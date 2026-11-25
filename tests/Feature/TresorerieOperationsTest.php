<?php

namespace Tests\Feature;

use App\Modules\Compta\PlanComptableMarocain;
use App\Modules\Tresorerie\CategoriesOperations;
use App\Modules\Tresorerie\Services\OperationsDiversesService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\MonteTresorerie;
use Tests\TestCase;

/**
 * Dépenses et recettes hors facture : écriture CGNC au journal BQ, TVA
 * ventilée au centime, contreparties admises, annulation par
 * contre-passation (et ses refus), cloisonnement et droits.
 */
class TresorerieOperationsTest extends TestCase
{
    use MonteTresorerie, RefreshDatabase;

    private function jour(int $ilYA): string
    {
        return now()->subDays($ilYA)->toDateString();
    }

    /** @param  array<string, mixed>  $donnees */
    private function operation(string $token, array $donnees): TestResponse
    {
        return $this->withToken($token)->postJson('/api/v1/tresorerie/operations', $donnees + [
            'type' => 'depense', 'date' => $this->jour(3), 'mode' => 'virement',
        ]);
    }

    /** @return array<string, string> code du compte => « débit/crédit » de la ligne */
    private function lignes(array $ecriture): array
    {
        $lignes = [];
        foreach ($ecriture['lignes'] as $l) {
            $lignes[$l['compte']['code']] = $l['debit'].'/'.$l['credit'];
        }

        return $lignes;
    }

    private function position(string $token, ?string $au = null): array
    {
        return $this->withToken($token)->getJson('/api/v1/tresorerie/position'.($au ? "?au={$au}" : ''))->assertOk()->json('data');
    }

    public function test_depense_sans_tva_au_journal_de_banque_et_visible_dans_les_mouvements(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');

        $op = $this->operation($a['token'], ['montant' => 3500, 'categorie' => 'loyer', 'libelle' => 'Loyer novembre', 'reference' => 'QUITT-11'])
            ->assertCreated()->json('data');

        $this->assertSame('DEP-'.substr($this->jour(3), 0, 4).'-00001', $op['code']);
        $this->assertSame(['depense', 'valide', 'loyer', 'virement'], [$op['type'], $op['statut'], $op['categorie'], $op['mode']]);
        $this->assertSame(['3500.00', '3500.00', '0.00', null], [$op['montant'], $op['montant_ht'], $op['montant_tva'], $op['taux_tva']]);
        $this->assertSame('Banque principale', $op['compte_tresorerie']['libelle']);
        $this->assertSame('6131', $op['compte_contrepartie']['code']);
        $this->assertTrue($op['annulable']);
        $this->assertCount(1, $op['ecritures']);
        $this->assertSame('BQ', $op['ecritures'][0]['journal']);
        $this->assertSame(['6131' => '3500.00/0.00', '5141' => '0.00/3500.00'], $this->lignes($op['ecritures'][0]));

        $this->assertSame('-3500.00', $this->position($a['token'])['totaux']['banques']);

        // Les mouvements du compte ouvrent la pièce : l'opération.
        $principale = $this->principale($a['token'], 'banque');
        $mouvement = $this->withToken($a['token'])->getJson("/api/v1/tresorerie/comptes/{$principale['id']}/mouvements")->json('data.0');
        $this->assertSame(['type' => 'operation', 'id' => $op['id'], 'code' => $op['code'], 'nature' => 'depense', 'annulee' => false], $mouvement['piece']);
        $this->assertSame($op['code'], $mouvement['reference']);
    }

    public function test_la_tva_est_ventilee_au_centime_sur_le_bon_compte(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $plan = $this->plan($a['token']);

        // 100 TTC à 20 % : 83,33 HT + 16,67 de TVA — et non 16,666…
        $tel = $this->operation($a['token'], ['montant' => 100, 'taux_tva' => 20, 'categorie' => 'telecom'])->assertCreated()->json('data');
        $this->assertSame(['100.00', '83.33', '16.67'], [$tel['montant'], $tel['montant_ht'], $tel['montant_tva']]);
        $this->assertEquals(20, $tel['taux_tva']);
        $this->assertSame(['6145' => '83.33/0.00', '34552' => '16.67/0.00', '5141' => '0.00/100.00'], $this->lignes($tel['ecritures'][0]));

        // 1 234,56 à 14 % : la TVA est le RESTE, HT + TVA = TTC exactement.
        $transport = $this->operation($a['token'], ['montant' => '1234.56', 'taux_tva' => 14, 'categorie' => 'transport'])->assertCreated()->json('data');
        $this->assertSame(['1082.95', '151.61'], [$transport['montant_ht'], $transport['montant_tva']]);

        // Immobilisation payée directement : TVA sur immobilisations (34551).
        $immo = $this->operation($a['token'], ['montant' => 6000, 'taux_tva' => 20, 'compte_contrepartie_id' => $plan['2355'], 'libelle' => 'Ordinateur'])
            ->assertCreated()->json('data');
        $this->assertSame(['2355' => '5000.00/0.00', '34551' => '1000.00/0.00', '5141' => '0.00/6000.00'], $this->lignes($immo['ecritures'][0]));

        // Taux 0 : pas de ligne de TVA.
        $zero = $this->operation($a['token'], ['montant' => 50, 'taux_tva' => 0, 'categorie' => 'frais_bancaires'])->assertCreated()->json('data');
        $this->assertSame(['6147' => '50.00/0.00', '5141' => '0.00/50.00'], $this->lignes($zero['ecritures'][0]));

        // La déclaration de TVA du mois la voit (elle lit le grand livre).
        $tva = $this->withToken($a['token'])->getJson('/api/v1/compta/tva?mois='.substr($this->jour(3), 0, 7))->assertOk()->json();
        $this->assertSame('1168.28', $tva['tva_recuperable']);
    }

    public function test_recettes_sur_banque_ou_caisse_avec_tiers(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $associe = $this->withToken($a['token'])->postJson('/api/v1/tiers', ['name' => 'M. Alaoui', 'is_client' => false, 'is_supplier' => false])
            ->assertCreated()->json('data.id');

        $produit = $this->operation($a['token'], ['type' => 'recette', 'montant' => 1200, 'taux_tva' => 20, 'categorie' => 'produits_divers'])
            ->assertCreated()->json('data');
        $this->assertSame('REC-'.substr($this->jour(3), 0, 4).'-00001', $produit['code']);
        $this->assertSame(['5141' => '1200.00/0.00', '7181' => '0.00/1000.00', '4455' => '0.00/200.00'], $this->lignes($produit['ecritures'][0]));

        // Apport en espèces : la caisse par défaut, le tiers sur la contrepartie.
        $apport = $this->operation($a['token'], ['type' => 'recette', 'montant' => 5000, 'mode' => 'especes', 'categorie' => 'apport_associe', 'tiers_id' => $associe])
            ->assertCreated()->json('data');
        $this->assertSame('caisse', $apport['compte_tresorerie']['type']);
        $this->assertSame('M. Alaoui', $apport['tiers']['name']);
        $this->assertSame(['5161' => '5000.00/0.00', '4463' => '0.00/5000.00'], $this->lignes($apport['ecritures'][0]));
        $this->assertSame('M. Alaoui', collect($apport['ecritures'][0]['lignes'])->firstWhere('compte.code', '4463')['tiers']['name']);

        // Un chèque reçu hors facture attend en 5111 jusqu'à sa remise, comme
        // celui d'un client : pas de compte de trésorerie, la banque n'a rien.
        $cheque = $this->operation($a['token'], ['type' => 'recette', 'montant' => 300, 'mode' => 'cheque', 'categorie' => 'interets_recus'])
            ->assertCreated()->json('data');
        $this->assertSame(['5111' => '300.00/0.00', '7381' => '0.00/300.00'], $this->lignes($cheque['ecritures'][0]));
        $this->assertNull($cheque['compte_tresorerie']);
        $this->assertNull($cheque['remise']);

        $p = $this->position($a['token']);
        $this->assertSame('1200.00', $p['totaux']['banques']);
        $this->assertSame('5000.00', $p['totaux']['caisses']);
        $this->assertSame('300.00', collect($p['hors_comptes'])->firstWhere('nature', 'cheques_a_encaisser')['cheques']['recus']);
    }

    public function test_contreparties_modes_et_taux_refuses(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $plan = $this->plan($a['token']);
        $caisse = $this->principale($a['token'], 'caisse');
        $banque = $this->principale($a['token'], 'banque');

        $refus = fn (array $donnees, string $champ) => $this->operation($a['token'], $donnees + ['montant' => 100])
            ->assertUnprocessable()->assertJsonValidationErrors($champ);

        $refus(['compte_contrepartie_id' => $plan['5141']], 'compte_contrepartie_id');   // classe 5 : un virement
        $refus(['compte_contrepartie_id' => $plan['5111']], 'compte_contrepartie_id');
        $refus(['compte_contrepartie_id' => $plan['3421']], 'compte_contrepartie_id');   // clients
        $refus(['compte_contrepartie_id' => $plan['3111']], 'compte_contrepartie_id');   // classe 3
        $refus(['compte_contrepartie_id' => $plan['4411']], 'compte_contrepartie_id');   // fournisseurs
        $refus(['compte_contrepartie_id' => $plan['4415']], 'compte_contrepartie_id');   // effets à payer
        $refus(['compte_contrepartie_id' => 999999], 'compte_contrepartie_id');
        $refus([], 'compte_contrepartie_id');                                             // ni catégorie ni compte
        $refus(['categorie' => 'apport_associe'], 'categorie');                           // recette, pas dépense
        $refus(['categorie' => 'inconnue'], 'categorie');
        $refus(['categorie' => 'loyer', 'mode' => 'especes', 'compte_tresorerie_id' => $banque['id']], 'compte_tresorerie_id');
        $refus(['categorie' => 'loyer', 'mode' => 'virement', 'compte_tresorerie_id' => $caisse['id']], 'compte_tresorerie_id');
        $refus(['categorie' => 'loyer', 'taux_tva' => 19], 'taux_tva');
        $refus(['categorie' => 'remboursement_associe', 'taux_tva' => 20], 'taux_tva');   // 4463 : pas taxable
        $refus(['categorie' => 'loyer', 'montant' => 0], 'montant');
        $refus(['categorie' => 'loyer', 'montant' => '10.005'], 'montant');
        $refus(['categorie' => 'loyer', 'mode' => 'troc'], 'mode');
        $this->operation($a['token'], ['type' => 'recette', 'montant' => 100, 'categorie' => 'apport_capital', 'taux_tva' => 20])
            ->assertUnprocessable()->assertJsonValidationErrors('taux_tva');

        // Compte désactivé.
        $ferme = $this->creerTresorerie($a['token'], ['type' => 'banque', 'libelle' => 'Fermé']);
        $this->withToken($a['token'])->putJson("/api/v1/tresorerie/comptes/{$ferme['id']}", ['actif' => false])->assertOk();
        $refus(['categorie' => 'loyer', 'compte_tresorerie_id' => $ferme['id']], 'compte_tresorerie_id');

        // Rien n'a été écrit, aucun numéro consommé.
        $this->assertSame(0, $this->lignesBq($a['token'])->count());
        $this->assertSame('DEP-'.substr($this->jour(3), 0, 4).'-00001', $this->operation($a['token'], ['montant' => 10, 'categorie' => 'loyer'])->assertCreated()->json('data.code'));
    }

    public function test_contreparties_d_inventaire_ou_de_resultat_refusees_et_tva_des_seules_immobilisations_corporelles_ou_incorporelles(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        // Absents du plan de départ : créés comme le ferait le comptable.
        $this->compteDuPlan($a['token'], '1181', 'Résultats nets en instance d\'affectation');
        $this->compteDuPlan($a['token'], '2920', 'Provisions pour dépréciation des immobilisations incorporelles');
        $plan = $this->plan($a['token']);
        $code = fn (string $prefixe) => collect(array_keys($plan))->first(fn ($c) => str_starts_with((string) $c, $prefixe));
        $refus = fn (array $donnees, string $champ) => $this->operation($a['token'], $donnees + ['montant' => 1200])
            ->assertUnprocessable()->assertJsonValidationErrors($champ);

        // Résultat et report à nouveau : la clôture seule y écrit.
        foreach (['116', '118', '119'] as $prefixe) {
            $this->assertNotNull($code($prefixe), $prefixe);
            $refus(['type' => 'recette', 'compte_contrepartie_id' => $plan[$code($prefixe)]], 'compte_contrepartie_id');
        }
        // Amortissements et provisions : des écritures d'inventaire.
        foreach (['28', '29'] as $prefixe) {
            $this->assertNotNull($code($prefixe), $prefixe);
            $refus(['compte_contrepartie_id' => $plan[$code($prefixe)]], 'compte_contrepartie_id');
        }

        // La TVA sur immobilisations (34551) : corporelles et incorporelles
        // seulement, jamais sur un dépôt, un prêt ou des titres.
        $refus(['compte_contrepartie_id' => $plan[$code('248')], 'taux_tva' => 20], 'taux_tva');
        $depot = $this->operation($a['token'], ['compte_contrepartie_id' => $plan[$code('248')], 'montant' => 1200])->assertCreated()->json('data');
        $this->assertSame([$code('248') => '1200.00/0.00', '5141' => '0.00/1200.00'], $this->lignes($depot['ecritures'][0]));

        $materiel = $this->operation($a['token'], ['compte_contrepartie_id' => $plan[$code('235')], 'taux_tva' => 20, 'montant' => 1200])->assertCreated()->json('data');
        $this->assertSame([$code('235') => '1000.00/0.00', '34551' => '200.00/0.00', '5141' => '0.00/1200.00'], $this->lignes($materiel['ecritures'][0]));
    }

    public function test_une_caisse_ne_devient_jamais_creditrice(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $caisse = $this->principale($a['token'], 'caisse');
        $banque = $this->principale($a['token'], 'banque');
        $especes = fn (float $montant, int $ilYA) => $this->operation($a['token'], ['montant' => $montant, 'categorie' => 'carburant', 'mode' => 'especes', 'date' => $this->jour($ilYA)]);
        $verser = fn (float $montant, int $ilYA) => $this->withToken($a['token'])->postJson('/api/v1/tresorerie/virements', [
            'compte_source_id' => $caisse['id'], 'compte_destination_id' => $banque['id'], 'montant' => $montant, 'date' => $this->jour($ilYA),
        ]);

        // Caisse vide : ni dépense en espèces, ni versement en banque.
        $especes(300, 3)->assertUnprocessable()->assertJsonValidationErrors('montant');
        $verser(2000, 3)->assertUnprocessable()->assertJsonValidationErrors('montant');
        // Le montant du message s'écrit à la française (espaces insécables).
        $this->assertStringContainsString("ne porte que 0,00\u{00A0}MAD", $especes(1, 3)->json('errors.montant.0'));

        // 1 000 entrés il y a 10 jours, 700 sortis il y a 2 jours.
        $this->operation($a['token'], ['type' => 'recette', 'montant' => 1000, 'mode' => 'especes', 'categorie' => 'apport_associe', 'date' => $this->jour(10)])->assertCreated();
        $verser(700, 2)->assertCreated();

        // Il reste 300 : une sortie de 300 passe, de 301 non — même datée
        // d'AVANT le versement, elle creuserait la caisse sous lui.
        $especes(301, 5)->assertUnprocessable()->assertJsonValidationErrors('montant');
        $especes(300, 5)->assertCreated();
        $especes(1, 0)->assertUnprocessable()->assertJsonValidationErrors('montant');
        $this->assertSame('0.00', collect($this->position($a['token'])['comptes'])->firstWhere('type', 'caisse')['solde']);

        // Une dépense en banque, elle, n'est pas bornée (découvert possible).
        $this->operation($a['token'], ['montant' => 5000, 'categorie' => 'loyer', 'date' => $this->jour(1)])->assertCreated();
    }

    public function test_une_entreprise_ne_touche_ni_ne_voit_les_comptes_d_une_autre(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $b = $this->entreprise('Brik', 'b@brik.ma');
        $banqueB = $this->creerTresorerie($b['token'], ['type' => 'banque', 'libelle' => 'Banque de B']);
        $chargeB = $this->compteDuPlan($b['token'], '61311', 'Loyer B');
        $tiersB = $this->client($b['token'], 'Client de B');

        $refus = fn (array $donnees, string $champ) => $this->operation($a['token'], ['montant' => 100, 'categorie' => 'loyer'] + $donnees)
            ->assertUnprocessable()->assertJsonValidationErrors($champ);
        $refus(['compte_tresorerie_id' => $banqueB['id']], 'compte_tresorerie_id');
        $refus(['compte_contrepartie_id' => $chargeB], 'compte_contrepartie_id');
        $refus(['tiers_id' => $tiersB], 'tiers_id');

        $op = $this->operation($a['token'], ['montant' => 100, 'categorie' => 'loyer'])->assertCreated()->json('data');

        // B ne voit ni ne touche l'opération de A.
        $this->withToken($b['token'])->getJson("/api/v1/tresorerie/operations/{$op['id']}")->assertNotFound();
        $this->withToken($b['token'])->postJson("/api/v1/tresorerie/operations/{$op['id']}/annuler")->assertNotFound();
        $this->withToken($b['token'])->getJson('/api/v1/tresorerie/operations')->assertOk()->assertJsonPath('meta.total', 0);
        $this->assertSame('0.00', $this->position($b['token'])['totaux']['general']);
        $this->assertSame(0, $this->lignesBq($b['token'])->count());
        $this->withToken($a['token'])->getJson('/api/v1/tresorerie/operations')->assertJsonPath('meta.total', 1);
    }

    public function test_annuler_passe_une_contre_passation_et_rend_le_solde(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $op = $this->operation($a['token'], ['montant' => 120, 'taux_tva' => 20, 'categorie' => 'honoraires', 'date' => $this->jour(5)])
            ->assertCreated()->json('data');

        // Pas avant l'opération elle-même.
        $this->withToken($a['token'])->postJson("/api/v1/tresorerie/operations/{$op['id']}/annuler", ['date' => $this->jour(6)])
            ->assertUnprocessable()->assertJsonValidationErrors('date');

        $annulee = $this->withToken($a['token'])->postJson("/api/v1/tresorerie/operations/{$op['id']}/annuler", ['date' => $this->jour(1), 'motif' => 'Doublon'])
            ->assertOk()->json('data');

        $this->assertSame('annulee', $annulee['statut']);
        $this->assertSame(['date' => $this->jour(1), 'motif' => 'Doublon'], array_intersect_key($annulee['annulation'], ['date' => 1, 'motif' => 1]));
        $this->assertFalse($annulee['annulable']);
        $this->assertCount(2, $annulee['ecritures']);
        [$origine, $contre] = $annulee['ecritures'];
        $this->assertSame(['origine', 'annulation'], [$origine['role'], $contre['role']]);
        $this->assertSame('BQ', $contre['journal']);
        $this->assertSame($this->jour(1), $contre['date']);
        // Mêmes comptes, sens inversés ; l'origine reste au grand livre.
        $this->assertSame(['6136' => '100.00/0.00', '34552' => '20.00/0.00', '5141' => '0.00/120.00'], $this->lignes($origine));
        $this->assertSame(['6136' => '0.00/100.00', '34552' => '0.00/20.00', '5141' => '120.00/0.00'], $this->lignes($contre));
        $this->assertSame(2, collect($this->withToken($a['token'])->getJson('/api/v1/compta/ecritures?journal=BQ')->json('data'))->count());

        // Entre les deux dates la banque portait la dépense ; ensuite plus rien.
        $this->assertSame('-120.00', $this->position($a['token'], $this->jour(3))['totaux']['banques']);
        $p = $this->position($a['token']);
        $this->assertSame('0.00', $p['totaux']['banques']);
        // Ni l'une ni l'autre n'est « à pointer » : aucune banque ne les passera.
        $this->assertSame(0, collect($p['comptes'])->firstWhere('type', 'banque')['lignes_non_pointees']);

        // Les mouvements les montrent toutes deux, liées à l'opération annulée.
        $principale = $this->principale($a['token'], 'banque');
        $mouvements = $this->withToken($a['token'])->getJson("/api/v1/tresorerie/comptes/{$principale['id']}/mouvements")->json('data');
        $this->assertCount(2, $mouvements);
        $this->assertSame([true, true], array_column(array_column($mouvements, 'piece'), 'annulee'));

        // Une seule fois.
        $this->withToken($a['token'])->postJson("/api/v1/tresorerie/operations/{$op['id']}/annuler")
            ->assertUnprocessable()->assertJsonValidationErrors('operation');

        // La liste filtre par statut, et les totaux ignorent l'annulée.
        $liste = $this->withToken($a['token'])->getJson('/api/v1/tresorerie/operations?statut=annulee')->assertOk();
        $liste->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.statut', 'annulee');
        $this->withToken($a['token'])->getJson('/api/v1/tresorerie/operations')->assertJsonPath('totaux.depense', '0.00');
    }

    public function test_une_annulation_ne_se_date_pas_dans_le_futur(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $loyer = $this->operation($a['token'], ['montant' => 500, 'categorie' => 'loyer', 'date' => $this->jour(3)])->assertCreated()->json('data');

        // Datée dans huit mois, elle serait « annulée » aujourd'hui alors que le
        // grand livre la porterait encore jusque-là.
        $this->withToken($a['token'])->postJson("/api/v1/tresorerie/operations/{$loyer['id']}/annuler", ['date' => now()->addMonthsNoOverflow(8)->toDateString()])
            ->assertUnprocessable()->assertJsonValidationErrors('date');
        $this->withToken($a['token'])->postJson("/api/v1/tresorerie/operations/{$loyer['id']}/annuler", ['date' => now()->addDay()->toDateString()])
            ->assertUnprocessable()->assertJsonValidationErrors('date');
        $this->assertSame('valide', $this->withToken($a['token'])->getJson("/api/v1/tresorerie/operations/{$loyer['id']}")->json('data.statut'));

        // Aujourd'hui, la date par défaut, passe.
        $this->withToken($a['token'])->postJson("/api/v1/tresorerie/operations/{$loyer['id']}/annuler", ['date' => $this->jour(0)])
            ->assertOk()->assertJsonPath('data.annulation.date', $this->jour(0));

        // Une opération datée d'avance se contre-passe au plus tard à SA date.
        $avance = $this->operation($a['token'], ['montant' => 80, 'categorie' => 'loyer', 'date' => now()->addDays(5)->toDateString()])->assertCreated()->json('data');
        $this->withToken($a['token'])->postJson("/api/v1/tresorerie/operations/{$avance['id']}/annuler", ['date' => now()->addDays(6)->toDateString()])
            ->assertUnprocessable()->assertJsonValidationErrors('date');
        $this->withToken($a['token'])->postJson("/api/v1/tresorerie/operations/{$avance['id']}/annuler", ['date' => now()->addDays(5)->toDateString()])->assertOk();
    }

    public function test_une_operation_datee_d_avance_ne_se_contre_passe_pas_avant_d_avoir_eu_lieu(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $dans3Jours = now()->addDays(3)->toDateString();
        $op = $this->operation($a['token'], ['montant' => 80, 'categorie' => 'telecom', 'date' => $dans3Jours])->assertCreated()->json('data');

        // Sans date : le jour de l'opération, pas aujourd'hui.
        $annulee = $this->withToken($a['token'])->postJson("/api/v1/tresorerie/operations/{$op['id']}/annuler")->assertOk()->json('data');
        $this->assertSame($dans3Jours, $annulee['annulation']['date']);
        $this->assertSame($dans3Jours, $annulee['ecritures'][1]['date']);
    }

    public function test_annulation_refusee_si_l_ecriture_est_pointee_sur_un_releve(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $plan = $this->plan($a['token']);
        $op = $this->operation($a['token'], ['montant' => 75, 'categorie' => 'frais_bancaires', 'date' => $this->jour(4)])->assertCreated()->json('data');

        $releve = $this->withToken($a['token'])->post('/api/v1/compta/rapprochement/import', [
            'compte_id' => $plan['5141'],
            'fichier' => UploadedFile::fake()->createWithContent('releve.csv', "Date,Libelle,Debit,Credit\n{$this->jour(4)},Frais,75,\n"),
            'date_fin' => $this->jour(0),
            'solde_final' => -75,
        ])->assertCreated()->json('data.statement.id');
        $this->withToken($a['token'])->postJson("/api/v1/compta/rapprochement/{$releve}/auto")->assertOk()->assertJsonPath('pointees', 1);

        $detail = $this->withToken($a['token'])->getJson("/api/v1/tresorerie/operations/{$op['id']}")->assertOk()->json('data');
        $this->assertFalse($detail['annulable']);
        $this->assertStringContainsString('pointée', $detail['raison_non_annulable']);

        $this->withToken($a['token'])->postJson("/api/v1/tresorerie/operations/{$op['id']}/annuler")
            ->assertUnprocessable()->assertJsonValidationErrors('operation');
        $this->assertSame('valide', $this->withToken($a['token'])->getJson("/api/v1/tresorerie/operations/{$op['id']}")->json('data.statut'));
        $this->assertSame(1, collect($this->withToken($a['token'])->getJson('/api/v1/compta/ecritures?journal=BQ')->json('data'))->count());
    }

    public function test_exercice_cloture_ni_saisie_ni_annulation(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $an = now()->year - 1;

        $op = $this->operation($a['token'], ['montant' => 400, 'categorie' => 'loyer', 'date' => "{$an}-06-15"])->assertCreated()->json('data');
        $this->assertSame("DEP-{$an}-00001", $op['code']);
        $this->withToken($a['token'])->postJson('/api/v1/compta/exercices/cloturer', ['annee' => $an])->assertCreated();

        // Saisir dans l'exercice clos : refusé, sur le champ de la date.
        $this->operation($a['token'], ['montant' => 10, 'categorie' => 'loyer', 'date' => "{$an}-12-31"])
            ->assertUnprocessable()->assertJsonValidationErrors('date');

        // Annuler une opération de l'exercice clos, même datée d'aujourd'hui : refusé.
        $this->withToken($a['token'])->postJson("/api/v1/tresorerie/operations/{$op['id']}/annuler", ['date' => $this->jour(0)])
            ->assertUnprocessable()->assertJsonValidationErrors('operation');
        $this->assertStringContainsString('clôturé', $this->withToken($a['token'])->getJson("/api/v1/tresorerie/operations/{$op['id']}")->json('data.raison_non_annulable'));

        // Une opération de l'année ouverte ne s'annule pas dans l'exercice clos.
        $recente = $this->operation($a['token'], ['montant' => 10, 'categorie' => 'loyer', 'date' => $this->jour(2)])->assertCreated()->json('data');
        $this->withToken($a['token'])->postJson("/api/v1/tresorerie/operations/{$recente['id']}/annuler", ['date' => "{$an}-12-31"])
            ->assertUnprocessable()->assertJsonValidationErrors('date');
    }

    public function test_liste_filtres_categories_et_droits(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $caisse = $this->principale($a['token'], 'caisse');
        // Des espèces en caisse (hors opérations) : une caisse n'est jamais créditrice.
        $this->ecriture($a['token'], $this->jour(30), ['5161' => 100], ['1111' => 100], 'Fonds de caisse');
        $this->operation($a['token'], ['montant' => 100, 'categorie' => 'loyer', 'date' => $this->jour(20)])->assertCreated();
        $this->operation($a['token'], ['montant' => 30, 'categorie' => 'carburant', 'mode' => 'especes', 'date' => $this->jour(2)])->assertCreated();
        $this->operation($a['token'], ['type' => 'recette', 'montant' => 500, 'categorie' => 'apport_associe', 'date' => $this->jour(1)])->assertCreated();

        $liste = fn (string $filtre = '') => $this->withToken($a['token'])->getJson('/api/v1/tresorerie/operations'.$filtre)->assertOk();

        $tout = $liste()->json();
        $this->assertSame(3, $tout['meta']['total']);
        $this->assertSame([$this->jour(1), $this->jour(2), $this->jour(20)], array_column($tout['data'], 'date'));
        $this->assertSame(['depense' => '130.00', 'recette' => '500.00', 'virement' => '0.00', 'remise' => '0.00', 'ouverture' => '0.00'], $tout['totaux']);
        $this->assertSame(1, $liste("?compte_tresorerie_id={$caisse['id']}")->json('meta.total'));
        $this->assertSame(2, $liste('?type=depense')->json('meta.total'));
        $this->assertSame(3, $liste('?type=depense,recette')->json('meta.total'));
        $this->assertSame(2, $liste('?du='.$this->jour(5))->json('meta.total'));
        $this->assertSame(1, $liste('?q=carbu')->json('meta.total'));
        $this->withToken($a['token'])->getJson('/api/v1/tresorerie/operations?type=autre')->assertUnprocessable();

        // Catégories : le compte visé, dans le plan de l'entreprise.
        $categories = collect($this->withToken($a['token'])->getJson('/api/v1/tresorerie/operations/categories?type=recette')->assertOk()->json('data'));
        $this->assertSame(['recette'], $categories->pluck('type')->unique()->values()->all());
        $this->assertSame('4463', $categories->firstWhere('cle', 'apport_associe')['compte']['code']);
        $this->assertSame($this->plan($a['token'])['4463'], $categories->firstWhere('cle', 'apport_associe')['compte']['id']);

        // Lecture seule : lit, n'écrit pas. Commercial : rien. Comptable : écrit.
        $lecture = $this->jetonPourRole($a['tenant_id'], 'lecture');
        $this->withToken($lecture)->getJson('/api/v1/tresorerie/operations')->assertOk();
        $this->operation($lecture, ['montant' => 10, 'categorie' => 'loyer'])->assertForbidden();
        $id = $tout['data'][0]['id'];
        $this->withToken($lecture)->postJson("/api/v1/tresorerie/operations/{$id}/annuler")->assertForbidden();

        $commercial = $this->jetonPourRole($a['tenant_id'], 'commercial');
        $this->withToken($commercial)->getJson('/api/v1/tresorerie/operations')->assertForbidden();
        $this->withToken($commercial)->getJson('/api/v1/tresorerie/remises/cheques')->assertForbidden();
        $this->operation($commercial, ['montant' => 10, 'categorie' => 'loyer'])->assertForbidden();

        $comptable = $this->jetonPourRole($a['tenant_id'], 'comptable');
        $this->operation($comptable, ['montant' => 10, 'categorie' => 'loyer'])->assertCreated()
            ->assertJsonPath('data.cree_par.name', fn ($nom) => is_string($nom) && $nom !== '');
    }

    public function test_chaque_categorie_vise_un_compte_du_plan(): void
    {
        $codes = array_column(PlanComptableMarocain::COMPTES, 0);

        foreach (CategoriesOperations::CATEGORIES as $cle => [$libelle, $type, $code, $taux]) {
            $this->assertContains($code, $codes, "Catégorie {$cle} : le compte {$code} n'est pas au plan.");
            $this->assertNotSame('5', $code[0], "Catégorie {$cle} : un compte de trésorerie n'est pas une contrepartie.");
            $this->assertTrue($taux === null || in_array($taux, OperationsDiversesService::TAUX_TVA, true));
        }
    }

    public function test_ventilation_ht_tva_au_centime(): void
    {
        foreach ([[100, 20, 83.33, 16.67], [1234.56, 14, 1082.95, 151.61], [0.01, 20, 0.01, 0.0], [10, 7, 9.35, 0.65], [99.99, 10, 90.9, 9.09]] as [$ttc, $taux, $ht, $tva]) {
            [$h, $t] = OperationsDiversesService::ventiler($ttc, $taux);
            $this->assertSame([$ht, $tva], [$h, $t], "{$ttc} à {$taux} %");
            $this->assertSame((int) round($ttc * 100), (int) round($h * 100) + (int) round($t * 100));
        }
    }
}
