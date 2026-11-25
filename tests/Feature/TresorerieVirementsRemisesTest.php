<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\MonteTresorerie;
use Tests\TestCase;

/**
 * Virements entre comptes (écriture directe au journal BQ, soldes justes des
 * deux côtés) et bordereaux de remise de chèques (seulement les chèques
 * REÇUS en attente, de l'entreprise ; plus remettables ensuite ; annulation
 * qui les rend), cloisonnement compris.
 */
class TresorerieVirementsRemisesTest extends TestCase
{
    use MonteTresorerie, RefreshDatabase;

    private function jour(int $ilYA): string
    {
        return now()->subDays($ilYA)->toDateString();
    }

    private function virer(string $token, int $source, int $destination, float $montant, ?string $date = null): TestResponse
    {
        return $this->withToken($token)->postJson('/api/v1/tresorerie/virements', [
            'compte_source_id' => $source, 'compte_destination_id' => $destination,
            'montant' => $montant, 'date' => $date ?? $this->jour(2),
        ]);
    }

    private function position(string $token, ?string $au = null): array
    {
        return $this->withToken($token)->getJson('/api/v1/tresorerie/position'.($au ? "?au={$au}" : ''))->assertOk()->json('data');
    }

    /** @return array<string, string> libellé du compte de trésorerie => solde */
    private function soldes(string $token, ?string $au = null): array
    {
        return collect($this->position($token, $au)['comptes'])->pluck('solde', 'libelle')->all();
    }

    /** Chèque client reçu (sans banque : il attend en 5111) ; renvoie l'id du règlement. */
    private function chequeRecu(string $token, float $montant, string $date, string $numero, string $client = 'Client X'): int
    {
        $facture = $this->pieceVente($token, $this->client($token, $client), 'facture', $montant / 1.2, $date);

        return $this->withToken($token)->postJson("/api/v1/ventes/documents/{$facture['id']}/paiements", [
            'montant' => $montant, 'mode' => 'cheque', 'date_paiement' => $date, 'reference' => $numero,
        ])->assertOk()->json('data.paiements.0.id');
    }

    private function aRemettre(string $token, ?string $au = null): array
    {
        return $this->withToken($token)->getJson('/api/v1/tresorerie/remises/cheques'.($au ? "?au={$au}" : ''))->assertOk()->json();
    }

    /** @param  array<string, mixed>  $donnees */
    private function remettre(string $token, array $donnees): TestResponse
    {
        return $this->withToken($token)->postJson('/api/v1/tresorerie/remises', $donnees + ['date' => $this->jour(1)]);
    }

    private function transit(string $token, ?string $au = null): array
    {
        return collect($this->position($token, $au)['hors_comptes'])->firstWhere('nature', 'cheques_a_encaisser')['cheques'];
    }

    public function test_virements_entre_banques_et_caisses_justes_des_deux_cotes(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $principale = $this->principale($a['token'], 'banque');
        $caisse = $this->principale($a['token'], 'caisse');
        $bmce = $this->creerTresorerie($a['token'], ['type' => 'banque', 'libelle' => 'BMCE']);
        $this->ecriture($a['token'], $this->jour(10), ['5141' => 20000], ['1111' => 20000], 'Apport');

        $virement = $this->virer($a['token'], $principale['id'], $bmce['id'], 8000)->assertCreated()->json('data');
        $this->assertSame('VIR-'.substr($this->jour(2), 0, 4).'-00001', $virement['code']);
        $this->assertSame('virement', $virement['nature_virement']);
        $this->assertSame(['Banque principale', 'BMCE'], [$virement['compte_tresorerie']['libelle'], $virement['compte_tresorerie_destination']['libelle']]);
        $this->assertSame('Virement Banque principale → BMCE', $virement['libelle']);
        $ecriture = $virement['ecritures'][0];
        $this->assertSame('BQ', $ecriture['journal']);
        $this->assertSame(
            [['514101', '8000.00', '0.00'], ['5141', '0.00', '8000.00']],
            array_map(fn ($l) => [$l['compte']['code'], $l['debit'], $l['credit']], $ecriture['lignes']),
        );

        // Retrait (banque → caisse) et versement d'espèces (caisse → banque).
        $this->assertSame('retrait', $this->virer($a['token'], $bmce['id'], $caisse['id'], 1500)->assertCreated()->json('data.nature_virement'));
        $this->assertSame('versement', $this->virer($a['token'], $caisse['id'], $principale['id'], 500, $this->jour(1))->assertCreated()->json('data.nature_virement'));

        $this->assertSame(['Banque principale' => '12500.00', 'BMCE' => '6500.00', 'Caisse principale' => '1000.00'], $this->soldes($a['token']));
        // Le total ne bouge pas : un virement déplace l'argent, il n'en crée pas.
        $this->assertSame('20000.00', $this->position($a['token'])['totaux']['general']);

        // Les deux comptes voient le virement, chacun dans ses mouvements et sa liste.
        foreach ([$principale, $bmce] as $compte) {
            $mouvements = $this->withToken($a['token'])->getJson("/api/v1/tresorerie/comptes/{$compte['id']}/mouvements")->json('data');
            $this->assertContains($virement['id'], array_column(array_filter(array_column($mouvements, 'piece')), 'id'));
            $this->assertContains($virement['code'], array_column(
                $this->withToken($a['token'])->getJson("/api/v1/tresorerie/operations?compte_tresorerie_id={$compte['id']}")->json('data'),
                'code',
            ));
        }

        // Annulé : la contre-passation rend chaque solde.
        $this->withToken($a['token'])->postJson("/api/v1/tresorerie/operations/{$virement['id']}/annuler")->assertOk();
        $this->assertSame(['Banque principale' => '20500.00', 'BMCE' => '-1500.00', 'Caisse principale' => '1000.00'], $this->soldes($a['token']));
    }

    public function test_virement_refuse_meme_compte_autre_entreprise_desactive_ou_montant_nul(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $b = $this->entreprise('Brik', 'b@brik.ma');
        $principale = $this->principale($a['token'], 'banque');
        $bmce = $this->creerTresorerie($a['token'], ['type' => 'banque', 'libelle' => 'BMCE']);
        $ferme = $this->creerTresorerie($a['token'], ['type' => 'banque', 'libelle' => 'Fermé']);
        $this->withToken($a['token'])->putJson("/api/v1/tresorerie/comptes/{$ferme['id']}", ['actif' => false])->assertOk();
        $banqueB = $this->creerTresorerie($b['token'], ['type' => 'banque', 'libelle' => 'Banque de B']);

        $this->virer($a['token'], $bmce['id'], $bmce['id'], 100)->assertUnprocessable()->assertJsonValidationErrors('compte_destination_id');
        $this->virer($a['token'], $principale['id'], $banqueB['id'], 100)->assertUnprocessable()->assertJsonValidationErrors('compte_destination_id');
        $this->virer($a['token'], $banqueB['id'], $principale['id'], 100)->assertUnprocessable()->assertJsonValidationErrors('compte_source_id');
        $this->virer($a['token'], $principale['id'], $ferme['id'], 100)->assertUnprocessable()->assertJsonValidationErrors('compte_destination_id');
        $this->virer($a['token'], $principale['id'], $bmce['id'], 0)->assertUnprocessable()->assertJsonValidationErrors('montant');

        $this->assertSame(0, $this->lignesBq($a['token'])->count());
        $this->assertSame(0, $this->lignesBq($b['token'])->count());
        $this->assertSame('0.00', $this->position($b['token'])['totaux']['general']);
    }

    public function test_remise_des_seuls_cheques_recus_en_attente_puis_annulation(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $b = $this->entreprise('Brik', 'b@brik.ma');
        $bmce = $this->creerTresorerie($a['token'], ['type' => 'banque', 'libelle' => 'BMCE']);

        $c1 = $this->chequeRecu($a['token'], 1200, $this->jour(5), 'CHQ-001', 'Client Un');
        $c2 = $this->chequeRecu($a['token'], 600, $this->jour(3), 'CHQ-002', 'Client Deux');
        // Ce qui n'est PAS à remettre : un virement reçu, un chèque fournisseur
        // et un remboursement d'avoir par chèque (émis), le chèque d'une autre
        // entreprise.
        $facture = $this->pieceVente($a['token'], $this->client($a['token'], 'Client Trois'));
        $this->withToken($a['token'])->postJson("/api/v1/ventes/documents/{$facture['id']}/paiements", ['montant' => 1200, 'mode' => 'virement'])->assertOk();
        $achat = $this->factureAchat($a['token'], $this->fournisseur($a['token']));
        $this->withToken($a['token'])->postJson("/api/v1/achats/documents/{$achat['id']}/paiements", ['montant' => 1200, 'mode' => 'cheque'])->assertOk();
        $avoir = $this->pieceVente($a['token'], $this->client($a['token'], 'Client Quatre'), 'avoir', 100);
        $this->withToken($a['token'])->postJson("/api/v1/ventes/documents/{$avoir['id']}/paiements", ['montant' => 120, 'mode' => 'cheque'])->assertOk();
        $chequeB = $this->chequeRecu($b['token'], 999, $this->jour(3), 'CHQ-B');

        $liste = $this->aRemettre($a['token']);
        $this->assertSame([$c1, $c2], array_column($liste['data'], 'paiement_id'));
        $this->assertSame(['CHQ-001', 'Client Un', '1200.00'], [$liste['data'][0]['reference'], $liste['data'][0]['tiers']['name'], $liste['data'][0]['montant']]);
        $this->assertSame('vente', $liste['data'][0]['piece']['type']);
        $this->assertSame(['nombre' => 2, 'cheques' => '1800.00', 'transit_recus' => '1800.00', 'historique_non_rattache' => '0.00', 'cheques_non_couverts' => '0.00'], $liste['totaux']);
        // À une date : seulement les chèques déjà reçus.
        $this->assertSame([$c1], array_column($this->aRemettre($a['token'], $this->jour(4))['data'], 'paiement_id'));

        // Refus : une caisse, le chèque d'une autre entreprise, une remise
        // antérieure au chèque, aucun chèque.
        $caisse = $this->principale($a['token'], 'caisse');
        $this->remettre($a['token'], ['compte_tresorerie_id' => $caisse['id'], 'paiement_ids' => [$c1]])->assertUnprocessable()->assertJsonValidationErrors('compte_tresorerie_id');
        $this->remettre($a['token'], ['compte_tresorerie_id' => $bmce['id'], 'paiement_ids' => [$c1, $chequeB]])->assertUnprocessable()->assertJsonValidationErrors('paiement_ids');
        $this->remettre($a['token'], ['compte_tresorerie_id' => $bmce['id'], 'paiement_ids' => [$c2], 'date' => $this->jour(4)])->assertUnprocessable()->assertJsonValidationErrors('date');
        $this->remettre($a['token'], ['compte_tresorerie_id' => $bmce['id'], 'paiement_ids' => []])->assertUnprocessable()->assertJsonValidationErrors('paiement_ids');

        $remise = $this->remettre($a['token'], ['compte_tresorerie_id' => $bmce['id'], 'paiement_ids' => [$c2, $c1], 'reference' => 'BORD-7'])
            ->assertCreated()->json('data');
        $this->assertSame('REM-'.substr($this->jour(1), 0, 4).'-00001', $remise['code']);
        $this->assertSame(['remise', '1800.00', 2, 'BMCE'], [$remise['type'], $remise['montant'], $remise['nombre_cheques'], $remise['compte_tresorerie']['libelle']]);
        $this->assertSame([$c1, $c2], array_column($remise['cheques'], 'paiement_id'));
        $this->assertSame(
            [['514101', '1800.00', '0.00'], ['5111', '0.00', '1200.00'], ['5111', '0.00', '600.00']],
            array_map(fn ($l) => [$l['compte']['code'], $l['debit'], $l['credit']], $remise['ecritures'][0]['lignes']),
        );
        $factureC1 = $remise['cheques'][0]['piece'];
        $this->assertSame("Chèque CHQ-001 — Client Un — {$factureC1['code']}", $remise['ecritures'][0]['lignes'][1]['libelle']);

        // Plus proposables, plus remettables ; le transit est vide, la banque créditée.
        $this->assertSame([], $this->aRemettre($a['token'])['data']);
        $this->remettre($a['token'], ['compte_tresorerie_id' => $bmce['id'], 'paiement_ids' => [$c1]])->assertUnprocessable()->assertJsonValidationErrors('paiement_ids');
        $this->assertSame(['recus' => '0.00', 'emis' => '0.00'], $this->transit($a['token']));
        $this->assertSame('1800.00', $this->soldes($a['token'])['BMCE']);
        // La facture dit par quel bordereau son chèque est parti.
        $this->assertSame($remise['id'], $this->withToken($a['token'])->getJson("/api/v1/ventes/documents/{$factureC1['id']}")->json('data.paiements.0.remise_id'));

        // B ne voit rien de tout cela, et son chèque l'attend toujours ; il ne
        // le remet pas sur la banque de A, ni n'annule le bordereau de A.
        $this->assertSame([$chequeB], array_column($this->aRemettre($b['token'])['data'], 'paiement_id'));
        $this->withToken($b['token'])->getJson("/api/v1/tresorerie/operations/{$remise['id']}")->assertNotFound();
        $this->withToken($b['token'])->postJson("/api/v1/tresorerie/operations/{$remise['id']}/annuler")->assertNotFound();
        $this->remettre($b['token'], ['compte_tresorerie_id' => $bmce['id'], 'paiement_ids' => [$chequeB]])
            ->assertUnprocessable()->assertJsonValidationErrors('compte_tresorerie_id');

        // Annulée : les chèques redeviennent remettables, le transit les reporte
        // en REÇUS (et non en émis débités), la banque est rendue. Le
        // bordereau annulé dit toujours ce qu'il contenait.
        $annulee = $this->withToken($a['token'])->postJson("/api/v1/tresorerie/operations/{$remise['id']}/annuler", ['date' => $this->jour(0)])->assertOk()
            ->assertJsonPath('data.statut', 'annulee')->json('data');
        $this->assertSame(2, $annulee['nombre_cheques']);
        $this->assertSame([$c1, $c2], array_column($annulee['cheques'], 'paiement_id'));
        $this->assertSame([null, null], array_column($annulee['cheques'], 'remise_id'));
        $this->assertSame([$c1, $c2], array_column($this->aRemettre($a['token'])['data'], 'paiement_id'));
        $this->assertSame(['recus' => '1800.00', 'emis' => '0.00'], $this->transit($a['token']));
        $this->assertSame('0.00', $this->soldes($a['token'])['BMCE']);
        // Entre la remise et son annulation, le transit était vide.
        $this->assertSame(['recus' => '0.00', 'emis' => '0.00'], $this->transit($a['token'], $this->jour(1)));

        // Et ils se remettent de nouveau ; l'ancien bordereau désigne le nouveau.
        $nouvelle = $this->remettre($a['token'], ['compte_tresorerie_id' => $bmce['id'], 'paiement_ids' => [$c1, $c2], 'date' => $this->jour(0)])
            ->assertCreated()->json('data');
        $this->assertSame([], $this->aRemettre($a['token'])['data']);
        $this->assertSame([$nouvelle['id'], $nouvelle['id']], array_column(
            $this->withToken($a['token'])->getJson("/api/v1/tresorerie/operations/{$remise['id']}")->json('data.cheques'),
            'remise_id',
        ));
    }

    public function test_un_cheque_deja_remis_a_la_main_bloque_les_bordereaux_jusqu_au_constat(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $b = $this->entreprise('Brik', 'b@brik.ma');
        $principale = $this->principale($a['token'], 'banque');
        // CHQ-1, reçu il y a 10 jours, a été remis À LA MAIN le lendemain (OD
        // D banque / C 5111, avant ce module) : il reste « à remettre » faute
        // de lien. CHQ-2, du même montant, est vraiment en portefeuille.
        $c1 = $this->chequeRecu($a['token'], 600, $this->jour(10), 'CHQ-1');
        $this->ecriture($a['token'], $this->jour(9), ['5141' => 600], ['5111' => 600], 'Remise manuelle CHQ-1');
        $c2 = $this->chequeRecu($a['token'], 600, $this->jour(5), 'CHQ-2');

        $liste = $this->aRemettre($a['token']);
        $this->assertSame([$c1, $c2], array_column($liste['data'], 'paiement_id'));
        $this->assertSame(['nombre' => 2, 'cheques' => '1200.00', 'transit_recus' => '600.00', 'historique_non_rattache' => '0.00', 'cheques_non_couverts' => '600.00'], $liste['totaux']);

        // On ne sait pas LEQUEL 5111 porte encore : aucun bordereau ne passe,
        // pas même celui d'un seul chèque que le total couvrirait. Remettre
        // CHQ-1 gonflerait la banque et rendrait CHQ-2 irremettable.
        foreach ([[$c1], [$c2], [$c1, $c2]] as $choix) {
            $this->remettre($a['token'], ['compte_tresorerie_id' => $principale['id'], 'paiement_ids' => $choix])
                ->assertUnprocessable()->assertJsonValidationErrors('paiement_ids');
        }

        // Le constat, sans écriture : borné par ce que 5111 ne porte plus, et
        // cloisonné (B ne constate pas le chèque de A).
        $constater = fn (string $token, array $ids) => $this->withToken($token)->postJson('/api/v1/tresorerie/remises/hors-bordereau', ['paiement_ids' => $ids]);
        $constater($a['token'], [$c1, $c2])->assertUnprocessable()->assertJsonValidationErrors('paiement_ids');
        $constater($b['token'], [$c1])->assertUnprocessable()->assertJsonValidationErrors('paiement_ids');
        $ecritures = $this->lignesBq($a['token'])->count();
        $apres = $constater($a['token'], [$c1])->assertOk()->json();
        $this->assertSame(['nombre' => 1, 'montant' => '600.00'], $apres['constat']);
        $this->assertSame([$c2], array_column($apres['data'], 'paiement_id'));
        $this->assertSame(['nombre' => 1, 'cheques' => '600.00', 'transit_recus' => '600.00', 'historique_non_rattache' => '0.00', 'cheques_non_couverts' => '0.00'], $apres['totaux']);
        $this->assertSame($ecritures, $this->lignesBq($a['token'])->count());
        // Plus rien à constater : 5111 couvre ce qui reste.
        $constater($a['token'], [$c2])->assertUnprocessable()->assertJsonValidationErrors('paiement_ids');

        // CHQ-1 ne se remet plus ; CHQ-2, le vrai, se remet.
        $this->remettre($a['token'], ['compte_tresorerie_id' => $principale['id'], 'paiement_ids' => [$c1]])
            ->assertUnprocessable()->assertJsonValidationErrors('paiement_ids');
        $this->remettre($a['token'], ['compte_tresorerie_id' => $principale['id'], 'paiement_ids' => [$c2]])->assertCreated();

        // La facture de CHQ-1 le dit déjà en banque, hors bordereau.
        $facture = $this->withToken($a['token'])->getJson('/api/v1/ventes/documents?type=facture')->json('data');
        $paiements = collect($facture)->flatMap(fn ($f) => $this->withToken($a['token'])->getJson("/api/v1/ventes/documents/{$f['id']}")->json('data.paiements'))->keyBy('id');
        $this->assertTrue($paiements[$c1]['remis_hors_bordereau']);
        $this->assertNull($paiements[$c1]['remise_id']);
        $this->assertFalse($paiements[$c2]['remis_hors_bordereau']);

        // Banque : 600 de la remise manuelle + 600 du bordereau. Transit vide.
        $p = $this->position($a['token']);
        $this->assertSame('1200.00', collect($p['comptes'])->firstWhere('libelle', 'Banque principale')['solde']);
        $this->assertSame(['recus' => '0.00', 'emis' => '0.00'], collect($p['hors_comptes'])->firstWhere('nature', 'cheques_a_encaisser')['cheques']);
        $this->assertSame('1200.00', $p['total_classe_5']);
    }

    public function test_une_recette_recue_par_cheque_attend_en_5111_et_se_remet_avec_les_cheques_clients(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $b = $this->entreprise('Brik', 'b@brik.ma');
        $plan = $this->plan($a['token']);
        $principale = $this->principale($a['token'], 'banque');
        $associe = $this->client($a['token'], 'M. Alaoui');

        $facture = $this->chequeRecu($a['token'], 1200, $this->jour(3), 'CHQ-F');
        $apport = fn (array $plus = []) => $this->withToken($a['token'])->postJson('/api/v1/tresorerie/operations', $plus + [
            'type' => 'recette', 'date' => $this->jour(3), 'montant' => 5000, 'mode' => 'cheque',
            'categorie' => 'apport_associe', 'tiers_id' => $associe, 'reference' => 'CHQ-A',
        ]);

        // La banque ne se choisit pas à la réception d'un chèque.
        $apport(['compte_tresorerie_id' => $principale['id']])->assertUnprocessable()->assertJsonValidationErrors('compte_tresorerie_id');
        $recette = $apport()->assertCreated()->json('data');
        $this->assertNull($recette['compte_tresorerie']);
        $this->assertSame(
            [['5111', '5000.00', '0.00'], ['4463', '0.00', '5000.00']],
            array_map(fn ($l) => [$l['compte']['code'], $l['debit'], $l['credit']], $recette['ecritures'][0]['lignes']),
        );
        // En transit comme un chèque client ; la banque n'a rien reçu.
        $this->assertSame(['recus' => '6200.00', 'emis' => '0.00'], $this->transit($a['token']));
        $this->assertSame('0.00', $this->soldes($a['token'])['Banque principale']);

        $liste = $this->aRemettre($a['token']);
        $this->assertSame([[$facture, null], [null, $recette['id']]], array_map(fn ($c) => [$c['paiement_id'], $c['recette_id']], $liste['data']));
        $this->assertSame(['operation', $recette['code'], 'M. Alaoui', 'CHQ-A'], [$liste['data'][1]['piece']['type'], $liste['data'][1]['piece']['code'], $liste['data'][1]['tiers']['name'], $liste['data'][1]['reference']]);
        $this->assertSame('6200.00', $liste['totaux']['cheques']);
        $this->assertSame([], $this->aRemettre($b['token'])['data']);

        // Cloisonné : B ne remet pas la recette de A.
        $bmceB = $this->principale($b['token'], 'banque');
        $this->remettre($b['token'], ['compte_tresorerie_id' => $bmceB['id'], 'recette_ids' => [$recette['id']]])
            ->assertUnprocessable()->assertJsonValidationErrors('recette_ids');

        // Un seul bordereau, une seule ligne de banque pour les deux chèques.
        $remise = $this->remettre($a['token'], ['compte_tresorerie_id' => $principale['id'], 'paiement_ids' => [$facture], 'recette_ids' => [$recette['id']], 'date' => $this->jour(2)])
            ->assertCreated()->json('data');
        $this->assertSame(['6200.00', 2], [$remise['montant'], $remise['nombre_cheques']]);
        $this->assertSame([[$facture, null], [null, $recette['id']]], array_map(fn ($c) => [$c['paiement_id'], $c['recette_id']], $remise['cheques']));
        $this->assertSame(
            [['5141', '6200.00', '0.00'], ['5111', '0.00', '1200.00'], ['5111', '0.00', '5000.00']],
            array_map(fn ($l) => [$l['compte']['code'], $l['debit'], $l['credit']], $remise['ecritures'][0]['lignes']),
        );
        $this->assertSame("Chèque CHQ-A — M. Alaoui — {$recette['code']}", $remise['ecritures'][0]['lignes'][2]['libelle']);
        $this->assertSame(['recus' => '0.00', 'emis' => '0.00'], $this->transit($a['token']));
        $this->assertSame([], $this->aRemettre($a['token'])['data']);

        // Le dépôt du relevé (+6 200) se rapproche de cette ligne unique.
        $releve = $this->withToken($a['token'])->post('/api/v1/compta/rapprochement/import', [
            'compte_id' => $plan['5141'],
            'fichier' => UploadedFile::fake()->createWithContent('releve.csv', "Date,Libelle,Debit,Credit
{$this->jour(1)},Remise cheques,,6200
"),
            'date_fin' => $this->jour(0), 'solde_final' => 6200,
        ])->assertCreated()->json('data.statement.id');
        $this->withToken($a['token'])->postJson("/api/v1/compta/rapprochement/{$releve}/auto")->assertOk()->assertJsonPath('pointees', 1);
        $this->assertSame('0.00', $this->withToken($a['token'])->getJson("/api/v1/compta/rapprochement/{$releve}")->json('data.soldes.ecart'));

        // Remise, la recette ne s'annule plus : le bordereau d'abord.
        $detail = $this->withToken($a['token'])->getJson("/api/v1/tresorerie/operations/{$recette['id']}")->json('data');
        $this->assertSame([$remise['id'], $remise['code']], [$detail['remise']['id'], $detail['remise']['code']]);
        $this->assertFalse($detail['annulable']);
        $this->assertStringContainsString($remise['code'], $detail['raison_non_annulable']);
        $this->withToken($a['token'])->postJson("/api/v1/tresorerie/operations/{$recette['id']}/annuler")
            ->assertUnprocessable()->assertJsonValidationErrors('operation');
    }

    public function test_un_bordereau_annule_rend_aussi_les_recettes_par_cheque(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $principale = $this->principale($a['token'], 'banque');
        $recette = $this->withToken($a['token'])->postJson('/api/v1/tresorerie/operations', [
            'type' => 'recette', 'date' => $this->jour(4), 'montant' => 300, 'mode' => 'cheque', 'categorie' => 'interets_recus',
        ])->assertCreated()->json('data');

        $remise = $this->remettre($a['token'], ['compte_tresorerie_id' => $principale['id'], 'recette_ids' => [$recette['id']]])->assertCreated()->json('data');
        $this->withToken($a['token'])->postJson("/api/v1/tresorerie/operations/{$remise['id']}/annuler", ['date' => $this->jour(0)])->assertOk()
            ->assertJsonPath('data.cheques.0.recette_id', $recette['id'])
            ->assertJsonPath('data.cheques.0.remise_id', null);
        $this->assertSame([$recette['id']], array_column($this->aRemettre($a['token'])['data'], 'recette_id'));

        // Rendue au transit, elle s'annule ; annulée, elle n'est plus à remettre.
        $this->withToken($a['token'])->postJson("/api/v1/tresorerie/operations/{$recette['id']}/annuler", ['date' => $this->jour(0)])->assertOk();
        $this->assertSame([], $this->aRemettre($a['token'])['data']);
        $this->assertSame(['recus' => '0.00', 'emis' => '0.00'], $this->transit($a['token']));
    }

    public function test_les_bordereaux_d_une_entreprise_passent_l_un_apres_l_autre(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $principale = $this->principale($a['token'], 'banque');
        $this->ecriture($a['token'], $this->jour(9), ['5111' => 2500], ['4497' => 2500], 'Reprise chèques en portefeuille');
        $transit = $this->plan($a['token'])['5111'];

        $requetes = [];
        DB::listen(function ($q) use (&$requetes) {
            $requetes[] = strtolower($q->sql);
        });
        $this->remettre($a['token'], ['compte_tresorerie_id' => $principale['id'], 'montant_hors_pieces' => 2500])->assertCreated();

        // Le verrou de 5111 est pris AVANT toute lecture du transit : sans lui,
        // deux bordereaux simultanés remettaient deux fois la même part
        // historique (le verrou des chèques choisis n'en couvre aucun).
        $verrou = collect($requetes)->search(fn ($sql) => str_contains($sql, 'from "comptes"') && str_contains($sql, '"comptes"."id" = ?')
            && (DB::connection()->getDriverName() !== 'pgsql' || str_contains($sql, 'for no key update')));
        $lecture = collect($requetes)->search(fn ($sql) => str_contains($sql, 'from "ecriture_lignes"') && str_contains($sql, 'recus'));
        $this->assertIsInt($verrou, 'verrou du compte 5111');
        $this->assertIsInt($lecture, 'lecture du transit');
        $this->assertLessThan($lecture, $verrou);
        $this->assertGreaterThan(0, $transit);

        // Le second bordereau, lui, voit que la part historique est partie.
        $this->remettre($a['token'], ['compte_tresorerie_id' => $principale['id'], 'montant_hors_pieces' => 2500])
            ->assertUnprocessable()->assertJsonValidationErrors('paiement_ids');
        $this->assertSame('2500.00', $this->soldes($a['token'])['Banque principale']);
    }

    public function test_le_solde_historique_de_5111_se_remet_sans_depasser_ce_qui_n_est_pas_rattache(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $principale = $this->principale($a['token'], 'banque');

        // 2 500 de chèques en portefeuille repris d'un autre logiciel (OD),
        // qu'aucun règlement ne désigne.
        $this->ecriture($a['token'], $this->jour(9), ['5111' => 2500], ['4497' => 2500], 'Reprise chèques en portefeuille');
        $c1 = $this->chequeRecu($a['token'], 1200, $this->jour(5), 'CHQ-1');

        $this->assertSame(
            ['nombre' => 1, 'cheques' => '1200.00', 'transit_recus' => '3700.00', 'historique_non_rattache' => '2500.00', 'cheques_non_couverts' => '0.00'],
            $this->aRemettre($a['token'])['totaux'],
        );

        // La part historique ne prend pas ce que le règlement CHQ-1 réclame.
        $this->remettre($a['token'], ['compte_tresorerie_id' => $principale['id'], 'montant_hors_pieces' => 2600])
            ->assertUnprocessable()->assertJsonValidationErrors('montant_hors_pieces');
        // Ni ce qui n'était pas encore en 5111 à la date de la remise.
        $this->remettre($a['token'], ['compte_tresorerie_id' => $principale['id'], 'montant_hors_pieces' => 100, 'date' => $this->jour(10)])
            ->assertUnprocessable()->assertJsonValidationErrors('paiement_ids');

        $historique = $this->remettre($a['token'], ['compte_tresorerie_id' => $principale['id'], 'montant_hors_pieces' => 1000])
            ->assertCreated()->json('data');
        $this->assertSame(['1000.00', '1000.00', 0, 'Remise de chèques antérieurs sur Banque principale'], [$historique['montant'], $historique['montant_hors_pieces'], $historique['nombre_cheques'], $historique['libelle']]);
        $this->assertSame('Chèques reçus antérieurs (solde du transit 5111)', collect($historique['ecritures'][0]['lignes'])->last()['libelle']);

        $remise = $this->remettre($a['token'], ['compte_tresorerie_id' => $principale['id'], 'paiement_ids' => [$c1], 'montant_hors_pieces' => 1500])
            ->assertCreated()->json('data');
        $this->assertSame(['2700.00', '1500.00', 1], [$remise['montant'], $remise['montant_hors_pieces'], $remise['nombre_cheques']]);

        $this->assertSame(['nombre' => 0, 'cheques' => '0.00', 'transit_recus' => '0.00', 'historique_non_rattache' => '0.00', 'cheques_non_couverts' => '0.00'], $this->aRemettre($a['token'])['totaux']);
        $this->assertSame('3700.00', collect($this->position($a['token'])['comptes'])->firstWhere('libelle', 'Banque principale')['solde']);
    }

    public function test_droits_sur_virements_et_remises(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $principale = $this->principale($a['token'], 'banque');
        $bmce = $this->creerTresorerie($a['token'], ['type' => 'banque', 'libelle' => 'BMCE']);
        $c1 = $this->chequeRecu($a['token'], 120, $this->jour(3), 'CHQ-1');

        $lecture = $this->jetonPourRole($a['tenant_id'], 'lecture');
        $this->withToken($lecture)->getJson('/api/v1/tresorerie/remises/cheques')->assertOk();
        $this->virer($lecture, $principale['id'], $bmce['id'], 10)->assertForbidden();
        $this->remettre($lecture, ['compte_tresorerie_id' => $bmce['id'], 'paiement_ids' => [$c1]])->assertForbidden();

        $commercial = $this->jetonPourRole($a['tenant_id'], 'commercial');
        $this->virer($commercial, $principale['id'], $bmce['id'], 10)->assertForbidden();

        $comptable = $this->jetonPourRole($a['tenant_id'], 'comptable');
        $this->remettre($comptable, ['compte_tresorerie_id' => $bmce['id'], 'paiement_ids' => [$c1]])->assertCreated();
        $this->virer($comptable, $principale['id'], $bmce['id'], 10)->assertCreated();
    }
}
