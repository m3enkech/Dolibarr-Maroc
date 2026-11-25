<?php

namespace Tests\Feature;

use App\Core\Tenancy\Tenant;
use App\Core\Tenancy\TenantContext;
use App\Modules\Tresorerie\Services\ParametresTresorerieService;
use App\Modules\Tresorerie\Services\PrevisionnelService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\MonteTresorerie;
use Tests\TestCase;

/**
 * Prévisionnel sur 13 semaines, chiffré au centime sur un jeu construit :
 * reste dû partiel, avoirs imputés (à échoir d'abord), facture tirée en effet
 * comptée une fois, chèques 5111 reçus et émis, chèques post-datés et remise
 * datée d'avance comptés une fois, soldes d'ouverture des tiers, retards
 * clients exclus puis inclus, dettes en retard en semaine 1, charges et
 * recettes récurrentes, écriture datée d'avance, TVA estimée (mensuelle,
 * trimestrielle, déjà payée, crédit), alerte au seuil, détail égal aux cases,
 * cloisonnement, droits, requêtes en nombre borné, alerte du tableau de bord
 * (périmée par une écriture même pendant son calcul), réglages préservés.
 *
 * Aujourd'hui : mercredi 25 novembre 2026. Semaine 1 : 23-29 novembre ;
 * semaine 13 : 15-21 février 2027.
 */
class TresoreriePrevisionnelTest extends TestCase
{
    use MonteTresorerie, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-25 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function vente(string $token, int $tiersId, float $ht, string $date, ?string $echeance = null, string $type = 'facture'): array
    {
        $piece = $this->withToken($token)->postJson('/api/v1/ventes/documents', [
            'type' => $type, 'tiers_id' => $tiersId, 'date_document' => $date, 'date_echeance' => $echeance,
            'lignes' => [['designation' => 'Prestation', 'quantite' => 1, 'prix_unitaire' => $ht, 'tva_rate' => 20]],
        ])->assertCreated()->json('data');

        return $this->withToken($token)->postJson("/api/v1/ventes/documents/{$piece['id']}/valider")->assertOk()->json('data');
    }

    private function achat(string $token, int $tiersId, float $ht, string $date, ?string $echeance = null): array
    {
        $piece = $this->withToken($token)->postJson('/api/v1/achats/documents', [
            'type' => 'facture', 'tiers_id' => $tiersId, 'date_document' => $date, 'date_echeance' => $echeance,
            'lignes' => [['designation' => 'Fournitures', 'quantite' => 1, 'prix_unitaire' => $ht, 'tva_rate' => 20]],
        ])->assertCreated()->json('data');

        return $this->withToken($token)->postJson("/api/v1/achats/documents/{$piece['id']}/valider")->assertOk()->json('data');
    }

    private function encaisser(string $token, int $documentId, float $montant, string $mode, string $date): void
    {
        $this->withToken($token)->postJson("/api/v1/ventes/documents/{$documentId}/paiements", [
            'montant' => $montant, 'mode' => $mode, 'date_paiement' => $date,
        ])->assertOk();
    }

    private function depense(string $token, array $donnees): array
    {
        return $this->withToken($token)->postJson('/api/v1/tresorerie/operations', $donnees + ['type' => 'depense', 'mode' => 'virement'])
            ->assertCreated()->json('data');
    }

    private function previsionnel(string $token, string $requete = ''): array
    {
        return $this->withToken($token)->getJson('/api/v1/tresorerie/previsionnel'.$requete)->assertOk()->json('data');
    }

    /** @return array<int, array{0: string, 1: string, 2: string}> numéro => [encaissements, décaissements, solde de fin] */
    private function resume(array $previsionnel): array
    {
        return collect($previsionnel['semaines'])
            ->mapWithKeys(fn ($s) => [$s['numero'] => [$s['encaissements']['total'], $s['decaissements']['total'], $s['solde_fin']]])
            ->all();
    }

    private function tiers(string $token, string $nom, array $champs = []): int
    {
        return $this->withToken($token)->postJson('/api/v1/tiers', ['name' => $nom] + $champs)->assertCreated()->json('data.id');
    }

    /**
     * Le jeu de données du prévisionnel (TVA coupée : elle a son propre test).
     *
     * @return array<string, mixed>
     */
    private function monterJeu(string $token): array
    {
        $this->withToken($token)->putJson('/api/v1/parametres', ['features' => ['effets' => true]])->assertOk();
        $this->withToken($token)->putJson('/api/v1/tresorerie/parametres', ['tva_previsionnel' => false])->assertOk();

        // Départ : 50 000 apportés, 200 encaissés, 3 500 de loyer d'octobre payés.
        $this->ecriture($token, '2026-11-01', ['5141' => 50000], ['1111' => 50000], 'Apport');

        // F1 : 1 200, échue le 10/12, réglée 200 → reste 1 000 en semaine 3.
        $f1 = $this->vente($token, $this->tiers($token, 'Client A'), 1000, '2026-11-20', '2026-12-10');
        $this->encaisser($token, $f1['id'], 200, 'virement', '2026-11-21');
        // F2 : 2 400 échue le 31/10 → en retard.
        $this->vente($token, $this->tiers($token, 'Client B'), 2000, '2026-10-01', '2026-10-31');
        // F3 : client à 30 jours, sans échéance → 25/12 ; un avoir libre de
        // 600 du même client s'y impute → 600 en semaine 5.
        $clientC = $this->tiers($token, 'Client C', ['delai_paiement_jours' => 30]);
        $this->vente($token, $clientC, 1000, '2026-11-25');
        $this->vente($token, $clientC, 500, '2026-11-25', null, 'avoir');
        // F4 : tirée en effet à recevoir au 15/01 → l'effet seul compte (semaine 8).
        $f4 = $this->vente($token, $this->tiers($token, 'Client D'), 1000, '2026-11-02', '2026-12-31');
        $this->withToken($token)->postJson('/api/v1/effets', ['type' => 'recevoir', 'facture_id' => $f4['id'], 'date_echeance' => '2027-01-15'])->assertCreated();
        // F5 : réglée par chèque, pas encore remis → 600 en 5111, semaine 1.
        $f5 = $this->vente($token, $this->tiers($token, 'Client E'), 500, '2026-11-24');
        $this->encaisser($token, $f5['id'], 600, 'cheque', '2026-11-24');
        // F6 et F7 du même client ; l'avoir tiré de F7 s'impute sur F7, sa
        // source, et non sur F6 dont l'échéance vient avant.
        $clientG = $this->tiers($token, 'Client G');
        $this->vente($token, $clientG, 1000, '2026-11-02', '2026-11-30');
        $f7 = $this->vente($token, $clientG, 1000, '2026-11-03', '2027-01-20');
        $avoir = $this->withToken($token)->postJson("/api/v1/ventes/documents/{$f7['id']}/transformer", ['type' => 'avoir'])->assertSuccessful()->json('data');
        $this->withToken($token)->postJson("/api/v1/ventes/documents/{$avoir['id']}/valider")->assertOk();
        // Un avoir sans facture ouverte : rien où l'imputer.
        $this->vente($token, $this->tiers($token, 'Client H'), 250, '2026-11-10', null, 'avoir');

        // Fournisseurs : FA1 en retard (semaine 1), FA2 au-delà, FA3 en effet à payer au 15/12.
        $fournisseur = $this->fournisseur($token, 'Grossiste');
        $this->achat($token, $fournisseur, 1000, '2026-10-15', '2026-11-15');
        $this->achat($token, $fournisseur, 500, '2026-11-25', '2027-03-10');
        $fa3 = $this->achat($token, $fournisseur, 2000, '2026-11-05', '2026-12-05');
        $this->withToken($token)->postJson('/api/v1/effets', ['type' => 'payer', 'facture_id' => $fa3['id'], 'date_echeance' => '2026-12-15'])->assertCreated();

        // Un chèque émis avant le 24/11/2026, crédité en 5111 (ancienne règle).
        $this->ecriture($token, '2026-11-10', ['4411' => 1000], ['5111' => 1000], 'Chèque émis au fournisseur');

        // Loyer payé : 3 500 le 5 ; octobre réglé, novembre en retard.
        $loyer = $this->withToken($token)->postJson('/api/v1/tresorerie/charges', [
            'type' => 'depense', 'libelle' => 'Loyer', 'categorie' => 'loyer', 'montant' => 3500, 'mode' => 'virement',
            'periodicite' => 'mensuelle', 'jour_echeance' => 5, 'date_debut' => '2026-10-01',
        ])->assertCreated()->json('data');
        $this->withToken($token)->postJson("/api/v1/tresorerie/charges/{$loyer['id']}/echeances/2026-10/payer", ['date' => '2026-10-05'])->assertCreated();
        // Loyer perçu : 1 000 le 1er ; novembre pas encore reçu (une créance en retard).
        $this->withToken($token)->postJson('/api/v1/tresorerie/charges', [
            'type' => 'recette', 'libelle' => 'Loyer perçu', 'categorie' => 'produits_divers', 'montant' => 1000, 'mode' => 'virement',
            'periodicite' => 'mensuelle', 'jour_echeance' => 1, 'date_debut' => '2026-11-01',
        ])->assertCreated();

        // Une dépense saisie d'avance, datée du 20/12 (semaine 4).
        $this->depense($token, ['date' => '2026-12-20', 'montant' => 500, 'categorie' => 'publicite', 'libelle' => 'Salon']);

        return ['loyer' => $loyer];
    }

    public function test_previsionnel_chiffre_sans_double_compte(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $this->monterJeu($a['token']);
        $p = $this->previsionnel($a['token']);

        $this->assertSame('2026-11-25', $p['aujourdhui']);
        $this->assertSame(['date' => '2026-11-25', 'banques' => '46700.00', 'caisses' => '0.00', 'solde' => '46700.00'], $p['depart']);
        $this->assertSame(['2026-11-23', '2026-11-29'], [$p['semaines'][0]['debut'], $p['semaines'][0]['fin']]);
        $this->assertSame(['2027-02-15', '2027-02-21'], [$p['semaines'][12]['debut'], $p['semaines'][12]['fin']]);
        $this->assertSame('exclure', $p['parametres']['retards_clients']);

        // Semaine 1 : le chèque reçu à remettre ; les dettes en retard
        // (fournisseur, loyer de novembre) et le chèque émis en 5111.
        $s1 = $p['semaines'][0];
        $this->assertSame('46700.00', $s1['solde_debut']);
        $this->assertSame(['clients' => '0.00', 'effets' => '0.00', 'cheques' => '600.00', 'recurrentes' => '0.00', 'comptabilise' => '0.00', 'total' => '600.00'], $s1['encaissements']);
        $this->assertSame(['fournisseurs' => '1200.00', 'effets' => '0.00', 'cheques' => '1000.00', 'charges' => '3500.00', 'tva' => '0.00', 'comptabilise' => '0.00', 'total' => '5700.00'], $s1['decaissements']);

        $this->assertSame([
            1 => ['600.00', '5700.00', '41600.00'],
            2 => ['2200.00', '3500.00', '40300.00'],   // F6 1 200 + loyer perçu 1 000 ; loyer 3 500
            3 => ['1000.00', '0.00', '41300.00'],      // reste de F1
            4 => ['0.00', '2900.00', '38400.00'],      // effet à payer 2 400 + dépense datée 500
            5 => ['600.00', '0.00', '39000.00'],       // F3 après avoir
            6 => ['1000.00', '0.00', '40000.00'],      // loyer perçu de janvier
            7 => ['0.00', '3500.00', '36500.00'],      // loyer de janvier
            8 => ['1200.00', '0.00', '37700.00'],      // effet à recevoir (F4 ne compte pas)
            9 => ['0.00', '0.00', '37700.00'],         // F7 soldée par son avoir
            10 => ['0.00', '0.00', '37700.00'],
            11 => ['1000.00', '3500.00', '35200.00'],
            12 => ['0.00', '0.00', '35200.00'],
            13 => ['0.00', '0.00', '35200.00'],
        ], $this->resume($p));
        $this->assertSame('2200.00', $p['semaines'][1]['encaissements']['total']);
        $this->assertSame(['1200.00', '1000.00'], [$p['semaines'][1]['encaissements']['clients'], $p['semaines'][1]['encaissements']['recurrentes']]);
        $this->assertSame(['2400.00', '500.00'], [$p['semaines'][3]['decaissements']['effets'], $p['semaines'][3]['decaissements']['comptabilise']]);

        // Au-delà, pour information : FA2 (10/03/2027).
        $this->assertSame(['2027-02-22', '600.00', '0.00'], [$p['au_dela']['debut'], $p['au_dela']['decaissements']['fournisseurs'], $p['au_dela']['encaissements']['total']]);

        // Les retards : créances à part, exclues ; dettes incluses.
        $this->assertSame(['montant' => '2400.00', 'nombre' => 1], $p['en_retard']['encaissements']['clients']);
        $this->assertSame(['montant' => '1000.00', 'nombre' => 1], $p['en_retard']['encaissements']['recurrentes']);
        $this->assertSame(['3400.00', false], [$p['en_retard']['encaissements']['total'], $p['en_retard']['encaissements']['inclus']]);
        $this->assertSame(['montant' => '1200.00', 'nombre' => 1], $p['en_retard']['decaissements']['fournisseurs']);
        $this->assertSame(['montant' => '3500.00', 'nombre' => 1], $p['en_retard']['decaissements']['charges']);
        $this->assertSame(['4700.00', true], [$p['en_retard']['decaissements']['total'], $p['en_retard']['decaissements']['inclus']]);

        // L'avoir du client H, sans facture ouverte, n'est pas projeté.
        $this->assertSame(['montant' => '300.00', 'nombre' => 1], $p['informations']['avoirs_non_imputes']);
        $this->assertNull($p['alerte']);

        // Retards clients inclus : en semaine 1, et tout le solde suit.
        $inclus = $this->previsionnel($a['token'], '?retards_clients=inclure');
        $this->assertSame(['2400.00', '1000.00', '4000.00', '45000.00'], [
            $inclus['semaines'][0]['encaissements']['clients'], $inclus['semaines'][0]['encaissements']['recurrentes'],
            $inclus['semaines'][0]['encaissements']['total'], $inclus['semaines'][0]['solde_fin'],
        ]);
        $this->assertSame('38600.00', $inclus['semaines'][12]['solde_fin']);
        $this->assertTrue($inclus['en_retard']['encaissements']['inclus']);
    }

    public function test_le_detail_retombe_sur_chaque_case(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $this->monterJeu($a['token']);
        $p = $this->previsionnel($a['token']);
        $detail = fn (string $semaine, string $rubrique, string $plus = '') => $this->withToken($a['token'])
            ->getJson("/api/v1/tresorerie/previsionnel/detail?semaine={$semaine}&rubrique={$rubrique}{$plus}")->assertOk()->json('data');

        $verifiees = 0;
        foreach ([...$p['semaines'], ['debut' => 'au_dela'] + $p['au_dela']] as $case) {
            foreach (PrevisionnelService::RUBRIQUES as $sens => $rubriques) {
                foreach ($rubriques as $rubrique) {
                    if ($case[$sens][$rubrique] === '0.00' && $verifiees % 7 !== 0) {
                        $verifiees++;

                        continue; // quelques cases vides suffisent
                    }

                    $d = $detail($case['debut'], "{$sens}.{$rubrique}");
                    $this->assertSame($case[$sens][$rubrique], $d['total'], "{$case['debut']} {$sens}.{$rubrique}");
                    $this->assertSame($d['total'], number_format(array_sum(array_map('floatval', array_column($d['lignes'], 'montant'))), 2, '.', ''));
                    $verifiees++;
                }
            }
        }

        // F3 : TTC 1 200, avoir de 600 imputé, attendue le 25/12 (délai du client).
        $f3 = $detail('2026-12-21', 'encaissements.clients')['lignes'][0];
        $this->assertSame(['facture_vente', '600.00', '2026-12-25', '2026-12-25', false], [$f3['type'], $f3['montant'], $f3['echeance_origine'], $f3['date_prevue'], $f3['en_retard']]);
        $this->assertSame(['total_ttc' => '1200.00', 'regle' => '0.00', 'effets' => '0.00', 'avoirs_imputes' => '600.00'], $f3['calcul']);
        $this->assertSame('Client C', $f3['tiers']['name']);
        $this->assertSame('vente', $f3['lien']['type']);

        // F1 : reste après le règlement partiel.
        $f1 = $detail('2026-12-07', 'encaissements.clients')['lignes'][0];
        $this->assertSame(['1000.00', '200.00'], [$f1['montant'], $f1['calcul']['regle']]);

        // Les retards : F2, exclue par défaut, au détail « en_retard ».
        $retard = $detail('en_retard', 'encaissements.clients');
        $this->assertSame(['2400.00', '2026-10-31', '2026-11-25', true], [$retard['total'], $retard['lignes'][0]['echeance_origine'], $retard['lignes'][0]['date_prevue'], $retard['lignes'][0]['en_retard']]);
        $this->assertSame('0.00', $detail('2026-11-23', 'encaissements.clients')['total']);
        $this->assertSame('2400.00', $detail('2026-11-23', 'encaissements.clients', '&retards_clients=inclure')['total']);

        // Le loyer de novembre, en retard, en semaine 1 ; lien vers sa charge et sa période.
        $loyer = $detail('2026-11-23', 'decaissements.charges')['lignes'][0];
        $this->assertSame(['echeance_charge', 'Loyer — novembre 2026', '2026-11-05', true], [$loyer['type'], $loyer['libelle'], $loyer['echeance_origine'], $loyer['en_retard']]);
        $this->assertSame('2026-11', $loyer['lien']['periode']);

        // L'effet à recevoir, pas la facture qu'il couvre.
        $effet = $detail('2027-01-11', 'encaissements.effets')['lignes'][0];
        $this->assertSame(['effet_a_recevoir', 'effet', '1200.00'], [$effet['type'], $effet['lien']['type'], $effet['montant']]);
        $this->assertStringStartsWith('EFR-', $effet['code']);

        // Chèques : celui de F5, à remettre ; l'émis en 5111.
        $this->assertSame('cheque_recu', $detail('2026-11-23', 'encaissements.cheques')['lignes'][0]['type']);
        $this->assertSame('cheques_emis_5111', $detail('2026-11-23', 'decaissements.cheques')['lignes'][0]['type']);
        // La dépense datée d'avance : l'opération.
        $this->assertSame('operation', $detail('2026-12-14', 'decaissements.comptabilise')['lignes'][0]['lien']['type']);

        // Paramètres refusés.
        $this->withToken($a['token'])->getJson('/api/v1/tresorerie/previsionnel/detail?semaine=2026-11-24&rubrique=encaissements.clients')->assertUnprocessable()->assertJsonValidationErrors('semaine');
        $this->withToken($a['token'])->getJson('/api/v1/tresorerie/previsionnel/detail?semaine=2026-11-23&rubrique=encaissements.tva')->assertUnprocessable()->assertJsonValidationErrors('rubrique');
        $this->withToken($a['token'])->getJson('/api/v1/tresorerie/previsionnel?retards_clients=peut-etre')->assertUnprocessable();
    }

    public function test_payer_ignorer_ou_payer_d_avance_une_echeance_deplace_le_previsionnel(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $jeu = $this->monterJeu($a['token']);
        $url = "/api/v1/tresorerie/charges/{$jeu['loyer']['id']}/echeances";

        // Payer novembre aujourd'hui : il sort de la semaine 1 (dette) et de la banque (départ).
        $this->withToken($a['token'])->postJson("{$url}/2026-11/payer")->assertCreated();
        $p = $this->previsionnel($a['token']);
        $this->assertSame(['43200.00', '0.00', '41600.00'], [$p['depart']['solde'], $p['semaines'][0]['decaissements']['charges'], $p['semaines'][0]['solde_fin']]);

        // Ignorer décembre : la semaine 2 ne le porte plus.
        $this->withToken($a['token'])->postJson("{$url}/2026-12/ignorer", ['motif' => 'Franchise'])->assertCreated();
        $this->assertSame('0.00', $this->previsionnel($a['token'])['semaines'][1]['decaissements']['charges']);

        // Payer janvier d'avance, daté du 05/01 : l'échéance est payée, mais
        // l'argent sort bien le 5 janvier (écriture datée d'avance).
        $this->withToken($a['token'])->postJson("{$url}/2027-01/payer", ['date' => '2027-01-05'])->assertCreated();
        $s7 = $this->previsionnel($a['token'])['semaines'][6]['decaissements'];
        $this->assertSame(['0.00', '3500.00', '3500.00'], [$s7['charges'], $s7['comptabilise'], $s7['total']]);
    }

    public function test_alerte_au_seuil_et_tableau_de_bord(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $this->monterJeu($a['token']);

        $this->assertSame(['seuil_alerte' => '0.00', 'tva_previsionnel' => false, 'tva_periodicite' => 'mensuelle'],
            $this->withToken($a['token'])->getJson('/api/v1/tresorerie/parametres')->assertOk()->json('data'));

        // Seuil à 40 000 : la semaine 4 (38 400) est la première en dessous.
        $this->withToken($a['token'])->putJson('/api/v1/tresorerie/parametres', ['seuil_alerte' => 40000])->assertOk()->assertJsonPath('data.seuil_alerte', '40000.00');
        $this->assertSame(['semaine' => 4, 'debut' => '2026-12-14', 'fin' => '2026-12-20', 'solde_fin' => '38400.00', 'seuil' => '40000.00'],
            $this->previsionnel($a['token'])['alerte']);
        // Strictement sous le seuil : 41 600 n'alerte pas à 41 600.
        $this->withToken($a['token'])->putJson('/api/v1/tresorerie/parametres', ['seuil_alerte' => 41600])->assertOk();
        $this->assertSame(2, $this->previsionnel($a['token'])['alerte']['semaine']);

        // Le tableau de bord le dit à qui lit la compta.
        $alerte = $this->withToken($a['token'])->getJson('/api/v1/dashboard')->assertOk()->json('data.alertes.decouvert_prevu');
        $this->assertSame(['semaine' => 2, 'debut' => '2026-11-30', 'solde' => '40300.00', 'seuil' => '41600.00'], $alerte);

        // Un seuil négatif (découvert autorisé) : plus d'alerte — le changement
        // de paramètre efface l'alerte gardée.
        $this->withToken($a['token'])->putJson('/api/v1/tresorerie/parametres', ['seuil_alerte' => '-5000.50'])->assertOk()->assertJsonPath('data.seuil_alerte', '-5000.50');
        $this->assertNull($this->withToken($a['token'])->getJson('/api/v1/dashboard')->json('data.alertes.decouvert_prevu'));

        // Une écriture aussi : 50 000 de dépense, et l'alerte revient.
        $this->depense($a['token'], ['date' => '2026-11-25', 'montant' => 50000, 'categorie' => 'honoraires']);
        $this->assertSame(1, $this->withToken($a['token'])->getJson('/api/v1/dashboard')->json('data.alertes.decouvert_prevu.semaine'));

        // Gardée : un second affichage ne relit pas les sources.
        $tenant = Tenant::find($a['tenant_id']);
        $requetes = app(TenantContext::class)->runAs($tenant, function () {
            $n = 0;
            DB::listen(function () use (&$n) {
                $n++;
            });
            app(PrevisionnelService::class)->alerteDuTableauDeBord();

            return $n;
        });
        $this->assertLessThanOrEqual(1, $requetes);

        // Le commercial (sans compta) n'a pas l'alerte.
        $commercial = $this->jetonPourRole($a['tenant_id'], 'commercial');
        $this->assertArrayNotHasKey('decouvert_prevu', $this->withToken($commercial)->getJson('/api/v1/dashboard')->assertOk()->json('data.alertes'));

        // Forme des paramètres.
        $this->withToken($a['token'])->putJson('/api/v1/tresorerie/parametres', ['tva_periodicite' => 'annuelle'])->assertUnprocessable()->assertJsonValidationErrors('tva_periodicite');
        $this->withToken($a['token'])->putJson('/api/v1/tresorerie/parametres', ['seuil_alerte' => '12.345'])->assertUnprocessable()->assertJsonValidationErrors('seuil_alerte');
    }

    public function test_tva_estimee_mensuelle_deja_payee_et_reglements_exclus(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $client = $this->tiers($a['token'], 'Client');
        $fournisseur = $this->fournisseur($a['token'], 'Fournisseur');

        // Septembre : 1 000 collectés, payés le 20/10 (dépense « TVA due »).
        $this->vente($a['token'], $client, 5000, '2026-09-10', '2026-09-10');
        $this->ecriture($a['token'], '2026-10-15', ['4455' => 1000], ['4456' => 1000], 'Liquidation TVA septembre');
        $paiementTva = $this->depense($a['token'], ['date' => '2026-10-20', 'montant' => 1000, 'categorie' => 'tva_due']);
        // Octobre : 2 000 collectés − 800 déductibles = 1 200, dus le 30/11.
        $this->vente($a['token'], $client, 10000, '2026-10-10', '2026-10-10');
        $this->achat($a['token'], $fournisseur, 4000, '2026-10-12', '2026-10-12');
        // Novembre : 200 collectés − 100 déductibles (dépense téléphone TTC 600) = 100, dus le 31/12.
        $this->vente($a['token'], $client, 1000, '2026-11-05', '2026-11-05');
        $this->depense($a['token'], ['date' => '2026-11-06', 'montant' => 600, 'taux_tva' => 20, 'categorie' => 'telecom']);

        $p = $this->previsionnel($a['token']);
        $tva = $p['tva'];
        $this->assertTrue($tva['estimation']);
        $this->assertSame(['mensuelle', '2026-10-20'], [$tva['periodicite'], $tva['dernier_paiement']]);
        $this->assertStringContainsString('dernier jour du mois qui suit la période', $tva['methode']);
        $periodes = collect($tva['periodes'])->keyBy('periode');
        $this->assertSame(['2025-10', '2026-12'], [$periodes->keys()->first(), $periodes->keys()->last()]);

        $this->assertSame(['1000.00', '0.00', '1000.00', true, false], [
            $periodes['2026-09']['collectee'], $periodes['2026-09']['deductible'], $periodes['2026-09']['a_payer'], $periodes['2026-09']['payee'], $periodes['2026-09']['en_retard'],
        ]);
        // La liquidation du 15/10 (4455 → 4456) n'est pas de la TVA d'octobre.
        $this->assertSame(['2000.00', '800.00', '1200.00', '1200.00', '2026-11-30', false], [
            $periodes['2026-10']['collectee'], $periodes['2026-10']['deductible'], $periodes['2026-10']['net'], $periodes['2026-10']['a_payer'],
            $periodes['2026-10']['echeance'], $periodes['2026-10']['payee'],
        ]);
        $this->assertSame(['100.00', '2026-12-31', false], [$periodes['2026-11']['a_payer'], $periodes['2026-11']['echeance'], $periodes['2026-11']['close']]);

        // Octobre en semaine 2 (30/11), novembre en semaine 6 (31/12), septembre nulle part.
        $this->assertSame('1200.00', $p['semaines'][1]['decaissements']['tva']);
        $this->assertSame('100.00', $p['semaines'][5]['decaissements']['tva']);
        $this->assertEqualsWithDelta(1300, array_sum(array_map(fn ($s) => (float) $s['decaissements']['tva'], $p['semaines'])), 0.001);
        $ligne = $this->withToken($a['token'])->getJson('/api/v1/tresorerie/previsionnel/detail?semaine=2026-11-30&rubrique=decaissements.tva')->json('data.lignes.0');
        $this->assertSame(['tva', '2026-10', true, '1200.00'], [$ligne['type'], $ligne['code'], $ligne['estimation'], $ligne['montant']]);

        // Le paiement annulé : septembre redevient dû, en retard (31/10), en semaine 1.
        $this->withToken($a['token'])->postJson("/api/v1/tresorerie/operations/{$paiementTva['id']}/annuler")->assertOk();
        $apres = $this->previsionnel($a['token']);
        $this->assertNull($apres['tva']['dernier_paiement']);
        $this->assertSame('1000.00', $apres['semaines'][0]['decaissements']['tva']);
        $this->assertSame(['montant' => '1000.00', 'nombre' => 1], $apres['en_retard']['decaissements']['tva']);

        // TVA coupée : plus rien.
        $this->withToken($a['token'])->putJson('/api/v1/tresorerie/parametres', ['tva_previsionnel' => false])->assertOk();
        $coupee = $this->previsionnel($a['token']);
        $this->assertSame([false, []], [$coupee['tva']['actif'], $coupee['tva']['periodes']]);
        $this->assertSame('0.00', $coupee['semaines'][0]['decaissements']['tva']);
    }

    public function test_tva_trimestrielle_et_credit_reporte(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $this->withToken($a['token'])->putJson('/api/v1/tresorerie/parametres', ['tva_periodicite' => 'trimestrielle'])->assertOk();
        $client = $this->tiers($a['token'], 'Client');
        $fournisseur = $this->fournisseur($a['token'], 'Fournisseur');

        // 3e trimestre : 1 000 collectés, 2 000 déductibles → crédit de 1 000.
        $this->achat($a['token'], $fournisseur, 10000, '2026-08-10', '2026-08-10');
        $this->vente($a['token'], $client, 5000, '2026-08-15', '2026-08-15');
        // 4e trimestre : 2 000 collectés, moins le crédit → 1 000 dus le 31/01/2027.
        $this->vente($a['token'], $client, 10000, '2026-10-10', '2026-10-10');

        $tva = $this->previsionnel($a['token'])['tva'];
        $periodes = collect($tva['periodes'])->keyBy('periode');
        $this->assertSame(['2025-T4', '2026-T1', '2026-T2', '2026-T3', '2026-T4'], $periodes->keys()->all());
        $this->assertSame(['-1000.00', '0.00', '2026-10-31'], [$periodes['2026-T3']['net'], $periodes['2026-T3']['a_payer'], $periodes['2026-T3']['echeance']]);
        $this->assertSame(['2000.00', '1000.00', '1000.00', '2027-01-31'], [$periodes['2026-T4']['net'], $periodes['2026-T4']['credit_impute'], $periodes['2026-T4']['a_payer'], $periodes['2026-T4']['echeance']]);
        $this->assertSame('4e trimestre 2026', $periodes['2026-T4']['libelle']);
        $this->assertSame('0.00', $tva['credit_reporte']);
        // Semaine 10 : du 25 au 31 janvier.
        $this->assertSame('1000.00', $this->previsionnel($a['token'])['semaines'][9]['decaissements']['tva']);

        // Plus d'achats que de ventes au 4e trimestre : le crédit reste à reporter.
        $this->achat($a['token'], $fournisseur, 20000, '2026-11-02', '2026-11-02');
        $tva = $this->previsionnel($a['token'])['tva'];
        $this->assertSame(['0.00', '3000.00'], [collect($tva['periodes'])->keyBy('periode')['2026-T4']['a_payer'], $tva['credit_reporte']]);
    }

    /**
     * Chaque chèque compte une fois : un chèque post-daté (règlement ou
     * recette récurrente) à sa date, un chèque remis par un bordereau daté
     * d'avance à la date de la remise — et plus en semaine 1.
     */
    public function test_cheques_post_dates_et_remise_datee_d_avance_comptes_une_seule_fois(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $t = $a['token'];
        $this->withToken($t)->putJson('/api/v1/tresorerie/parametres', ['tva_previsionnel' => false])->assertOk();
        $this->ecriture($t, '2026-11-01', ['5141' => 10000], ['1111' => 10000], 'Apport');
        $entrees = fn (array $p) => array_sum(array_map(fn ($s) => (float) $s['encaissements']['total'], $p['semaines']));
        $ajustements = fn (array $p) => collect($p['semaines'])->flatMap(fn ($s) => $this->withToken($t)
            ->getJson("/api/v1/tresorerie/previsionnel/detail?semaine={$s['debut']}&rubrique=encaissements.cheques")->json('data.lignes'))
            ->where('type', 'transit_5111')->count();

        // Reçu hier, en 5111 : en semaine 1.
        $f1 = $this->vente($t, $this->tiers($t, 'Client A'), 1000, '2026-11-20', '2026-11-24');
        $paiement = $this->withToken($t)->postJson("/api/v1/ventes/documents/{$f1['id']}/paiements", [
            'montant' => 1200, 'mode' => 'cheque', 'date_paiement' => '2026-11-24',
        ])->assertOk()->json('data.paiements.0.id');
        $avant = $this->previsionnel($t);
        $this->assertSame(['1200.00', '11200.00'], [$avant['semaines'][0]['encaissements']['cheques'], $avant['semaines'][12]['solde_fin']]);

        // Remis par un bordereau daté du 01/12 : compté à la remise (semaine 2), plus en semaine 1.
        $this->withToken($t)->postJson('/api/v1/tresorerie/remises', [
            'compte_tresorerie_id' => $this->principale($t, 'banque')['id'], 'date' => '2026-12-01', 'paiement_ids' => [$paiement],
        ])->assertCreated();
        $apres = $this->previsionnel($t);
        $this->assertSame(['0.00', '1200.00'], [$apres['semaines'][0]['encaissements']['cheques'], $apres['semaines'][1]['encaissements']['comptabilise']]);
        $this->assertEqualsWithDelta(1200, $entrees($apres), 0.001);
        $this->assertSame('11200.00', $apres['semaines'][12]['solde_fin']);
        $this->assertSame(0, $ajustements($apres));

        // Un chèque post-daté du 15/12 règle une facture : elle ne compte plus,
        // le chèque compte à sa date (semaine 4).
        $f2 = $this->vente($t, $this->tiers($t, 'Client B'), 1000, '2026-11-20', '2026-12-15');
        $this->encaisser($t, $f2['id'], 1200, 'cheque', '2026-12-15');
        $p = $this->previsionnel($t);
        $this->assertSame(['0.00', '1200.00', '0.00'], [
            $p['semaines'][3]['encaissements']['clients'], $p['semaines'][3]['encaissements']['cheques'], $p['semaines'][0]['encaissements']['cheques'],
        ]);
        $ligne = $this->withToken($t)->getJson('/api/v1/tresorerie/previsionnel/detail?semaine=2026-12-14&rubrique=encaissements.cheques')->json('data.lignes.0');
        $this->assertSame(['cheque_recu', '2026-12-15', '2026-12-15', false, '1200.00'], [$ligne['type'], $ligne['echeance_origine'], $ligne['date_prevue'], $ligne['en_retard'], $ligne['montant']]);
        $this->assertSame('12400.00', $p['semaines'][12]['solde_fin']);

        // Une recette trimestrielle encaissée par un chèque daté du 31/12 :
        // l'échéance est payée, le chèque compte à sa date (semaine 6).
        $recette = $this->withToken($t)->postJson('/api/v1/tresorerie/charges', [
            'type' => 'recette', 'libelle' => 'Sous-location', 'categorie' => 'produits_divers', 'montant' => 6000, 'mode' => 'cheque',
            'periodicite' => 'trimestrielle', 'jour_echeance' => 31, 'date_debut' => '2026-12-01',
        ])->assertCreated()->json('data');
        $this->assertSame('6000.00', $this->previsionnel($t)['semaines'][5]['encaissements']['recurrentes']);
        $this->withToken($t)->postJson("/api/v1/tresorerie/charges/{$recette['id']}/echeances/2026-T4/payer", ['date' => '2026-12-31'])->assertCreated();
        $p = $this->previsionnel($t);
        $this->assertSame(['0.00', '6000.00'], [$p['semaines'][5]['encaissements']['recurrentes'], $p['semaines'][5]['encaissements']['cheques']]);
        $this->assertEqualsWithDelta(8400, $entrees($p), 0.001);
        $this->assertSame('18400.00', $p['semaines'][12]['solde_fin']);
        $this->assertSame(0, $ajustements($p));
    }

    /**
     * Un avoir libre s'impute sur ce qu'on attend avant ce qui est échu : une
     * facture en retard qui apparaît ne fait pas MONTER le solde projeté.
     */
    public function test_un_avoir_libre_s_impute_d_abord_sur_les_factures_a_echoir(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $t = $a['token'];
        $this->withToken($t)->putJson('/api/v1/tresorerie/parametres', ['tva_previsionnel' => false])->assertOk();
        $client = $this->tiers($t, 'Client C1');

        // B (1 200, au 15/12) moins un avoir libre de 600 : 600 en semaine 4.
        $this->vente($t, $client, 1000, '2026-11-20', '2026-12-15');
        $this->vente($t, $client, 500, '2026-11-20', null, 'avoir');
        $this->assertSame('600.00', $this->previsionnel($t)['semaines'][3]['encaissements']['clients']);

        // A, échue le 01/10 : à part, en retard ; l'avoir reste sur B.
        $this->vente($t, $client, 1000, '2026-09-01', '2026-10-01');
        $p = $this->previsionnel($t);
        $this->assertSame('600.00', $p['semaines'][3]['encaissements']['clients']);
        $this->assertSame(['montant' => '1200.00', 'nombre' => 1], $p['en_retard']['encaissements']['clients']);
        $this->assertSame('600.00', $p['semaines'][12]['solde_fin']);

        // Les retards comptés : 1 800 en tout.
        $inclus = $this->previsionnel($t, '?retards_clients=inclure');
        $this->assertSame(['1200.00', '600.00', '1800.00'], [
            $inclus['semaines'][0]['encaissements']['clients'], $inclus['semaines'][3]['encaissements']['clients'], $inclus['semaines'][12]['solde_fin'],
        ]);
    }

    /**
     * Un solde d'ouverture saisi sur la fiche d'un tiers, sans facture : la
     * dette fournisseur tombe en semaine 1, pour ce qu'il en reste dû ; la
     * créance d'un client est en retard, exclue par défaut.
     */
    public function test_soldes_d_ouverture_des_tiers_sans_facture(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $b = $this->entreprise('Bahia', 'b@bahia.ma');
        $t = $a['token'];
        $this->withToken($t)->putJson('/api/v1/tresorerie/parametres', ['tva_previsionnel' => false])->assertOk();
        $this->ecriture($t, '2026-11-01', ['5141' => 100000], ['1111' => 100000], 'Apport');

        $grossiste = $this->fournisseur($t, 'Grossiste');
        $this->withToken($t)->postJson("/api/v1/tiers/{$grossiste}/solde-ouverture", [
            'montant' => 50000, 'sens' => 'credit', 'compte' => 'fournisseur', 'date' => '2026-10-31',
        ])->assertCreated();
        $p = $this->previsionnel($t);
        $this->assertSame('50000.00', $p['semaines'][0]['decaissements']['fournisseurs']);
        $this->assertSame(['montant' => '50000.00', 'nombre' => 1], $p['en_retard']['decaissements']['fournisseurs']);
        $this->assertSame('50000.00', $p['semaines'][12]['solde_fin']);
        $ligne = $this->withToken($t)->getJson('/api/v1/tresorerie/previsionnel/detail?semaine=en_retard&rubrique=decaissements.fournisseurs')->json('data.lignes.0');
        $this->assertSame(['solde_ouverture', ['type' => 'tiers', 'id' => $grossiste], '2026-10-31', true, 'Grossiste'], [
            $ligne['type'], $ligne['lien'], $ligne['echeance_origine'], $ligne['en_retard'], $ligne['tiers']['name'],
        ]);

        // Une facture du même fournisseur compte à part : l'ouverture ne bouge pas.
        $this->achat($t, $grossiste, 1000, '2026-11-20', '2026-12-20');
        $p = $this->previsionnel($t);
        $this->assertSame(['50000.00', '1200.00'], [$p['semaines'][0]['decaissements']['fournisseurs'], $p['semaines'][3]['decaissements']['fournisseurs']]);

        // 20 000 réglés par une OD sur le compte du fournisseur : il en reste 30 000.
        $plan = $this->plan($t);
        $this->withToken($t)->postJson('/api/v1/compta/ecritures', [
            'date_ecriture' => '2026-11-24', 'libelle' => 'Règlement du solde repris', 'lignes' => [
                ['compte_id' => $plan['4411'], 'tiers_id' => $grossiste, 'debit' => 20000, 'credit' => 0],
                ['compte_id' => $plan['5141'], 'debit' => 0, 'credit' => 20000],
            ],
        ])->assertCreated();
        $p = $this->previsionnel($t);
        $this->assertSame(['80000.00', '30000.00', '1200.00'], [$p['depart']['solde'], $p['semaines'][0]['decaissements']['fournisseurs'], $p['semaines'][3]['decaissements']['fournisseurs']]);

        // La créance d'ouverture d'un client : en retard, hors solde sauf demande.
        $client = $this->tiers($t, 'Client ancien');
        $this->withToken($t)->postJson("/api/v1/tiers/{$client}/solde-ouverture", [
            'montant' => 5000, 'sens' => 'debit', 'date' => '2026-10-31',
        ])->assertCreated();
        $p = $this->previsionnel($t);
        $this->assertSame(['0.00', ['montant' => '5000.00', 'nombre' => 1]], [$p['semaines'][0]['encaissements']['clients'], $p['en_retard']['encaissements']['clients']]);
        $this->assertSame('5000.00', $this->previsionnel($t, '?retards_clients=inclure')['semaines'][0]['encaissements']['clients']);

        // Une autre entreprise n'en voit rien.
        $pb = $this->previsionnel($b['token']);
        $this->assertSame(['0.00', '0.00'], [$pb['en_retard']['decaissements']['total'], $pb['en_retard']['encaissements']['total']]);
    }

    /**
     * Une écriture validée PENDANT le calcul de l'alerte (une autre requête)
     * périme ce calcul : il ne resert pas, le suivant relit les sources.
     */
    public function test_une_ecriture_pendant_le_calcul_de_l_alerte_la_perime(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $this->monterJeu($a['token']);
        $this->withToken($a['token'])->putJson('/api/v1/tresorerie/parametres', ['seuil_alerte' => 41600])->assertOk();
        $tenant = Tenant::find($a['tenant_id']);

        app(TenantContext::class)->runAs($tenant, function () use ($tenant) {
            $service = app(PrevisionnelService::class);
            $pendant = true;
            DB::listen(function () use (&$pendant, $tenant) {
                if ($pendant) {
                    $pendant = false;
                    PrevisionnelService::oublierAlerte($tenant->id);
                }
            });
            $this->assertSame(2, $service->alerteDuTableauDeBord()['semaine']);

            $n = 0;
            DB::listen(function () use (&$n) {
                $n++;
            });
            $this->assertSame(2, $service->alerteDuTableauDeBord()['semaine']);
            $this->assertGreaterThan(10, $n);

            // Commencé après l'écriture, celui-là resert.
            $n = 0;
            $service->alerteDuTableauDeBord();
            $this->assertSame(0, $n);
        });
    }

    /**
     * `settings` est un seul JSON : l'écran de la société et celui des modules
     * l'écrivent sur sa version relue sous verrou, pas sur la copie chargée en
     * début de requête — le seuil enregistré entre-temps reste.
     */
    public function test_les_reglages_de_tresorerie_survivent_aux_autres_ecrans(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $tenant = Tenant::findOrFail($a['tenant_id']);
        $reglages = fn () => Tenant::findOrFail($a['tenant_id'])->settings;

        // Une autre requête enregistre le seuil JUSTE APRÈS que celle de
        // l'écran a chargé l'entreprise (SetTenantContext), avant qu'elle
        // n'écrive : la fenêtre que le verrou et la relecture referment.
        $seuil = null;
        Tenant::retrieved(function (Tenant $lue) use (&$seuil, $tenant) {
            if ($seuil !== null && $lue->id === $tenant->id) {
                [$valeur, $seuil] = [$seuil, null];
                app(TenantContext::class)->runAs($tenant, fn () => app(ParametresTresorerieService::class)->modifier(['seuil_alerte' => $valeur]));
            }
        });

        $seuil = 30000;
        $this->withToken($a['token'])->putJson('/api/v1/parametres/societe', ['ice' => '001234567000089'])->assertOk();
        $this->assertNull($seuil);
        $this->assertSame([30000.0, '001234567000089'], [(float) $reglages()['tresorerie']['seuil_alerte'], $reglages()['ice']]);

        // De même pour les modules.
        $seuil = 40000;
        $this->withToken($a['token'])->putJson('/api/v1/parametres', ['features' => ['effets' => true]])->assertOk();
        $this->assertNull($seuil);
        $this->assertSame([40000.0, true, '001234567000089'], [
            (float) $reglages()['tresorerie']['seuil_alerte'], $reglages()['features']['effets'], $reglages()['ice'],
        ]);
    }

    public function test_cloisonnement_droits_et_requetes_bornees(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $b = $this->entreprise('Bahia', 'b@bahia.ma');
        $this->monterJeu($a['token']);

        // B ne voit rien de A : ni départ, ni factures, ni charges, ni détail.
        $pb = $this->previsionnel($b['token']);
        $this->assertSame('0.00', $pb['depart']['solde']);
        $this->assertSame([], array_filter(array_column($pb['semaines'], 'solde_fin'), fn ($s) => $s !== '0.00'));
        $this->assertSame('0.00', $pb['en_retard']['encaissements']['total']);
        $this->assertSame([], $this->withToken($b['token'])->getJson('/api/v1/tresorerie/previsionnel/detail?semaine=en_retard&rubrique=encaissements.clients')->json('data.lignes'));
        $this->assertSame([], $this->withToken($b['token'])->getJson('/api/v1/tresorerie/previsionnel/detail?semaine=2026-11-23&rubrique=decaissements.charges')->json('data.lignes'));
        // Ses réglages sont les siens.
        $this->withToken($b['token'])->putJson('/api/v1/tresorerie/parametres', ['seuil_alerte' => 99])->assertOk();
        $this->assertSame('0.00', $this->withToken($a['token'])->getJson('/api/v1/tresorerie/parametres')->json('data.seuil_alerte'));

        // Droits : lecture voit, ne règle pas ; sans compta, rien.
        $lecture = $this->jetonPourRole($a['tenant_id'], 'lecture');
        $this->withToken($lecture)->getJson('/api/v1/tresorerie/previsionnel')->assertOk();
        $this->withToken($lecture)->getJson('/api/v1/tresorerie/previsionnel/detail?semaine=en_retard&rubrique=encaissements.clients')->assertOk();
        $this->withToken($lecture)->getJson('/api/v1/tresorerie/parametres')->assertOk();
        $this->withToken($lecture)->putJson('/api/v1/tresorerie/parametres', ['seuil_alerte' => 1])->assertForbidden();
        $commercial = $this->jetonPourRole($a['tenant_id'], 'commercial');
        $this->withToken($commercial)->getJson('/api/v1/tresorerie/previsionnel')->assertForbidden();
        $this->withToken($commercial)->getJson('/api/v1/tresorerie/parametres')->assertForbidden();

        // Requêtes : autant pour un jeu doublé — aucune par pièce ni par semaine.
        $tenant = Tenant::find($a['tenant_id']);
        $compter = fn () => app(TenantContext::class)->runAs($tenant, function () {
            $n = 0;
            DB::listen(function () use (&$n) {
                $n++;
            });
            app(PrevisionnelService::class)->previsionnel();

            return $n;
        });
        $avant = $compter();
        $this->monterJeu($a['token']);
        $this->assertSame($avant, $compter());
        $this->assertLessThanOrEqual(40, $avant);
    }
}
