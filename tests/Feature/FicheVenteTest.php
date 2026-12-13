<?php

namespace Tests\Feature;

use App\Core\Tenancy\Tenant;
use App\Core\Tenancy\TenantContext;
use App\Models\User;
use App\Modules\Catalogue\Models\CategorieTarifaire;
use App\Modules\Catalogue\Models\Produit;
use App\Modules\Catalogue\Models\ProduitTarif;
use App\Modules\Crm\Models\Opportunite;
use App\Modules\Stock\Models\Entrepot;
use App\Modules\Stock\Models\Stock;
use App\Modules\Tiers\Models\Tiers;
use App\Modules\Ventes\Models\DocumentVente;
use App\Modules\Ventes\Services\VenteService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Recherche dans les formulaires de pièce (tiers du bon côté, classement par
 * pertinence, prix au tarif du client et stock des articles), fiche enrichie
 * d'une pièce de vente (client, encours, chaîne des pièces, TVA ventilée,
 * montant en lettres) et PDF affichable dans la page (Content-Disposition
 * inline). Tout cela cloisonné par entreprise.
 *
 * À jouer AUSSI sous `phpunit.pgsql.xml` : le classement passe par des
 * LOWER/LIKE dont SQLite et PostgreSQL n'ont pas le même comportement.
 */
class FicheVenteTest extends TestCase
{
    use RefreshDatabase;

    private string $jeton;

    private Tenant $entreprise;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->jeton, $this->entreprise] = $this->inscrire('Atlas Bureautique', 'admin@atlas.test');
    }

    /** @return array{0: string, 1: Tenant} */
    private function inscrire(string $societe, string $email): array
    {
        $jeton = $this->postJson('/api/v1/auth/register', [
            'company_name' => $societe, 'name' => 'Admin', 'email' => $email, 'password' => 'password123',
        ])->assertCreated()->json('token');

        return [$jeton, User::withoutGlobalScopes()->firstWhere('email', $email)->tenant];
    }

    private function dans(Tenant $entreprise): void
    {
        app(TenantContext::class)->set($entreprise);
    }

    private function tiers(array $champs): Tiers
    {
        $this->dans($this->entreprise);

        return Tiers::create($champs + ['code' => 'T-'.uniqid()]);
    }

    private function produit(array $champs): Produit
    {
        $this->dans($this->entreprise);

        return Produit::create($champs + [
            'code' => 'PR-'.uniqid(), 'type' => 'product', 'sell_price' => 100, 'tva_rate' => 20, 'is_active' => true,
        ]);
    }

    /** @return list<string> */
    private function noms(string $url, ?string $jeton = null): array
    {
        return collect($this->withToken($jeton ?? $this->jeton)->getJson($url)->assertOk()->json('data'))->pluck('name')->all();
    }

    /* ------------------------------ recherche ----------------------------- */

    public function test_une_vente_ne_propose_que_des_clients_et_un_achat_que_des_fournisseurs(): void
    {
        $this->tiers(['name' => 'Decathlon Maroc FR', 'is_client' => false, 'is_supplier' => true]);
        $this->tiers(['name' => 'Decathlon Maroc Client', 'is_client' => true]);
        $this->tiers(['name' => 'Decathlon Les Deux', 'is_client' => true, 'is_supplier' => true]);
        $this->tiers(['name' => 'Decathlon Prospect', 'is_client' => true, 'is_prospect' => true]);

        $this->assertSame(
            ['Decathlon Les Deux', 'Decathlon Maroc Client', 'Decathlon Prospect'],
            $this->noms('/api/v1/tiers?search=decathlon&pour=vente'),
        );
        $this->assertSame(
            ['Decathlon Les Deux', 'Decathlon Maroc FR'],
            $this->noms('/api/v1/tiers?search=decathlon&pour=achat'),
        );
        // Sans le paramètre, rien ne change pour les autres écrans.
        $this->assertCount(4, $this->noms('/api/v1/tiers?search=decathlon'));
    }

    /**
     * Le cas de production : « Société GEONAS Ingénierie », prospect du CRM NON
     * marqué client, introuvable dans le devis et refusé par le serveur.
     */
    public function test_un_prospect_non_marque_client_recoit_son_devis(): void
    {
        $prospect = $this->tiers(['name' => 'Société GEONAS Ingénierie', 'is_client' => false, 'is_prospect' => true]);
        $fournisseur = $this->tiers(['name' => 'GEONAS Fournitures', 'is_client' => false, 'is_supplier' => true]);

        $this->assertSame(['Société GEONAS Ingénierie'], $this->noms('/api/v1/tiers?search=geonas&pour=vente'));

        $piece = fn (int $tiersId) => $this->withToken($this->jeton)->postJson('/api/v1/ventes/documents', [
            'type' => 'devis',
            'tiers_id' => $tiersId,
            'lignes' => [['designation' => 'Étude', 'quantite' => 1, 'prix_unitaire' => 1000, 'tva_rate' => 20]],
        ]);

        $piece($prospect->id)->assertCreated();
        $piece($fournisseur->id)->assertUnprocessable()->assertJsonValidationErrors('tiers_id');
    }

    public function test_le_classement_par_pertinence_met_le_code_exact_puis_le_debut_du_nom(): void
    {
        $this->tiers(['name' => 'Bureau Kaida', 'is_client' => true]);
        $this->tiers(['name' => 'Agence Aida Conseil', 'is_client' => true]);
        $this->tiers(['name' => 'AIDA SARL', 'is_client' => true]);
        $this->tiers(['name' => 'Zénith', 'is_client' => true, 'code' => 'AIDA']);

        $this->assertSame(
            ['Zénith', 'AIDA SARL', 'Agence Aida Conseil', 'Bureau Kaida'],
            $this->noms('/api/v1/tiers?search=aida&tri=pertinence&pour=vente'),
        );
        // Sans `tri`, l'ordre alphabétique d'avant : le code exact ne remonte pas.
        $this->assertSame('Zénith', collect($this->noms('/api/v1/tiers?search=aida'))->last());

        $this->produit(['name' => 'Cartouche toner noir']);
        $this->produit(['name' => 'Toner 217A Adaptable']);
        $this->assertSame(
            ['Toner 217A Adaptable', 'Cartouche toner noir'],
            $this->noms('/api/v1/produits?search=toner&tri=pertinence'),
        );
    }

    public function test_les_articles_portent_stock_et_prix_au_tarif_du_client_a_la_demande(): void
    {
        $this->dans($this->entreprise);
        $gros = CategorieTarifaire::create(['name' => 'Gros']);
        $client = $this->tiers(['name' => 'Grossiste', 'is_client' => true, 'categorie_tarifaire_id' => $gros->id]);
        $stocke = $this->produit(['name' => 'Toner 217A Adaptable', 'sell_price' => 100]);
        $homonyme = $this->produit(['name' => 'Toner 217A Adaptable', 'sell_price' => 120]);
        $service = $this->produit(['name' => 'Toner pose', 'type' => 'service', 'sell_price' => 50]);
        ProduitTarif::create(['produit_id' => $stocke->id, 'categorie_tarifaire_id' => $gros->id, 'quantite_min' => 1, 'prix' => 80]);

        $entrepot = Entrepot::create(['code' => 'E1', 'name' => 'Principal', 'is_default' => true, 'is_active' => true]);
        $second = Entrepot::create(['code' => 'E2', 'name' => 'Dépôt', 'is_default' => false, 'is_active' => true]);
        Stock::create(['produit_id' => $stocke->id, 'entrepot_id' => $entrepot->id, 'quantite' => 7]);
        Stock::create(['produit_id' => $stocke->id, 'entrepot_id' => $second->id, 'quantite' => 5]);

        $lus = collect($this->withToken($this->jeton)
            ->getJson("/api/v1/produits?search=toner&avec_stock=1&avec_tarif=1&tiers_id={$client->id}")
            ->assertOk()->json('data'))->keyBy('id');

        $this->assertSame('12.000', $lus[$stocke->id]['stock_disponible']);
        $this->assertSame('0.000', $lus[$homonyme->id]['stock_disponible']);
        // Un service n'a pas de stock : ni zéro, ni quantité.
        $this->assertNull($lus[$service->id]['stock_disponible']);

        $this->assertSame('80.00', $lus[$stocke->id]['prix_tarif']);
        $this->assertSame('categorie', $lus[$stocke->id]['prix_tarif_origine']);
        $this->assertSame('120.00', $lus[$homonyme->id]['prix_tarif']);
        $this->assertSame('catalogue', $lus[$homonyme->id]['prix_tarif_origine']);

        // Sans la demande, ces clés n'existent pas.
        $simple = $this->withToken($this->jeton)->getJson('/api/v1/produits?search=toner')->assertOk()->json('data.0');
        $this->assertArrayNotHasKey('stock_disponible', $simple);
        $this->assertArrayNotHasKey('prix_tarif', $simple);
    }

    public function test_le_tarif_ignore_un_client_d_une_autre_entreprise(): void
    {
        [$jetonB, $entrepriseB] = $this->inscrire('Concurrent', 'admin@concurrent.test');
        $this->dans($entrepriseB);
        $gros = CategorieTarifaire::create(['name' => 'Gros B']);
        $clientB = Tiers::create(['code' => 'CB', 'name' => 'Client B', 'is_client' => true, 'categorie_tarifaire_id' => $gros->id]);

        $produit = $this->produit(['name' => 'Ramette', 'sell_price' => 40]);

        $lu = $this->withToken($this->jeton)
            ->getJson("/api/v1/produits?search=ramette&avec_tarif=1&tiers_id={$clientB->id}")
            ->assertOk()->json('data.0');
        $this->assertSame($produit->id, $lu['id']);
        $this->assertSame('40.00', $lu['prix_tarif']);
        $this->assertSame('catalogue', $lu['prix_tarif_origine']);

        // Et la recherche de tiers de B ne voit pas ceux de A.
        $this->tiers(['name' => 'Client de A', 'is_client' => true]);
        $this->assertSame(['Client B'], $this->noms('/api/v1/tiers?pour=vente', $jetonB));
    }

    /* -------------------------------- fiche -------------------------------- */

    private function ventes(): VenteService
    {
        $this->dans($this->entreprise);

        return app(VenteService::class);
    }

    public function test_la_fiche_expose_client_encours_chaine_tva_et_montant_en_lettres(): void
    {
        $client = $this->tiers([
            'name' => 'Clinique Atlas', 'is_client' => true, 'ice' => '002345678000012',
            'phone' => '05 37 11 22 33', 'email' => 'achats@clinique.test', 'address' => '12 rue Atlas', 'city' => 'Rabat',
        ]);

        // Une facture ancienne, échue et impayée : le client est en retard.
        $ancienne = $this->ventes()->create([
            'type' => 'facture', 'tiers_id' => $client->id,
            'date_document' => now()->subDays(60)->toDateString(), 'date_echeance' => now()->subDays(30)->toDateString(),
            'lignes' => [['designation' => 'Ancien', 'quantite' => 1, 'prix_unitaire' => 500, 'tva_rate' => 20]],
        ]);
        $this->ventes()->valider($ancienne);

        $devis = $this->ventes()->valider($this->ventes()->create([
            'type' => 'devis', 'tiers_id' => $client->id, 'date_document' => now()->toDateString(),
            'date_echeance' => now()->addDays(15)->toDateString(),
            'lignes' => [
                ['designation' => 'Toner', 'quantite' => 2, 'prix_unitaire' => 100, 'remise_percent' => 10, 'tva_rate' => 20],
                ['designation' => 'Installation', 'quantite' => 1, 'prix_unitaire' => 300, 'tva_rate' => 10],
            ],
        ]));
        $commande = $this->ventes()->valider($this->ventes()->transformer($devis->fresh(), 'commande'));
        $bl = $this->ventes()->valider($this->ventes()->transformer($commande->fresh(), 'bon_livraison'));
        $facture = $this->ventes()->valider($this->ventes()->transformer($bl->fresh(), 'facture'));

        $reponse = $this->withToken($this->jeton)->getJson("/api/v1/ventes/documents/{$commande->id}?fiche=1")->assertOk();
        $fiche = $reponse->json('fiche');

        $this->assertSame('Clinique Atlas', $fiche['client']['name']);
        $this->assertSame('002345678000012', $fiche['client']['ice']);
        $this->assertSame('05 37 11 22 33', $fiche['client']['phone']);
        $this->assertSame('achats@clinique.test', $fiche['client']['email']);
        $this->assertSame(1, $fiche['client']['factures_en_retard']);
        $this->assertSame('600.00', $fiche['client']['montant_en_retard']);
        // Au grand livre : l'ancienne facture et celle de la chaîne.
        $this->assertSame(number_format(600 + (float) $facture->fresh()->total_ttc, 2, '.', ''), $fiche['client']['solde']);

        $this->assertSame([$devis->id], array_column($fiche['chaine']['amont'], 'id'));
        $this->assertSame([$bl->id, $facture->id], array_column($fiche['chaine']['aval'], 'id'));
        $this->assertSame([1, 2], array_column($fiche['chaine']['aval'], 'niveau'));
        $this->assertSame('facture', $fiche['chaine']['aval'][1]['type']);

        // TVA ventilée par taux, taux décroissants, comme le PDF.
        $this->assertSame([
            ['taux' => '20.00', 'base' => '180.00', 'tva' => '36.00'],
            ['taux' => '10.00', 'base' => '300.00', 'tva' => '30.00'],
        ], $fiche['tva']);
        $this->assertSame('500.00', $fiche['brut_ht']);
        $this->assertSame('20.00', $fiche['remise_totale']);
        $this->assertStringContainsString('cinq cent quarante-six', mb_strtolower($fiche['montant_en_lettres']));

        // La miniature de l'article (ligne libre ici : pas d'article).
        $this->assertNull($reponse->json('data.lignes.0.produit'));

        // Sans `fiche=1` (formulaire de modification) : rien de tout cela.
        $this->withToken($this->jeton)->getJson("/api/v1/ventes/documents/{$commande->id}")
            ->assertOk()->assertJsonMissingPath('fiche');
    }

    public function test_la_fiche_reste_dans_son_entreprise(): void
    {
        $client = $this->tiers(['name' => 'Client A', 'is_client' => true]);
        $devisA = $this->ventes()->valider($this->ventes()->create([
            'type' => 'devis', 'tiers_id' => $client->id, 'date_document' => now()->toDateString(),
            'lignes' => [['designation' => 'X', 'quantite' => 1, 'prix_unitaire' => 10, 'tva_rate' => 20]],
        ]));

        [$jetonB, $entrepriseB] = $this->inscrire('Concurrent', 'admin@concurrent.test');
        $this->dans($entrepriseB);
        $clientB = Tiers::create(['code' => 'CB', 'name' => 'Client B', 'is_client' => true]);
        $devisB = app(VenteService::class)->create([
            'type' => 'devis', 'tiers_id' => $clientB->id, 'date_document' => now()->toDateString(),
            'lignes' => [['designation' => 'Y', 'quantite' => 1, 'prix_unitaire' => 10, 'tva_rate' => 20]],
        ]);

        // La pièce de A n'existe pas pour B, ni sa fiche, ni son PDF.
        $this->withToken($jetonB)->getJson("/api/v1/ventes/documents/{$devisA->id}?fiche=1")->assertNotFound();
        $this->withToken($jetonB)->get("/api/v1/ventes/documents/{$devisA->id}/pdf?affichage=inline")->assertNotFound();

        // Un lien forgé vers une pièce de B (donnée corrompue) n'apparaît pas
        // dans la chaîne de A.
        DocumentVente::withoutGlobalScopes()->whereKey($devisA->id)->update(['source_document_id' => $devisB->id]);
        DocumentVente::withoutGlobalScopes()->whereKey($devisB->id)->update(['source_document_id' => $devisA->id]);

        $fiche = $this->withToken($this->jeton)->getJson("/api/v1/ventes/documents/{$devisA->id}?fiche=1")->assertOk()->json('fiche');
        $this->assertSame([], $fiche['chaine']['amont']);
        $this->assertSame([], $fiche['chaine']['aval']);
    }

    public function test_une_piece_de_vente_refuse_un_fournisseur_pur_sauf_s_il_est_deja_le_sien(): void
    {
        $fournisseur = $this->tiers(['name' => 'Decathlon Maroc FR', 'is_client' => false, 'is_supplier' => true]);
        $client = $this->tiers(['name' => 'Decathlon Client', 'is_client' => true]);
        $ligne = [['designation' => 'X', 'quantite' => 1, 'prix_unitaire' => 10, 'tva_rate' => 20]];

        // Le filtre de la liste ne suffit pas : un appel direct est refusé.
        $this->withToken($this->jeton)->postJson('/api/v1/ventes/documents', [
            'type' => 'facture', 'tiers_id' => $fournisseur->id, 'lignes' => $ligne,
        ])->assertUnprocessable()->assertJsonValidationErrors(['tiers_id' => 'Ce tiers n\'est ni un client ni un prospect.']);

        $devis = $this->withToken($this->jeton)->postJson('/api/v1/ventes/documents', [
            'type' => 'devis', 'tiers_id' => $client->id, 'lignes' => $ligne,
        ])->assertCreated()->json('data.id');

        // Basculer une pièce vers un fournisseur pur : refusé aussi.
        $this->withToken($this->jeton)->putJson("/api/v1/ventes/documents/{$devis}", ['tiers_id' => $fournisseur->id])
            ->assertUnprocessable()->assertJsonValidationErrors('tiers_id');

        // Pièce reprise d'un import avec un tiers mal typé : la garder sur ce
        // tiers reste permis, sinon elle ne serait plus modifiable.
        DocumentVente::withoutGlobalScopes()->whereKey($devis)->update(['tiers_id' => $fournisseur->id]);
        $this->withToken($this->jeton)->putJson("/api/v1/ventes/documents/{$devis}", [
            'tiers_id' => $fournisseur->id, 'notes' => 'Repris de Zoho',
        ])->assertOk();
    }

    public function test_l_opportunite_d_origine_n_est_montree_qu_a_qui_lit_le_crm(): void
    {
        $client = $this->tiers(['name' => 'Client CRM', 'is_client' => true]);
        $opportunite = Opportunite::create([
            'tiers_id' => $client->id, 'code' => 'OPP-2026-00001', 'titre' => 'Renouvellement du parc',
        ]);
        $devis = $this->ventes()->create([
            'type' => 'devis', 'tiers_id' => $client->id, 'date_document' => now()->toDateString(),
            'lignes' => [['designation' => 'X', 'quantite' => 1, 'prix_unitaire' => 10, 'tva_rate' => 20]],
        ]);
        DocumentVente::whereKey($devis->id)->update(['opportunite_id' => $opportunite->id]);

        $this->withToken($this->jeton)->getJson("/api/v1/ventes/documents/{$devis->id}?fiche=1")
            ->assertOk()->assertJsonPath('fiche.opportunite.titre', 'Renouvellement du parc');

        // Le comptable lit les ventes, pas le CRM : ni titre, ni lien.
        $comptable = User::factory()->create(['tenant_id' => $this->entreprise, 'role' => 'comptable', 'is_active' => true])
            ->createToken('spa')->plainTextToken;
        $this->withToken($comptable)->getJson("/api/v1/ventes/documents/{$devis->id}?fiche=1")
            ->assertOk()->assertJsonPath('fiche.opportunite', null);
    }

    public function test_le_prix_au_tarif_suit_la_quantite_de_la_ligne(): void
    {
        $this->dans($this->entreprise);
        $gros = CategorieTarifaire::create(['name' => 'Gros']);
        $client = $this->tiers(['name' => 'Grossiste', 'is_client' => true, 'categorie_tarifaire_id' => $gros->id]);
        $produit = $this->produit(['name' => 'Toner dégressif', 'sell_price' => 165]);
        ProduitTarif::create(['produit_id' => $produit->id, 'categorie_tarifaire_id' => $gros->id, 'quantite_min' => 10, 'prix' => 140]);

        $url = "/api/v1/produits?search=toner&avec_tarif=1&tiers_id={$client->id}";
        // Pour une unité, le prix « dès 10 » ne s'applique pas…
        $this->withToken($this->jeton)->getJson($url)->assertOk()->assertJsonPath('data.0.prix_tarif', '165.00');
        // … pour la quantité de la ligne, si : la liste montre ce que la ligne recevra.
        $this->withToken($this->jeton)->getJson("{$url}&quantite=10")->assertOk()->assertJsonPath('data.0.prix_tarif', '140.00');
        // Une quantité invalide revient à 1.
        $this->withToken($this->jeton)->getJson("{$url}&quantite=-3")->assertOk()->assertJsonPath('data.0.prix_tarif', '165.00');
    }

    public function test_la_chaine_d_un_bl_montre_la_facture_deja_tiree_meme_en_brouillon(): void
    {
        // La fiche en déduit son bouton principal : « Ouvrir la facture » et
        // non « Créer la facture », qui en tirerait une seconde (le serveur
        // l'accepte, le BL restant « valide »).
        $client = $this->tiers(['name' => 'Client BL', 'is_client' => true]);
        $bl = $this->ventes()->valider($this->ventes()->create([
            'type' => 'bon_livraison', 'tiers_id' => $client->id, 'date_document' => now()->toDateString(),
            'lignes' => [['designation' => 'X', 'quantite' => 1, 'prix_unitaire' => 10, 'tva_rate' => 20]],
        ]));
        $facture = $this->ventes()->transformer($bl->fresh(), 'facture');

        $fiche = $this->withToken($this->jeton)->getJson("/api/v1/ventes/documents/{$bl->id}?fiche=1")->assertOk();
        $fiche->assertJsonPath('data.statut', 'valide');
        $this->assertSame(
            [['id' => $facture->id, 'type' => 'facture', 'statut' => 'brouillon', 'niveau' => 1]],
            array_map(fn ($p) => array_intersect_key($p, array_flip(['id', 'type', 'statut', 'niveau'])), $fiche->json('fiche.chaine.aval')),
        );
    }

    /* --------------------------------- PDF --------------------------------- */

    public function test_le_pdf_s_affiche_dans_la_page_ou_se_telecharge(): void
    {
        $client = $this->tiers(['name' => 'Client A', 'is_client' => true, 'is_supplier' => true]);
        $devis = $this->ventes()->create([
            'type' => 'devis', 'tiers_id' => $client->id, 'date_document' => now()->toDateString(),
            'lignes' => [['designation' => 'X', 'quantite' => 1, 'prix_unitaire' => 10, 'tva_rate' => 20]],
        ]);

        $inline = $this->withToken($this->jeton)->get("/api/v1/ventes/documents/{$devis->id}/pdf?affichage=inline")->assertOk();
        $this->assertSame('application/pdf', $inline->headers->get('content-type'));
        $this->assertStringStartsWith('inline;', (string) $inline->headers->get('content-disposition'));
        $this->assertStringStartsWith('%PDF', $inline->getContent());

        $telecharge = $this->withToken($this->jeton)->get("/api/v1/ventes/documents/{$devis->id}/pdf")->assertOk();
        $this->assertStringStartsWith('attachment;', (string) $telecharge->headers->get('content-disposition'));

        // La pièce d'achat a le même double mode.
        $achat = $this->withToken($this->jeton)->postJson('/api/v1/achats/documents', [
            'type' => 'commande', 'tiers_id' => $client->id, 'date_document' => now()->toDateString(),
            'lignes' => [['designation' => 'Papier', 'quantite' => 1, 'prix_unitaire' => 10, 'tva_rate' => 20]],
        ])->assertCreated()->json('data.id');

        $inlineAchat = $this->withToken($this->jeton)->get("/api/v1/achats/documents/{$achat}/pdf?affichage=inline")->assertOk();
        $this->assertStringStartsWith('inline;', (string) $inlineAchat->headers->get('content-disposition'));
        $telechargeAchat = $this->withToken($this->jeton)->get("/api/v1/achats/documents/{$achat}/pdf")->assertOk();
        $this->assertStringStartsWith('attachment;', (string) $telechargeAchat->headers->get('content-disposition'));
    }
}
