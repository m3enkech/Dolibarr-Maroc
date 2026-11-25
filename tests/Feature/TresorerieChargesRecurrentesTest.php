<?php

namespace Tests\Feature;

use App\Core\Tenancy\Tenant;
use App\Core\Tenancy\TenantContext;
use App\Modules\Tresorerie\EcheancierCharges;
use App\Modules\Tresorerie\Models\ChargeRecurrente;
use App\Modules\Tresorerie\Models\OperationTresorerie;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\MonteTresorerie;
use Tests\TestCase;

/**
 * Charges et recettes récurrentes : calendrier des échéances (fin de mois,
 * trimestre, année, semaine, date de fin, suspension), paiement d'un geste
 * (dépense liée, écriture juste), un seul paiement par échéance, annulation
 * qui rend l'échéance due, ignorance, suppression refusée après paiement,
 * cloisonnement et droits ; au passage, `annulable` dans la liste des
 * opérations et les montants à la française dans les messages.
 */
class TresorerieChargesRecurrentesTest extends TestCase
{
    use MonteTresorerie, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Un mercredi : semaine 1 du lundi 23 au dimanche 29 novembre 2026.
        Carbon::setTestNow('2026-11-25 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $attributs */
    private function modele(array $attributs): ChargeRecurrente
    {
        $charge = new ChargeRecurrente($attributs + ['type' => 'depense', 'montant' => 100, 'mode' => 'virement', 'libelle' => 'X']);
        $charge->forceFill(['statut' => 'active', 'suspensions' => $attributs['suspensions'] ?? []]);

        return $charge;
    }

    /** @return array<string, string> période => date */
    private function dates(ChargeRecurrente $charge, string $du, string $au): array
    {
        return collect(EcheancierCharges::echeances($charge, $du, $au))
            ->reject(fn ($e) => $e['suspendue'])
            ->mapWithKeys(fn ($e) => [$e['periode'] => $e['date']])
            ->all();
    }

    /** @param  array<string, mixed>  $donnees */
    private function charge(string $token, array $donnees = []): TestResponse
    {
        return $this->withToken($token)->postJson('/api/v1/tresorerie/charges', $donnees + [
            'type' => 'depense', 'libelle' => 'Loyer du dépôt', 'categorie' => 'loyer', 'montant' => 3500,
            'mode' => 'virement', 'periodicite' => 'mensuelle', 'jour_echeance' => 5, 'date_debut' => '2026-09-01',
        ]);
    }

    /** @return array<string, array<string, mixed>> période => échéance */
    private function echeancier(string $token, int $chargeId): array
    {
        return collect($this->withToken($token)->getJson("/api/v1/tresorerie/charges/echeances?charge_recurrente_id={$chargeId}")->assertOk()->json('data'))
            ->keyBy('periode')
            ->all();
    }

    private function payer(string $token, int $chargeId, string $periode, array $donnees = []): TestResponse
    {
        return $this->withToken($token)->postJson("/api/v1/tresorerie/charges/{$chargeId}/echeances/{$periode}/payer", $donnees);
    }

    public function test_calendrier_fin_de_mois_trimestre_annee_semaine_fin_et_suspension(): void
    {
        // Le 31 : ramené au 28 (ou 29) février, puis de nouveau le 31 — sans
        // dériver au 28 pour toujours.
        $mensuelle = $this->modele(['periodicite' => 'mensuelle', 'jour_echeance' => 31, 'date_debut' => '2027-01-01']);
        $this->assertSame([
            '2027-01' => '2027-01-31', '2027-02' => '2027-02-28', '2027-03' => '2027-03-31', '2027-04' => '2027-04-30',
        ], $this->dates($mensuelle, '2027-01-01', '2027-04-30'));
        $this->assertSame('2028-02-29', $this->dates($mensuelle, '2028-02-01', '2028-02-29')['2028-02']);

        // Trimestrielle commencée en février : février, mai, août, novembre —
        // une par trimestre civil ; une date de début après le jour fait
        // partir au cycle suivant.
        $trimestrielle = $this->modele(['periodicite' => 'trimestrielle', 'jour_echeance' => 31, 'date_debut' => '2026-02-01']);
        $this->assertSame([
            '2026-T1' => '2026-02-28', '2026-T2' => '2026-05-31', '2026-T3' => '2026-08-31', '2026-T4' => '2026-11-30',
        ], $this->dates($trimestrielle, '2026-01-01', '2026-12-31'));
        $tardive = $this->modele(['periodicite' => 'trimestrielle', 'jour_echeance' => 10, 'date_debut' => '2026-02-15']);
        $this->assertSame(['2026-T2' => '2026-05-10', '2026-T3' => '2026-08-10'], $this->dates($tardive, '2026-01-01', '2026-09-30'));

        // Annuelle et semestrielle, bornées par la date de fin.
        $annuelle = $this->modele(['periodicite' => 'annuelle', 'jour_echeance' => 15, 'date_debut' => '2026-03-01', 'date_fin' => '2028-03-14']);
        $this->assertSame(['2026' => '2026-03-15', '2027' => '2027-03-15'], $this->dates($annuelle, '2025-01-01', '2030-12-31'));
        $semestrielle = $this->modele(['periodicite' => 'semestrielle', 'jour_echeance' => 1, 'date_debut' => '2026-04-01']);
        $this->assertSame(['2026-S1' => '2026-04-01', '2026-S2' => '2026-10-01', '2027-S1' => '2027-04-01'], $this->dates($semestrielle, '2026-01-01', '2027-06-30'));

        // Hebdomadaire, le vendredi (5), semaines ISO.
        $hebdo = $this->modele(['periodicite' => 'hebdomadaire', 'jour_echeance' => 5, 'date_debut' => '2026-11-25']);
        $this->assertSame(['2026-W48' => '2026-11-27', '2026-W49' => '2026-12-04'], $this->dates($hebdo, '2026-11-01', '2026-12-10'));

        // Suspension du 1er au 31 décembre (reprise le 1er janvier) : décembre
        // n'est pas dû, janvier l'est.
        $suspendue = $this->modele(['periodicite' => 'mensuelle', 'jour_echeance' => 5, 'date_debut' => '2026-10-01', 'suspensions' => [['du' => '2026-12-01', 'au' => '2027-01-01']]]);
        $this->assertSame(['2026-10' => '2026-10-05', '2026-11' => '2026-11-05', '2027-01' => '2027-01-05'], $this->dates($suspendue, '2026-10-01', '2027-01-31'));

        // Une période se retrouve par son nom, et seulement si elle existe.
        $this->assertSame('2026-11-30', EcheancierCharges::echeance($trimestrielle, '2026-T4')['date']);
        $this->assertNull(EcheancierCharges::echeance($trimestrielle, '2025-T4'));
        $this->assertNull(EcheancierCharges::echeance($trimestrielle, '2026-11'));
        $this->assertSame('2027-01-01', EcheancierCharges::echeance($hebdo, '2026-W53')['date']);
        $this->assertNull(EcheancierCharges::echeance($hebdo, '2027-W53'));
        $this->assertSame('4e trimestre 2026', EcheancierCharges::libelle('trimestrielle', '2026-T4'));
        $this->assertSame('février 2027', EcheancierCharges::libelle('mensuelle', '2027-02'));
    }

    public function test_payer_une_echeance_cree_la_depense_liee_et_une_seule_fois(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $charge = $this->charge($a['token'])->assertCreated()->json('data');

        $this->assertSame(['mensuelle', 5, '3500.00', 'active'], [$charge['periodicite'], $charge['jour_echeance'], $charge['montant'], $charge['statut']]);
        $this->assertSame(['nombre' => 3, 'montant' => '10500.00'], $charge['en_retard']);
        $this->assertSame(['2026-12', '2026-12-05', 'a_venir'], [$charge['prochaine_echeance']['periode'], $charge['prochaine_echeance']['date'], $charge['prochaine_echeance']['etat']]);

        // Septembre, octobre, novembre en retard ; décembre à février à venir
        // (la 13e semaine finit le 21 février 2027).
        $echeances = $this->echeancier($a['token'], $charge['id']);
        $this->assertSame(['2026-09', '2026-10', '2026-11', '2026-12', '2027-01', '2027-02'], array_keys($echeances));
        $this->assertSame(['en_retard', 'en_retard', 'en_retard', 'a_venir', 'a_venir', 'a_venir'], array_column($echeances, 'etat'));
        $this->assertSame('novembre 2026', $echeances['2026-11']['libelle_periode']);

        // Payer, sans rien changer : la dépense du lot 2, liée, au compte de la catégorie.
        $paye = $this->payer($a['token'], $charge['id'], '2026-11')->assertCreated()->json();
        $op = $paye['data'];
        $this->assertSame(['depense', 'valide', 'loyer', '3500.00', '2026-11-25'], [$op['type'], $op['statut'], $op['categorie'], $op['montant'], $op['date']]);
        $this->assertSame('Loyer du dépôt — novembre 2026', $op['libelle']);
        $this->assertSame(['id' => $charge['id'], 'libelle' => 'Loyer du dépôt', 'type' => 'depense'], $op['charge_recurrente']);
        $this->assertSame('2026-11', $op['periode']);
        $this->assertSame(['6131' => '3500.00/0.00', '5141' => '0.00/3500.00'], $this->lignesEcriture($op['ecritures'][0]));
        $this->assertSame(['payee', $op['code']], [$paye['echeance']['etat'], $paye['echeance']['operation']['code']]);

        // Une seconde fois (double clic, second onglet) : refusé, rien d'écrit.
        $this->payer($a['token'], $charge['id'], '2026-11')->assertUnprocessable()->assertJsonValidationErrors('periode');
        $this->assertCount(1, $this->withToken($a['token'])->getJson('/api/v1/tresorerie/operations')->json('data'));

        // Montant, date, mode et référence modifiables : l'électricité varie.
        $octobre = $this->payer($a['token'], $charge['id'], '2026-10', [
            'montant' => '3612.40', 'date' => '2026-10-06', 'mode' => 'cheque', 'reference' => 'CHQ 5521',
        ])->assertCreated()->json('data');
        $this->assertSame(['3612.40', '2026-10-06', 'cheque', 'CHQ 5521', 'banque'], [$octobre['montant'], $octobre['date'], $octobre['mode'], $octobre['reference'], $octobre['compte_tresorerie']['type']]);

        // Une échéance qui n'existe pas, ou d'avant la date de début.
        $this->payer($a['token'], $charge['id'], '2026-08')->assertUnprocessable()->assertJsonValidationErrors('periode');
        $this->payer($a['token'], $charge['id'], '2026-T4')->assertUnprocessable()->assertJsonValidationErrors('periode');
        $this->payer($a['token'], $charge['id'], 'novembre')->assertNotFound();

        // Annuler le paiement (contre-passation) rend l'échéance de nouveau due…
        $this->withToken($a['token'])->postJson("/api/v1/tresorerie/operations/{$op['id']}/annuler")->assertOk();
        $this->assertSame('en_retard', $this->echeancier($a['token'], $charge['id'])['2026-11']['etat']);

        // … et payable : l'index unique ne compte que les paiements valides.
        $repaye = $this->payer($a['token'], $charge['id'], '2026-11', ['montant' => 3500])->assertCreated()->json('data');
        $this->assertNotSame($op['code'], $repaye['code']);
        $this->assertSame('payee', $this->echeancier($a['token'], $charge['id'])['2026-11']['etat']);

        // L'historique de la charge : ses paiements, valides et annulés.
        $historique = $this->withToken($a['token'])->getJson("/api/v1/tresorerie/operations?charge_recurrente_id={$charge['id']}")->assertOk()->json('data');
        $this->assertCount(3, $historique);

        // Le filet en base, sans le service (deux requêtes passées ensemble) :
        // un second paiement VALIDE de la même échéance est refusé par l'index.
        $refuse = app(TenantContext::class)->runAs(Tenant::find($a['tenant_id']), function () use ($repaye) {
            $doublon = OperationTresorerie::findOrFail($repaye['id'])->replicate();
            $doublon->code = 'DEP-DOUBLON';

            try {
                DB::transaction(fn () => $doublon->save());
            } catch (UniqueConstraintViolationException) {
                return true;
            }

            return false;
        });
        $this->assertTrue($refuse);
    }

    public function test_ignorer_suspendre_et_supprimer(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $charge = $this->charge($a['token'])->assertCreated()->json('data');
        $url = "/api/v1/tresorerie/charges/{$charge['id']}";

        // Ignorer septembre : il quitte les retards ; il ne se paie plus.
        $ignoree = $this->withToken($a['token'])->postJson("{$url}/echeances/2026-09/ignorer", ['motif' => 'Mois offert par le bailleur'])
            ->assertCreated()->json('data');
        $this->assertSame(['ignoree', 'Mois offert par le bailleur'], [$ignoree['etat'], $ignoree['ignoree']['motif']]);
        $this->withToken($a['token'])->postJson("{$url}/echeances/2026-09/ignorer")->assertUnprocessable()->assertJsonValidationErrors('periode');
        $this->payer($a['token'], $charge['id'], '2026-09')->assertUnprocessable()->assertJsonValidationErrors('periode');
        $this->assertSame(['nombre' => 2, 'montant' => '7000.00'], $this->withToken($a['token'])->getJson($url)->json('data.en_retard'));

        // Annuler l'ignorance : de nouveau en retard.
        $this->assertSame('en_retard', $this->withToken($a['token'])->deleteJson("{$url}/echeances/2026-09/ignorer")->assertOk()->json('data.etat'));
        $this->withToken($a['token'])->deleteJson("{$url}/echeances/2026-09/ignorer")->assertUnprocessable();

        // Une échéance payée ne s'ignore pas.
        $this->payer($a['token'], $charge['id'], '2026-10')->assertCreated();
        $this->withToken($a['token'])->postJson("{$url}/echeances/2026-10/ignorer")->assertUnprocessable()->assertJsonValidationErrors('periode');

        // Suspendue au 1er décembre : décembre et la suite ne sont plus dus,
        // novembre l'est encore ; reprise le 1er février : janvier sauté.
        $this->withToken($a['token'])->postJson("{$url}/suspendre", ['date' => '2026-12-01'])->assertOk()->assertJsonPath('data.statut', 'suspendue');
        $this->withToken($a['token'])->postJson("{$url}/suspendre")->assertUnprocessable();
        $this->assertSame(['2026-09', '2026-10', '2026-11'], array_keys($this->echeancier($a['token'], $charge['id'])));
        $this->payer($a['token'], $charge['id'], '2026-12')->assertUnprocessable()->assertJsonValidationErrors('periode');
        $this->withToken($a['token'])->postJson("{$url}/reprendre", ['date' => '2026-11-30'])->assertUnprocessable()->assertJsonValidationErrors('date');
        $this->withToken($a['token'])->postJson("{$url}/reprendre", ['date' => '2027-02-01'])->assertOk()->assertJsonPath('data.statut', 'active');
        $this->assertSame(['2026-09', '2026-10', '2026-11', '2027-02'], array_keys($this->echeancier($a['token'], $charge['id'])));

        // Nature et périodicité figées une fois une échéance payée ; le reste se modifie.
        $this->withToken($a['token'])->putJson($url, ['periodicite' => 'trimestrielle'])->assertUnprocessable()->assertJsonValidationErrors('periodicite');
        $this->withToken($a['token'])->putJson($url, ['montant' => 3800, 'jour_echeance' => 10, 'date_fin' => '2026-12-31'])
            ->assertOk()->assertJsonPath('data.montant', '3800.00')->assertJsonPath('data.jour_echeance', 10);
        // Le jour change, la période payée reste attachée à son échéance.
        $this->assertSame(['payee', '2026-10-10'], [$this->echeancier($a['token'], $charge['id'])['2026-10']['etat'], $this->echeancier($a['token'], $charge['id'])['2026-10']['date']]);

        // Une charge payée ne se supprime pas ; sans paiement valide, si.
        $this->withToken($a['token'])->deleteJson($url)->assertUnprocessable()->assertJsonValidationErrors('charge');
        $autre = $this->charge($a['token'], ['libelle' => 'Abonnement', 'categorie' => 'telecom', 'montant' => 300])->assertCreated()->json('data');
        $paiement = $this->payer($a['token'], $autre['id'], '2026-11')->assertCreated()->json('data');
        $this->withToken($a['token'])->postJson("/api/v1/tresorerie/operations/{$paiement['id']}/annuler")->assertOk();
        $this->withToken($a['token'])->postJson("/api/v1/tresorerie/charges/{$autre['id']}/echeances/2026-09/ignorer")->assertCreated();
        $this->assertTrue($this->withToken($a['token'])->getJson("/api/v1/tresorerie/charges/{$autre['id']}")->json('data.supprimable'));
        $this->withToken($a['token'])->deleteJson("/api/v1/tresorerie/charges/{$autre['id']}")->assertNoContent();
        $this->withToken($a['token'])->getJson("/api/v1/tresorerie/charges/{$autre['id']}")->assertNotFound();
        // Le paiement annulé reste, sans lien.
        $this->assertNull($this->withToken($a['token'])->getJson("/api/v1/tresorerie/operations/{$paiement['id']}")->json('data.charge_recurrente'));
    }

    public function test_les_regles_d_une_depense_valent_pour_la_charge(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $banque = $this->principale($a['token'], 'banque');
        $caisse = $this->principale($a['token'], 'caisse');

        // Forme.
        $this->charge($a['token'], ['jour_echeance' => 32])->assertUnprocessable()->assertJsonValidationErrors('jour_echeance');
        $this->charge($a['token'], ['periodicite' => 'hebdomadaire', 'jour_echeance' => 8])->assertUnprocessable()->assertJsonValidationErrors('jour_echeance');
        $this->charge($a['token'], ['date_fin' => '2026-08-31'])->assertUnprocessable()->assertJsonValidationErrors('date_fin');
        $this->charge($a['token'], ['montant' => 0])->assertUnprocessable()->assertJsonValidationErrors('montant');
        $this->charge($a['token'], ['periodicite' => 'quotidienne'])->assertUnprocessable()->assertJsonValidationErrors('periodicite');

        // Règles d'OperationsDiversesService, à l'identique.
        $this->charge($a['token'], ['categorie' => 'apport_associe'])->assertUnprocessable()->assertJsonValidationErrors('categorie');
        $this->charge($a['token'], ['mode' => 'especes', 'compte_tresorerie_id' => $banque['id']])->assertUnprocessable()->assertJsonValidationErrors('compte_tresorerie_id');
        $this->charge($a['token'], ['categorie' => 'loyer', 'taux_tva' => 20, 'compte_contrepartie_id' => $this->plan($a['token'])['4463']])
            ->assertUnprocessable()->assertJsonValidationErrors('taux_tva');
        $this->charge($a['token'], ['type' => 'recette', 'categorie' => 'produits_divers', 'mode' => 'cheque', 'compte_tresorerie_id' => $banque['id']])
            ->assertUnprocessable()->assertJsonValidationErrors('compte_tresorerie_id');

        // Une recette récurrente (loyer perçu) reçue par chèque attend en 5111.
        $loyerPercu = $this->charge($a['token'], [
            'type' => 'recette', 'libelle' => 'Loyer perçu — local B', 'categorie' => 'produits_divers', 'montant' => 2000,
            'mode' => 'cheque', 'periodicite' => 'trimestrielle', 'jour_echeance' => 1, 'date_debut' => '2026-10-01', 'taux_tva' => 20,
        ])->assertCreated()->json('data');
        $recu = $this->payer($a['token'], $loyerPercu['id'], '2026-T4')->assertCreated()->json('data');
        $this->assertSame(['recette', null], [$recu['type'], $recu['compte_tresorerie']]);
        $this->assertSame(['5111' => '2000.00/0.00', '7181' => '0.00/1666.67', '4455' => '0.00/333.33'], $this->lignesEcriture($recu['ecritures'][0]));

        // Une charge en espèces : la caisse ne devient pas créditrice, et le
        // montant du message s'écrit à la française.
        $this->withToken($a['token'])->postJson('/api/v1/tresorerie/operations', [
            'type' => 'recette', 'date' => '2026-11-02', 'mode' => 'especes', 'montant' => 3600, 'categorie' => 'apport_associe',
        ])->assertCreated();
        $especes = $this->charge($a['token'], ['libelle' => 'Gardiennage', 'categorie' => 'honoraires', 'mode' => 'especes', 'compte_tresorerie_id' => $caisse['id'], 'montant' => 5000])
            ->assertCreated()->json('data');
        $refus = $this->payer($a['token'], $especes['id'], '2026-11')->assertUnprocessable()->json('errors.montant.0');
        $this->assertStringContainsString("ne porte que 3\u{00A0}600,00\u{00A0}MAD à partir du 25/11/2026", $refus);
    }

    /**
     * Ce que l'écran doit savoir pour ne rien proposer que le serveur refuse
     * (`structure_figee`), et ce qu'une charge retient : la banque et le tiers
     * qu'elle désigne ne se suppriment pas — un refus, pas une erreur 500, ni
     * des échéances devenues impayables.
     */
    public function test_structure_figee_et_ce_que_retient_une_charge(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $t = $a['token'];

        // Un paiement ANNULÉ fige la nature et la périodicité, sans compter
        // parmi les paiements : la charge reste supprimable.
        $charge = $this->charge($t)->assertCreated()->json('data');
        $this->assertFalse($charge['structure_figee']);
        $paiement = $this->payer($t, $charge['id'], '2026-10')->assertCreated()->json('data');
        $this->withToken($t)->postJson("/api/v1/tresorerie/operations/{$paiement['id']}/annuler")->assertOk();
        $fiche = $this->withToken($t)->getJson("/api/v1/tresorerie/charges/{$charge['id']}")->assertOk()->json('data');
        $this->assertSame([0, true, true], [$fiche['nombre_paiements'], $fiche['supprimable'], $fiche['structure_figee']]);
        $this->withToken($t)->putJson("/api/v1/tresorerie/charges/{$charge['id']}", ['periodicite' => 'trimestrielle'])
            ->assertUnprocessable()->assertJsonValidationErrors('periodicite');

        // Une échéance ignorée aussi, dans la liste comme dans la fiche.
        $abonnement = $this->charge($t, ['libelle' => 'Abonnement', 'categorie' => 'telecom', 'montant' => 300])->assertCreated()->json('data');
        $this->withToken($t)->postJson("/api/v1/tresorerie/charges/{$abonnement['id']}/echeances/2026-09/ignorer")->assertCreated();
        $liste = collect($this->withToken($t)->getJson('/api/v1/tresorerie/charges')->assertOk()->json('data'))->keyBy('id');
        $this->assertSame([true, 0], [$liste[$abonnement['id']]['structure_figee'], $liste[$abonnement['id']]['nombre_paiements']]);
        $this->assertFalse($this->charge($t, ['libelle' => 'Neuve'])->json('data.structure_figee'));

        // La banque désignée sur une charge ne se supprime pas.
        $bmce = $this->creerTresorerie($t, ['type' => 'banque', 'libelle' => 'BMCE']);
        $this->charge($t, ['libelle' => 'Assurance flotte', 'categorie' => 'assurances', 'compte_tresorerie_id' => $bmce['id'], 'date_debut' => '2026-12-01'])->assertCreated();
        $refus = $this->withToken($t)->deleteJson("/api/v1/tresorerie/comptes/{$bmce['id']}")->assertUnprocessable()->assertJsonValidationErrors('compte');
        $this->assertStringContainsString('« Assurance flotte »', $refus->json('errors.compte.0'));
        $this->withToken($t)->getJson("/api/v1/tresorerie/comptes/{$bmce['id']}")->assertOk();

        // Le tiers désigné ne va pas à la corbeille, dans la langue de l'écran ;
        // désactivé, il reste payable.
        $bailleur = $this->fournisseur($t, 'Bailleur');
        $loyer = $this->charge($t, ['libelle' => 'Loyer du bureau', 'tiers_id' => $bailleur, 'date_debut' => '2026-11-01'])->assertCreated()->json('data');
        $this->withToken($t)->deleteJson("/api/v1/tiers/{$bailleur}")->assertUnprocessable()
            ->assertJsonPath('message', 'Ce tiers est désigné sur une charge ou une recette récurrente de la trésorerie : désactivez-le plutôt.');
        $this->withToken($t)->withHeader('Accept-Language', 'ar')->deleteJson("/api/v1/tiers/{$bailleur}")->assertUnprocessable()
            ->assertJsonPath('message', 'هذا الزبون أو المورد مُعيَّن في مصروف أو مدخول متكرر بالخزينة: قم بتعطيله بدلًا من حذفه.');
        $this->withToken($t)->putJson("/api/v1/tiers/{$bailleur}", ['is_active' => false])->assertOk();
        $this->assertSame('Bailleur', $this->payer($t, $loyer['id'], '2026-11')->assertCreated()->json('data.tiers.name'));
    }

    public function test_cloisonnement_et_droits(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $b = $this->entreprise('Bahia', 'b@bahia.ma');
        $charge = $this->charge($a['token'])->assertCreated()->json('data');
        $url = "/api/v1/tresorerie/charges/{$charge['id']}";

        // Une autre entreprise ne voit ni ne paie rien.
        $this->withToken($b['token'])->getJson($url)->assertNotFound();
        $this->withToken($b['token'])->putJson($url, ['montant' => 1])->assertNotFound();
        $this->withToken($b['token'])->deleteJson($url)->assertNotFound();
        $this->payer($b['token'], $charge['id'], '2026-11')->assertNotFound();
        $this->withToken($b['token'])->postJson("{$url}/echeances/2026-11/ignorer")->assertNotFound();
        $this->withToken($b['token'])->postJson("{$url}/suspendre")->assertNotFound();
        $this->assertSame([], $this->withToken($b['token'])->getJson('/api/v1/tresorerie/charges')->assertOk()->json('data'));
        $this->assertSame([], $this->withToken($b['token'])->getJson("/api/v1/tresorerie/charges/echeances?charge_recurrente_id={$charge['id']}")->json('data'));

        // Ni ses tiers, ni ses comptes, ni son plan.
        $tiersA = $this->fournisseur($a['token'], 'Bailleur Atlas');
        $this->charge($b['token'], ['tiers_id' => $tiersA])->assertUnprocessable()->assertJsonValidationErrors('tiers_id');
        $this->charge($b['token'], ['compte_tresorerie_id' => $this->principale($a['token'], 'banque')['id']])->assertUnprocessable()->assertJsonValidationErrors('compte_tresorerie_id');
        $this->charge($b['token'], ['categorie' => null, 'compte_contrepartie_id' => $this->plan($a['token'])['6131']])->assertUnprocessable()->assertJsonValidationErrors('compte_contrepartie_id');

        // Lecture : voir, pas payer ; sans la compta : rien.
        $lecture = $this->jetonPourRole($a['tenant_id'], 'lecture');
        $this->withToken($lecture)->getJson('/api/v1/tresorerie/charges')->assertOk();
        $this->withToken($lecture)->getJson('/api/v1/tresorerie/charges/echeances')->assertOk();
        $this->charge($lecture)->assertForbidden();
        $this->payer($lecture, $charge['id'], '2026-11')->assertForbidden();
        $this->withToken($lecture)->postJson("{$url}/echeances/2026-11/ignorer")->assertForbidden();
        $commercial = $this->jetonPourRole($a['tenant_id'], 'commercial');
        $this->withToken($commercial)->getJson('/api/v1/tresorerie/charges')->assertForbidden();
        $comptable = $this->jetonPourRole($a['tenant_id'], 'comptable');
        $this->payer($comptable, $charge['id'], '2026-11')->assertCreated();
    }

    public function test_la_liste_des_operations_dit_si_chacune_s_annule_sans_requete_par_ligne(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $depense = fn (int $montant) => $this->withToken($a['token'])->postJson('/api/v1/tresorerie/operations', [
            'type' => 'depense', 'date' => '2026-11-20', 'mode' => 'virement', 'montant' => $montant, 'categorie' => 'frais_bancaires',
        ])->assertCreated()->json('data');

        $gardee = $depense(10);
        $annulee = $depense(20);
        $this->withToken($a['token'])->postJson("/api/v1/tresorerie/operations/{$annulee['id']}/annuler")->assertOk();

        $liste = collect($this->withToken($a['token'])->getJson('/api/v1/tresorerie/operations')->assertOk()->json('data'))->keyBy('id');
        $this->assertTrue($liste[$gardee['id']]['annulable']);
        $this->assertFalse($liste[$annulee['id']]['annulable']);

        $compter = function () use ($a): int {
            $n = 0;
            DB::listen(function () use (&$n) {
                $n++;
            });
            $this->withToken($a['token'])->getJson('/api/v1/tresorerie/operations')->assertOk();

            return $n;
        };
        $avant = $compter();
        foreach (range(1, 6) as $i) {
            $depense($i);
        }
        $this->assertSame($avant, $compter());
    }

    /** @return array<string, string> code du compte => « débit/crédit » */
    private function lignesEcriture(array $ecriture): array
    {
        $lignes = [];
        foreach ($ecriture['lignes'] as $l) {
            $lignes[$l['compte']['code']] = $l['debit'].'/'.$l['credit'];
        }

        return $lignes;
    }
}
