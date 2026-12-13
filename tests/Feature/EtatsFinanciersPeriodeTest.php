<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Compta\Services\FluxTresorerieService;
use App\Modules\Compta\Services\GrandLivreService;
use App\Modules\Compta\Services\JournauxService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * États sur période : CPC, bilan, balance, grand livre, journaux, analyse
 * des ventes, flux de trésorerie réels — et leurs exports.
 *
 * Jeu construit sur DEUX exercices, le premier clôturé :
 *
 *   N-1  10/01  OD  capital 100 000 (5141 / 1111)
 *        15/03  VT  facture 10 × article A à 100 HT (coût 60) = 1 000 HT / 1 200 TTC
 *        20/03  BQ  encaissement 1 200
 *        30/06  OD  loyer 300 (6131 / 5141)
 *        clôture N-1 : résultat 700 (OD 31/12 + à-nouveaux 01/01/N)
 *   N    10/02  VT  facture 5 × A (500) + ligne libre 200 = 700 HT / 840 TTC
 *        05/03  VT  avoir 1 × A = 100 HT / 120 TTC
 *        20/02  BQ  encaissement 720
 *        15/04  OD  loyer 500 (6131 / 5141)
 *        02/05  OD  virement interne 1 000 (5161 / 5141)
 *
 * Attendu N : CA 600, charges 500, résultat 100 ; banque 100 120, caisse
 * 1 000 ; capital 100 000, résultat N-1 en 1191 700, TVA 320.
 */
class EtatsFinanciersPeriodeTest extends TestCase
{
    use RefreshDatabase;

    private int $n;

    private int $n1;

    protected function setUp(): void
    {
        parent::setUp();
        $this->n = (int) now()->year;
        $this->n1 = $this->n - 1;
        // Jour fixe : la comparaison d'une période EN COURS s'arrête à
        // aujourd'hui (moins un an), les assertions ne doivent pas dépendre
        // du jour où la suite tourne.
        $this->travelTo(CarbonImmutable::create($this->n, 12, 13, 10));
    }

    /** @return array{0: string, 1: int} token, tenant */
    private function entreprise(string $nom, string $email): array
    {
        $res = $this->postJson('/api/v1/auth/register', [
            'company_name' => $nom, 'name' => 'Admin '.$nom, 'email' => $email, 'password' => 'password123',
        ])->assertCreated();

        return [$res->json('token'), (int) $res->json('tenant.id')];
    }

    /** @return array<string, int> code → id */
    private function comptes(string $token): array
    {
        return collect($this->withToken($token)->getJson('/api/v1/compta/comptes')->assertOk()->json('data'))
            ->pluck('id', 'code')->all();
    }

    /** Écriture OD : lignes [code, débit, crédit]. */
    private function od(string $token, string $date, string $libelle, array $lignes): void
    {
        $ids = $this->comptes($token);
        $this->withToken($token)->postJson('/api/v1/compta/ecritures', [
            'date_ecriture' => $date,
            'libelle' => $libelle,
            'lignes' => array_map(fn ($l) => ['compte_id' => $ids[$l[0]], 'debit' => $l[1], 'credit' => $l[2]], $lignes),
        ])->assertCreated();
    }

    private function vente(string $token, string $type, int $tiersId, string $date, array $lignes): array
    {
        $doc = $this->withToken($token)->postJson('/api/v1/ventes/documents', [
            'type' => $type, 'tiers_id' => $tiersId, 'date_document' => $date, 'lignes' => $lignes,
        ])->assertCreated()->json('data');
        $this->withToken($token)->postJson("/api/v1/ventes/documents/{$doc['id']}/valider")->assertOk();

        return $doc;
    }

    private function encaisser(string $token, int $documentId, float $montant, string $date): void
    {
        $this->withToken($token)->postJson("/api/v1/ventes/documents/{$documentId}/paiements", [
            'montant' => $montant, 'mode' => 'virement', 'date_paiement' => $date,
        ])->assertOk();
    }

    /** Construit le jeu décrit en tête ; renvoie [tiers, article]. */
    private function jeu(string $token): array
    {
        $n = $this->n;
        $n1 = $this->n1;

        $client = $this->withToken($token)->postJson('/api/v1/tiers', ['name' => 'Client Atlas'])->json('data');
        $article = $this->withToken($token)->postJson('/api/v1/produits', [
            'name' => 'Article A', 'type' => 'product', 'sell_price' => 100, 'buy_price' => 60, 'tva_rate' => 20,
        ])->assertCreated()->json('data');

        $this->od($token, "{$n1}-01-10", 'Apport en capital', [['5141', 100000, 0], ['1111', 0, 100000]]);
        $f1 = $this->vente($token, 'facture', $client['id'], "{$n1}-03-15", [
            ['produit_id' => $article['id'], 'designation' => 'Article A', 'quantite' => 10, 'prix_unitaire' => 100, 'tva_rate' => 20],
        ]);
        $this->encaisser($token, $f1['id'], 1200, "{$n1}-03-20");
        $this->od($token, "{$n1}-06-30", 'Loyer', [['6131', 300, 0], ['5141', 0, 300]]);

        $this->withToken($token)->postJson('/api/v1/compta/exercices/cloturer', ['annee' => $n1])->assertCreated();

        $f2 = $this->vente($token, 'facture', $client['id'], "{$n}-02-10", [
            ['produit_id' => $article['id'], 'designation' => 'Article A', 'quantite' => 5, 'prix_unitaire' => 100, 'tva_rate' => 20],
            ['designation' => 'Installation', 'quantite' => 1, 'prix_unitaire' => 200, 'tva_rate' => 20],
        ]);
        $this->vente($token, 'avoir', $client['id'], "{$n}-03-05", [
            ['produit_id' => $article['id'], 'designation' => 'Article A', 'quantite' => 1, 'prix_unitaire' => 100, 'tva_rate' => 20],
        ]);
        $this->encaisser($token, $f2['id'], 720, "{$n}-02-20");
        $this->od($token, "{$n}-04-15", 'Loyer', [['6131', 500, 0], ['5141', 0, 500]]);
        $this->od($token, "{$n}-05-02", 'Alimentation de la caisse', [['5161', 1000, 0], ['5141', 0, 1000]]);

        return [$client, $article];
    }

    private function masse(array $masses, string $cle): array
    {
        return collect($masses)->firstWhere('cle', $cle);
    }

    // ----------------------------------------------------------------- CPC

    public function test_cpc_sur_exercice_avec_comparaison_n_1_et_exercice_clos_non_nul(): void
    {
        [$token] = $this->entreprise('Atlas', 'a@test.ma');
        $this->jeu($token);

        $cpc = $this->withToken($token)->getJson("/api/v1/compta/rapports/cpc?exercice={$this->n}")->assertOk();

        $cpc->assertJsonPath('periode.du', "{$this->n}-01-01")
            ->assertJsonPath('periode.au', "{$this->n}-12-31")
            ->assertJsonPath('periode.libelle', "Exercice {$this->n}")
            ->assertJsonPath('reference.du', "{$this->n1}-01-01")
            ->assertJsonPath('synthese.produits_exploitation', '600.00')
            ->assertJsonPath('synthese.charges_exploitation', '500.00')
            ->assertJsonPath('synthese.resultat_net', '100.00')
            // L'exercice N-1 est CLOS : sa détermination du résultat (qui solde
            // 6 et 7) est écartée, son CPC vaut toujours 700.
            ->assertJsonPath('synthese_reference.resultat_net', '700.00')
            ->assertJsonPath('resultat_net.ecart', '-600.00');

        $etat = $cpc->json('etat');
        $produits = collect($etat)->firstWhere('cle', 'produits_exploitation');
        $this->assertSame('masse', $produits['type']);
        $this->assertSame('1000.00', $produits['reference']);
        $this->assertSame('-40', (string) $produits['ecart_pct']);
        // Détail par compte : la somme des comptes vaut la masse.
        $comptes = collect($produits['rubriques'])->flatMap(fn ($r) => $r['comptes']);
        $this->assertSame(60000, $comptes->sum(fn ($c) => (int) round($c['montant'] * 100)));

        $loyer = collect($this->masse($etat, 'charges_exploitation')['rubriques'])->firstWhere('code', '613');
        $this->assertSame('6131', $loyer['comptes'][0]['code']);
        $this->assertSame('500.00', $loyer['comptes'][0]['montant']);
        $this->assertSame('300.00', $loyer['comptes'][0]['reference']);

        // Soldes intermédiaires dans l'ordre CGNC, après leur masse.
        $ordre = collect($etat)->pluck('cle')->all();
        $this->assertSame(['produits_exploitation', 'charges_exploitation', 'resultat_exploitation'], array_slice($ordre, 0, 3));
        $this->assertSame('resultat_net', end($ordre));
    }

    public function test_cpc_d_un_exercice_clos_et_periodes_mois_trimestre_precedente(): void
    {
        [$token] = $this->entreprise('Atlas', 'a@test.ma');
        $this->jeu($token);

        $this->withToken($token)->getJson("/api/v1/compta/rapports/cpc?exercice={$this->n1}&comparaison=aucune")
            ->assertOk()
            ->assertJsonPath('synthese.resultat_net', '700.00')
            ->assertJsonPath('reference', null);

        // T1 N : facture et avoir, pas le loyer d'avril.
        $this->withToken($token)->getJson("/api/v1/compta/rapports/cpc?trimestre={$this->n}-T1&comparaison=precedente")
            ->assertOk()
            ->assertJsonPath('periode.libelle', "T1 {$this->n}")
            ->assertJsonPath('reference.du', "{$this->n1}-10-01")
            ->assertJsonPath('reference.au', "{$this->n1}-12-31")
            ->assertJsonPath('synthese.resultat_net', '600.00')
            // T4 N-1 : rien (la détermination du résultat du 31/12 est écartée).
            ->assertJsonPath('synthese_reference.resultat_net', '0.00');

        $this->withToken($token)->getJson("/api/v1/compta/rapports/cpc?mois={$this->n}-04")
            ->assertOk()
            ->assertJsonPath('periode.libelle', "Avril {$this->n}")
            ->assertJsonPath('synthese.resultat_net', '-500.00');
    }

    public function test_periode_validee(): void
    {
        [$token] = $this->entreprise('Atlas', 'a@test.ma');

        $this->withToken($token)->getJson('/api/v1/compta/rapports/cpc?du=2026-05-01&au=2026-04-01')->assertStatus(422);
        $this->withToken($token)->getJson('/api/v1/compta/rapports/cpc?du=1900-01-01&au=1900-12-31')->assertStatus(422);
        $this->withToken($token)->getJson('/api/v1/compta/rapports/cpc?du=2000-01-01&au=2020-12-31')->assertStatus(422);
        $this->withToken($token)->getJson('/api/v1/compta/rapports/cpc?mois=2026-13')->assertStatus(422);
        $this->withToken($token)->getJson('/api/v1/compta/rapports/cpc?trimestre=2026-T5')->assertStatus(422);
        $this->withToken($token)->getJson('/api/v1/compta/rapports/balance?compte=41%25')->assertStatus(422);

        // Défaut : l'exercice en cours.
        $this->withToken($token)->getJson('/api/v1/compta/rapports/cpc')
            ->assertOk()
            ->assertJsonPath('periode.du', now()->year.'-01-01')
            ->assertJsonPath('periode.au', now()->year.'-12-31');
    }

    // --------------------------------------------------------------- BILAN

    public function test_bilan_equilibre_resultat_coherent_avec_le_cpc_et_comparaison(): void
    {
        [$token] = $this->entreprise('Atlas', 'a@test.ma');
        $this->jeu($token);

        $bilan = $this->withToken($token)->getJson("/api/v1/compta/rapports/bilan?exercice={$this->n}")->assertOk();
        $bilan->assertJsonPath('au', "{$this->n}-12-31")
            ->assertJsonPath('reference_au', "{$this->n1}-12-31")
            ->assertJsonPath('equilibre', true)
            ->assertJsonPath('totaux.actif.montant', '101120.00')
            ->assertJsonPath('totaux.passif.montant', '101120.00')
            ->assertJsonPath('totaux.actif.reference', '100900.00')
            ->assertJsonPath('resultat_exercice.montant', '100.00')
            ->assertJsonPath('resultat_exercice.reference', '700.00');

        // Résultat du bilan = résultat du CPC de l'exercice.
        $cpc = $this->withToken($token)->getJson("/api/v1/compta/rapports/cpc?exercice={$this->n}")->json('synthese.resultat_net');
        $this->assertSame($cpc, $bilan->json('resultat_exercice.montant'));

        // Trésorerie-actif : banque et caisse, chacune à son solde.
        $treso = $this->masse($bilan->json('actif'), 'tresorerie_actif');
        $this->assertSame('101120.00', $treso['montant']);
        $comptes = collect($treso['rubriques'])->flatMap(fn ($r) => $r['comptes'])->pluck('montant', 'code');
        $this->assertSame('100120.00', $comptes['5141']);
        $this->assertSame('1000.00', $comptes['5161']);

        // Passif : capital, résultat N-1 en instance (1191, posé par la clôture), résultat N, TVA.
        $fp = $this->masse($bilan->json('passif'), 'financement_permanent');
        $rubriques = collect($fp['rubriques'])->keyBy('code');
        $this->assertSame('100000.00', $rubriques['11']['montant']);
        $this->assertSame('700.00', $rubriques['119']['montant']);
        $this->assertSame('100.00', $rubriques['resultat_exercice']['montant']);
        $this->assertSame('100800.00', $fp['montant']);
        $this->assertSame('320.00', $this->masse($bilan->json('passif'), 'passif_circulant')['montant']);

        // Bilan d'un exercice clos, au 31/12 : la détermination du résultat
        // est écartée, le résultat se lit sur le CPC (700), pas deux fois.
        $this->withToken($token)->getJson("/api/v1/compta/rapports/bilan?exercice={$this->n1}&comparaison=aucune")
            ->assertOk()
            ->assertJsonPath('equilibre', true)
            ->assertJsonPath('resultat_exercice.montant', '700.00')
            ->assertJsonPath('totaux.passif.montant', '100900.00');
    }

    public function test_bilan_classe_5_crediteur_au_passif_et_amortissements_en_deduction(): void
    {
        [$token] = $this->entreprise('Atlas', 'a@test.ma');
        $n = $this->n;
        if (! isset($this->comptes($token)['6193'])) {
            $this->withToken($token)->postJson('/api/v1/compta/comptes', ['code' => '6193', 'label' => 'Dotations d\'exploitation aux amortissements'])->assertCreated();
        }
        $this->od($token, "{$n}-01-05", 'Achat matériel à crédit bancaire', [['2355', 12000, 0], ['5141', 0, 12000]]);
        $this->od($token, "{$n}-06-30", 'Dotation', [['6193', 2000, 0], ['28355', 0, 2000]]);

        $bilan = $this->withToken($token)->getJson("/api/v1/compta/rapports/bilan?exercice={$n}&comparaison=aucune")->assertOk();
        $bilan->assertJsonPath('equilibre', true);

        $immo = $this->masse($bilan->json('actif'), 'actif_immobilise');
        $this->assertSame('10000.00', $immo['montant']);
        $corporelles = collect($immo['rubriques'])->firstWhere('code', '23');
        $this->assertSame('12000.00', $corporelles['brut']);
        $this->assertSame('2000.00', $corporelles['amortissements']);
        $this->assertSame('10000.00', $corporelles['montant']);

        // Banque créditrice : au passif (trésorerie-passif), pas en actif négatif.
        $this->assertSame('12000.00', $this->masse($bilan->json('passif'), 'tresorerie_passif')['montant']);
        $this->assertSame('0.00', $this->masse($bilan->json('actif'), 'tresorerie_actif')['montant']);
        $bilan->assertJsonPath('resultat_exercice.montant', '-2000.00');
    }

    public function test_etats_synthese_historique_est_sur_l_exercice_en_cours(): void
    {
        [$token] = $this->entreprise('Atlas', 'a@test.ma');
        $this->jeu($token);

        // Avant : cumul depuis la « période ouverte ». Désormais : l'exercice.
        $this->withToken($token)->getJson("/api/v1/compta/etats-synthese?exercice={$this->n}")
            ->assertOk()
            ->assertJsonPath('cpc.resultat_net', '100.00')
            ->assertJsonPath('bilan.dont_resultat_net', '100.00')
            ->assertJsonPath('bilan.equilibre', true);
    }

    // ------------------------------------------------------------- BALANCE

    public function test_balance_ouverture_mouvements_cloture_et_filtres(): void
    {
        [$token] = $this->entreprise('Atlas', 'a@test.ma');
        $this->jeu($token);

        $balance = $this->withToken($token)->getJson("/api/v1/compta/rapports/balance?exercice={$this->n}")->assertOk();
        $balance->assertJsonPath('equilibre.ouverture', true)
            ->assertJsonPath('equilibre.mouvements', true)
            ->assertJsonPath('equilibre.cloture', true)
            // Ouverture = à-nouveaux de la clôture (historique cumulé, AN écartés).
            ->assertJsonPath('totaux.ouverture_debit', '100900.00');

        $banque = collect($balance->json('data'))->firstWhere('code', '5141');
        $this->assertSame('100900.00', $banque['ouverture_debit']);
        $this->assertSame('720.00', $banque['mouvements_debit']);
        $this->assertSame('1500.00', $banque['mouvements_credit']);
        $this->assertSame('100120.00', $banque['cloture_debit']);

        $resultat = collect($balance->json('data'))->firstWhere('code', '1191');
        $this->assertSame('700.00', $resultat['ouverture_credit']);

        $classe5 = $this->withToken($token)->getJson("/api/v1/compta/rapports/balance?exercice={$this->n}&classe=5")->assertOk();
        $this->assertSame(['5141', '5161'], collect($classe5->json('data'))->pluck('code')->all());
        $classe5->assertJsonPath('equilibre', null);

        $prefixe = $this->withToken($token)->getJson("/api/v1/compta/rapports/balance?exercice={$this->n}&compte=61")->assertOk();
        $this->assertSame(['6131'], collect($prefixe->json('data'))->pluck('code')->all());
    }

    // --------------------------------------------------------- GRAND LIVRE

    public function test_grand_livre_solde_initial_progressif_et_pagination_serveur(): void
    {
        [$token] = $this->entreprise('Atlas', 'a@test.ma');
        [$client] = $this->jeu($token);

        $gl = $this->withToken($token)->getJson("/api/v1/compta/rapports/grand-livre?exercice={$this->n}&compte=5141")->assertOk();
        $gl->assertJsonPath('comptes.0.code', '5141')
            ->assertJsonPath('comptes.0.solde_ouverture', '100900.00')
            ->assertJsonPath('comptes.0.solde_cloture', '100120.00')
            ->assertJsonPath('meta.total', 3);
        $this->assertSame(['101620.00', '101120.00', '100120.00'], collect($gl->json('data'))->pluck('solde')->all());

        // Page 2 de 2 lignes : le solde progressif repart d'où la page 1 s'arrête.
        $page2 = $this->withToken($token)->getJson("/api/v1/compta/rapports/grand-livre?exercice={$this->n}&compte=5141&par_page=2&page=2")->assertOk();
        $page2->assertJsonPath('meta.last_page', 2)->assertJsonPath('data.0.solde', '100120.00');
        // La page 2 CONTINUE le 5141 : l'interface n'y répète pas l'ouverture.
        $ids = $this->comptes($token);
        $page2->assertJsonPath('meta.suite_compte_id', $ids['5141']);
        $this->withToken($token)->getJson("/api/v1/compta/rapports/grand-livre?exercice={$this->n}&compte=5141")
            ->assertJsonPath('meta.suite_compte_id', null);
        // 5141 (3 lignes) puis 5161 : la page 2 de 3 lignes COMMENCE le 5161.
        $this->withToken($token)->getJson("/api/v1/compta/rapports/grand-livre?exercice={$this->n}&compte_de=5141&compte_a=5161&par_page=3&page=2")
            ->assertOk()
            ->assertJsonPath('data.0.compte', '5161')
            ->assertJsonPath('meta.suite_compte_id', null);

        // Par tiers : les lignes du client sur 3421, lettrage compris.
        $tiers = $this->withToken($token)->getJson("/api/v1/compta/rapports/grand-livre?exercice={$this->n}&tiers_id={$client['id']}")->assertOk();
        $this->assertSame(['3421'], collect($tiers->json('comptes'))->pluck('code')->unique()->values()->all());
        $tiers->assertJsonPath('comptes.0.solde_cloture', '0.00');
        $this->assertArrayHasKey('lettrage', $tiers->json('data.0'));

        // Plage de comptes.
        $plage = $this->withToken($token)->getJson("/api/v1/compta/rapports/grand-livre?exercice={$this->n}&compte_de=5&compte_a=5161")->assertOk();
        $this->assertSame(['5141', '5161'], collect($plage->json('comptes'))->pluck('code')->all());
    }

    // ------------------------------------------------------------ JOURNAUX

    public function test_journaux_equilibres_avec_lignes_et_a_nouveaux(): void
    {
        [$token] = $this->entreprise('Atlas', 'a@test.ma');
        $this->jeu($token);

        $res = $this->withToken($token)->getJson("/api/v1/compta/rapports/journaux?exercice={$this->n}")->assertOk();
        $res->assertJsonPath('totaux.equilibre', true);
        foreach ($res->json('journaux') as $journal) {
            $this->assertTrue($journal['equilibre'], "Journal {$journal['code']} déséquilibré");
        }
        $journaux = collect($res->json('journaux'))->keyBy('code');
        $this->assertSame(2, $journaux['VT']['nb_ecritures']);
        // Le journal AN montre les à-nouveaux de la clôture (une pièce).
        $this->assertSame(1, $journaux['AN']['nb_ecritures']);
        foreach ($res->json('data') as $ecriture) {
            $this->assertTrue($ecriture['equilibree']);
            $this->assertNotEmpty($ecriture['lignes']);
        }

        $vt = $this->withToken($token)->getJson("/api/v1/compta/rapports/journaux?exercice={$this->n}&journal=VT&par_page=1")->assertOk();
        $vt->assertJsonPath('meta.total', 2)->assertJsonPath('meta.last_page', 2)->assertJsonPath('data.0.journal', 'VT');
        $vt->assertJsonPath('totaux.debit', $journaux['VT']['total_debit']);
    }

    // -------------------------------------------------- ANALYSE DES VENTES

    public function test_analyse_des_ventes_avoirs_deduits_marge_et_evolution(): void
    {
        [$token] = $this->entreprise('Atlas', 'a@test.ma');
        [$client, $article] = $this->jeu($token);

        $res = $this->withToken($token)->getJson("/api/v1/ventes/analyse?exercice={$this->n}")->assertOk();
        $res->assertJsonPath('totaux.ca_ht', '600.00')
            ->assertJsonPath('totaux.factures_ht', '700.00')
            ->assertJsonPath('totaux.avoirs_ht', '100.00')
            ->assertJsonPath('totaux.nb_factures', 1)
            ->assertJsonPath('totaux.nb_avoirs', 1)
            // Marge sur les seules lignes qui ont un coût : 400 − 4 × 60.
            ->assertJsonPath('totaux.marge', '160.00')
            ->assertJsonPath('totaux.ca_couvert_par_cout', '400.00')
            ->assertJsonPath('totaux.marge_statut', 'partielle')
            ->assertJsonPath('totaux.reference_ca_ht', '1000.00')
            ->assertJsonPath('totaux.evolution_pct', -40);

        $articles = collect($res->json('par_produit.top'))->keyBy(fn ($p) => $p['produit_id'] ?? 'libre');
        $this->assertSame('400.00', $articles[$article['id']]['ca_ht']);
        $this->assertEquals(4, $articles[$article['id']]['quantite']);
        $this->assertSame('complete', $articles[$article['id']]['marge_statut']);
        $this->assertSame(40.0, (float) $articles[$article['id']]['taux_marge']);
        $this->assertSame('non_calculable', $articles['libre']['marge_statut']);
        $this->assertNull($articles['libre']['marge']);

        $res->assertJsonPath('par_client.top.0.tiers_id', $client['id'])
            ->assertJsonPath('par_client.top.0.ca_ht', '600.00')
            ->assertJsonPath('par_client.top.0.reference_ca_ht', '1000.00')
            ->assertJsonPath('par_categorie.0.nom', 'Sans catégorie')
            ->assertJsonPath('par_categorie.0.ca_ht', '600.00');

        // Série mensuelle : 12 mois de l'exercice, face au même mois N-1.
        $mois = collect($res->json('par_mois'))->keyBy('mois');
        $this->assertCount(12, $mois);
        $this->assertSame('700.00', $mois["{$this->n}-02"]['ca_ht']);
        $this->assertSame('-100.00', $mois["{$this->n}-03"]['ca_ht']);
        $this->assertSame('1000.00', $mois["{$this->n}-03"]['reference_ca_ht']);

        // Top 1 client + reste ; période sans vente.
        $this->withToken($token)->getJson("/api/v1/ventes/analyse?exercice={$this->n}&top=1")
            ->assertOk()->assertJsonPath('par_client.reste.nb_clients', 0);
        $this->withToken($token)->getJson("/api/v1/ventes/analyse?mois={$this->n}-06")
            ->assertOk()
            ->assertJsonPath('totaux.ca_ht', '0.00')
            ->assertJsonPath('totaux.marge_statut', 'non_calculable')
            ->assertJsonPath('totaux.marge', null);
    }

    // ------------------------------------------------- FLUX DE TRÉSORERIE

    public function test_flux_de_tresorerie_reel_coherent_avec_la_position(): void
    {
        [$token] = $this->entreprise('Atlas', 'a@test.ma');
        $this->jeu($token);

        $flux = $this->withToken($token)->getJson("/api/v1/compta/rapports/flux-tresorerie?exercice={$this->n}")->assertOk();
        $flux->assertJsonPath('totaux.solde_debut', '100900.00')
            ->assertJsonPath('totaux.solde_fin', '101120.00')
            ->assertJsonPath('totaux.encaissements.clients', '720.00')
            ->assertJsonPath('totaux.decaissements.charges', '500.00')
            ->assertJsonPath('totaux.virements_internes', '1000.00')
            ->assertJsonPath('controle.coherent', true)
            ->assertJsonPath('controle.solde_fin_position', '101120.00')
            ->assertJsonPath('detail_charges.0.code', '6131');
        // Les à-nouveaux de clôture (01/01) ne sont pas un flux.
        $this->assertArrayNotHasKey('a_nouveaux', $flux->json('totaux.encaissements'));

        $mois = collect($flux->json('mois'))->keyBy('mois');
        $this->assertCount(12, $mois);
        $this->assertSame('100900.00', $mois["{$this->n}-02"]['solde_debut']);
        $this->assertSame('101620.00', $mois["{$this->n}-02"]['solde_fin']);
        $this->assertSame('101620.00', $mois["{$this->n}-03"]['solde_debut']);
        $this->assertSame('0.00', $mois["{$this->n}-05"]['flux_net']);

        // Cohérent avec l'écran de position de trésorerie à la même date.
        $position = $this->withToken($token)->getJson("/api/v1/tresorerie/position?au={$this->n}-12-31")->assertOk();
        $this->assertSame('101120.00', $position->json('data.totaux.general'));
    }

    // ------------------------------------------------------------- EXPORTS

    public function test_exports_csv_xlsx_et_pdf(): void
    {
        [$token] = $this->entreprise('Atlas', 'a@test.ma');
        $this->jeu($token);

        foreach (['cpc', 'bilan', 'balance', 'grand-livre', 'journaux', 'flux-tresorerie'] as $etat) {
            $csv = $this->withToken($token)->get("/api/v1/compta/rapports/{$etat}/export?exercice={$this->n}&format=csv")->assertOk();
            $contenu = $csv->streamedContent();
            $this->assertStringStartsWith("\xEF\xBB\xBF", $contenu, $etat);
            $this->assertStringContainsString(';', $contenu, $etat);
            $this->assertStringContainsString('text/csv', $csv->headers->get('Content-Type'));

            $pdf = $this->withToken($token)->get("/api/v1/compta/rapports/{$etat}/export?exercice={$this->n}&format=pdf")->assertOk();
            $this->assertStringStartsWith('%PDF', $pdf->getContent() ?: $pdf->streamedContent(), $etat);
        }

        $cpc = $this->withToken($token)->get("/api/v1/compta/rapports/cpc/export?exercice={$this->n}&format=csv")->streamedContent();
        $this->assertStringContainsString('Compte de produits et charges', $cpc);
        // Décimales à la virgule pour Excel FR.
        $this->assertStringContainsString('600,00', $cpc);

        $xlsx = $this->withToken($token)->get("/api/v1/compta/rapports/balance/export?exercice={$this->n}&format=xlsx")->assertOk();
        $this->assertStringStartsWith('PK', $xlsx->streamedContent());

        $ventes = $this->withToken($token)->get("/api/v1/ventes/analyse/export?exercice={$this->n}&format=csv")->assertOk();
        $this->assertStringContainsString('Analyse des ventes', $ventes->streamedContent());
        $pdf = $this->withToken($token)->get("/api/v1/ventes/analyse/export?exercice={$this->n}")->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent() ?: $pdf->streamedContent());

        $this->withToken($token)->get('/api/v1/compta/rapports/inconnu/export?format=csv')->assertNotFound();
        $this->withToken($token)->getJson('/api/v1/compta/rapports/cpc/export?format=doc')->assertStatus(422);
    }

    // ----------------------------------------------- DROITS ET CLOISONNEMENT

    public function test_permissions_une_par_route(): void
    {
        [, $tenantId] = $this->entreprise('Atlas', 'a@test.ma');
        $commercial = User::factory()->create(['tenant_id' => $tenantId, 'role' => 'commercial', 'is_active' => true])
            ->createToken('spa')->plainTextToken;
        $comptable = User::factory()->create(['tenant_id' => $tenantId, 'role' => 'comptable', 'is_active' => true])
            ->createToken('spa')->plainTextToken;

        $this->withToken($commercial)->getJson('/api/v1/compta/rapports/cpc')->assertForbidden();
        $this->withToken($commercial)->getJson('/api/v1/compta/rapports/flux-tresorerie')->assertForbidden();
        $this->withToken($commercial)->getJson('/api/v1/ventes/analyse')->assertOk();

        $this->withToken($comptable)->getJson('/api/v1/compta/rapports/grand-livre')->assertOk();
        $this->withToken($comptable)->getJson('/api/v1/ventes/analyse')->assertOk();
    }

    public function test_cloisonnement_entre_entreprises(): void
    {
        [$tokenA] = $this->entreprise('Atlas', 'a@test.ma');
        [$tokenB] = $this->entreprise('Bravo', 'b@test.ma');
        [$clientA] = $this->jeu($tokenA);
        $n = $this->n;

        $this->withToken($tokenB)->getJson("/api/v1/compta/rapports/cpc?exercice={$n}")
            ->assertOk()->assertJsonPath('synthese.resultat_net', '0.00')->assertJsonPath('synthese_reference.resultat_net', '0.00');
        $this->withToken($tokenB)->getJson("/api/v1/compta/rapports/bilan?exercice={$n}")
            ->assertOk()->assertJsonPath('totaux.actif.montant', '0.00')->assertJsonPath('equilibre', true);
        $this->withToken($tokenB)->getJson("/api/v1/compta/rapports/balance?exercice={$n}")
            ->assertOk()->assertJsonCount(0, 'data');
        // Même en visant un tiers de A : rien.
        $this->withToken($tokenB)->getJson("/api/v1/compta/rapports/grand-livre?exercice={$n}&tiers_id={$clientA['id']}")
            ->assertOk()->assertJsonCount(0, 'data')->assertJsonCount(0, 'comptes');
        $this->withToken($tokenB)->getJson("/api/v1/compta/rapports/journaux?exercice={$n}")
            ->assertOk()->assertJsonCount(0, 'data');
        $this->withToken($tokenB)->getJson("/api/v1/ventes/analyse?exercice={$n}")
            ->assertOk()->assertJsonPath('totaux.ca_ht', '0.00')->assertJsonPath('par_client.nb_clients', 0);
        $this->withToken($tokenB)->getJson("/api/v1/compta/rapports/flux-tresorerie?exercice={$n}")
            ->assertOk()->assertJsonPath('totaux.solde_fin', '0.00')->assertJsonPath('totaux.encaissements', []);

        // Et A, lui, voit ses chiffres (la clôture de A n'écarte rien chez B).
        $this->withToken($tokenA)->getJson("/api/v1/compta/rapports/cpc?exercice={$n}")
            ->assertJsonPath('synthese.resultat_net', '100.00');
    }

    // ------------------------------------------------------- PAS DE N + 1

    public function test_nombre_de_requetes_independant_du_volume(): void
    {
        [$token] = $this->entreprise('Atlas', 'a@test.ma');
        $this->jeu($token);
        $n = $this->n;

        $urls = [
            "/api/v1/compta/rapports/cpc?exercice={$n}",
            "/api/v1/compta/rapports/bilan?exercice={$n}",
            "/api/v1/compta/rapports/balance?exercice={$n}",
            "/api/v1/compta/rapports/grand-livre?exercice={$n}",
            "/api/v1/compta/rapports/journaux?exercice={$n}",
            "/api/v1/compta/rapports/flux-tresorerie?exercice={$n}",
            "/api/v1/ventes/analyse?exercice={$n}",
        ];

        $compter = function () use ($token, $urls): array {
            $nombres = [];
            foreach ($urls as $url) {
                $this->withToken($token)->getJson($url)->assertOk(); // chauffe (plan comptable, fiches de trésorerie)
                DB::flushQueryLog();
                DB::enableQueryLog();
                $this->withToken($token)->getJson($url)->assertOk();
                // Hors jeton Sanctum : `last_used_at` n'est réécrit que s'il a
                // changé (même seconde : aucune requête), donc au gré de l'horloge.
                $nombres[$url] = collect(DB::getQueryLog())
                    ->reject(fn (array $q) => str_contains($q['query'], 'personal_access_tokens'))
                    ->count();
                DB::disableQueryLog();
            }

            return $nombres;
        };

        $avant = $compter();

        // Trois clients, trois articles, trois factures et règlements de plus.
        for ($i = 1; $i <= 3; $i++) {
            $client = $this->withToken($token)->postJson('/api/v1/tiers', ['name' => "Client {$i}"])->json('data');
            $article = $this->withToken($token)->postJson('/api/v1/produits', [
                'name' => "Article {$i}", 'type' => 'product', 'sell_price' => 50, 'buy_price' => 20, 'tva_rate' => 20,
            ])->json('data');
            $f = $this->vente($token, 'facture', $client['id'], "{$n}-0{$i}-12", [
                ['produit_id' => $article['id'], 'designation' => "Article {$i}", 'quantite' => 2, 'prix_unitaire' => 50, 'tva_rate' => 20],
            ]);
            $this->encaisser($token, $f['id'], 120, "{$n}-0{$i}-20");
        }

        $this->assertSame($avant, $compter());
    }

    // ------------------------------------- EXPORTS VOLUMINEUX ET RENVOIS

    /** $nombre OD d'un jour, D 6131 / C 5141 à 1,00 chacune, insérées en masse. */
    private function odEnMasse(string $token, int $tenant, int $nombre, string $date): array
    {
        $ids = $this->comptes($token);
        $maintenant = now();
        $ecritures = [];
        for ($i = 1; $i <= $nombre; $i++) {
            $ecritures[] = [
                'tenant_id' => $tenant, 'journal' => 'OD', 'numero' => sprintf('OD-MASSE-%05d', $i),
                'date_ecriture' => $date, 'libelle' => "Pièce de masse {$i}", 'created_at' => $maintenant, 'updated_at' => $maintenant,
            ];
        }
        foreach (array_chunk($ecritures, 200) as $paquet) {
            DB::table('ecritures')->insert($paquet);
        }
        $ecritureIds = DB::table('ecritures')->where('tenant_id', $tenant)->where('numero', 'like', 'OD-MASSE-%')->orderBy('numero')->pluck('id')->all();
        $lignes = [];
        foreach ($ecritureIds as $id) {
            $lignes[] = ['ecriture_id' => $id, 'compte_id' => $ids['6131'], 'libelle' => 'Ligne de masse', 'debit' => 1, 'credit' => 0, 'created_at' => $maintenant, 'updated_at' => $maintenant];
            $lignes[] = ['ecriture_id' => $id, 'compte_id' => $ids['5141'], 'libelle' => 'Ligne de masse', 'debit' => 0, 'credit' => 1, 'created_at' => $maintenant, 'updated_at' => $maintenant];
        }
        foreach (array_chunk($lignes, 200) as $paquet) {
            DB::table('ecriture_lignes')->insert($paquet);
        }

        return $ecritureIds;
    }

    public function test_exports_grand_livre_et_journaux_complets_au_dela_d_une_page(): void
    {
        [$token, $tenant] = $this->entreprise('Atlas', 'a@test.ma');
        $nombre = JournauxService::ECRITURES_EXPORT_PDF_MAX + 1;
        $this->assertGreaterThan(GrandLivreService::PAR_PAGE_MAX, $nombre);
        $this->odEnMasse($token, $tenant, $nombre, "{$this->n}-02-01");
        $n = $this->n;

        // Grand livre du 6131 : TOUTES les lignes, pas les 500 d'une page.
        $csv = $this->withToken($token)->get("/api/v1/compta/rapports/grand-livre/export?exercice={$n}&compte=6131&format=csv")
            ->assertOk()->streamedContent();
        $this->assertSame($nombre, substr_count($csv, 'Ligne de masse'));
        $this->assertStringContainsString(number_format($nombre, 2, ',', ''), $csv);

        // Journal OD : TOUTES les écritures, pas les 200 d'une page.
        $csv = $this->withToken($token)->get("/api/v1/compta/rapports/journaux/export?exercice={$n}&journal=OD&format=csv")
            ->assertOk()->streamedContent();
        $this->assertSame($nombre, substr_count($csv, 'Pièce de masse'));
        $this->assertStringContainsString("Total du journal ({$nombre} écritures)", $csv);

        // Le classeur passe en largeurs fixes au-delà de 2 000 rangées.
        $xlsx = $this->withToken($token)->get("/api/v1/compta/rapports/journaux/export?exercice={$n}&journal=OD&format=xlsx")->assertOk();
        $this->assertStringStartsWith('PK', $xlsx->streamedContent());

        // PDF : plafond propre au format, qui renvoie vers le CSV ou l'Excel.
        $this->withToken($token)->getJson("/api/v1/compta/rapports/journaux/export?exercice={$n}&journal=OD&format=pdf")
            ->assertStatus(422)
            ->assertJsonValidationErrors('format');
        $this->assertGreaterThan(GrandLivreService::LIGNES_EXPORT_PDF_MAX, 3 * $nombre);

        // L'écran, lui, reste paginé et plafonné.
        $this->withToken($token)->getJson("/api/v1/compta/rapports/grand-livre?exercice={$n}&compte=6131&par_page=".GrandLivreService::PAR_PAGE_MAX)
            ->assertOk()
            ->assertJsonCount(GrandLivreService::PAR_PAGE_MAX, 'data')
            ->assertJsonPath('meta.total', $nombre);
    }

    public function test_journaux_ouvrent_la_page_de_l_ecriture_visee(): void
    {
        [$token, $tenant] = $this->entreprise('Atlas', 'a@test.ma');
        $ids = $this->odEnMasse($token, $tenant, 120, "{$this->n}-02-01");
        $jour = "{$this->n}-02-01";

        // La 111e écriture du jour : page 3 à 50 par page, sans dire de page.
        $res = $this->withToken($token)->getJson("/api/v1/compta/rapports/journaux?journal=OD&du={$jour}&au={$jour}&ecriture={$ids[110]}")
            ->assertOk()
            ->assertJsonPath('meta.current_page', 3)
            ->assertJsonPath('meta.ecriture_trouvee', true);
        $this->assertContains($ids[110], collect($res->json('data'))->pluck('id')->all());

        // Écriture hors du journal choisi : la page demandée, et on le dit.
        $this->withToken($token)->getJson("/api/v1/compta/rapports/journaux?journal=VT&du={$jour}&au={$jour}&ecriture={$ids[0]}")
            ->assertOk()
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.ecriture_trouvee', false);

        // Une écriture d'une autre entreprise n'est jamais trouvée.
        [$tokenB] = $this->entreprise('Beta', 'b@test.ma');
        $this->withToken($tokenB)->getJson("/api/v1/compta/rapports/journaux?du={$jour}&au={$jour}&ecriture={$ids[0]}")
            ->assertOk()
            ->assertJsonPath('meta.ecriture_trouvee', false)
            ->assertJsonPath('meta.total', 0);
    }

    // ------------------------------------- PÉRIODE EN COURS, COMPARAISON

    public function test_periode_en_cours_comparee_au_meme_jour_de_l_annee_precedente(): void
    {
        [$token] = $this->entreprise('Atlas', 'a@test.ma');
        $this->jeu($token);
        $n = $this->n;
        $n1 = $this->n1;

        // Le 10/03/N : l'exercice N n'a que 10 semaines, N-1 se lit jusqu'au 10/03/N-1.
        $this->travelTo(CarbonImmutable::create($n, 3, 10, 10));

        $this->withToken($token)->getJson("/api/v1/compta/rapports/cpc?exercice={$n}")
            ->assertOk()
            ->assertJsonPath('reference.du', "{$n1}-01-01")
            ->assertJsonPath('reference.au', "{$n1}-03-10")
            ->assertJsonPath('reference.libelle', "Du 01/01/{$n1} au 10/03/{$n1}")
            // Au 10/03/N-1, ni la facture du 15/03 ni le loyer de juin.
            ->assertJsonPath('synthese_reference.resultat_net', '0.00');

        // Période précédente d'un trimestre en cours : même nombre de jours.
        $this->withToken($token)->getJson("/api/v1/compta/rapports/cpc?trimestre={$n}-T1&comparaison=precedente")
            ->assertOk()
            ->assertJsonPath('reference.du', "{$n1}-10-01")
            ->assertJsonPath('reference.au', CarbonImmutable::create($n1, 10, 1)->addDays((int) CarbonImmutable::create($n, 1, 1)->diffInDays(CarbonImmutable::create($n, 3, 10)))->format('Y-m-d'));

        // Une période close garde sa référence entière.
        $this->withToken($token)->getJson("/api/v1/compta/rapports/cpc?mois={$n}-02")
            ->assertOk()
            ->assertJsonPath('reference.au', "{$n1}-02-".CarbonImmutable::create($n1, 2, 1)->daysInMonth);

        // Le bilan se compare toujours à la clôture N-1 entière.
        $this->withToken($token)->getJson("/api/v1/compta/rapports/bilan?exercice={$n}")
            ->assertOk()
            ->assertJsonPath('reference_au', "{$n1}-12-31");

        // Analyse des ventes : N-1 arrêté au 10/03 (la facture du 15/03 n'y est pas).
        $res = $this->withToken($token)->getJson("/api/v1/ventes/analyse?exercice={$n}")->assertOk();
        $res->assertJsonPath('totaux.reference_ca_ht', '0.00')
            ->assertJsonPath('reference.au', "{$n1}-03-10");
        $mois = collect($res->json('par_mois'))->keyBy('mois');
        $this->assertSame('clos', $mois["{$n}-02"]['statut_mois']);
        // Mars en cours : face à mars N-1 jusqu'au 10 (rien), pas à mars entier (1 000).
        $this->assertSame('en_cours', $mois["{$n}-03"]['statut_mois']);
        $this->assertSame("{$n1}-03-10", $mois["{$n}-03"]['reference_jusquau']);
        $this->assertSame('0.00', $mois["{$n}-03"]['reference_ca_ht']);
        // Mois à venir : aucune évolution (pas de −100 %).
        $this->assertSame('a_venir', $mois["{$n}-06"]['statut_mois']);
        $this->assertNull($mois["{$n}-06"]['evolution_pct']);
    }

    public function test_categories_de_flux_des_comptes_du_plan(): void
    {
        $this->assertSame('investissements', FluxTresorerieService::categorie('4481'));
        $this->assertSame('investissements', FluxTresorerieService::categorie('2332'));
        $this->assertSame('autres', FluxTresorerieService::categorie('4488'));
        $this->assertSame('tva', FluxTresorerieService::categorie('3456'));
        $this->assertSame('tva', FluxTresorerieService::categorie('4455'));
        $this->assertSame('fournisseurs', FluxTresorerieService::categorie('4411'));
        $this->assertSame('clients', FluxTresorerieService::categorie('3421'));
    }
}
