<?php

namespace Tests\Feature;

use App\Core\Activite\EntreeJournal;
use App\Core\Tenancy\Tenant;
use App\Core\Tenancy\TenantContext;
use App\Models\User;
use App\Modules\Catalogue\Models\Produit;
use App\Modules\Catalogue\Services\CoutAchatService;
use App\Modules\Communications\Services\JournalEnvois;
use App\Modules\Effets\Models\Effet;
use App\Modules\Relances\Services\RelanceService;
use App\Modules\Stock\Services\StockService;
use App\Modules\Tiers\Models\Tiers;
use App\Modules\Ventes\Models\DocumentVente;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Les vues « 360 » côté serveur : journal d'activité des pièces, coût moyen
 * pondéré et marge, et les quatre endpoints agrégés (tiers, pièce de vente,
 * produit, tableau de bord) — chiffres justes sur des jeux construits,
 * cloisonnement entre entreprises, droits par rôle, et nombre de requêtes
 * indépendant du volume (pas de N+1).
 *
 * À jouer AUSSI sous `phpunit.pgsql.xml` : agrégats par jour, jointures de
 * lecture et sous-requêtes corrélées n'ont pas le même comportement partout.
 */
class Vue360Test extends TestCase
{
    use RefreshDatabase;

    private string $jeton;

    private Tenant $entreprise;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-06-15 10:00:00'));
        [$this->jeton, $this->entreprise, $this->admin] = $this->inscrire('Atlas Négoce', 'admin@atlas.test');
    }

    /* ------------------------------------------------------------------ */
    /* Décor */
    /* ------------------------------------------------------------------ */

    /** @return array{0: string, 1: Tenant, 2: User} */
    private function inscrire(string $societe, string $email): array
    {
        $jeton = $this->postJson('/api/v1/auth/register', [
            'company_name' => $societe, 'name' => 'Admin '.$societe, 'email' => $email, 'password' => 'password123',
        ])->assertCreated()->json('token');
        $user = User::withoutGlobalScopes()->firstWhere('email', $email);

        return [$jeton, $user->tenant, $user];
    }

    private function dans(Tenant $entreprise): void
    {
        app(TenantContext::class)->set($entreprise);
    }

    private function jetonRole(string $role): string
    {
        return User::factory()->create(['tenant_id' => $this->entreprise->id, 'role' => $role, 'is_active' => true])
            ->createToken('spa')->plainTextToken;
    }

    private function tiers(array $champs): Tiers
    {
        $this->dans($this->entreprise);

        return Tiers::create($champs + ['code' => 'T-'.uniqid(), 'is_client' => true]);
    }

    private function produit(array $champs = []): Produit
    {
        $this->dans($this->entreprise);

        return Produit::create($champs + [
            'code' => 'PR-'.uniqid(), 'name' => 'Article '.uniqid(), 'type' => 'product', 'sell_price' => 100, 'tva_rate' => 20, 'is_active' => true,
        ]);
    }

    private function entrepotId(): int
    {
        $this->dans($this->entreprise);

        return app(StockService::class)->entrepotParDefaut()->id;
    }

    private function entree(Produit $produit, float $quantite): void
    {
        $this->withToken($this->jeton)->postJson('/api/v1/stock/mouvements', [
            'produit_id' => $produit->id, 'entrepot_id' => $this->entrepotId(), 'type' => 'entree', 'quantite' => $quantite,
        ])->assertCreated();
    }

    /**
     * Une pièce de vente par les vraies routes.
     *
     * @param  list<array<string, mixed>>  $lignes
     */
    private function vente(string $type, int $tiersId, array $lignes, ?string $date = null, ?string $echeance = null, bool $valider = true, ?string $jeton = null): array
    {
        $jeton ??= $this->jeton;
        $piece = $this->withToken($jeton)->postJson('/api/v1/ventes/documents', [
            'type' => $type, 'tiers_id' => $tiersId, 'date_document' => $date ?? now()->toDateString(), 'date_echeance' => $echeance,
            'lignes' => array_map(fn ($l) => $l + ['designation' => 'Ligne', 'tva_rate' => 20], $lignes),
        ])->assertCreated()->json('data');

        return $valider
            ? $this->withToken($jeton)->postJson("/api/v1/ventes/documents/{$piece['id']}/valider")->assertOk()->json('data')
            : $piece;
    }

    /** @param  list<array<string, mixed>>  $lignes */
    private function achat(string $type, int $fournisseurId, array $lignes, ?string $date = null, bool $valider = true): array
    {
        $piece = $this->withToken($this->jeton)->postJson('/api/v1/achats/documents', [
            'type' => $type, 'tiers_id' => $fournisseurId, 'date_document' => $date ?? now()->toDateString(),
            'entrepot_id' => $this->entrepotId(),
            'lignes' => array_map(fn ($l) => $l + ['designation' => 'Achat', 'tva_rate' => 20], $lignes),
        ])->assertCreated()->json('data');

        return $valider
            ? $this->withToken($this->jeton)->postJson("/api/v1/achats/documents/{$piece['id']}/valider")->assertOk()->json('data')
            : $piece;
    }

    private function payer(int $documentId, float $montant, ?string $date = null): void
    {
        $this->withToken($this->jeton)->postJson("/api/v1/ventes/documents/{$documentId}/paiements", [
            'montant' => $montant, 'mode' => 'virement', 'date_paiement' => $date ?? now()->toDateString(),
        ])->assertOk();
    }

    /** Nombre de requêtes SQL d'un appel. */
    private function requetes(callable $appel): int
    {
        $n = 0;
        DB::listen(function () use (&$n) {
            $n++;
        });
        $appel();
        DB::flushQueryLog();

        return $n;
    }

    /** @return list<string> */
    private function actions(int $documentId, string $famille = 'ventes'): array
    {
        return array_column($this->withToken($this->jeton)
            ->getJson("/api/v1/{$famille}/documents/{$documentId}/historique")->assertOk()->json('data'), 'action');
    }

    /* ------------------------------------------------------------------ */
    /* A. Journal d'activité */
    /* ------------------------------------------------------------------ */

    public function test_le_journal_suit_toute_la_chaine_de_vente(): void
    {
        $client = $this->tiers(['name' => 'Client Chaîne']);
        $produit = $this->produit();
        $this->entree($produit, 50);

        $devis = $this->vente('devis', $client->id, [['produit_id' => $produit->id, 'quantite' => 10, 'prix_unitaire' => 100]]);
        $this->withToken($this->jeton)->postJson("/api/v1/ventes/documents/{$devis['id']}/statut", ['statut' => 'accepte'])->assertOk();
        $commande = $this->withToken($this->jeton)->postJson("/api/v1/ventes/documents/{$devis['id']}/transformer", ['type' => 'commande'])->assertOk()->json('data');
        $this->withToken($this->jeton)->postJson("/api/v1/ventes/documents/{$commande['id']}/valider")->assertOk();

        $ligne = DocumentVente::query()->find($commande['id'])->lignes()->first();
        $bl = $this->withToken($this->jeton)->postJson("/api/v1/ventes/documents/{$commande['id']}/livrer", [
            'lignes' => [['source_ligne_id' => $ligne->id, 'quantite' => 4]],
        ])->assertOk()->json('data');
        $this->withToken($this->jeton)->postJson("/api/v1/ventes/documents/{$bl['id']}/valider")->assertOk();
        $facture = $this->withToken($this->jeton)->postJson("/api/v1/ventes/documents/{$bl['id']}/transformer", ['type' => 'facture'])->assertOk()->json('data');
        $facture = $this->withToken($this->jeton)->postJson("/api/v1/ventes/documents/{$facture['id']}/valider")->assertOk()->json('data');
        $this->payer($facture['id'], 200);
        $this->payer($facture['id'], 280);

        $this->assertEqualsCanonicalizing(['cree', 'valide', 'accepte', 'converti'], $this->actions($devis['id']));
        $this->assertEqualsCanonicalizing(['cree', 'valide', 'converti', 'livre'], $this->actions($commande['id']));
        $this->assertEqualsCanonicalizing(['cree', 'valide', 'converti', 'facture'], $this->actions($bl['id']));
        $this->assertEqualsCanonicalizing(['cree', 'valide', 'paiement', 'paiement', 'paye'], $this->actions($facture['id']));

        $historique = $this->withToken($this->jeton)->getJson("/api/v1/ventes/documents/{$facture['id']}/historique")->json('data');
        // Du plus récent au plus ancien, signé, et rien de déduit : tout est au journal.
        $this->assertSame('paye', $historique[0]['action']);
        $this->assertSame('Admin Atlas Négoce', $historique[0]['utilisateur']['name']);
        $this->assertSame(['journal'], array_values(array_unique(array_column($historique, 'origine'))));
        $paiements = array_values(array_filter($historique, fn ($e) => $e['action'] === 'paiement'));
        $this->assertSame(['280.00', '200.00'], array_column(array_column($paiements, 'detail'), 'montant'));

        // Le converti du devis désigne la commande.
        $devisHisto = $this->withToken($this->jeton)->getJson("/api/v1/ventes/documents/{$devis['id']}/historique")->json('data');
        $converti = collect($devisHisto)->firstWhere('action', 'converti');
        $this->assertSame($commande['id'], $converti['detail']['vers']['id']);
    }

    public function test_relance_envoi_whatsapp_refus_et_suppression_sont_journalises(): void
    {
        $client = $this->tiers(['name' => 'Client Relancé', 'phone' => '0612345678']);
        $facture = $this->vente('facture', $client->id, [['quantite' => 1, 'prix_unitaire' => 1000]], now()->subDays(40)->toDateString(), now()->subDays(10)->toDateString());

        $this->actingAs($this->admin);
        $this->dans($this->entreprise);
        $doc = DocumentVente::query()->find($facture['id']);
        app(RelanceService::class)->enregistrer($doc, 1, 'telephone', 'Appel');
        app(JournalEnvois::class)->enregistrer('facture', $doc, null, null, null, 'fr', 'Bonjour', $this->admin);

        $histo = $this->withToken($this->jeton)->getJson("/api/v1/ventes/documents/{$facture['id']}/historique")->json('data');
        $relance = collect($histo)->firstWhere('action', 'relance');
        $this->assertSame(1, $relance['detail']['niveau']);
        $this->assertSame('telephone', $relance['detail']['canal']);
        $this->assertNotNull(collect($histo)->firstWhere('action', 'envoi_whatsapp'));
        // Ni la relance ni l'envoi ne sont comptés deux fois (journal + table d'origine).
        $this->assertCount(1, array_filter($histo, fn ($e) => $e['action'] === 'relance'));
        $this->assertCount(1, array_filter($histo, fn ($e) => $e['action'] === 'envoi_whatsapp'));

        $devis = $this->vente('devis', $client->id, [['quantite' => 1, 'prix_unitaire' => 10]]);
        $this->withToken($this->jeton)->postJson("/api/v1/ventes/documents/{$devis['id']}/statut", ['statut' => 'refuse'])->assertOk();
        $this->assertContains('refuse', $this->actions($devis['id']));

        $brouillon = $this->vente('devis', $client->id, [['quantite' => 1, 'prix_unitaire' => 10]], valider: false);
        $this->withToken($this->jeton)->deleteJson("/api/v1/ventes/documents/{$brouillon['id']}")->assertOk();
        $this->dans($this->entreprise);
        $this->assertTrue(EntreeJournal::query()->where('document_id', $brouillon['id'])->where('action', 'supprime')->exists());
    }

    public function test_le_journal_des_achats_suit_commande_reception_facture_paiement(): void
    {
        $fournisseur = $this->tiers(['name' => 'Fournisseur', 'is_client' => false, 'is_supplier' => true]);
        $produit = $this->produit();

        $commande = $this->achat('commande', $fournisseur->id, [['produit_id' => $produit->id, 'quantite' => 5, 'prix_unitaire' => 20]]);
        $reception = $this->withToken($this->jeton)->postJson("/api/v1/achats/documents/{$commande['id']}/transformer", ['type' => 'reception'])->assertOk()->json('data');
        $this->withToken($this->jeton)->postJson("/api/v1/achats/documents/{$reception['id']}/valider")->assertOk();
        $facture = $this->withToken($this->jeton)->postJson("/api/v1/achats/documents/{$reception['id']}/transformer", ['type' => 'facture'])->assertOk()->json('data');
        $this->withToken($this->jeton)->postJson("/api/v1/achats/documents/{$facture['id']}/valider")->assertOk();
        $this->withToken($this->jeton)->postJson("/api/v1/achats/documents/{$facture['id']}/paiements", ['montant' => 120, 'mode' => 'virement'])->assertOk();

        $this->assertEqualsCanonicalizing(['cree', 'valide', 'converti', 'recu'], $this->actions($commande['id'], 'achats'));
        $this->assertEqualsCanonicalizing(['cree', 'valide', 'converti', 'facture'], $this->actions($reception['id'], 'achats'));
        $this->assertEqualsCanonicalizing(['cree', 'valide', 'paiement', 'paye'], $this->actions($facture['id'], 'achats'));
    }

    public function test_l_historique_d_une_piece_ancienne_se_deduit_de_ce_qui_est_date_sans_doublon(): void
    {
        $client = $this->tiers(['name' => 'Ancien client']);
        $facture = $this->vente('facture', $client->id, [['quantite' => 1, 'prix_unitaire' => 500]]);
        $this->payer($facture['id'], 600);

        // Une pièce d'avant le journal : la table est vide pour elle.
        $this->dans($this->entreprise);
        EntreeJournal::query()->delete();

        $histo = $this->withToken($this->jeton)->getJson("/api/v1/ventes/documents/{$facture['id']}/historique")->assertOk()->json('data');
        $this->assertEqualsCanonicalizing(['cree', 'valide', 'paiement', 'paye'], array_column($histo, 'action'));
        $this->assertSame(['deduit'], array_values(array_unique(array_column($histo, 'origine'))));
        $this->assertSame('600.00', collect($histo)->firstWhere('action', 'paiement')['detail']['montant']);
        // Rien d'inventé : sans trace d'auteur, pas d'auteur.
        $this->assertNull(collect($histo)->firstWhere('action', 'valide')['utilisateur']);
    }

    /* ------------------------------------------------------------------ */
    /* B. Coût d'achat et marge */
    /* ------------------------------------------------------------------ */

    public function test_cout_moyen_pondere_lu_dans_les_factures_puis_receptions_puis_saisi(): void
    {
        $fournisseur = $this->tiers(['name' => 'Grossiste', 'is_client' => false, 'is_supplier' => true]);
        $facture = $this->produit(['buy_price' => 40]);
        $receptionSeule = $this->produit();
        $saisi = $this->produit(['buy_price' => 30]);
        $inconnu = $this->produit();

        // 10 à 50, puis 30 à 80 remisés de 12,5 % (70 net) : (500 + 2 100) / 40 = 65.
        $this->achat('facture', $fournisseur->id, [['produit_id' => $facture->id, 'quantite' => 10, 'prix_unitaire' => 50]]);
        $this->achat('facture', $fournisseur->id, [['produit_id' => $facture->id, 'quantite' => 30, 'prix_unitaire' => 80, 'remise_percent' => 12.5]]);
        // Un brouillon ne compte pas.
        $this->achat('facture', $fournisseur->id, [['produit_id' => $facture->id, 'quantite' => 100, 'prix_unitaire' => 1]], valider: false);

        $commande = $this->achat('commande', $fournisseur->id, [['produit_id' => $receptionSeule->id, 'quantite' => 5, 'prix_unitaire' => 22]]);
        $reception = $this->withToken($this->jeton)->postJson("/api/v1/achats/documents/{$commande['id']}/transformer", ['type' => 'reception'])->json('data');
        $this->withToken($this->jeton)->postJson("/api/v1/achats/documents/{$reception['id']}/valider")->assertOk();

        $this->dans($this->entreprise);
        $couts = app(CoutAchatService::class)->couts([$facture->id, $receptionSeule->id, $saisi->id, $inconnu->id]);

        $this->assertSame(['cout' => 65.0, 'origine' => 'factures'], $couts[$facture->id]);
        $this->assertSame(['cout' => 22.0, 'origine' => 'receptions'], $couts[$receptionSeule->id]);
        $this->assertSame(['cout' => 30.0, 'origine' => 'saisi'], $couts[$saisi->id]);
        $this->assertSame(['cout' => null, 'origine' => null], $couts[$inconnu->id]);

        // Marge : 4 × 100 − 4 × 65 = 140 (35 %) ; une ligne sans coût la rend non calculable.
        $marge = CoutAchatService::marge([['produit_id' => $facture->id, 'quantite' => 4, 'montant_ht' => 400]], $couts);
        $this->assertSame(['140.00', 35.0, true], [$marge['marge'], $marge['taux'], $marge['calculable']]);

        $partielle = CoutAchatService::marge([
            ['produit_id' => $facture->id, 'quantite' => 4, 'montant_ht' => 400],
            ['produit_id' => $inconnu->id, 'quantite' => 1, 'montant_ht' => 100],
        ], $couts);
        $this->assertNull($partielle['marge']);
        $this->assertNull($partielle['taux']);
        $this->assertSame(['400.00', '140.00', 1], [$partielle['ht_couvert'], $partielle['marge_partielle'], $partielle['lignes_sans_cout']]);
    }

    public function test_le_cout_d_un_kit_est_la_somme_de_ses_composants(): void
    {
        $a = $this->produit(['buy_price' => 10]);
        $b = $this->produit(['buy_price' => 4]);
        $kit = $this->withToken($this->jeton)->postJson('/api/v1/produits', [
            'name' => 'Coffret', 'type' => 'kit', 'sell_price' => 50, 'tva_rate' => 20,
            'composants' => [['produit_id' => $a->id, 'quantite' => 2], ['produit_id' => $b->id, 'quantite' => 3]],
        ])->assertCreated()->json('data.id');

        $this->dans($this->entreprise);
        $this->assertSame(['cout' => 32.0, 'origine' => 'composants'], app(CoutAchatService::class)->couts([$kit])[$kit]);
    }

    /* ------------------------------------------------------------------ */
    /* C. Pièce de vente 360 */
    /* ------------------------------------------------------------------ */

    public function test_piece_360_disponibilite_par_ligne_rentabilite_et_parcours(): void
    {
        $client = $this->tiers(['name' => 'Client Pièce']);
        $article = $this->produit(['buy_price' => 60]);
        $service = $this->produit(['type' => 'service']);
        $this->entree($article, 5);

        $devis = $this->vente('devis', $client->id, [
            ['produit_id' => $article->id, 'quantite' => 3, 'prix_unitaire' => 100],
            ['produit_id' => $article->id, 'quantite' => 4, 'prix_unitaire' => 100, 'remise_percent' => 10],
            ['produit_id' => $service->id, 'quantite' => 1, 'prix_unitaire' => 50],
        ]);

        $vue = $this->withToken($this->jeton)->getJson("/api/v1/ventes/documents/{$devis['id']}/vue-360")->assertOk()->json('data');

        // Le stock du dépôt est réparti dans l'ordre des lignes.
        $this->assertSame(['disponible', '5.000', '0.000'], [$vue['lignes'][0]['disponibilite']['statut'], $vue['lignes'][0]['disponibilite']['disponible'], $vue['lignes'][0]['disponibilite']['manque']]);
        $this->assertSame(['manque', '2.000', '2.000'], [$vue['lignes'][1]['disponibilite']['statut'], $vue['lignes'][1]['disponibilite']['disponible'], $vue['lignes'][1]['disponibilite']['manque']]);
        $this->assertSame('non_suivi', $vue['lignes'][2]['disponibilite']['statut']);

        // HT 300 + 360 + 50 = 710 ; le service n'a pas de coût : marge non calculable.
        $r = $vue['rentabilite'];
        $this->assertSame(['710.00', null, false, '660.00', '240.00', '40.00'], [$r['ht'], $r['marge'], $r['calculable'], $r['ht_couvert'], $r['marge_partielle'], $r['remise_accordee']]);
        $this->assertSame('120.00', $vue['lignes'][0]['marge']);

        $this->assertSame(['brouillon', 'envoye', 'accepte', 'commande', 'livre', 'facture', 'paye'], array_column($vue['parcours'], 'etape'));
        $this->assertSame(['fait', 'a_faire', 'a_faire'], array_column(array_slice($vue['parcours'], 0, 3), 'etat'));
        $this->assertNotEmpty($vue['historique']);

        // Facturé : la marchandise est sortie, plus rien ne « manque ».
        $facture = $this->withToken($this->jeton)->postJson("/api/v1/ventes/documents/{$devis['id']}/transformer", ['type' => 'facture'])->json('data');
        $this->withToken($this->jeton)->postJson("/api/v1/ventes/documents/{$facture['id']}/valider")->assertOk();
        $vueFacture = $this->withToken($this->jeton)->getJson("/api/v1/ventes/documents/{$facture['id']}/vue-360")->json('data');
        $this->assertSame('deja_sortie', $vueFacture['lignes'][1]['disponibilite']['statut']);

        $parcoursDevis = $this->withToken($this->jeton)->getJson("/api/v1/ventes/documents/{$devis['id']}/vue-360")->json('data.parcours');
        $etats = array_column($parcoursDevis, 'etat', 'etape');
        $this->assertSame(['fait', 'fait', 'fait', 'a_faire'], [$etats['accepte'], $etats['facture'], $etats['envoye'], $etats['paye']]);
    }

    /* ------------------------------------------------------------------ */
    /* C. Tiers 360 */
    /* ------------------------------------------------------------------ */

    public function test_tiers_360_chiffres_sur_un_jeu_construit(): void
    {
        $client = $this->tiers(['name' => 'Maroc Bureau', 'delai_paiement_jours' => 30, 'plafond_credit' => 5000, 'ice' => '001122334455667']);
        $article = $this->produit(['buy_price' => 50, 'name' => 'Toner']);

        // Douze mois : 1 000 HT de toner, avoir de 200 HT. L'an d'avant : 400 HT.
        $f1 = $this->vente('facture', $client->id, [['produit_id' => $article->id, 'quantite' => 10, 'prix_unitaire' => 100]], '2026-05-26', '2026-06-25');
        $this->vente('avoir', $client->id, [['produit_id' => $article->id, 'quantite' => 2, 'prix_unitaire' => 100]], '2026-05-27');
        $this->vente('facture', $client->id, [['quantite' => 1, 'prix_unitaire' => 400]], '2025-03-10');

        // En retard : 1 200 TTC échue depuis 30 jours, 200 d'acompte.
        $retard = $this->vente('facture', $client->id, [['produit_id' => $article->id, 'quantite' => 1, 'prix_unitaire' => 1000]], '2026-04-16', '2026-05-16');
        $this->payer($retard['id'], 200);

        // Soldée en 20 jours : facturée le 26/05, réglée le 15/06.
        $this->payer($f1['id'], 1200);

        $devis = $this->vente('devis', $client->id, [['quantite' => 1, 'prix_unitaire' => 300]]);

        $r = $this->withToken($this->jeton)->getJson("/api/v1/tiers/{$client->id}/vue-360")->assertOk();
        $d = $r->json('data');

        $this->assertSame('MB', $d['tiers']['initiales']);
        $this->assertSame('2025-03-10', $d['tiers']['premiere_piece']);
        // CA 12 mois : 1 000 − 200 + 1 000 = 1 800 ; N-1 : 400 → +350 %.
        $this->assertEquals(['1800.00', '400.00', 350.0], [
            $d['client']['indicateurs']['ca_12m']['ht'], $d['client']['indicateurs']['ca_12m']['precedent_ht'], $d['client']['indicateurs']['ca_12m']['evolution_pct'],
        ]);
        // Marge : 9 toners nets (10 − 2 + 1) au coût de 50 = 450 ; 1 800 − 450 = 1 350.
        $marge = $d['client']['indicateurs']['marge_12m'];
        $this->assertEquals(['1800.00', '450.00', '1350.00', 75.0], [$marge['ht'], $marge['cout'], $marge['marge'], $marge['taux']]);

        $this->assertSame(['1000.00', 1, 30], [
            $d['client']['indicateurs']['en_retard']['montant'], $d['client']['indicateurs']['en_retard']['nb_factures'], $d['client']['indicateurs']['en_retard']['plus_ancienne_jours'],
        ]);
        $this->assertSame(['moyen_jours' => 20, 'nb_factures' => 1, 'conditions_jours' => 30], $d['client']['indicateurs']['delai_paiement']);
        $this->assertSame(1, $d['client']['pieces_ouvertes']['devis_envoyes']['count']);
        $this->assertSame($devis['id'], $d['client']['pieces_ouvertes']['devis_envoyes']['liste'][0]['id']);
        $this->assertSame(1, $d['client']['pieces_ouvertes']['factures_en_retard']['count']);
        // 2026, hors brouillon : la facture, l'avoir, la facture en retard et le devis.
        $this->assertSame(4, $d['client']['indicateurs']['pieces_annee']);

        $serie = collect($d['client']['serie_12m'])->keyBy('mois');
        $this->assertCount(12, $serie);
        $this->assertSame(['800.00', '0.00'], [$serie['2026-05']['ca_ht'], $serie['2026-05']['encaisse']]);
        $this->assertSame(['0.00', '1400.00'], [$serie['2026-06']['ca_ht'], $serie['2026-06']['encaisse']]);
        $this->assertSame('1000.00', $serie['2026-04']['ca_ht']);

        $this->assertSame([$article->id, '9.000', '1800.00'], [
            $d['client']['top_articles'][0]['produit_id'], $d['client']['top_articles'][0]['quantite'], $d['client']['top_articles'][0]['ca_ht'],
        ]);
        $this->assertSame('5000.00', $d['compte']['plafond']);

        $types = array_column($d['activite_recente'], 'type');
        $this->assertContains('reglement', $types);
        $this->assertContains('piece_validee', $types);
        $this->assertContains('piece_creee', $types);
    }

    public function test_tiers_360_cote_fournisseur(): void
    {
        $fournisseur = $this->tiers(['name' => 'Papeterie Sud', 'is_client' => false, 'is_supplier' => true]);
        $article = $this->produit();
        $facture = $this->achat('facture', $fournisseur->id, [['produit_id' => $article->id, 'quantite' => 10, 'prix_unitaire' => 50]], '2026-06-01');
        $this->withToken($this->jeton)->postJson("/api/v1/achats/documents/{$facture['id']}/paiements", ['montant' => 100, 'mode' => 'virement'])->assertOk();
        $this->achat('commande', $fournisseur->id, [['produit_id' => $article->id, 'quantite' => 4, 'prix_unitaire' => 50]]);

        $d = $this->withToken($this->jeton)->getJson("/api/v1/tiers/{$fournisseur->id}/vue-360")->assertOk()->json('data');

        $this->assertArrayNotHasKey('client', $d);
        $f = $d['fournisseur'];
        $this->assertSame(['500.00', '500.00'], [$f['indicateurs']['du_fournisseur'], $f['indicateurs']['achats_12m']['ht']]);
        $this->assertSame([1, '200.00'], [$f['pieces_ouvertes']['commandes_a_recevoir']['count'], $f['pieces_ouvertes']['commandes_a_recevoir']['reste_ht']]);
        $this->assertSame(['10.000', '50.00'], [$f['top_articles'][0]['quantite'], $f['top_articles'][0]['prix_moyen']]);
        $this->assertSame('100.00', collect($f['serie_12m'])->firstWhere('mois', '2026-06')['paye']);
    }

    /* ------------------------------------------------------------------ */
    /* C. Produit 360 */
    /* ------------------------------------------------------------------ */

    public function test_produit_360_stock_reserve_valeur_ventes_clients_fournisseurs(): void
    {
        $fournisseur = $this->tiers(['name' => 'Fabricant', 'is_client' => false, 'is_supplier' => true]);
        $client = $this->tiers(['name' => 'Gros client']);
        $article = $this->produit(['sell_price' => 120, 'stock_min' => 2]);

        // Facture fournisseur directe : 10 entrent à 60.
        $this->achat('facture', $fournisseur->id, [['produit_id' => $article->id, 'quantite' => 10, 'prix_unitaire' => 60]], '2026-06-01');
        // Commande client confirmée de 3 : réservées, pas encore sorties.
        $this->vente('commande', $client->id, [['produit_id' => $article->id, 'quantite' => 3, 'prix_unitaire' => 120]]);
        // Vendues : 2 à 120 (le stock tombe à 8).
        $this->vente('facture', $client->id, [['produit_id' => $article->id, 'quantite' => 2, 'prix_unitaire' => 120]], '2026-06-10');

        $r = $this->withToken($this->jeton)->getJson("/api/v1/produits/{$article->id}/vue-360")->assertOk();
        $d = $r->json('data');

        $this->assertSame(['physique' => '8.000', 'reserve' => '3.000', 'disponible' => '5.000', 'en_commande' => '0.000'], $d['indicateurs']['stock']);
        $this->assertSame(['480.00', '60.00', 'factures'], [$d['indicateurs']['valeur_stock']['montant'], $d['indicateurs']['valeur_stock']['cout_unitaire'], $d['indicateurs']['valeur_stock']['origine']]);
        $this->assertSame(['2.000', '240.00'], [$d['indicateurs']['ventes_90j']['quantite'], $d['indicateurs']['ventes_90j']['ca_ht']]);
        $this->assertEquals(['120.00', 50.0], [$d['indicateurs']['marge_12m']['marge'], $d['indicateurs']['marge_12m']['taux']]);
        $this->assertSame('3.000', $d['stock_par_depot']['depots'][0]['reserve']);
        $this->assertSame(['60.00', 'factures'], [$d['prix']['cout_moyen_pondere'], $d['prix']['origine_cout']]);
        $this->assertSame([$client->id, '2.000', '240.00'], [$d['top_clients'][0]['tiers_id'], $d['top_clients'][0]['quantite'], $d['top_clients'][0]['ca_ht']]);
        $this->assertSame([$fournisseur->id, '60.00', '10.000'], [$d['fournisseurs'][0]['tiers_id'], $d['fournisseurs'][0]['dernier_prix'], $d['fournisseurs'][0]['quantite_facturee']]);
        $juin = collect($d['serie_12m'])->firstWhere('mois', '2026-06');
        $this->assertSame(['2.000', '10.000'], [$juin['qte_vendue'], $juin['qte_achetee']]);
        $this->assertNotEmpty($d['mouvements']);
        $this->assertArrayHasKey('suggestion', $d['reappro']);
    }

    /* ------------------------------------------------------------------ */
    /* C. Tableau de bord 360 */
    /* ------------------------------------------------------------------ */

    public function test_tableau_de_bord_360_periode_et_a_faire(): void
    {
        $client = $this->tiers(['name' => 'Client TB']);
        $article = $this->produit(['buy_price' => 40]);

        $this->vente('facture', $client->id, [['produit_id' => $article->id, 'quantite' => 10, 'prix_unitaire' => 100]], '2026-06-05', '2026-07-05');
        $n1 = $this->vente('facture', $client->id, [['quantite' => 1, 'prix_unitaire' => 500]], '2025-06-10');
        $this->payer($n1['id'], 600);
        $this->vente('facture', $client->id, [['quantite' => 1, 'prix_unitaire' => 300]], '2026-03-01', '2026-04-01');
        $this->vente('devis', $client->id, [['quantite' => 1, 'prix_unitaire' => 10]], '2026-06-10', '2026-06-18');
        $this->vente('commande', $client->id, [['produit_id' => $article->id, 'quantite' => 2, 'prix_unitaire' => 100]]);

        $d = $this->withToken($this->jeton)->getJson('/api/v1/dashboard/360?periode=mois')->assertOk()->json('data');

        $this->assertSame(['2026-06-01', '2026-06-15', '2025-06-01', '2025-06-15'], [$d['periode']['du'], $d['periode']['au'], $d['periode']['n1']['du'], $d['periode']['n1']['au']]);
        $this->assertEquals(['1000.00', '500.00', 100.0], [$d['indicateurs']['ca_ht']['valeur'], $d['indicateurs']['ca_ht']['n1'], $d['indicateurs']['ca_ht']['evolution_pct']]);
        $this->assertEquals(['600.00', 60.0], [$d['indicateurs']['marge_brute']['marge'], $d['indicateurs']['marge_brute']['taux']]);
        $this->assertSame([1, '360.00'], [$d['a_faire']['factures_a_relancer']['count'], $d['a_faire']['factures_a_relancer']['reste']]);
        $this->assertSame(1, $d['a_faire']['devis_expirant']['count']);
        $this->assertSame(1, $d['a_faire']['commandes_a_livrer']['count']);
        $this->assertSame('360.00', $d['indicateurs']['creances']['en_retard']);
        $this->assertCount(13, $d['previsionnel']['semaines']);
        $this->assertSame($client->id, $d['top_clients'][0]['tiers_id']);

        $juin = collect($d['serie_12m'])->firstWhere('mois', '2026-06');
        $this->assertSame(['1000.00', '500.00'], [$juin['ca_ht'], $juin['ca_ht_n1']]);

        $exercice = $this->withToken($this->jeton)->getJson('/api/v1/dashboard/360?periode=exercice')->assertOk()->json('data');
        $this->assertSame('1300.00', $exercice['indicateurs']['ca_ht']['valeur']);
        $this->withToken($this->jeton)->getJson('/api/v1/dashboard/360?periode=semaine')->assertUnprocessable();
    }

    /* ------------------------------------------------------------------ */
    /* Cloisonnement et droits */
    /* ------------------------------------------------------------------ */

    public function test_une_autre_entreprise_ne_voit_rien(): void
    {
        $client = $this->tiers(['name' => 'Client secret']);
        $article = $this->produit(['buy_price' => 10]);
        $facture = $this->vente('facture', $client->id, [['produit_id' => $article->id, 'quantite' => 1, 'prix_unitaire' => 9999]]);

        [$autre] = $this->inscrire('Concurrent', 'patron@concurrent.test');

        $this->withToken($autre)->getJson("/api/v1/tiers/{$client->id}/vue-360")->assertNotFound();
        $this->withToken($autre)->getJson("/api/v1/produits/{$article->id}/vue-360")->assertNotFound();
        $this->withToken($autre)->getJson("/api/v1/ventes/documents/{$facture['id']}/vue-360")->assertNotFound();
        $this->withToken($autre)->getJson("/api/v1/ventes/documents/{$facture['id']}/historique")->assertNotFound();

        $tb = $this->withToken($autre)->getJson('/api/v1/dashboard/360')->assertOk()->json('data');
        $this->assertSame('0.00', $tb['indicateurs']['ca_ht']['valeur']);
        $this->assertSame([], $tb['top_clients']);

        // Son propre client au même nom ne ramène rien de l'autre entreprise.
        $this->dans(User::withoutGlobalScopes()->firstWhere('email', 'patron@concurrent.test')->tenant);
        $sien = Tiers::create(['code' => 'X-1', 'name' => 'Client secret', 'is_client' => true]);
        $d = $this->withToken($autre)->getJson("/api/v1/tiers/{$sien->id}/vue-360")->assertOk()->json('data');
        $this->assertSame('0.00', $d['client']['indicateurs']['ca_12m']['ht']);
        $this->assertSame([], $d['activite_recente']);
    }

    public function test_les_blocs_suivent_les_droits_du_role(): void
    {
        $tiers = $this->tiers(['name' => 'Mixte', 'is_supplier' => true]);
        $article = $this->produit();
        $facture = $this->vente('facture', $tiers->id, [['produit_id' => $article->id, 'quantite' => 1, 'prix_unitaire' => 100]]);

        // Caissier : ni ventes ni compta ; le stock seulement.
        $caissier = $this->jetonRole('caissier');
        $tb = $this->withToken($caissier)->getJson('/api/v1/dashboard/360')->assertOk()->json();
        $this->assertFalse($tb['capacites']['ventes']);
        $this->assertArrayNotHasKey('ca_ht', $tb['data']['indicateurs']);
        $this->assertArrayNotHasKey('tresorerie', $tb['data']['indicateurs']);
        $this->assertArrayNotHasKey('serie_12m', $tb['data']);
        $this->assertArrayHasKey('stock_a_surveiller', $tb['data']);
        $this->withToken($caissier)->getJson("/api/v1/ventes/documents/{$facture['id']}/vue-360")->assertForbidden();
        $produit = $this->withToken($caissier)->getJson("/api/v1/produits/{$article->id}/vue-360")->assertOk()->json('data');
        $this->assertArrayNotHasKey('top_clients', $produit);
        $this->assertArrayNotHasKey('fournisseurs', $produit);
        $this->assertArrayHasKey('stock', $produit['indicateurs']);
        $fiche = $this->withToken($caissier)->getJson("/api/v1/tiers/{$tiers->id}/vue-360")->assertOk()->json('data');
        $this->assertArrayNotHasKey('client', $fiche);
        $this->assertArrayHasKey('compte', $fiche);

        // Commercial : ventes et CRM, pas les achats ni la compta.
        $commercial = $this->jetonRole('commercial');
        $fiche = $this->withToken($commercial)->getJson("/api/v1/tiers/{$tiers->id}/vue-360")->assertOk()->json('data');
        $this->assertArrayHasKey('client', $fiche);
        $this->assertArrayNotHasKey('fournisseur', $fiche);
        $this->assertArrayHasKey('crm', $fiche);
        $tb = $this->withToken($commercial)->getJson('/api/v1/dashboard/360')->assertOk()->json('data');
        $this->assertArrayHasKey('ca_ht', $tb['indicateurs']);
        $this->assertArrayNotHasKey('resultat', $tb['indicateurs']);
        $this->assertArrayNotHasKey('previsionnel', $tb);

        // Comptable : pas de CRM.
        $comptable = $this->jetonRole('comptable');
        $fiche = $this->withToken($comptable)->getJson("/api/v1/tiers/{$tiers->id}/vue-360")->assertOk()->json('data');
        $this->assertArrayNotHasKey('crm', $fiche);
        $this->assertArrayHasKey('fournisseur', $fiche);
    }

    /* ------------------------------------------------------------------ */
    /* Corrections de la relecture */
    /* ------------------------------------------------------------------ */

    public function test_une_periode_commencee_se_compare_a_n1_au_meme_jour(): void
    {
        $client = $this->tiers(['name' => 'Client régulier']);
        // Le 15/06 : 1 000 HT ce mois-ci ; N-1, 1 000 au 10/06 et 1 000 au 25/06.
        $this->vente('facture', $client->id, [['quantite' => 1, 'prix_unitaire' => 1000]], '2026-06-10');
        $this->vente('facture', $client->id, [['quantite' => 1, 'prix_unitaire' => 1000]], '2025-06-10');
        $this->vente('facture', $client->id, [['quantite' => 1, 'prix_unitaire' => 1000]], '2025-06-25');

        $d = $this->withToken($this->jeton)->getJson('/api/v1/dashboard/360?periode=mois')->assertOk()->json('data');
        // Le 25/06 de N-1 n'est pas encore « atteint » cette année : stable, pas « −50 % ».
        $this->assertEquals(['1000.00', '1000.00', 0.0], [$d['indicateurs']['ca_ht']['valeur'], $d['indicateurs']['ca_ht']['n1'], $d['indicateurs']['ca_ht']['evolution_pct']]);

        // Fiche tiers : douze mois jusqu'à AUJOURD'HUI, face aux douze mêmes mois de N-1.
        $c = $this->withToken($this->jeton)->getJson("/api/v1/tiers/{$client->id}/vue-360")->assertOk()->json('data.client.indicateurs.ca_12m');
        $this->assertSame(['1000.00', '1000.00', '2026-06-15'], [$c['ht'], $c['precedent_ht'], $c['au']]);
    }

    public function test_en_retard_exclut_les_factures_eteintes_par_avoir_ou_couvertes_par_un_effet(): void
    {
        $client = $this->tiers(['name' => 'Client soldé autrement']);
        $avoiree = $this->vente('facture', $client->id, [['quantite' => 1, 'prix_unitaire' => 10000]], '2026-04-01', '2026-05-01');
        $avoir = $this->withToken($this->jeton)->postJson("/api/v1/ventes/documents/{$avoiree['id']}/transformer", ['type' => 'avoir'])->assertOk()->json('data');
        $this->withToken($this->jeton)->postJson("/api/v1/ventes/documents/{$avoir['id']}/valider")->assertOk();

        $lcn = $this->vente('facture', $client->id, [['quantite' => 1, 'prix_unitaire' => 500]], '2026-04-01', '2026-05-01');
        $this->dans($this->entreprise);
        Effet::create([
            'tiers_id' => $client->id, 'document_vente_id' => $lcn['id'], 'type' => 'recevoir', 'code' => 'LCN-1',
            'montant' => 600, 'date_creation' => '2026-05-01', 'date_echeance' => '2026-07-01', 'statut' => 'portefeuille',
        ]);

        // Seule vraie créance échue : 1 200 TTC, 200 d'acompte.
        $due = $this->vente('facture', $client->id, [['quantite' => 1, 'prix_unitaire' => 1000]], '2026-04-01', '2026-05-01');
        $this->payer($due['id'], 200);

        $r = $this->withToken($this->jeton)->getJson("/api/v1/tiers/{$client->id}/vue-360")->assertOk()->json('data.client');
        $this->assertSame(['1000.00', 1], [$r['indicateurs']['en_retard']['montant'], $r['indicateurs']['en_retard']['nb_factures']]);
        $this->assertSame([$due['id']], array_column($r['pieces_ouvertes']['factures_en_retard']['liste'], 'id'));

        $tb = $this->withToken($this->jeton)->getJson('/api/v1/dashboard/360')->assertOk()->json('data');
        $this->assertSame('1000.00', $tb['indicateurs']['creances']['en_retard']);
        $this->assertSame([1, '1000.00'], [$tb['a_faire']['factures_a_relancer']['count'], $tb['a_faire']['factures_a_relancer']['reste']]);

        // Un avoir REMBOURSÉ n'éteint plus rien : la facture redevient due.
        $this->payer($avoir['id'], 12000);
        $r = $this->withToken($this->jeton)->getJson("/api/v1/tiers/{$client->id}/vue-360")->assertOk()->json('data.client.indicateurs.en_retard');
        $this->assertSame(['13000.00', 2], [$r['montant'], $r['nb_factures']]);

        // …et ce remboursement se lit comme tel dans l'activité, pas comme un règlement reçu.
        $activite = $this->withToken($this->jeton)->getJson("/api/v1/tiers/{$client->id}/vue-360")->json('data.activite_recente');
        $remb = collect($activite)->firstWhere('type', 'remboursement');
        $this->assertSame($avoir['id'], $remb['piece']['id']);
    }

    public function test_dettes_de_moins_de_30_jours_jamais_negatives(): void
    {
        $fournisseur = $this->tiers(['name' => 'Fournisseur ancien', 'is_client' => false, 'is_supplier' => true]);
        // Vieille facture réglée récemment, sans lettrage : rien de récent n'est dû.
        $vieille = $this->achat('facture', $fournisseur->id, [['quantite' => 1, 'prix_unitaire' => 10000]], '2026-03-01');
        $this->withToken($this->jeton)->postJson("/api/v1/achats/documents/{$vieille['id']}/paiements", ['montant' => 12000, 'mode' => 'virement', 'date_paiement' => '2026-06-10'])->assertOk();

        $tb = $this->withToken($this->jeton)->getJson('/api/v1/dashboard/360')->assertOk()->json('data.indicateurs.dettes');
        $this->assertSame('0.00', $tb['moins_30j']);

        // Une facture récente de 600 TTC : c'est elle, et elle seule.
        $this->achat('facture', $fournisseur->id, [['quantite' => 1, 'prix_unitaire' => 500]], '2026-06-10');
        $tb = $this->withToken($this->jeton)->getJson('/api/v1/dashboard/360')->assertOk()->json('data.indicateurs.dettes');
        $this->assertSame(['600.00', '600.00'], [$tb['total'], $tb['moins_30j']]);
    }

    public function test_marge_partielle_chiffree_avec_sa_couverture(): void
    {
        $article = $this->produit(['buy_price' => 60]);
        $this->dans($this->entreprise);
        $couts = app(CoutAchatService::class)->couts([$article->id]);

        // 900 HT chiffrés (marge 300), 100 HT de transport en texte libre.
        $m = CoutAchatService::marge([
            ['produit_id' => $article->id, 'quantite' => 10, 'montant_ht' => 900],
            ['produit_id' => null, 'quantite' => 1, 'montant_ht' => 100],
        ], $couts);

        $this->assertFalse($m['calculable']);
        $this->assertSame(['300.00', 33.3, 90.0], [$m['marge_partielle'], $m['taux_partiel'], $m['couverture_pct']]);
    }

    public function test_disponibilite_ne_compte_pas_ce_qui_est_deja_sorti_ni_deux_fois_le_meme_composant(): void
    {
        $client = $this->tiers(['name' => 'Client stock']);
        $a = $this->produit();
        $this->entree($a, 10);

        // Commande facturée directement : la facture a sorti le stock.
        $commande = $this->vente('commande', $client->id, [['produit_id' => $a->id, 'quantite' => 10, 'prix_unitaire' => 10]]);
        $facture = $this->withToken($this->jeton)->postJson("/api/v1/ventes/documents/{$commande['id']}/transformer", ['type' => 'facture'])->assertOk()->json('data');
        $this->withToken($this->jeton)->postJson("/api/v1/ventes/documents/{$facture['id']}/valider")->assertOk();
        $vue = $this->withToken($this->jeton)->getJson("/api/v1/ventes/documents/{$commande['id']}/vue-360")->assertOk()->json('data');
        $this->assertSame('deja_sortie', $vue['lignes'][0]['disponibilite']['statut']);

        // Commande livrée par BL, puis facture brouillon tirée de la commande : elle ne sortira rien.
        $this->entree($a, 10);
        $commande2 = $this->vente('commande', $client->id, [['produit_id' => $a->id, 'quantite' => 10, 'prix_unitaire' => 10]]);
        $ligne = DocumentVente::query()->find($commande2['id'])->lignes()->first();
        $bl = $this->withToken($this->jeton)->postJson("/api/v1/ventes/documents/{$commande2['id']}/livrer", [
            'lignes' => [['source_ligne_id' => $ligne->id, 'quantite' => 10]],
        ])->assertOk()->json('data');
        $this->withToken($this->jeton)->postJson("/api/v1/ventes/documents/{$bl['id']}/valider")->assertOk();
        $brouillon = $this->withToken($this->jeton)->postJson("/api/v1/ventes/documents/{$commande2['id']}/transformer", ['type' => 'facture'])->assertOk()->json('data');
        $vue = $this->withToken($this->jeton)->getJson("/api/v1/ventes/documents/{$brouillon['id']}/vue-360")->assertOk()->json('data');
        $this->assertSame(['deja_sortie', '0.000'], [$vue['lignes'][0]['disponibilite']['statut'], $vue['lignes'][0]['disponibilite']['besoin']]);

        // Un kit (1 × B) et B sur la même pièce : 5 B en stock, 10 demandés.
        $b = $this->produit();
        $this->entree($b, 5);
        $kit = $this->withToken($this->jeton)->postJson('/api/v1/produits', [
            'name' => 'Lot B', 'type' => 'kit', 'sell_price' => 50, 'tva_rate' => 20,
            'composants' => [['produit_id' => $b->id, 'quantite' => 1]],
        ])->assertCreated()->json('data.id');
        $devis = $this->vente('devis', $client->id, [
            ['produit_id' => $kit, 'quantite' => 5, 'prix_unitaire' => 50],
            ['produit_id' => $b->id, 'quantite' => 5, 'prix_unitaire' => 10],
        ]);
        $vue = $this->withToken($this->jeton)->getJson("/api/v1/ventes/documents/{$devis['id']}/vue-360")->assertOk()->json('data');
        $this->assertSame('disponible', $vue['lignes'][0]['disponibilite']['statut']);
        $this->assertSame(['manque', '0.000', '5.000'], [$vue['lignes'][1]['disponibilite']['statut'], $vue['lignes'][1]['disponibilite']['disponible'], $vue['lignes'][1]['disponibilite']['manque']]);
    }

    public function test_produit_couverture_sur_le_physique_et_fournisseurs_comptes_par_facture(): void
    {
        $fournisseur = $this->tiers(['name' => 'Fabricant', 'is_client' => false, 'is_supplier' => true]);
        $autre = $this->tiers(['name' => 'Fournisseur pressenti', 'is_client' => false, 'is_supplier' => true]);
        $client = $this->tiers(['name' => 'Client']);
        $article = $this->produit(['stock_min' => 6]);

        // Une facture, deux lignes du même article à deux prix.
        $this->achat('facture', $fournisseur->id, [
            ['produit_id' => $article->id, 'quantite' => 4, 'prix_unitaire' => 50],
            ['produit_id' => $article->id, 'quantite' => 6, 'prix_unitaire' => 55],
        ], '2026-06-01');
        // Une commande seulement, plus récente et moins chère : pas un achat.
        $this->achat('commande', $autre->id, [['produit_id' => $article->id, 'quantite' => 5, 'prix_unitaire' => 10]], '2026-06-12');
        // Physique 10, réservé 5 : disponible 5 sous le seuil de 6, mais pas le physique.
        $this->vente('commande', $client->id, [['produit_id' => $article->id, 'quantite' => 5, 'prix_unitaire' => 100]]);

        $d = $this->withToken($this->jeton)->getJson("/api/v1/produits/{$article->id}/vue-360")->assertOk()->json('data');

        $this->assertSame('5.000', $d['indicateurs']['stock']['disponible']);
        $this->assertFalse($d['indicateurs']['couverture']['sous_seuil']);
        $this->assertSame($d['reappro']['couverture_restante'] === null ? null : (int) floor($d['reappro']['couverture_restante']), $d['indicateurs']['couverture']['jours']);

        $this->assertCount(1, $d['fournisseurs']);
        $this->assertSame([$fournisseur->id, 1, '10.000', '2026-06-01'], [
            $d['fournisseurs'][0]['tiers_id'], $d['fournisseurs'][0]['nb_factures'], $d['fournisseurs'][0]['quantite_facturee'], $d['fournisseurs'][0]['derniere_date'],
        ]);
        // La ligne la plus récente de la dernière facture.
        $this->assertSame('55.00', $d['fournisseurs'][0]['dernier_prix']);
    }

    public function test_les_couts_d_achat_exigent_le_droit_achats_partout(): void
    {
        $fournisseur = $this->tiers(['name' => 'Grossiste', 'is_client' => false, 'is_supplier' => true]);
        $client = $this->tiers(['name' => 'Client']);
        $article = $this->produit(['buy_price' => 40, 'stock_min' => 50]);
        $this->achat('facture', $fournisseur->id, [['produit_id' => $article->id, 'quantite' => 10, 'prix_unitaire' => 60]]);
        $facture = $this->vente('facture', $client->id, [['produit_id' => $article->id, 'quantite' => 1, 'prix_unitaire' => 100]]);

        // Caissier (stock et catalogue, sans achats) : ni coût, ni fournisseur, ni valeur du stock.
        $caissier = $this->jetonRole('caissier');
        $p = $this->withToken($caissier)->getJson("/api/v1/produits/{$article->id}/vue-360")->assertOk()->json('data');
        $this->assertArrayNotHasKey('cout_moyen_pondere', $p['prix']);
        $this->assertArrayNotHasKey('achat_saisi', $p['prix']);
        $this->assertArrayNotHasKey('valeur_stock', $p['indicateurs']);
        $this->assertArrayNotHasKey('fournisseur_nom', $p['reappro']);
        $this->assertArrayNotHasKey('dernier_prix_achat', $p['reappro']);
        $this->assertArrayHasKey('suggestion', $p['reappro']);

        // Commercial (ventes, sans achats) : la pièce sans coût ni rentabilité, la fiche sans marge.
        $commercial = $this->jetonRole('commercial');
        $r = $this->withToken($commercial)->getJson("/api/v1/ventes/documents/{$facture['id']}/vue-360")->assertOk()->json();
        $this->assertFalse($r['capacites']['couts']);
        $this->assertArrayNotHasKey('rentabilite', $r['data']);
        $this->assertArrayNotHasKey('cout_unitaire', $r['data']['lignes'][0]);
        $this->assertArrayNotHasKey('marge', $r['data']['lignes'][0]);
        $fiche = $this->withToken($commercial)->getJson("/api/v1/tiers/{$client->id}/vue-360")->assertOk()->json('data.client');
        $this->assertArrayNotHasKey('marge_12m', $fiche['indicateurs']);
        $this->assertArrayNotHasKey('cout_unitaire', $fiche['top_articles'][0]);
        $this->assertArrayNotHasKey('marge_brute', $this->withToken($commercial)->getJson('/api/v1/dashboard/360')->json('data.indicateurs'));

        // L'administrateur voit tout.
        $p = $this->withToken($this->jeton)->getJson("/api/v1/produits/{$article->id}/vue-360")->json('data');
        $this->assertSame(['60.00', 'Grossiste'], [$p['prix']['cout_moyen_pondere'], $p['reappro']['fournisseur_nom']]);
        $this->assertArrayHasKey('rentabilite', $this->withToken($this->jeton)->getJson("/api/v1/ventes/documents/{$facture['id']}/vue-360")->json('data'));
    }

    public function test_un_geste_un_evenement_relance_whatsapp_et_transformation(): void
    {
        $client = $this->tiers(['name' => 'Client relancé', 'phone' => '0612345678']);
        $facture = $this->vente('facture', $client->id, [['quantite' => 1, 'prix_unitaire' => 1000]], '2026-04-01', '2026-05-01');

        // Relance envoyée par WhatsApp : une relance ET un envoi rattaché.
        $this->actingAs($this->admin);
        $this->dans($this->entreprise);
        $doc = DocumentVente::query()->find($facture['id']);
        $relance = app(RelanceService::class)->enregistrer($doc, 1, 'whatsapp');
        app(JournalEnvois::class)->enregistrer('relance', $doc, null, 1, null, 'fr', 'Rappel', $this->admin, $relance->id);

        $histo = $this->withToken($this->jeton)->getJson("/api/v1/ventes/documents/{$facture['id']}/historique")->json('data');
        $this->assertCount(1, array_filter($histo, fn ($e) => $e['action'] === 'relance'));
        $this->assertCount(0, array_filter($histo, fn ($e) => $e['action'] === 'envoi_whatsapp'));

        // Transformer un devis : la commande créée suffit, pas de « Transformation » en plus.
        $devis = $this->vente('devis', $client->id, [['quantite' => 1, 'prix_unitaire' => 10]]);
        $commande = $this->withToken($this->jeton)->postJson("/api/v1/ventes/documents/{$devis['id']}/transformer", ['type' => 'commande'])->assertOk()->json('data');

        $activite = $this->withToken($this->jeton)->getJson("/api/v1/tiers/{$client->id}/vue-360")->json('data.activite_recente');
        $types = array_column($activite, 'type');
        $this->assertNotContains('etape_converti', $types);
        $this->assertNotContains('envoi_whatsapp', $types);
        $this->assertContains('relance', $types);
        $this->assertTrue(collect($activite)->contains(fn ($e) => $e['type'] === 'piece_creee' && $e['piece']['id'] === $commande['id']));
        // L'acceptation déduite de la transformation reste marquée comme telle.
        $accepte = collect($activite)->firstWhere('type', 'etape_accepte');
        $this->assertTrue($accepte['detail']['par_conversion'] ?? false);
    }

    public function test_devis_refuse_parcours_coupe_et_tableau_de_bord_par_blocs(): void
    {
        $client = $this->tiers(['name' => 'Client']);
        $devis = $this->vente('devis', $client->id, [['quantite' => 1, 'prix_unitaire' => 10]]);
        $this->withToken($this->jeton)->postJson("/api/v1/ventes/documents/{$devis['id']}/statut", ['statut' => 'refuse'])->assertOk();
        $parcours = $this->withToken($this->jeton)->getJson("/api/v1/ventes/documents/{$devis['id']}/vue-360")->json('data.parcours');
        $this->assertSame(['brouillon', 'envoye', 'accepte'], array_column($parcours, 'etape'));
        $this->assertSame('refuse', end($parcours)['etat']);

        $periode = $this->withToken($this->jeton)->getJson('/api/v1/dashboard/360?periode=exercice&blocs=periode')->assertOk()->json('data');
        $this->assertArrayHasKey('ca_ht', $periode['indicateurs']);
        $this->assertArrayNotHasKey('tresorerie', $periode['indicateurs']);
        $this->assertArrayNotHasKey('a_faire', $periode);
        $this->assertArrayNotHasKey('stock_a_surveiller', $periode);

        $fixes = $this->withToken($this->jeton)->getJson('/api/v1/dashboard/360?blocs=fixes')->assertOk()->json('data');
        $this->assertArrayNotHasKey('ca_ht', $fixes['indicateurs']);
        $this->assertArrayHasKey('tresorerie', $fixes['indicateurs']);
        $this->assertArrayHasKey('a_faire', $fixes);
        $this->assertArrayHasKey('serie_12m', $fixes);
        $this->withToken($this->jeton)->getJson('/api/v1/dashboard/360?blocs=tout')->assertUnprocessable();

        // La vue d'ensemble du tiers peut se passer de la série des revenus.
        $this->assertArrayNotHasKey('revenus', $this->withToken($this->jeton)->getJson("/api/v1/tiers/{$client->id}/vue-ensemble?revenus=0")->assertOk()->json('data'));
        $this->assertArrayHasKey('revenus', $this->withToken($this->jeton)->getJson("/api/v1/tiers/{$client->id}/vue-ensemble")->json('data'));
    }

    /* ------------------------------------------------------------------ */
    /* Pas de N+1 */
    /* ------------------------------------------------------------------ */

    public function test_le_nombre_de_requetes_ne_depend_pas_du_volume(): void
    {
        $fournisseur = $this->tiers(['name' => 'Fournisseur', 'is_client' => false, 'is_supplier' => true]);
        $produits = collect(range(1, 12))->map(fn () => $this->produit(['buy_price' => 10]));
        foreach ($produits as $p) {
            $this->entree($p, 100);
        }

        $mesurer = function (int $n) use ($produits, $fournisseur): array {
            $client = $this->tiers(['name' => 'Client '.$n]);
            $lignes = $produits->take($n)->map(fn ($p) => ['produit_id' => $p->id, 'quantite' => 1, 'prix_unitaire' => 100])->values()->all();
            $derniere = null;
            for ($i = 0; $i < $n; $i++) {
                $derniere = $this->vente('facture', $client->id, $lignes, now()->subDays($i + 1)->toDateString(), now()->addDays(10)->toDateString());
                $this->payer($derniere['id'], 10);
                $this->achat('facture', $fournisseur->id, [['produit_id' => $produits[$i]->id, 'quantite' => 2, 'prix_unitaire' => 12]]);
            }
            $devis = $this->vente('devis', $client->id, $lignes, valider: false);

            return [
                'tiers' => $this->requetes(fn () => $this->withToken($this->jeton)->getJson("/api/v1/tiers/{$client->id}/vue-360")->assertOk()),
                'piece' => $this->requetes(fn () => $this->withToken($this->jeton)->getJson("/api/v1/ventes/documents/{$devis['id']}/vue-360")->assertOk()),
                'facture' => $this->requetes(fn () => $this->withToken($this->jeton)->getJson("/api/v1/ventes/documents/{$derniere['id']}/historique")->assertOk()),
                'produit' => $this->requetes(fn () => $this->withToken($this->jeton)->getJson("/api/v1/produits/{$produits[0]->id}/vue-360")->assertOk()),
                'fournisseur' => $this->requetes(fn () => $this->withToken($this->jeton)->getJson("/api/v1/tiers/{$fournisseur->id}/vue-360")->assertOk()),
                'tableau' => $this->requetes(fn () => $this->withToken($this->jeton)->getJson('/api/v1/dashboard/360')->assertOk()),
            ];
        };

        // La première lecture de la trésorerie crée les comptes de banque et
        // de caisse par défaut (ComptesTresorerieService) : une fois, pas par pièce.
        $this->withToken($this->jeton)->getJson('/api/v1/dashboard/360')->assertOk();

        $petit = $mesurer(2);
        $grand = $mesurer(10);

        $this->assertSame($petit, $grand);
    }
}
