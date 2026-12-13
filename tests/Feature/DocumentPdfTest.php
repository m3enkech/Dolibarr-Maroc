<?php

namespace Tests\Feature;

use App\Core\Tenancy\Tenant;
use App\Core\Tenancy\TenantContext;
use App\Models\User;
use App\Modules\Achats\Models\DocumentAchat;
use App\Modules\Ventes\Models\DocumentVente;
use App\Modules\Ventes\Services\DocumentPdfService;
use App\Modules\Ventes\Services\VenteService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Habillage des pièces imprimées (devis, commande, BL, facture, avoir, bon de
 * commande fournisseur) : chaque type se rend sans erreur, l'en-tête et le
 * bandeau légal viennent de l'identité de L'ENTREPRISE du document, la formule
 * d'arrêté s'accorde au type, et un document non définitif porte un filigrane.
 */
class DocumentPdfTest extends TestCase
{
    use RefreshDatabase;

    private string $jeton;

    private Tenant $entreprise;

    private int $clientId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->jeton = $this->postJson('/api/v1/auth/register', [
            'company_name' => 'Atlas Bureautique', 'name' => 'Admin', 'email' => 'admin@atlas.test', 'password' => 'password123',
        ])->assertCreated()->json('token');
        $this->entreprise = User::withoutGlobalScopes()->firstWhere('email', 'admin@atlas.test')->tenant;

        Tenant::modifierReglages($this->entreprise->id, fn (array $s) => array_merge($s, [
            'ice' => '001234567000089', 'if' => '12345678', 'rc' => 'Casablanca 456789', 'patente' => '34567890',
            'cnss' => '9876543', 'capital' => '100 000,00 DH', 'conditions_paiement' => '30 jours fin de mois',
            'address' => '25, boulevard Zerktouni', 'city' => 'Casablanca', 'phone' => '05 22 00 11 22',
        ]));

        $this->clientId = $this->withToken($this->jeton)->postJson('/api/v1/tiers', [
            'name' => 'Clinique Atlas', 'is_client' => true, 'ice' => '002345678000012', 'if_number' => '23456789',
            'rc' => 'Rabat 112233', 'phone' => '05 37 11 22 33', 'email' => 'achats@clinique.test',
        ])->assertCreated()->json('data.id');
    }

    private function ventes(): VenteService
    {
        app(TenantContext::class)->set($this->entreprise);

        return app(VenteService::class);
    }

    private function creer(string $type, array $lignes = []): DocumentVente
    {
        return $this->ventes()->create([
            'type' => $type, 'tiers_id' => $this->clientId, 'date_document' => now()->toDateString(),
            'date_echeance' => now()->addDays(30)->toDateString(),
            'lignes' => $lignes ?: [
                ['designation' => 'Toner', 'quantite' => 2, 'prix_unitaire' => 100, 'tva_rate' => 20],
                ['designation' => 'Installation', 'quantite' => 1, 'prix_unitaire' => 300, 'tva_rate' => 10],
            ],
        ]);
    }

    /** Le HTML exact que DomPDF met en page. */
    private function html(DocumentVente $document): string
    {
        return view('pdf.document-vente', app(DocumentPdfService::class)->donneesVue($document->fresh()))->render();
    }

    private function pdf(DocumentVente $document): string
    {
        $reponse = $this->withToken($this->jeton)->get("/api/v1/ventes/documents/{$document->id}/pdf")->assertOk();
        $this->assertSame('application/pdf', $reponse->headers->get('content-type'));

        return $reponse->getContent();
    }

    public function test_chaque_type_de_document_se_rend_avec_son_titre_et_sa_formule_d_arrete(): void
    {
        $devis = $this->ventes()->valider($this->creer('devis'));
        $commande = $this->ventes()->valider($this->ventes()->transformer($devis->fresh(), 'commande'));
        $bl = $this->ventes()->valider($this->ventes()->transformer($commande->fresh(), 'bon_livraison'));
        $facture = $this->ventes()->valider($this->ventes()->transformer($bl->fresh(), 'facture'));
        $avoir = $this->ventes()->valider($this->ventes()->transformer($facture->fresh(), 'avoir'));

        $attendus = [
            [$devis, 'DEVIS', 'Arrêté le présent devis à la somme de'],
            [$commande, 'BON DE COMMANDE', 'Arrêté le présent bon de commande à la somme de'],
            [$bl, 'BON DE LIVRAISON', 'Arrêté le présent bon de livraison à la somme de'],
            [$facture, 'FACTURE', 'Arrêtée la présente facture à la somme de'],
            [$avoir, 'AVOIR', 'Arrêté le présent avoir à la somme de'],
        ];

        foreach ($attendus as [$document, $titre, $arrete]) {
            $html = $this->html($document);
            $this->assertStringContainsString('<div class="type">'.$titre.'</div>', $html, $document->type);
            $this->assertStringContainsString($arrete, $html, $document->type);
            $this->assertStringContainsString($document->fresh()->code, $html);
            // Un document validé ne porte aucun filigrane.
            $this->assertStringNotContainsString('class="filigrane"', $html, $document->type);
            $this->assertStringStartsWith('%PDF', $this->pdf($document));
        }

        // Les pièces liées remontent la chaîne : la facture cite la livraison,
        // la commande et le devis ; l'avoir cite sa facture.
        $html = $this->html($facture);
        $this->assertStringContainsString($bl->code, $html);
        $this->assertStringContainsString($commande->code, $html);
        $this->assertStringContainsString($devis->code, $html);
        $this->assertStringContainsString('Avoir sur facture', $this->html($avoir));

        // Le bon de livraison garde les conditions de paiement de l'entreprise.
        $this->assertStringContainsString('Paiement : <strong>30 jours fin de mois</strong>', $this->html($bl));
    }

    public function test_l_en_tete_et_le_bandeau_viennent_de_l_entreprise_du_document(): void
    {
        $html = $this->html($this->creer('facture'));

        $this->assertStringContainsString('Atlas Bureautique', $html);
        $this->assertStringContainsString('Capital de 100 000,00 DH', $html);
        $this->assertStringContainsString('25, boulevard Zerktouni', $html);
        $this->assertStringContainsString('Tél. 05 22 00 11 22', $html);
        // Mentions légales séparées par « · », toutes présentes.
        $this->assertStringContainsString('R.C : Casablanca 456789 · I.F : 12345678 · ICE : 001234567000089 · Patente : 34567890 · C.N.S.S : 9876543', $html);
        // Le destinataire : identifiants et coordonnées.
        $this->assertStringContainsString('ICE : 002345678000012 · I.F : 23456789 · R.C : Rabat 112233', $html);
        $this->assertStringContainsString('Tél. 05 37 11 22 33 · achats@clinique.test', $html);
        // Conditions de paiement et ventilation de la TVA par taux, base comprise.
        $this->assertStringContainsString('30 jours fin de mois', $html);
        $this->assertMatchesRegularExpression('/TVA 20\x{00A0}% <span class="petit">sur 200,00<\/span>/u', $html);
        $this->assertMatchesRegularExpression('/TVA 10\x{00A0}% <span class="petit">sur 300,00<\/span>/u', $html);
        // Aucune identité d'une autre entreprise (ni de l'application modèle).
        $this->assertStringNotContainsStringIgnoringCase('Glass Auto', $html);
        $this->assertStringNotContainsString('gat-logo', $html);
    }

    public function test_un_document_non_definitif_porte_un_filigrane(): void
    {
        $brouillon = $this->creer('facture');
        $this->assertStringContainsString('<div class="filigrane">BROUILLON</div>', $this->html($brouillon));
        $this->assertStringContainsString('BROUILLON — NON DÉFINITIF', $this->html($brouillon));

        $refuse = $this->ventes()->changerStatutDevis($this->ventes()->valider($this->creer('devis')), DocumentVente::STATUT_REFUSE);
        $this->assertStringContainsString('<div class="filigrane">REFUSÉ</div>', $this->html($refuse));
    }

    public function test_seul_le_devis_porte_le_bon_pour_accord_et_sa_validite(): void
    {
        $devis = $this->html($this->creer('devis'));
        $this->assertStringContainsString('Bon pour accord', $devis);
        $this->assertStringContainsString('Valable jusqu’au', $devis);
        $this->assertStringContainsString('Cachet et signature', $devis);

        $facture = $this->html($this->creer('facture'));
        $this->assertStringNotContainsString('Bon pour accord', $facture);
        $this->assertStringContainsString('Cachet et signature', $facture);
    }

    public function test_la_colonne_remise_n_apparait_que_si_une_ligne_en_porte_une(): void
    {
        $this->assertStringNotContainsString('>Remise</th>', $this->html($this->creer('facture')));

        $avecRemise = $this->creer('facture', [
            ['designation' => 'Toner', 'quantite' => 2, 'prix_unitaire' => 100, 'tva_rate' => 20, 'remise_percent' => 5],
            ['designation' => 'Papier', 'quantite' => 1, 'prix_unitaire' => 50, 'tva_rate' => 20],
        ]);
        $this->assertStringContainsString('>Remise</th>', $this->html($avecRemise));
    }

    public function test_une_facture_longue_se_rend_sur_plusieurs_pages(): void
    {
        $lignes = [];
        for ($i = 1; $i <= 40; $i++) {
            $lignes[] = ['designation' => "Article n° $i, désignation volontairement longue pour occuper la largeur", 'quantite' => 1, 'prix_unitaire' => 10 + $i, 'tva_rate' => 20];
        }

        $pdf = $this->pdf($this->creer('facture', $lignes));

        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertGreaterThanOrEqual(2, preg_match_all('#/Type\s*/Page[^s]#', $pdf));
    }

    public function test_les_documents_fournisseur_portent_le_meme_habillage(): void
    {
        $api = $this->withToken($this->jeton);
        $fournisseur = $api->postJson('/api/v1/tiers', ['name' => 'Papeterie du Sud', 'is_client' => false, 'is_supplier' => true])->json('data.id');
        $produit = $api->postJson('/api/v1/produits', ['name' => 'Ramette A4', 'type' => 'product', 'sell_price' => 60, 'buy_price' => 40, 'tva_rate' => 20])->json('data.id');
        $entrepot = $api->postJson('/api/v1/stock/entrepots', ['name' => 'Dépôt central'])->json('data.id');

        $commande = $api->postJson('/api/v1/achats/documents', [
            'type' => 'commande', 'tiers_id' => $fournisseur, 'entrepot_id' => $entrepot, 'ref_fournisseur' => 'PROF-2026-77',
            'lignes' => [['produit_id' => $produit, 'quantite' => 10, 'prix_unitaire' => 40]],
        ])->assertCreated()->json('data.id');

        // Mêmes données que AchatsController::pdf() (ventilation de la TVA comprise).
        $rendre = function (int $id) {
            $document = DocumentAchat::withoutGlobalScopes()->findOrFail($id)->load(['lignes.produit', 'tiers', 'tenant', 'entrepot', 'paiements', 'source']);
            $tvaBreakdown = $document->lignes->groupBy(fn ($l) => (string) $l->tva_rate)
                ->map(fn ($lignes, $rate) => ['rate' => (float) $rate, 'ht' => $lignes->sum('montant_ht'), 'tva' => $lignes->sum('montant_tva')])
                ->values();

            return view('pdf.document-achat', ['document' => $document, 'tvaBreakdown' => $tvaBreakdown])->render();
        };

        // Bon de commande en brouillon : titre, référence fournisseur, filigrane,
        // en-tête et mentions de L'ENTREPRISE du document, rien d'une autre.
        $html = $rendre($commande);
        $this->assertStringContainsString('<div class="type">BON DE COMMANDE</div>', $html);
        $this->assertStringContainsString('PROF-2026-77', $html);
        $this->assertStringContainsString('<div class="filigrane">BROUILLON</div>', $html);
        $this->assertStringContainsString('Atlas Bureautique', $html);
        $this->assertStringContainsString('R.C : Casablanca 456789 · I.F : 12345678 · ICE : 001234567000089 · Patente : 34567890 · C.N.S.S : 9876543', $html);
        $this->assertStringNotContainsStringIgnoringCase('Glass Auto', $html);
        $this->assertStringNotContainsString('gat-logo', $html);
        $pdf = $api->get("/api/v1/achats/documents/{$commande}/pdf")->assertOk()->getContent();
        $this->assertStringStartsWith('%PDF', $pdf);

        // Réception puis facture fournisseur : titres longs, pièce d'origine citée,
        // plus de filigrane une fois validées.
        $api->postJson("/api/v1/achats/documents/{$commande}/valider")->assertOk();
        $reception = $api->postJson("/api/v1/achats/documents/{$commande}/transformer", ['type' => 'reception'])->json('data.id');
        $api->postJson("/api/v1/achats/documents/{$reception}/valider")->assertOk();
        $facture = $api->postJson("/api/v1/achats/documents/{$reception}/transformer", ['type' => 'facture'])->json('data.id');
        $api->postJson("/api/v1/achats/documents/{$facture}/valider")->assertOk();

        foreach ([[$reception, 'BON DE RÉCEPTION', 'Commande'], [$facture, 'FACTURE FOURNISSEUR', 'Réception']] as [$id, $titre, $origine]) {
            $html = $rendre($id);
            $this->assertStringContainsString('<div class="type">'.$titre.'</div>', $html);
            $this->assertStringContainsString('<td class="libelle">'.$origine.'</td>', $html);
            $this->assertStringNotContainsString('class="filigrane"', $html);
            $this->assertStringStartsWith('%PDF', $api->get("/api/v1/achats/documents/{$id}/pdf")->assertOk()->getContent());
        }
    }
}
