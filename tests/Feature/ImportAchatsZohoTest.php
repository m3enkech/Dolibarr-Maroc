<?php

namespace Tests\Feature;

use App\Core\Tenancy\TenantContext;
use App\Models\User;
use App\Modules\Achats\Models\DocumentAchat;
use App\Modules\Achats\Models\PaiementFournisseur;
use App\Modules\Achats\Services\AchatService;
use App\Modules\Compta\Models\Compte;
use App\Modules\Compta\Models\Ecriture;
use App\Modules\Compta\Models\EcritureLigne;
use App\Modules\Compta\Models\Exercice;
use App\Modules\Compta\Models\Immobilisation;
use App\Modules\Integrations\Zoho\CorrespondanceComptesZoho;
use App\Modules\Integrations\Zoho\ImportAchatsZoho;
use App\Modules\Tiers\Models\Tiers;
use App\Modules\Tiers\Services\TiersService;
use App\Modules\Tresorerie\Models\OperationTresorerie;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Reprise des ACHATS depuis Zoho Books : factures fournisseurs, règlements,
 * dépenses hors facture.
 *
 * Zoho n'est jamais appelé : `Http::fake` rend des réponses bâties sur la
 * FORME réelle de l'organisation Media Desk (plan des comptes, comptes de
 * banque, dépenses lus en lecture seule par le connecteur), noms et montants
 * anonymisés. La forme des factures fournisseurs suit l'API Books v3
 * (/bills, /bills/{id} avec `line_items` et `payments`).
 */
class ImportAchatsZohoTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, int> appels reçus, par chemin */
    private array $appels = [];

    /** @var array{0: list<array>, 1: array<string, array>, 2: list<array>, 3: list<array>, 4: list<array>}|null ce que Zoho rend en ce moment */
    private ?array $donnees = null;

    /** @var array<string, int> chemin → statut d'erreur que Zoho rend */
    private array $pannes = [];

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('zoho.books', [
            'client_id' => '1000.TEST',
            'client_secret' => 'secret-de-test',
            'refresh_token' => '1000.refresh',
            'organization_id' => '20080363566',
            'accounts_url' => 'https://accounts.zoho.eu',
            'api_url' => 'https://www.zohoapis.eu/books/v3',
            'pause_entre_pages_ms' => 0,
            'pause_entre_details_ms' => 0,
        ]);

        Cache::flush();
    }

    /* ----------------------------- décor ---------------------------- */

    private function entreprise(string $email = 'admin@mediadesk.ma', string $nom = 'Media Desk'): void
    {
        $this->postJson('/api/v1/auth/register', [
            'company_name' => $nom, 'name' => 'Admin',
            'email' => $email, 'password' => 'password123',
        ])->assertCreated();

        app(TenantContext::class)->set(User::withoutGlobalScopes()->firstWhere('email', $email)->tenant);
    }

    /** Chez Media Desk, « Lodging » est un loyer : la décision que la proposition ne prend pas. */
    private function loyerDecide(): void
    {
        app(CorrespondanceComptesZoho::class)->associer('Lodging', '6131');
    }

    private function fournisseur(): Tiers
    {
        return app(TiersService::class)->create([
            'name' => 'IMPRIMERIE ALPHA', 'is_client' => false, 'is_supplier' => true,
            'source_systeme' => 'zoho_books', 'source_id' => 'vendeur-1',
        ]);
    }

    /** Le résumé de la LISTE des bills (sans lignes ni règlements). */
    private function resume(array $valeurs = []): array
    {
        return array_merge([
            'bill_id' => 'bill-1',
            'bill_number' => 'F-2025-118',
            'vendor_id' => 'vendeur-1',
            'vendor_name' => 'IMPRIMERIE ALPHA',
            'status' => 'paid',
            'date' => '2025-03-10',
            'due_date' => '2025-04-09',
            'currency_code' => 'MAD',
            'total' => 570,
            'balance' => 0,
        ], $valeurs);
    }

    /** Le DÉTAIL d'un bill : TVA mixte (20 % et 10 %), soldé par un règlement sur la banque. */
    private function detail(array $valeurs = [], ?array $lignes = null, ?array $paiements = null): array
    {
        // Books rend la TVA de la pièce : celle des lignes données, sauf avis contraire.
        if ($lignes !== null && ! array_key_exists('tax_total', $valeurs)) {
            $valeurs['tax_total'] = round(array_sum(array_map(
                fn ($l) => (float) ($l['item_total'] ?? 0) * (float) ($l['tax_percentage'] ?? 0) / 100,
                $lignes,
            )), 2);
        }

        return array_merge([
            'bill_id' => 'bill-1',
            'bill_number' => 'F-2025-118',
            'reference_number' => 'BC-77',
            'date' => '2025-03-10',
            'due_date' => '2025-04-09',
            'status' => 'paid',
            'vendor_id' => 'vendeur-1',
            'vendor_name' => 'IMPRIMERIE ALPHA',
            'currency_code' => 'MAD',
            'exchange_rate' => 1,
            'is_inclusive_tax' => false,
            'sub_total' => 500,
            'tax_total' => 70,
            'total' => 570,
            'balance' => 0,
            'adjustment' => 0,
            'line_items' => $lignes ?? [
                $this->ligne(['line_item_id' => 'l1', 'account_name' => 'Telephone Expense', 'name' => 'Forfait internet', 'quantity' => 1, 'rate' => 200, 'item_total' => 200, 'tax_percentage' => 20]),
                $this->ligne(['line_item_id' => 'l2', 'account_name' => 'Meals and Entertainment', 'name' => 'Repas client', 'quantity' => 2, 'rate' => 150, 'item_total' => 300, 'tax_percentage' => 10, 'tax_name' => 'TVA 10%']),
            ],
            'payments' => $paiements ?? [$this->paiement()],
        ], $valeurs);
    }

    private function ligne(array $valeurs): array
    {
        return array_merge([
            'item_id' => '',
            'account_id' => '238926000000000000',
            'description' => '',
            'tax_id' => '238926000000038202',
            'tax_name' => 'TVA',
            'tax_type' => 'tax',
        ], $valeurs);
    }

    private function paiement(array $valeurs = []): array
    {
        return array_merge([
            'payment_id' => 'paiement-1',
            'bill_payment_id' => 'bp-1',
            'bill_id' => 'bill-1',
            'payment_mode' => 'Bank Transfer',
            'date' => '2025-03-20',
            'reference_number' => 'VIR-0320',
            'amount' => 570,
            'paid_through_account_id' => 'banque-1',
            'paid_through_account_name' => 'BP',
        ], $valeurs);
    }

    /** Une dépense telle que la rend /expenses/{id} chez Media Desk (forme réelle, montant anonymisé). */
    private function depense(array $valeurs = []): array
    {
        return array_merge([
            'expense_id' => 'depense-1',
            'transaction_type' => 'expense',
            'account_id' => '238926000000000454',
            'account_name' => 'Lodging',
            'paid_through_account_id' => 'banque-1',
            'paid_through_account_name' => 'BP',
            'vendor_id' => '',
            'vendor_name' => '',
            'date' => '2025-06-01',
            'tax_id' => '',
            'tax_percentage' => 0,
            'currency_code' => 'MAD',
            'exchange_rate' => 1,
            'tax_amount' => 0,
            'sub_total' => 4500,
            'total' => 4500,
            'is_inclusive_tax' => false,
            'reference_number' => '',
            'description' => '',
            'is_personal' => false,
            'payment_mode' => 'Cash',
            'line_items' => [[
                'line_item_id' => 'dl1', 'account_id' => '238926000000000454', 'account_name' => 'Lodging',
                'description' => '', 'tax_amount' => 0, 'tax_id' => '', 'tax_percentage' => 0,
                'item_total' => 4500, 'amount' => 4500,
            ]],
        ], $valeurs);
    }

    /**
     * Zoho simulé. Les détails sont indexés par identifiant ; chaque appel est
     * compté par chemin, pour vérifier qu'un rejeu ne paie pas d'appel inutile.
     *
     * @param  list<array>  $bills
     * @param  array<string, array>  $details
     * @param  list<array>  $depenses
     * @param  list<array>  $avoirs
     */
    private function zoho(array $bills, array $details, array $depenses = [], array $avoirs = [], array $reglements = []): void
    {
        $this->appels = [];
        $premiereFois = $this->donnees === null;
        $this->donnees = [$bills, $details, $depenses, $avoirs, $reglements];

        // Un second Http::fake S'AJOUTE au premier, qui répondrait toujours :
        // la doublure est posée une fois et lit les données du moment.
        if (! $premiereFois) {
            return;
        }

        Http::fake(function (Request $requete) {
            [$bills, $details, $depenses, $avoirs, $reglements] = $this->donnees;

            if (str_contains($requete->url(), 'accounts.zoho.eu')) {
                return Http::response(['access_token' => 'jeton-test']);
            }

            $chemin = (string) parse_url($requete->url(), PHP_URL_PATH);
            $chemin = substr($chemin, strlen('/books/v3'));
            $this->appels[$chemin] = ($this->appels[$chemin] ?? 0) + 1;
            $page = ['page_context' => ['has_more_page' => false]];

            if (isset($this->pannes[$chemin])) {
                return Http::response(['code' => 57, 'message' => 'You are not authorized to perform this operation'], $this->pannes[$chemin]);
            }

            return match (true) {
                $chemin === '/vendorpayments' => Http::response(['code' => 0, 'vendorpayments' => $reglements] + $page),
                $chemin === '/settings/taxes' => Http::response(['code' => 0, 'taxes' => [
                    ['tax_id' => '238926000000038202', 'tax_name' => 'TVA', 'tax_percentage' => 20],
                    ['tax_id' => '238926000000038300', 'tax_name' => 'TVA GASOIL', 'tax_percentage' => 10],
                ]] + $page),
                $chemin === '/bills' => Http::response(['code' => 0, 'bills' => $bills] + $page),
                str_starts_with($chemin, '/bills/') => Http::response(['code' => 0, 'bill' => $details[substr($chemin, 7)] ?? []]),
                $chemin === '/vendorcredits' => Http::response(['code' => 0, 'vendorcredits' => $avoirs] + $page),
                $chemin === '/expenses' => Http::response(['code' => 0, 'expenses' => array_map(fn ($d) => array_intersect_key($d, array_flip([
                    'expense_id', 'date', 'account_name', 'paid_through_account_name', 'total', 'vendor_id', 'vendor_name', 'reference_number', 'is_personal',
                ])), $depenses)] + $page),
                str_starts_with($chemin, '/expenses/') => Http::response(['code' => 0, 'expense' => collect($depenses)->firstWhere('expense_id', substr($chemin, 10)) ?? []]),
                $chemin === '/bankaccounts' => Http::response(['code' => 0, 'bankaccounts' => [
                    ['account_id' => 'banque-1', 'account_name' => 'BP', 'account_type' => 'bank', 'currency_code' => 'MAD'],
                    ['account_id' => 'caisse-1', 'account_name' => 'Petty Cash', 'account_type' => 'cash', 'currency_code' => 'MAD'],
                    ['account_id' => 'transit-1', 'account_name' => 'Undeposited Funds', 'account_type' => 'cash', 'currency_code' => 'MAD'],
                ]] + $page),
                default => Http::response(['code' => 1, 'message' => 'inconnu'], 404),
            };
        });
    }

    private function importer(array $options = []): array
    {
        return app(ImportAchatsZoho::class)->executer($options);
    }

    /** Solde d'un compte (débit − crédit) dans un journal. */
    private function solde(string $code, ?string $journal = null): float
    {
        return round((float) EcritureLigne::query()
            ->join('ecritures', 'ecritures.id', '=', 'ecriture_lignes.ecriture_id')
            ->join('comptes', 'comptes.id', '=', 'ecriture_lignes.compte_id')
            ->where('ecritures.tenant_id', app(TenantContext::class)->id())
            ->where('comptes.code', $code)
            ->when($journal, fn ($q) => $q->where('ecritures.journal', $journal))
            ->selectRaw('COALESCE(SUM(ecriture_lignes.debit), 0) - COALESCE(SUM(ecriture_lignes.credit), 0) AS s')
            ->value('s'), 2);
    }

    /* ------------------------- factures ------------------------------ */

    public function test_une_facture_a_tva_mixte_arrive_avec_ses_charges_sa_tva_et_sa_dette(): void
    {
        $this->entreprise();
        $fournisseur = $this->fournisseur();
        $this->zoho([$this->resume()], ['bill-1' => $this->detail()]);

        $rapport = $this->importer();

        $this->assertSame(1, $rapport['factures']['reprises']);
        $this->assertSame(500.0, $rapport['factures']['ht']);
        $this->assertSame(70.0, $rapport['factures']['tva']);

        $facture = DocumentAchat::sole();
        $this->assertSame(DocumentAchat::TYPE_FACTURE, $facture->type);
        $this->assertSame($fournisseur->id, $facture->tiers_id);
        $this->assertSame('F-2025-118', $facture->ref_fournisseur);
        $this->assertSame('2025-03-10', $facture->date_document->toDateString());
        $this->assertSame('500.00', $facture->total_ht);
        $this->assertSame('70.00', $facture->total_tva);
        $this->assertSame('570.00', $facture->total_ttc);
        $this->assertSame('bill-1', $facture->source_id);

        // L'écriture d'achat : chaque ligne sous le compte de SA correspondance.
        $this->assertSame(200.0, $this->solde('6145', Ecriture::JOURNAL_ACHATS), 'Telephone Expense → 6145.');
        $this->assertSame(300.0, $this->solde('6143', Ecriture::JOURNAL_ACHATS), 'Meals and Entertainment → 6143.');
        $this->assertSame(70.0, $this->solde('34552', Ecriture::JOURNAL_ACHATS), 'TVA 20 % + 10 % récupérable sur charges.');
        $this->assertSame(-570.0, $this->solde('4411', Ecriture::JOURNAL_ACHATS));
        $this->assertSame($fournisseur->id, EcritureLigne::whereHas('compte', fn ($q) => $q->where('code', '4411'))->value('tiers_id'));

        // Le règlement : soldé, sur la banque, au journal de trésorerie.
        $this->assertSame(DocumentAchat::STATUT_PAYE, $facture->fresh()->statut);
        $paiement = PaiementFournisseur::sole();
        $this->assertSame('bp-1', $paiement->source_id);
        $this->assertSame('virement', $paiement->mode);
        $this->assertSame('2025-03-20', $paiement->date_paiement->toDateString());
        $this->assertSame(-570.0, $this->solde('5141', Ecriture::JOURNAL_TRESORERIE));
        $this->assertSame(0.0, $this->solde('4411'), 'Dette née puis soldée.');
        $this->assertSame(1, $rapport['paiements']['repris']);
    }

    public function test_une_ligne_d_immobilisation_porte_sa_tva_en_34551(): void
    {
        $this->entreprise();
        $this->fournisseur();
        $this->zoho([$this->resume(['total' => 1440, 'status' => 'open', 'balance' => 1440])], ['bill-1' => $this->detail(
            ['total' => 1440, 'status' => 'open', 'balance' => 1440],
            [
                $this->ligne(['account_name' => 'Furniture and Equipment', 'name' => 'Bureau direction', 'quantity' => 1, 'rate' => 1000, 'item_total' => 1000, 'tax_percentage' => 20]),
                $this->ligne(['account_name' => 'Office Supplies', 'name' => 'Ramettes', 'quantity' => 10, 'rate' => 20, 'item_total' => 200, 'tax_percentage' => 20]),
            ],
            [],
        )]);

        $this->importer();

        $this->assertSame(1000.0, $this->solde('2352'), 'Furniture and Equipment → 2352.');
        $this->assertSame(200.0, $this->solde('34551'), 'TVA sur immobilisation.');
        $this->assertSame(40.0, $this->solde('34552'), 'TVA sur charges.');
        $this->assertSame(-1440.0, $this->solde('4411'));
        $this->assertSame(0, Immobilisation::count(), 'Pas de fiche d\'immobilisation créée par la reprise.');
        $this->assertSame(DocumentAchat::STATUT_VALIDE, DocumentAchat::sole()->statut);
    }

    public function test_une_facture_partiellement_payee_garde_son_reste_du(): void
    {
        $this->entreprise();
        $this->fournisseur();
        $this->zoho(
            [$this->resume(['status' => 'partially_paid', 'balance' => 370])],
            ['bill-1' => $this->detail(['status' => 'partially_paid', 'balance' => 370], null, [$this->paiement(['amount' => 200])])],
        );

        $rapport = $this->importer();

        $facture = DocumentAchat::sole();
        $this->assertSame(DocumentAchat::STATUT_VALIDE, $facture->statut);
        $this->assertSame(370.0, $facture->resteAPayer());
        $this->assertSame(-370.0, $this->solde('4411'), 'La dette fournisseur restante.');
        $this->assertSame(200.0, $rapport['paiements']['montant']);
    }

    public function test_un_reglement_par_caisse_passe_en_especes_sur_la_caisse(): void
    {
        $this->entreprise();
        $this->fournisseur();
        $this->zoho([$this->resume()], ['bill-1' => $this->detail([], null, [$this->paiement([
            'payment_mode' => 'Cash', 'paid_through_account_id' => 'caisse-1', 'paid_through_account_name' => 'Petty Cash',
        ])])]);

        $this->importer();

        $this->assertSame('especes', PaiementFournisseur::sole()->mode);
        $this->assertSame(-570.0, $this->solde('5161'));
    }

    public function test_le_rejeu_ne_cree_aucun_doublon_et_ne_relit_pas_le_detail(): void
    {
        $this->entreprise();
        $this->fournisseur();
        $this->loyerDecide();
        $this->zoho([$this->resume()], ['bill-1' => $this->detail()], [$this->depense()]);

        $this->importer();
        $this->zoho([$this->resume()], ['bill-1' => $this->detail()], [$this->depense()]);
        $rapport = $this->importer();

        $this->assertSame(1, $rapport['factures']['deja_presentes']);
        $this->assertSame(1, $rapport['depenses']['deja_presentes']);
        $this->assertSame(1, DocumentAchat::count());
        $this->assertSame(1, PaiementFournisseur::count());
        $this->assertSame(1, OperationTresorerie::count());
        $this->assertArrayNotHasKey('/bills/bill-1', $this->appels, 'Une facture complète ne coûte pas son appel au rejeu.');
        $this->assertArrayNotHasKey('/expenses/depense-1', $this->appels);
    }

    public function test_le_rejeu_ajoute_les_reglements_manquants_meme_apres_sans_paiements(): void
    {
        $this->entreprise();
        $this->fournisseur();
        $this->zoho([$this->resume()], ['bill-1' => $this->detail()]);

        $premier = $this->importer(['avec_paiements' => false]);
        $this->assertSame(0, PaiementFournisseur::count());
        $this->assertSame(1, $premier['factures']['reprises']);

        $second = $this->importer();

        $this->assertSame(1, $second['factures']['completees'], 'Le défaut des ventes ne doit pas se reproduire. '.json_encode($second['details'], JSON_UNESCAPED_UNICODE));
        $this->assertSame(1, PaiementFournisseur::count());
        $this->assertSame(DocumentAchat::STATUT_PAYE, DocumentAchat::sole()->statut);
        $this->assertSame(1, DocumentAchat::count());
    }

    public function test_le_rejeu_ajoute_un_reglement_survenu_depuis(): void
    {
        $this->entreprise();
        $this->fournisseur();
        $premierReglement = $this->paiement(['amount' => 200]);
        $this->zoho(
            [$this->resume(['status' => 'partially_paid', 'balance' => 370])],
            ['bill-1' => $this->detail(['balance' => 370], null, [$premierReglement])],
        );
        $this->importer();

        // Entre-temps, le solde a été réglé chez Books.
        $this->zoho([$this->resume()], ['bill-1' => $this->detail([], null, [
            $premierReglement,
            $this->paiement(['payment_id' => 'paiement-2', 'bill_payment_id' => 'bp-2', 'amount' => 370, 'date' => '2025-04-02']),
        ])]);
        $rapport = $this->importer();

        $this->assertSame(1, $rapport['factures']['completees'], json_encode($rapport['details'], JSON_UNESCAPED_UNICODE));
        $this->assertSame(1, $rapport['paiements']['repris'], 'Seul le règlement manquant est ajouté.');
        $this->assertSame(2, PaiementFournisseur::count());
        $this->assertSame(0.0, DocumentAchat::sole()->resteAPayer());
    }

    public function test_un_compte_sans_correspondance_fait_refuser_la_piece_et_se_nomme(): void
    {
        $this->entreprise();
        $this->fournisseur();
        $detail = $this->detail([], [
            $this->ligne(['account_name' => 'Uncategorized', 'quantity' => 1, 'rate' => 475, 'item_total' => 475, 'tax_percentage' => 20]),
        ], []);
        $this->zoho([$this->resume(['status' => 'open', 'balance' => 570])], ['bill-1' => $detail]);

        $rapport = $this->importer();

        $this->assertSame(1, $rapport['factures']['refusees']);
        $this->assertStringContainsString('« Uncategorized »', $rapport['details'][0]['raison']);
        $this->assertSame(0, DocumentAchat::count());
        $this->assertSame(0, Ecriture::count(), 'Jamais de compte d\'attente silencieux.');

        // La décision de l'entreprise débloque la pièce au rejeu.
        app(CorrespondanceComptesZoho::class)->associer('Uncategorized', '6126');
        $rapport = $this->importer();

        $this->assertSame(1, $rapport['factures']['reprises']);
        $this->assertSame(475.0, $this->solde('6126'));
    }

    public function test_un_exercice_clos_fait_refuser_la_piece_sans_arreter_l_import(): void
    {
        $this->entreprise();
        $this->fournisseur();
        Exercice::create(['annee' => 2024, 'resultat' => 0, 'cloture_at' => now()]);

        $ancienne = $this->detail(['bill_id' => 'bill-0', 'date' => '2024-11-05'], null, [$this->paiement(['bill_payment_id' => 'bp-0', 'date' => '2024-11-20'])]);
        $this->zoho(
            [$this->resume(['bill_id' => 'bill-0', 'date' => '2024-11-05']), $this->resume()],
            ['bill-0' => $ancienne, 'bill-1' => $this->detail()],
        );

        $rapport = $this->importer();

        $this->assertSame(2024, $rapport['exercice_clos']);
        $this->assertSame(1, $rapport['factures']['refusees']);
        $this->assertSame(1, $rapport['factures']['reprises'], 'La facture de 2025 passe quand même.');
        $this->assertStringContainsString('clôturé', $rapport['details'][0]['raison']);
        $this->assertSame('bill-1', DocumentAchat::sole()->source_id);
    }

    public function test_un_total_incoherent_fait_refuser_la_piece(): void
    {
        $this->entreprise();
        $this->fournisseur();
        $this->zoho([$this->resume(['total' => 640])], ['bill-1' => $this->detail(['total' => 640], null, [])]);

        $rapport = $this->importer();

        $this->assertSame(1, $rapport['factures']['refusees']);
        $this->assertStringContainsString('total incohérent', $rapport['details'][0]['raison']);
        $this->assertSame(0, DocumentAchat::count());
        $this->assertSame(0, Ecriture::count());
    }

    public function test_un_ecart_d_arrondi_borne_est_absorbe(): void
    {
        $this->entreprise();
        $this->fournisseur();
        // 300 impressions à 0,93333 : Books dit 280,00 HT, deux décimales donnent 279,00.
        $this->zoho([$this->resume(['total' => 336, 'status' => 'open', 'balance' => 336])], ['bill-1' => $this->detail(
            ['total' => 336, 'balance' => 336],
            [$this->ligne(['account_name' => 'Printing and Stationery', 'quantity' => 300, 'rate' => 0.93333, 'item_total' => 280, 'tax_percentage' => 20])],
            [],
        )]);

        $rapport = $this->importer();

        $this->assertSame(1, $rapport['factures']['reprises']);
        $this->assertSame('336.00', DocumentAchat::sole()->total_ttc);
        $this->assertSame(-336.0, $this->solde('4411'));
        $this->assertStringContainsString('écart d\'arrondi', $rapport['details'][0]['raison']);
    }

    public function test_brouillons_et_annulees_sont_ignores_et_les_avoirs_signales(): void
    {
        $this->entreprise();
        $this->fournisseur();
        $this->zoho(
            [$this->resume(['bill_id' => 'b-d', 'status' => 'draft']), $this->resume(['bill_id' => 'b-v', 'status' => 'void'])],
            [],
            [],
            [['vendor_credit_id' => 'avoir-1', 'vendor_credit_number' => 'AV-3', 'status' => 'open', 'date' => '2025-05-02', 'vendor_name' => 'IMPRIMERIE ALPHA', 'total' => 120]],
        );

        $rapport = $this->importer();

        $this->assertSame(2, $rapport['factures']['ignorees']);
        $this->assertSame(1, $rapport['avoirs_signales']);
        $this->assertSame(0, DocumentAchat::count());
        $this->assertArrayNotHasKey('/bills/b-d', $this->appels);
    }

    public function test_un_fournisseur_inconnu_fait_refuser_la_facture(): void
    {
        $this->entreprise();
        $this->zoho([$this->resume()], ['bill-1' => $this->detail()]);

        $rapport = $this->importer();

        $this->assertSame(1, $rapport['factures']['refusees']);
        $this->assertStringContainsString('zoho:import-tiers', $rapport['details'][0]['raison']);
        $this->assertSame(0, Tiers::count(), 'Aucun fournisseur créé au passage.');
    }

    /* -------------------------- dépenses ----------------------------- */

    public function test_lodging_n_a_pas_de_proposition_la_depense_attend_la_decision(): void
    {
        $this->entreprise();
        $this->zoho([], [], [$this->depense()]);

        $rapport = $this->importer();

        $this->assertSame(1, $rapport['depenses']['refusees'], 'Ni 6131 ni 6143 sans décision : jamais de rangement silencieux.');
        $this->assertStringContainsString('« Lodging »', $rapport['details'][0]['raison']);
        $this->assertSame(0, OperationTresorerie::count());

        $this->loyerDecide();
        $this->assertSame(1, $this->importer()['depenses']['reprises']);
        $this->assertSame('6131', OperationTresorerie::sole()->compteContrepartie->code);
    }

    public function test_une_depense_devient_une_depense_de_tresorerie_rejouable(): void
    {
        $this->entreprise();
        $this->loyerDecide();
        $this->zoho([], [], [
            $this->depense(),
            $this->depense([
                'expense_id' => 'depense-2', 'account_name' => 'Telephone Expense', 'total' => 1200, 'sub_total' => 1000,
                'tax_amount' => 200, 'tax_percentage' => 20, 'description' => 'Abonnement fibre', 'reference_number' => 'FAC-TEL-9',
                'line_items' => [['account_name' => 'Telephone Expense', 'tax_percentage' => 20, 'tax_amount' => 200, 'item_total' => 1000]],
            ]),
        ]);

        $rapport = $this->importer();

        $this->assertSame(2, $rapport['depenses']['reprises']);
        $this->assertSame(5700.0, $rapport['depenses']['ttc']);
        $this->assertSame(200.0, $rapport['depenses']['tva']);

        $loyer = OperationTresorerie::where('source_id', 'depense-1')->sole();
        $this->assertSame(OperationTresorerie::TYPE_DEPENSE, $loyer->type);
        $this->assertSame('4500.00', $loyer->montant);
        $this->assertSame('6131', $loyer->compteContrepartie->code, 'Lodging → 6131 (décision de l\'entreprise).');
        $this->assertSame('2025-06-01', $loyer->date_operation->toDateString());

        $this->assertSame(1000.0, $this->solde('6145'));
        $this->assertSame(200.0, $this->solde('34552'));
        $this->assertSame(-5700.0, $this->solde('5141'), 'Payées par la banque « BP ».');

        $this->importer();
        $this->assertSame(2, OperationTresorerie::count(), 'Rejouable sans doublon.');
    }

    public function test_une_depense_a_un_taux_hors_bareme_est_refusee(): void
    {
        $this->entreprise();
        $this->zoho([], [], [$this->depense([
            'account_name' => 'Office Supplies', 'tax_percentage' => 15, 'tax_amount' => 587.0, 'total' => 4500,
            'line_items' => [['account_name' => 'Office Supplies', 'tax_percentage' => 15]],
        ])]);

        $rapport = $this->importer();

        $this->assertSame(1, $rapport['depenses']['refusees']);
        $this->assertStringContainsString('15 %', $rapport['details'][0]['raison']);
        $this->assertSame(0, OperationTresorerie::count());
    }

    /* ---------------------- simulation, cloisonnement ---------------- */

    public function test_la_simulation_annonce_le_resultat_sans_rien_ecrire(): void
    {
        $this->entreprise();
        $this->fournisseur();
        $this->loyerDecide();
        $this->zoho([$this->resume()], ['bill-1' => $this->detail()], [$this->depense()]);

        $rapport = $this->importer(['simulation' => true]);

        $this->assertSame(1, $rapport['factures']['reprises']);
        $this->assertSame(1, $rapport['paiements']['repris'], 'Le règlement est joué, lui aussi.');
        $this->assertSame(1, $rapport['depenses']['reprises']);
        $this->assertSame(0, DocumentAchat::count());
        $this->assertSame(0, PaiementFournisseur::count());
        $this->assertSame(0, OperationTresorerie::count());
        $this->assertSame(0, Ecriture::count());

        // Et le passage réel qui suit reprend tout.
        $reel = $this->importer();
        $this->assertSame(1, $reel['factures']['reprises']);
        $this->assertSame(1, PaiementFournisseur::count());
    }

    public function test_deux_entreprises_restent_cloisonnees(): void
    {
        $this->entreprise('a@alpha.ma', 'Alpha');
        $this->fournisseur();
        app(CorrespondanceComptesZoho::class)->associer('Lodging', '6131');
        $this->zoho([$this->resume()], ['bill-1' => $this->detail()], [$this->depense()]);
        $this->importer();
        $tenantA = app(TenantContext::class)->id();

        $this->entreprise('b@beta.ma', 'Beta');
        $this->assertSame(0, DocumentAchat::count(), 'Les achats d\'Alpha sont invisibles chez Beta.');
        $this->assertSame(0, OperationTresorerie::count());

        // Mêmes identifiants Zoho chez Beta : ni « déjà présente », ni la
        // décision d'Alpha sur « Lodging ».
        $this->fournisseur();
        $rapport = $this->importer();

        $this->assertSame(1, $rapport['factures']['reprises']);
        $this->assertSame(1, DocumentAchat::count());
        $this->assertSame(1, $rapport['depenses']['refusees'], 'Beta n\'a rien décidé pour « Lodging ».');
        $this->assertSame(0, OperationTresorerie::count());
        $this->assertSame(2, DocumentAchat::withoutGlobalScopes()->count());
        $this->assertSame('6131', OperationTresorerie::withoutGlobalScopes()->where('tenant_id', $tenantA)->sole()->compteContrepartie()->withoutGlobalScopes()->value('code'));
    }
    /* ---------------------- correspondance, commandes ---------------- */

    public function test_zoho_comptes_affiche_et_ajuste_la_correspondance(): void
    {
        $this->entreprise();

        $this->artisan('zoho:comptes', ['email' => 'admin@mediadesk.ma', '--hors-ligne' => true, '--associer' => ['Lodging=6131', 'Rent Expense=']])
            ->expectsOutputToContain('« Lodging » → 6131.')
            ->expectsOutputToContain('« Rent Expense » : aucune correspondance')
            ->assertSuccessful();

        $correspondance = app(CorrespondanceComptesZoho::class);
        $this->assertSame(['code' => '6131', 'origine' => 'entreprise'], $correspondance->resoudre('lodging'));
        $this->assertSame(['code' => null, 'origine' => 'entreprise'], $correspondance->resoudre('Rent Expense'));
        $this->assertSame(['code' => '6147', 'origine' => 'proposition'], $correspondance->resoudre('Bank Fees and Charges'));

        $this->artisan('zoho:comptes', ['email' => 'admin@mediadesk.ma', '--hors-ligne' => true, '--associer' => ['Lodging=9999']])
            ->expectsOutputToContain('n\'existe pas au plan comptable')
            ->assertFailed();

        $this->artisan('zoho:comptes', ['email' => 'admin@mediadesk.ma', '--hors-ligne' => true, '--retirer' => ['Lodging']])
            ->assertSuccessful();
        $this->assertSame(['code' => null, 'origine' => 'aucune'], app(CorrespondanceComptesZoho::class)->resoudre('Lodging'),
            'Retirée, la décision laisse « Lodging » sans correspondance : la proposition n\'en a pas.');

        $this->artisan('zoho:comptes', ['email' => 'admin@mediadesk.ma', '--hors-ligne' => true, '--tva' => ['TVA GASOIL=non-deductible']])
            ->expectsOutputToContain('TVA NON déductible')
            ->assertSuccessful();
        $this->assertSame(['deductible' => false, 'origine' => 'entreprise'], app(CorrespondanceComptesZoho::class)->resoudreTva('tva gasoil'));

        $this->artisan('zoho:comptes', ['email' => 'admin@mediadesk.ma', '--hors-ligne' => true, '--tva' => ['TVA GASOIL=peut-etre']])
            ->assertFailed();
        $this->artisan('zoho:comptes', ['email' => 'admin@mediadesk.ma', '--hors-ligne' => true, '--tva' => ['TVA GASOIL=']])
            ->assertSuccessful();
        $this->assertSame(['deductible' => null, 'origine' => 'aucune'], app(CorrespondanceComptesZoho::class)->resoudreTva('TVA GASOIL'));
    }

    public function test_zoho_import_achats_rend_son_bilan_et_son_journal(): void
    {
        $this->entreprise();
        $this->fournisseur();
        $this->zoho([$this->resume()], ['bill-1' => $this->detail([], [
            $this->ligne(['account_name' => 'Other Expenses', 'quantity' => 1, 'rate' => 475, 'item_total' => 475, 'tax_percentage' => 20]),
        ])]);
        $journal = tempnam(sys_get_temp_dir(), 'achats');

        $this->artisan('zoho:import-achats', ['email' => 'admin@mediadesk.ma', '--simulation' => true, '--journal' => $journal])
            ->expectsOutputToContain('Comptes de Books sans correspondance CGNC')
            ->assertSuccessful();

        $csv = file_get_contents($journal);
        @unlink($journal);
        $this->assertStringContainsString('piece;zoho_id;numero;date;fournisseur;total;ht;tva;action;raison', $csv);
        $this->assertStringContainsString('« Other Expenses »', $csv);
        $this->assertSame(0, DocumentAchat::count());
    }

    /* ---------------- revue : arrondi, remise, TVA ------------------- */

    public function test_une_remise_d_en_tete_est_refusee_et_jamais_prise_pour_un_arrondi(): void
    {
        $this->entreprise();
        $this->fournisseur();
        // 10 000 flyers à 0,50 HT, 20 %, remise d'en-tête de 50 : 5 950 chez Books.
        $lignes = [$this->ligne(['account_name' => 'Advertising And Marketing', 'name' => 'Flyers', 'quantity' => 10000, 'rate' => 0.5, 'item_total' => 5000, 'tax_percentage' => 20])];
        $this->zoho([$this->resume(['total' => 5950, 'status' => 'open', 'balance' => 5950])], ['bill-1' => $this->detail(
            ['total' => 5950, 'balance' => 5950, 'discount' => 50, 'discount_amount' => 50, 'discount_type' => 'entity_level', 'tax_total' => 990],
            $lignes,
            [],
        )]);

        $rapport = $this->importer();

        $this->assertSame(1, $rapport['factures']['refusees']);
        $this->assertStringContainsString('remise d\'en-tête de 50.00 MAD', $rapport['details'][0]['raison']);
        $this->assertSame(0, Ecriture::count());

        // Même écart SANS champ de remise : le budget d'arrondi est celui de
        // l'arrondi réellement fait (aucun, le prix a deux décimales), pas
        // un demi-centime par unité qui couvrirait 60 MAD.
        $this->zoho([$this->resume(['total' => 5950, 'status' => 'open', 'balance' => 5950])], ['bill-1' => $this->detail(
            ['total' => 5950, 'balance' => 5950, 'tax_total' => 990],
            $lignes,
            [],
        )]);

        $rapport = $this->importer();

        $this->assertSame(1, $rapport['factures']['refusees']);
        $this->assertStringContainsString('total incohérent', $rapport['details'][0]['raison']);
        $this->assertSame(0, DocumentAchat::count());
    }

    public function test_la_tva_gasoil_est_a_trancher_puis_laissee_dans_la_charge(): void
    {
        $this->entreprise();
        $this->fournisseur();
        $this->loyerDecide();
        $gasoil = $this->detail([], [
            $this->ligne(['account_name' => 'Telephone Expense', 'name' => 'Forfait internet', 'quantity' => 1, 'rate' => 200, 'item_total' => 200, 'tax_percentage' => 20]),
            // La taxe n'est connue que par son identifiant : son nom vient de /settings/taxes.
            $this->ligne(['account_name' => 'Fuel/Mileage Expenses', 'name' => 'Gasoil', 'quantity' => 2, 'rate' => 150, 'item_total' => 300, 'tax_percentage' => 10, 'tax_name' => '', 'tax_id' => '238926000000038300']),
        ], []);
        $depenseGasoil = $this->depense([
            'expense_id' => 'depense-g', 'account_name' => 'Fuel/Mileage Expenses', 'total' => 1100, 'tax_amount' => 100,
            'tax_percentage' => 10, 'tax_name' => 'TVA GASOIL',
            'line_items' => [['account_name' => 'Fuel/Mileage Expenses', 'tax_percentage' => 10, 'tax_name' => 'TVA GASOIL']],
        ]);
        $this->zoho([$this->resume(['status' => 'open', 'balance' => 570])], ['bill-1' => $gasoil + ['balance' => 570]], [$depenseGasoil]);

        $rapport = $this->importer();

        $this->assertSame(1, $rapport['factures']['refusees']);
        $this->assertSame(1, $rapport['depenses']['refusees']);
        $this->assertStringContainsString('« TVA GASOIL » : droit à déduction à trancher', $rapport['details'][0]['raison']);
        $this->assertSame(0, Ecriture::count());

        app(CorrespondanceComptesZoho::class)->deciderTva('TVA GASOIL', CorrespondanceComptesZoho::NON_DEDUCTIBLE);
        $rapport = $this->importer();

        $this->assertSame(1, $rapport['factures']['reprises']);
        $this->assertSame(1, $rapport['depenses']['reprises']);
        $this->assertStringContainsString('TVA non déductible de 30.00', $rapport['details'][0]['raison']);
        $this->assertSame('70.00', DocumentAchat::sole()->total_tva, 'La facture garde la TVA qu\'elle porte…');
        $this->assertSame(330.0 + 1100.0, $this->solde('6125'), '…mais la TVA gasoil reste dans la charge (facture et dépense).');
        $this->assertSame(40.0, $this->solde('34552'), 'Seule la TVA du forfait internet est récupérable.');
        $this->assertSame(-570.0, $this->solde('4411'));
    }

    public function test_un_taux_hors_bareme_fait_refuser_la_facture_comme_la_depense(): void
    {
        $this->entreprise();
        $this->fournisseur();
        $this->zoho([$this->resume(['total' => 575])], ['bill-1' => $this->detail(['total' => 575], [
            $this->ligne(['account_name' => 'Office Supplies', 'quantity' => 1, 'rate' => 500, 'item_total' => 500, 'tax_percentage' => 15]),
        ], [])]);

        $rapport = $this->importer();

        $this->assertSame(1, $rapport['factures']['refusees']);
        $this->assertStringContainsString('15 % hors barème', $rapport['details'][0]['raison']);
        $this->assertSame(0, DocumentAchat::count());
    }

    public function test_une_tva_perdue_en_route_fait_refuser_la_facture(): void
    {
        $this->entreprise();
        $this->fournisseur();
        // Facture TTC : 120 dont 20 de TVA chez Books, mais la ligne ne porte pas son taux.
        $sansTaux = $this->ligne(['account_name' => 'Telephone Expense', 'quantity' => 1, 'rate' => 120, 'item_total' => 120, 'tax_id' => '']);
        $this->zoho([$this->resume(['total' => 120, 'status' => 'open', 'balance' => 120])], ['bill-1' => $this->detail(
            ['total' => 120, 'balance' => 120, 'is_inclusive_tax' => true, 'sub_total' => 100, 'tax_total' => 20],
            [$sansTaux],
            [],
        )]);

        $rapport = $this->importer();

        $this->assertSame(1, $rapport['factures']['refusees']);
        $this->assertStringContainsString('TVA incohérente : 20.00 chez Books, 0.00', $rapport['details'][0]['raison']);
        $this->assertSame(0, Ecriture::count());

        // Une taxe nommée sans taux est refusée d'emblée, sans compter sur tax_total.
        $this->zoho([$this->resume(['total' => 120, 'status' => 'open', 'balance' => 120])], ['bill-1' => $this->detail(
            ['total' => 120, 'balance' => 120, 'is_inclusive_tax' => true],
            [array_merge($sansTaux, ['tax_id' => '238926000000038202'])],
            [],
        )]);

        $this->assertStringContainsString('sans taux', $this->importer()['details'][0]['raison']);
    }

    /* ---------------- revue : avoirs, avances, doublons --------------- */

    public function test_un_avoir_impute_est_chiffre_et_ne_fait_pas_relire_la_facture(): void
    {
        $this->entreprise();
        $this->fournisseur();
        // 570 TTC : 500 payés par la banque, 70 soldés par un avoir chez Books.
        $detail = $this->detail(['vendor_credits' => [['vendor_credit_id' => 'avoir-7', 'vendor_credit_number' => 'AV-7', 'amount' => 70]]],
            null, [$this->paiement(['amount' => 500])]);
        $this->zoho([$this->resume()], ['bill-1' => $detail]);

        $rapport = $this->importer();

        $this->assertSame(1, $rapport['factures']['reprises']);
        $this->assertSame(['factures' => 1, 'montant' => 70.0], $rapport['avoirs_imputes']);
        $this->assertStringContainsString('70.00 par avoir AV-7 NON repris', $rapport['details'][0]['raison']);
        $facture = DocumentAchat::sole();
        $this->assertSame(70.0, $facture->resteAPayer(), 'Le reste dû de Dolibarr, expliqué par le rapport.');
        $this->assertSame(70.0, (float) $facture->source_solde_par_avoir);
        $this->assertSame(-70.0, $this->solde('4411'));

        $this->zoho([$this->resume()], ['bill-1' => $detail]);
        $rejeu = $this->importer();

        $this->assertSame(1, $rejeu['factures']['deja_presentes']);
        $this->assertArrayNotHasKey('/bills/bill-1', $this->appels, 'L\'avoir connu ne fait plus relire la facture.');
        $this->assertSame(1, PaiementFournisseur::count());
    }

    public function test_un_reglement_fournisseur_non_impute_est_signale(): void
    {
        $this->entreprise();
        $this->zoho([], [], [], [], [
            ['payment_id' => 'vp-9', 'vendor_name' => 'IMPRIMERIE ALPHA', 'date' => '2025-02-01', 'amount' => 10000, 'balance' => 10000, 'paid_through_account_name' => 'BP'],
            ['payment_id' => 'vp-1', 'vendor_name' => 'IMPRIMERIE ALPHA', 'date' => '2025-03-20', 'amount' => 570, 'balance' => 0, 'paid_through_account_name' => 'BP'],
        ]);

        $rapport = $this->importer();

        $this->assertSame(['nombre' => 1, 'montant' => 10000.0], $rapport['avances_signalees']);
        $ligne = collect($rapport['details'])->firstWhere('piece', 'reglement');
        $this->assertSame('vp-9', $ligne['zoho_id']);
        $this->assertStringContainsString('10000.00 ne sont imputés à aucune facture', $ligne['raison']);
    }

    public function test_une_facture_ressaisie_chez_books_n_est_pas_reprise_deux_fois(): void
    {
        $this->entreprise();
        $this->fournisseur();
        $this->zoho([$this->resume()], ['bill-1' => $this->detail()]);
        $this->importer();

        // Supprimée puis ressaisie à l'identique chez Books, sous un autre identifiant.
        $this->zoho([$this->resume(['bill_id' => 'bill-9'])], ['bill-9' => $this->detail(['bill_id' => 'bill-9'], null, [
            $this->paiement(['bill_payment_id' => 'bp-9', 'bill_id' => 'bill-9']),
        ])]);
        $rapport = $this->importer();

        $this->assertSame(1, $rapport['factures']['refusees']);
        $this->assertStringContainsString('déjà reprise de Books sous l\'identifiant bill-1', $rapport['details'][0]['raison']);
        $this->assertSame(1, DocumentAchat::count());
        $this->assertSame(-570.0, $this->solde('4411', Ecriture::JOURNAL_ACHATS));

        // Et la facture reprise que Books ne liste plus est nommée.
        $this->assertSame(1, $rapport['factures_disparues']);
        $this->assertStringContainsString('absente de Books', collect($rapport['details'])->firstWhere('zoho_id', 'bill-1')['raison']);
    }

    public function test_une_facture_annulee_chez_books_apres_sa_reprise_est_signalee(): void
    {
        $this->entreprise();
        $this->fournisseur();
        $this->zoho([$this->resume()], ['bill-1' => $this->detail()]);
        $this->importer();

        $this->zoho([$this->resume(['status' => 'void'])], []);
        $rapport = $this->importer();

        $this->assertSame('signale', $rapport['details'][0]['action']);
        $this->assertStringContainsString('APRÈS sa reprise', $rapport['details'][0]['raison']);
    }

    /* ---------------- revue : erreurs visibles ----------------------- */

    public function test_des_types_de_tresorerie_illisibles_sont_dits(): void
    {
        $this->entreprise();
        $this->loyerDecide();
        $this->pannes = ['/bankaccounts' => 401];
        $this->zoho([], [], [$this->depense()]);

        $rapport = $this->importer();

        $this->assertSame(1, $rapport['depenses']['refusees']);
        $this->assertStringContainsString('types des comptes de paiement de Books illisibles : HTTP request returned status code 401', $rapport['details'][0]['raison']);
        $this->assertStringContainsString('banking.READ', implode(' ', $rapport['avertissements']));
    }

    public function test_un_echec_reseau_au_complement_des_reglements_est_compte_et_visible(): void
    {
        $this->entreprise();
        $this->fournisseur();
        $this->zoho([$this->resume()], ['bill-1' => $this->detail()]);
        $this->importer(['avec_paiements' => false]);

        $this->pannes = ['/bills/bill-1' => 500];
        $rapport = $this->importer();

        $this->assertSame(1, $rapport['paiements']['refuses']);
        $this->assertSame('refuse', $rapport['details'][0]['action']);
        $this->assertStringContainsString('570.00 réglés chez Books n\'ont pu être relus', $rapport['details'][0]['raison']);
        $this->assertSame(0, PaiementFournisseur::count());
    }

    public function test_un_reglement_en_especes_au_dela_du_seuil_signale_la_tva(): void
    {
        $this->entreprise();
        $this->fournisseur();
        $this->zoho([$this->resume(['total' => 6000])], ['bill-1' => $this->detail(['total' => 6000], [
            $this->ligne(['account_name' => 'Office Supplies', 'quantity' => 1, 'rate' => 5000, 'item_total' => 5000, 'tax_percentage' => 20]),
        ], [$this->paiement(['amount' => 6000, 'payment_mode' => 'Cash', 'paid_through_account_id' => 'caisse-1', 'paid_through_account_name' => 'Petty Cash'])])]);

        $rapport = $this->importer();

        $this->assertSame(1, $rapport['paiements']['repris']);
        $this->assertStringContainsString('art. 106-II', $rapport['details'][0]['raison']);
    }

    /* ------------- compte courant d'associé (« Petty Cash » → 4463) ------------- */

    /** Décision de Media Desk du 2026-12-13 : ce que « Petty Cash » paie, c'est l'argent d'un associé. */
    private function pettyCashAuCompteCourant(): void
    {
        app(CorrespondanceComptesZoho::class)->associer('Petty Cash', '4463', 'cash');
    }

    /** Une dépense de fournitures payée par « Petty Cash », 1 200 TTC dont 200 de TVA. */
    private function depensePettyCash(array $valeurs = []): array
    {
        return $this->depense(array_merge([
            'expense_id' => 'depense-pc', 'account_name' => 'Office Supplies', 'total' => 1200, 'sub_total' => 1000,
            'tax_amount' => 200, 'tax_percentage' => 20, 'description' => 'Cartouches', 'payment_mode' => 'Cash',
            'paid_through_account_id' => 'caisse-1', 'paid_through_account_name' => 'Petty Cash',
            'line_items' => [['account_name' => 'Office Supplies', 'tax_percentage' => 20, 'tax_amount' => 200, 'item_total' => 1000]],
        ], $valeurs));
    }

    public function test_une_depense_petty_cash_passe_au_compte_courant_d_associe_en_od_equilibree(): void
    {
        $this->entreprise();
        $this->pettyCashAuCompteCourant();
        $this->zoho([], [], [$this->depensePettyCash()]);

        $rapport = $this->importer();

        $this->assertSame(1, $rapport['depenses']['reprises']);
        $this->assertSame(['depenses' => 1, 'reglements' => 0, 'montant' => 1200.0], $rapport['compte_courant_associe']);
        $this->assertStringContainsString('compte courant 4463', $rapport['details'][0]['raison']);

        // Une écriture OD, équilibrée, sans opération de trésorerie.
        $ecriture = Ecriture::with('lignes')->sole();
        $this->assertSame(Ecriture::JOURNAL_DIVERS, $ecriture->journal);
        $this->assertSame('depense-pc', $ecriture->source_id);
        $this->assertSame(round((float) $ecriture->lignes->sum('debit'), 2), round((float) $ecriture->lignes->sum('credit'), 2));
        $this->assertSame(1000.0, $this->solde('6125', Ecriture::JOURNAL_DIVERS), 'Office Supplies → 6125.');
        $this->assertSame(200.0, $this->solde('34552', Ecriture::JOURNAL_DIVERS), 'TVA récupérable.');
        $this->assertSame(-1200.0, $this->solde('4463', Ecriture::JOURNAL_DIVERS), 'Dette envers l\'associé.');
        $this->assertSame(0.0, $this->solde('5161'), 'La caisse n\'a pas bougé — et n\'a pas eu à être couverte.');
        $this->assertSame(0, OperationTresorerie::count());

        // Rejeu : reconnue par son identité Books, aucune seconde écriture.
        $rejeu = $this->importer();
        $this->assertSame(1, $rejeu['depenses']['deja_presentes']);
        $this->assertSame(0, $rejeu['compte_courant_associe']['depenses']);
        $this->assertSame(1, Ecriture::count());
    }

    public function test_une_depense_petty_cash_en_especes_au_dela_du_seuil_garde_la_tva_dans_la_charge(): void
    {
        $this->entreprise();
        $this->pettyCashAuCompteCourant();
        $this->zoho([], [], [$this->depensePettyCash([
            'total' => 6000, 'sub_total' => 5000, 'tax_amount' => 1000,
            'line_items' => [['account_name' => 'Office Supplies', 'tax_percentage' => 20, 'tax_amount' => 1000, 'item_total' => 5000]],
        ])]);

        $rapport = $this->importer();

        $this->assertSame(1, $rapport['depenses']['reprises']);
        $this->assertSame(6000.0, $this->solde('6125'), 'Art. 106-II : la TVA reste dans la charge.');
        $this->assertSame(0.0, $this->solde('34552'));
        $this->assertSame(-6000.0, $this->solde('4463'));
    }

    public function test_le_reglement_d_une_facture_par_petty_cash_solde_la_dette_au_compte_courant(): void
    {
        $this->entreprise();
        $fournisseur = $this->fournisseur();
        $this->pettyCashAuCompteCourant();
        $this->zoho(
            [$this->resume(['status' => 'partially_paid', 'balance' => 370])],
            ['bill-1' => $this->detail(['status' => 'partially_paid', 'balance' => 370], null, [$this->paiement([
                'amount' => 200, 'payment_mode' => 'Cash', 'reference_number' => '',
                'paid_through_account_id' => 'caisse-1', 'paid_through_account_name' => 'Petty Cash',
            ])])],
        );

        $rapport = $this->importer();

        $this->assertSame(1, $rapport['paiements']['repris']);
        $this->assertSame(['depenses' => 0, 'reglements' => 1, 'montant' => 200.0], $rapport['compte_courant_associe']);

        $facture = DocumentAchat::sole();
        $this->assertSame(370.0, $facture->resteAPayer(), 'Le reste dû baisse comme pour tout règlement.');

        $paiement = PaiementFournisseur::sole();
        $this->assertNull($paiement->compte_tresorerie_id, 'Aucune trésorerie.');
        $this->assertSame('4463', $paiement->compteContrepartie->code);
        $this->assertSame('bp-1', $paiement->source_id);

        // D 4411 (au fournisseur) / C 4463, au journal OD.
        $this->assertSame(200.0, $this->solde('4411', Ecriture::JOURNAL_DIVERS));
        $this->assertSame($fournisseur->id, EcritureLigne::query()
            ->whereHas('ecriture', fn ($q) => $q->where('journal', Ecriture::JOURNAL_DIVERS))
            ->whereHas('compte', fn ($q) => $q->where('code', '4411'))->value('tiers_id'));
        $this->assertSame(-200.0, $this->solde('4463', Ecriture::JOURNAL_DIVERS));
        $this->assertSame(-370.0, $this->solde('4411'), 'La dette fournisseur restante.');
        $this->assertSame(0.0, $this->solde('5161'));
        $this->assertSame(0, Ecriture::where('journal', Ecriture::JOURNAL_TRESORERIE)->count());
        $this->assertStringContainsString('réglé par compte courant d\'associé (4463)',
            Ecriture::where('journal', Ecriture::JOURNAL_DIVERS)->sole()->libelle, 'Le grand livre le dit.');

        // La fiche le dit aussi.
        $this->withToken(User::firstWhere('email', 'admin@mediadesk.ma')->createToken('test')->plainTextToken)
            ->getJson("/api/v1/achats/documents/{$facture->id}")
            ->assertOk()
            ->assertJsonPath('data.paiements.0.compte_contrepartie.code', '4463')
            ->assertJsonPath('data.paiements.0.compte_tresorerie', null)
            ->assertJsonPath('data.reste_a_payer', '370.00');

        // Rejeu : rien de neuf.
        $this->importer();
        $this->assertSame(1, PaiementFournisseur::count());
        $this->assertSame(1, Ecriture::where('journal', Ecriture::JOURNAL_DIVERS)->count());
    }

    public function test_un_reglement_en_especes_par_l_associe_au_dela_du_seuil_garde_le_mode_et_signale_la_tva(): void
    {
        $this->entreprise();
        $this->fournisseur();
        $this->pettyCashAuCompteCourant();
        $this->zoho([$this->resume(['total' => 6000])], ['bill-1' => $this->detail(['total' => 6000], [
            $this->ligne(['account_name' => 'Office Supplies', 'quantity' => 1, 'rate' => 5000, 'item_total' => 5000, 'tax_percentage' => 20]),
        ], [$this->paiement(['amount' => 6000, 'payment_mode' => 'Cash', 'paid_through_account_id' => 'caisse-1', 'paid_through_account_name' => 'Petty Cash'])])]);

        $rapport = $this->importer();

        $this->assertSame(1, $rapport['paiements']['repris']);
        $paiement = PaiementFournisseur::sole();
        $this->assertSame('4463', $paiement->compteContrepartie->code);
        $this->assertSame('especes', $paiement->mode, 'Le relevé de déduction déclare des espèces, pas « autre ».');
        $this->assertStringContainsString('art. 106-II', $rapport['details'][0]['raison']);
        $this->assertStringContainsString('compte courant d\'associé 4463', $rapport['details'][0]['raison']);
    }

    public function test_un_reglement_par_l_associe_garde_le_mode_de_books_hors_especes(): void
    {
        $this->entreprise();
        $this->fournisseur();
        $this->pettyCashAuCompteCourant();
        $this->zoho([$this->resume(['total' => 6000])], ['bill-1' => $this->detail(['total' => 6000], [
            $this->ligne(['account_name' => 'Office Supplies', 'quantity' => 1, 'rate' => 5000, 'item_total' => 5000, 'tax_percentage' => 20]),
        ], [$this->paiement(['amount' => 6000, 'payment_mode' => 'Check', 'paid_through_account_id' => 'caisse-1', 'paid_through_account_name' => 'Petty Cash'])])]);

        $rapport = $this->importer();

        $this->assertSame('cheque', PaiementFournisseur::sole()->mode);
        $this->assertStringNotContainsString('art. 106-II', $rapport['details'][0]['raison']);
    }

    public function test_sans_mode_le_type_cash_du_compte_books_vaut_especes_pour_l_associe(): void
    {
        $this->entreprise();
        $this->fournisseur();
        $this->pettyCashAuCompteCourant();
        // Règlement de facture ET dépense, sans payment_mode : le compte
        // « Petty Cash » est de type « cash » chez Books.
        $this->zoho([$this->resume(['total' => 6000])], ['bill-1' => $this->detail(['total' => 6000], [
            $this->ligne(['account_name' => 'Office Supplies', 'quantity' => 1, 'rate' => 5000, 'item_total' => 5000, 'tax_percentage' => 20]),
        ], [$this->paiement(['amount' => 6000, 'payment_mode' => '', 'paid_through_account_id' => 'caisse-1', 'paid_through_account_name' => 'Petty Cash'])])],
            [$this->depensePettyCash([
                'payment_mode' => '', 'total' => 6000, 'sub_total' => 5000, 'tax_amount' => 1000,
                'line_items' => [['account_name' => 'Office Supplies', 'tax_percentage' => 20, 'tax_amount' => 1000, 'item_total' => 5000]],
            ])]);

        $rapport = $this->importer();

        $this->assertSame('especes', PaiementFournisseur::sole()->mode);
        $this->assertSame(1, $rapport['depenses']['reprises']);
        $raisons = implode(' | ', array_column($rapport['details'], 'raison'));
        $this->assertSame(2, substr_count($raisons, 'art. 106-II'), $raisons);
        // La dépense : TVA laissée dans la charge (1 000 de la facture en 34552, rien de la dépense).
        $this->assertSame(1000.0, $this->solde('34552'), 'Seule la TVA de la facture (à régulariser) est en 34552.');
    }

    public function test_seul_un_compte_courant_d_associe_ou_une_tresorerie_repond_a_un_compte_de_paiement(): void
    {
        $this->entreprise();
        $commande = fn (string $consigne) => $this->artisan('zoho:comptes', [
            'email' => 'admin@mediadesk.ma', '--hors-ligne' => true, '--associer' => [$consigne],
        ]);

        $commande('Petty Cash=4411')->expectsOutputToContain('seule une trésorerie (classe 5) ou un compte courant')->assertFailed();
        $commande('Petty Cash=6131')->expectsOutputToContain('compte de paiement')->assertFailed();
        $commande('Lodging=4411')->expectsOutputToContain('Le compte de tiers 4411')->assertFailed();
        $commande('Lodging=4463')->expectsOutputToContain('n\'est pas un compte de paiement')->assertFailed();
        $this->assertSame(['code' => '5161', 'origine' => 'proposition'],
            app(CorrespondanceComptesZoho::class)->resoudre('Petty Cash', 'tresorerie'), 'Rien n\'a été enregistré.');

        $commande('Petty Cash=4463')->expectsOutputToContain('« Petty Cash » → 4463 : ce qu\'il paie est passé au compte courant')->assertSuccessful();
        $this->assertSame(['code' => '4463', 'origine' => 'entreprise'],
            app(CorrespondanceComptesZoho::class)->resoudre('petty cash', 'tresorerie'));

        // Un refus d'AchatService, même appelé directement : aucun autre compte ne règle sans trésorerie.
        $this->fournisseur();
        $this->zoho([$this->resume(['status' => 'open', 'balance' => 570])], ['bill-1' => $this->detail(['status' => 'open', 'balance' => 570], null, [])]);
        $this->importer();
        $this->expectException(ValidationException::class);
        app(AchatService::class)->ajouterPaiement(DocumentAchat::sole(), [
            'montant' => 100, 'mode' => 'autre',
            'compte_contrepartie_id' => Compte::where('code', '4411')->value('id'),
        ]);
    }

    public function test_la_simulation_compte_le_compte_courant_sans_rien_ecrire(): void
    {
        $this->entreprise();
        $this->fournisseur();
        $this->pettyCashAuCompteCourant();
        $this->zoho([$this->resume()], ['bill-1' => $this->detail([], null, [$this->paiement([
            'paid_through_account_id' => 'caisse-1', 'paid_through_account_name' => 'Petty Cash',
        ])])], [$this->depensePettyCash()]);

        $rapport = $this->importer(['simulation' => true]);

        $this->assertSame(['depenses' => 1, 'reglements' => 1, 'montant' => 1770.0], $rapport['compte_courant_associe']);
        $this->assertSame(0, Ecriture::count());
        $this->assertSame(0, PaiementFournisseur::count());

        $this->artisan('zoho:import-achats', ['email' => 'admin@mediadesk.ma', '--simulation' => true])
            ->expectsOutputToContain('1 dépense(s) et 1 règlement(s) de facture pour 1 770,00 MAD')
            ->assertSuccessful();
        $this->assertSame(0, Ecriture::count());
    }

    public function test_le_compte_courant_d_associe_reste_cloisonne_par_entreprise(): void
    {
        $this->entreprise('a@alpha.ma', 'Alpha');
        $this->pettyCashAuCompteCourant();
        $this->zoho([], [], [$this->depensePettyCash()]);
        $this->assertSame(1, $this->importer()['compte_courant_associe']['depenses']);
        $tenantA = app(TenantContext::class)->id();

        // Beta : même dépense Books, mais AUCUNE décision — la décision d'Alpha ne
        // s'applique pas (Petty Cash reste la caisse, vide : refusée), et
        // l'écriture d'Alpha ne la fait pas passer pour « déjà présente ».
        $this->entreprise('b@beta.ma', 'Beta');
        $this->assertSame(0, Ecriture::count(), 'Les écritures d\'Alpha sont invisibles chez Beta.');
        $rapport = $this->importer();
        $this->assertSame(0, $rapport['compte_courant_associe']['depenses']);
        $this->assertSame(0, $rapport['depenses']['deja_presentes']);
        $this->assertSame(0, Ecriture::count());

        $this->pettyCashAuCompteCourant();
        $this->assertSame(1, $this->importer()['depenses']['reprises'], 'Même expense_id chez Beta : reprise, pas « déjà présente ».');
        $this->assertSame(-1200.0, $this->solde('4463'));
        $this->assertSame(2, Ecriture::withoutGlobalScopes()->where('source_id', 'depense-pc')->count());
        $this->assertSame(1, Ecriture::withoutGlobalScopes()->where('tenant_id', $tenantA)->where('source_id', 'depense-pc')->count());
    }

    public function test_une_date_depuis_invalide_est_refusee_proprement(): void
    {
        $this->entreprise();

        $this->artisan('zoho:import-achats', ['email' => 'admin@mediadesk.ma', '--depuis' => '2025-13-45'])
            ->expectsOutputToContain('attendu une date AAAA-MM-JJ')
            ->assertFailed();
    }
}
