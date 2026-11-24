<?php

namespace Tests\Feature;

use App\Core\Tenancy\Tenant;
use App\Core\Tenancy\TenantContext;
use App\Modules\Tresorerie\Models\CompteTresorerie;
use App\Modules\Tresorerie\Services\ComptesTresorerieService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\MonteTresorerie;
use Tests\TestCase;

/**
 * Comptes de trésorerie : banque et caisse principales créées à la demande
 * sur les comptes des mappings, sous-comptes générés, RIB, compte par défaut,
 * désactivation et suppression, cloisonnement et droits.
 */
class TresorerieComptesTest extends TestCase
{
    use MonteTresorerie, RefreshDatabase;

    private const RIB_VALIDE = '011519000001205000534921';

    public function test_banque_et_caisse_principales_naissent_a_la_demande_une_seule_fois(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');

        $premiere = $this->tresoreries($a['token']);
        $this->assertCount(2, $premiere);
        $this->assertSame(['banque', 'caisse'], array_column($premiere, 'type'));
        $this->assertSame(['Banque principale', 'Caisse principale'], array_column($premiere, 'libelle'));
        $this->assertSame(['5141', '5161'], array_map(fn ($t) => $t['compte']['code'], $premiere));
        $this->assertSame([true, true], array_column($premiere, 'est_defaut'));
        $this->assertSame([false, false], array_column($premiere, 'compte_genere'));

        // Idempotent : chaque lecture (liste, choix, position) relance la
        // vérification, aucune ne recrée quoi que ce soit.
        $this->withToken($a['token'])->getJson('/api/v1/tresorerie/position')->assertOk();
        $this->withToken($a['token'])->getJson('/api/v1/tresorerie/comptes/choix')->assertOk();
        $this->assertSame(array_column($premiere, 'id'), array_column($this->tresoreries($a['token']), 'id'));
    }

    public function test_les_principales_suivent_les_mappings_choisis_par_l_entreprise(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $plan = $this->plan($a['token']);
        $bmce = $this->compteDuPlan($a['token'], '5142', 'Banque BMCE');

        // 5141 porte déjà de l'historique quand l'entreprise change de banque
        // par défaut, avant que la trésorerie n'existe.
        $this->ecriture($a['token'], now()->subDays(5)->toDateString(), ['5141' => 900], ['1111' => 900]);
        $this->withToken($a['token'])->putJson('/api/v1/compta/mappings', ['cle' => 'banque', 'compte_id' => $bmce])->assertOk();

        $banques = collect($this->tresoreries($a['token']))->where('type', 'banque')->values();

        // La banque par défaut est celle du mapping ; 5141, mouvementé, reste
        // visible (son historique ne sort pas de la position).
        $this->assertCount(2, $banques);
        $defaut = $banques->firstWhere('est_defaut', true);
        $this->assertSame($bmce, $defaut['compte']['id']);
        $this->assertSame('Banque principale', $defaut['libelle']);
        $this->assertSame($plan['5141'], $banques->firstWhere('est_defaut', false)['compte']['id']);
    }

    public function test_un_5141_jamais_mouvemente_n_est_pas_rattache_quand_le_mapping_pointe_ailleurs(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $this->plan($a['token']);
        $bmce = $this->compteDuPlan($a['token'], '5142', 'Banque BMCE');
        $this->withToken($a['token'])->putJson('/api/v1/compta/mappings', ['cle' => 'banque', 'compte_id' => $bmce])->assertOk();

        $banques = collect($this->tresoreries($a['token']))->where('type', 'banque');
        $this->assertCount(1, $banques);
        $this->assertSame('5142', $banques->first()['compte']['code']);
    }

    public function test_un_nouveau_compte_recoit_un_sous_compte_libre_de_sa_racine(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $this->plan($a['token']);

        $bmce = $this->creerTresorerie($a['token'], ['type' => 'banque', 'libelle' => 'BMCE Maârif', 'etablissement' => 'BMCE Bank']);
        $this->assertSame('514101', $bmce['compte']['code']);
        $this->assertSame('BMCE Maârif', $bmce['compte']['label']);
        $this->assertTrue($bmce['compte_genere']);
        $this->assertFalse($bmce['est_defaut']);

        // Un code saisi à la main n'est jamais repris…
        $this->compteDuPlan($a['token'], '514102', 'Compte manuel');
        $cih = $this->creerTresorerie($a['token'], ['type' => 'banque', 'libelle' => 'CIH']);
        $this->assertSame('514103', $cih['compte']['code']);

        // … ni un sous-compte saisi à la main ne se voit attribuer d'enfant :
        // 51410 existe, donc 514104…514109 seraient ses « enfants ».
        $this->compteDuPlan($a['token'], '51410', 'Sous-poste manuel');
        $bp = $this->creerTresorerie($a['token'], ['type' => 'banque', 'libelle' => 'Banque Populaire']);
        $this->assertSame('514110', $bp['compte']['code']);

        $caisse = $this->creerTresorerie($a['token'], ['type' => 'caisse', 'libelle' => 'Caisse magasin']);
        $this->assertSame('516101', $caisse['compte']['code']);

        // Le sous-compte est au plan, en classe 5 (bilan : trésorerie).
        $plan = collect($this->withToken($a['token'])->getJson('/api/v1/compta/comptes?classe=5')->json('data'));
        $this->assertSame(5, $plan->firstWhere('code', '514101')['classe']);

        // Renommer la trésorerie renomme son sous-compte, jamais 5141.
        $this->withToken($a['token'])->putJson("/api/v1/tresorerie/comptes/{$bmce['id']}", ['libelle' => 'BMCE Anfa'])
            ->assertOk()->assertJsonPath('data.compte.label', 'BMCE Anfa');
        $principale = $this->principale($a['token'], 'banque');
        $this->withToken($a['token'])->putJson("/api/v1/tresorerie/comptes/{$principale['id']}", ['libelle' => 'Attijari'])
            ->assertOk()->assertJsonPath('data.compte.label', 'Banques');
    }

    public function test_rib_et_swift_sont_normalises_et_verifies(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');

        $banque = $this->creerTresorerie($a['token'], [
            'type' => 'banque', 'libelle' => 'BMCE',
            'rib' => '011 519 0000012050005349 21', 'swift' => 'bmce ma mc',
        ]);
        $this->assertSame(self::RIB_VALIDE, $banque['rib']);
        $this->assertSame('011 519 0000012050005349 21', $banque['rib_formate']);
        $this->assertSame('BMCEMAMC', $banque['swift']);

        $refus = fn (array $donnees, string $champ) => $this->withToken($a['token'])
            ->postJson('/api/v1/tresorerie/comptes', ['type' => 'banque', 'libelle' => 'X'] + $donnees)
            ->assertUnprocessable()->assertJsonValidationErrors($champ);

        $refus(['rib' => '011519000001205000534922'], 'rib');   // clé fausse
        $refus(['rib' => '01151900000120500053492'], 'rib');    // 23 chiffres
        $refus(['rib' => 'MA64011519000001205000534921'], 'rib'); // un IBAN n'est pas un RIB
        $refus(['rib' => self::RIB_VALIDE], 'rib');             // déjà saisi
        $refus(['swift' => 'BMCE'], 'swift');
        $this->withToken($a['token'])->postJson('/api/v1/tresorerie/comptes', [
            'type' => 'caisse', 'libelle' => 'Caisse', 'rib' => '007780000123456789012396',
        ])->assertUnprocessable()->assertJsonValidationErrors('rib');

        // Le même RIB chez une autre entreprise ne regarde pas celle-ci.
        $b = $this->entreprise('Brik', 'b@brik.ma');
        $this->creerTresorerie($b['token'], ['type' => 'banque', 'libelle' => 'BMCE', 'rib' => self::RIB_VALIDE]);

        // Modifier son propre RIB n'est pas un doublon ; vider le RIB est permis.
        $this->withToken($a['token'])->putJson("/api/v1/tresorerie/comptes/{$banque['id']}", ['rib' => self::RIB_VALIDE])->assertOk();
        $this->withToken($a['token'])->putJson("/api/v1/tresorerie/comptes/{$banque['id']}", ['rib' => null])
            ->assertOk()->assertJsonPath('data.rib', null);
    }

    public function test_un_seul_defaut_par_type_porte_par_le_mapping(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $principale = $this->principale($a['token'], 'banque');

        $bmce = $this->creerTresorerie($a['token'], ['type' => 'banque', 'libelle' => 'BMCE', 'est_defaut' => true]);
        $this->assertTrue($bmce['est_defaut']);

        $banques = collect($this->tresoreries($a['token']))->where('type', 'banque');
        $this->assertSame([$bmce['id']], $banques->where('est_defaut', true)->pluck('id')->values()->all());

        // Le défaut EST le mapping banque : les règlements sans choix y iront.
        $mapping = collect($this->withToken($a['token'])->getJson('/api/v1/compta/mappings')->json('data'))->firstWhere('cle', 'banque');
        $this->assertSame('514101', $mapping['compte_code']);

        // On ne retire pas le défaut : on en désigne un autre.
        $this->withToken($a['token'])->putJson("/api/v1/tresorerie/comptes/{$bmce['id']}", ['est_defaut' => false])
            ->assertUnprocessable()->assertJsonValidationErrors('est_defaut');
        $this->withToken($a['token'])->putJson("/api/v1/tresorerie/comptes/{$principale['id']}", ['est_defaut' => true])
            ->assertOk()->assertJsonPath('data.est_defaut', true);
        $this->assertFalse(collect($this->tresoreries($a['token']))->firstWhere('id', $bmce['id'])['est_defaut']);
    }

    public function test_desactivation_refusee_pour_le_defaut_et_le_dernier_actif(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $banque = $this->principale($a['token'], 'banque');
        $caisse = $this->principale($a['token'], 'caisse');

        $this->withToken($a['token'])->putJson("/api/v1/tresorerie/comptes/{$banque['id']}", ['actif' => false])
            ->assertUnprocessable()->assertJsonValidationErrors('actif');
        $this->withToken($a['token'])->putJson("/api/v1/tresorerie/comptes/{$caisse['id']}", ['actif' => false])
            ->assertUnprocessable()->assertJsonValidationErrors('actif');

        // Un compte désactivé ne peut pas devenir le défaut.
        $bmce = $this->creerTresorerie($a['token'], ['type' => 'banque', 'libelle' => 'BMCE']);
        $this->withToken($a['token'])->putJson("/api/v1/tresorerie/comptes/{$bmce['id']}", ['actif' => false])
            ->assertOk()->assertJsonPath('data.actif', false);
        $this->withToken($a['token'])->putJson("/api/v1/tresorerie/comptes/{$bmce['id']}", ['est_defaut' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('est_defaut');

        // Ni le mapping banque, par la porte de la compta.
        $this->withToken($a['token'])->putJson('/api/v1/compta/mappings', ['cle' => 'banque', 'compte_id' => $bmce['compte']['id']])
            ->assertUnprocessable()->assertJsonValidationErrors('compte_id');
        $this->withToken($a['token'])->putJson('/api/v1/compta/mappings', ['cle' => 'banque', 'compte_id' => $caisse['compte']['id']])
            ->assertUnprocessable()->assertJsonValidationErrors('compte_id');

        // Réactivé puis désigné, il libère l'ancienne principale.
        $this->withToken($a['token'])->putJson("/api/v1/tresorerie/comptes/{$bmce['id']}", ['actif' => true, 'est_defaut' => true])->assertOk();
        $this->withToken($a['token'])->putJson("/api/v1/tresorerie/comptes/{$banque['id']}", ['actif' => false])->assertOk();

        // Seule banque active restante, et défaut : intouchable.
        $this->withToken($a['token'])->putJson("/api/v1/tresorerie/comptes/{$bmce['id']}", ['actif' => false])
            ->assertUnprocessable();
        $this->withToken($a['token'])->deleteJson("/api/v1/tresorerie/comptes/{$bmce['id']}")
            ->assertUnprocessable()->assertJsonValidationErrors('compte');
    }

    public function test_suppression_seulement_sans_mouvement(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');

        // Jamais servi : supprimé, et son sous-compte quitte le plan.
        $vierge = $this->creerTresorerie($a['token'], ['type' => 'banque', 'libelle' => 'Vierge']);
        $this->assertTrue($vierge['supprimable']);
        $this->withToken($a['token'])->deleteJson("/api/v1/tresorerie/comptes/{$vierge['id']}")->assertOk();
        $this->assertArrayNotHasKey('514101', $this->plan($a['token']));

        // Un encaissement dessus : il se désactive, il ne se supprime plus.
        $bmce = $this->creerTresorerie($a['token'], ['type' => 'banque', 'libelle' => 'BMCE']);
        $facture = $this->pieceVente($a['token'], $this->client($a['token']));
        $this->withToken($a['token'])->postJson("/api/v1/ventes/documents/{$facture['id']}/paiements", [
            'montant' => 100, 'mode' => 'virement', 'compte_tresorerie_id' => $bmce['id'],
        ])->assertOk();

        $this->assertFalse(collect($this->tresoreries($a['token']))->firstWhere('id', $bmce['id'])['supprimable']);
        $this->withToken($a['token'])->deleteJson("/api/v1/tresorerie/comptes/{$bmce['id']}")
            ->assertUnprocessable()->assertJsonValidationErrors('compte');
        $this->withToken($a['token'])->putJson("/api/v1/tresorerie/comptes/{$bmce['id']}", ['actif' => false])->assertOk();

        // Les principales sont le défaut : jamais supprimées en l'état.
        $principale = $this->principale($a['token'], 'banque');
        $this->withToken($a['token'])->deleteJson("/api/v1/tresorerie/comptes/{$principale['id']}")->assertUnprocessable();
    }

    public function test_rattacher_un_compte_existant_du_plan(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $plan = $this->plan($a['token']);
        $manuel = $this->compteDuPlan($a['token'], '5143', 'Trésorerie générale');

        $t = $this->creerTresorerie($a['token'], ['type' => 'banque', 'libelle' => 'TG', 'compte_id' => $manuel]);
        $this->assertSame('5143', $t['compte']['code']);
        $this->assertFalse($t['compte_genere']);

        $refus = fn (int $compteId) => $this->withToken($a['token'])
            ->postJson('/api/v1/tresorerie/comptes', ['type' => 'banque', 'libelle' => 'X', 'compte_id' => $compteId])
            ->assertUnprocessable()->assertJsonValidationErrors('compte_id');

        $refus($manuel);            // déjà rattaché
        $refus($plan['5111']);      // transit des chèques
        $refus($plan['4411']);      // pas de la classe 5
        $refus($plan['5161']);      // la caisse principale

        $b = $this->entreprise('Brik', 'b@brik.ma');
        $refus($this->plan($b['token'])['5141']); // compte d'une autre entreprise
    }

    public function test_cloisonnement_entre_entreprises(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $b = $this->entreprise('Brik', 'b@brik.ma');
        $bmceA = $this->creerTresorerie($a['token'], ['type' => 'banque', 'libelle' => 'BMCE Atlas']);

        $listeB = $this->tresoreries($b['token']);
        $this->assertNotContains($bmceA['id'], array_column($listeB, 'id'));
        $this->assertNotContains('BMCE Atlas', array_column($listeB, 'libelle'));

        $this->withToken($b['token'])->getJson("/api/v1/tresorerie/comptes/{$bmceA['id']}")->assertNotFound();
        $this->withToken($b['token'])->putJson("/api/v1/tresorerie/comptes/{$bmceA['id']}", ['libelle' => 'Pris'])->assertNotFound();
        $this->withToken($b['token'])->deleteJson("/api/v1/tresorerie/comptes/{$bmceA['id']}")->assertNotFound();
        $this->withToken($b['token'])->getJson("/api/v1/tresorerie/comptes/{$bmceA['id']}/mouvements")->assertNotFound();
        $this->withToken($b['token'])->getJson("/api/v1/tresorerie/comptes/{$bmceA['id']}/evolution")->assertNotFound();
        $this->assertNotContains($bmceA['id'], array_column(
            $this->withToken($b['token'])->getJson('/api/v1/tresorerie/comptes/choix')->json('data'), 'id',
        ));

        // Chaque entreprise a sa propre racine : B commence aussi à 514101.
        $this->assertSame('514101', $this->creerTresorerie($b['token'], ['type' => 'banque', 'libelle' => 'BMCE Brik'])['compte']['code']);
        $this->withToken($a['token'])->getJson("/api/v1/tresorerie/comptes/{$bmceA['id']}")
            ->assertOk()->assertJsonPath('data.libelle', 'BMCE Atlas');
    }

    public function test_droits_position_sous_compta_liste_de_choix_sous_le_droit_du_reglement(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $this->creerTresorerie($a['token'], ['type' => 'banque', 'libelle' => 'BMCE', 'rib' => self::RIB_VALIDE]);

        // Commercial : ventes oui, compta non.
        $commercial = $this->jetonPourRole($a['tenant_id'], 'commercial');
        $this->withToken($commercial)->getJson('/api/v1/tresorerie/position')->assertForbidden();
        $this->withToken($commercial)->getJson('/api/v1/tresorerie/comptes')->assertForbidden();
        $this->withToken($commercial)->getJson('/api/v1/tresorerie/evolution')->assertForbidden();
        $this->withToken($commercial)->postJson('/api/v1/tresorerie/comptes', ['type' => 'banque', 'libelle' => 'X'])->assertForbidden();

        $choix = $this->withToken($commercial)->getJson('/api/v1/tresorerie/comptes/choix')->assertOk();
        $this->assertCount(3, $choix->json('data'));
        foreach ($choix->json('data') as $compte) {
            // Ni solde, ni RIB, ni compte comptable : le strict nécessaire.
            $this->assertSame(['id', 'libelle', 'type', 'est_defaut'], array_keys($compte));
        }

        // Filtré par le mode : espèces → caisses ; chèque reçu → rien.
        $this->assertSame(['caisse'], array_unique(array_column(
            $this->withToken($commercial)->getJson('/api/v1/tresorerie/comptes/choix?mode=especes')->json('data'), 'type',
        )));
        $this->withToken($commercial)->getJson('/api/v1/tresorerie/comptes/choix?mode=cheque&sens=encaissement')
            ->assertOk()->assertJsonCount(0, 'data')
            ->assertJsonPath('regles.cheque.decaissement', ['banque'])
            // Sans choix, un chèque — même émis — part sur le transit 5111 :
            // l'écran ne doit pas présélectionner une banque à sa place.
            ->assertJsonPath('sans_choix', [
                'especes' => 'caisse', 'cheque' => 'cheques', 'virement' => 'banque',
                'carte' => 'banque', 'autre' => 'banque', 'effet' => 'banque',
            ]);

        // Caissier : ni ventes, ni achats, ni effets, ni compta.
        $caissier = $this->jetonPourRole($a['tenant_id'], 'caissier');
        $this->withToken($caissier)->getJson('/api/v1/tresorerie/comptes/choix')->assertForbidden();

        // Lecture seule : la position, pas la gestion.
        $lecture = $this->jetonPourRole($a['tenant_id'], 'lecture');
        $this->withToken($lecture)->getJson('/api/v1/tresorerie/position')->assertOk();
        $this->withToken($lecture)->getJson('/api/v1/tresorerie/comptes')->assertOk();
        $this->withToken($lecture)->postJson('/api/v1/tresorerie/comptes', ['type' => 'banque', 'libelle' => 'X'])->assertForbidden();

        // Comptable : la gestion.
        $comptable = $this->jetonPourRole($a['tenant_id'], 'comptable');
        $this->withToken($comptable)->postJson('/api/v1/tresorerie/comptes', ['type' => 'banque', 'libelle' => 'CIH'])->assertCreated();
    }

    public function test_le_rib_complet_ne_part_qu_a_qui_peut_modifier_la_fiche(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $bmce = $this->creerTresorerie($a['token'], ['type' => 'banque', 'libelle' => 'BMCE', 'rib' => self::RIB_VALIDE]);

        // Lecture seule : ni le RIB, ni sa forme lisible — seulement le masque,
        // calculé par le serveur (masqué à l'écran, il se lirait dans le réseau).
        $lecture = $this->jetonPourRole($a['tenant_id'], 'lecture');
        $liste = collect($this->withToken($lecture)->getJson('/api/v1/tresorerie/comptes')->assertOk()->json('data'));
        $this->assertSame([null], $liste->pluck('rib')->unique()->values()->all());
        $this->assertSame([null], $liste->pluck('rib_formate')->unique()->values()->all());
        $this->assertSame('011 519 ••••5349 21', $liste->firstWhere('id', $bmce['id'])['rib_masque']);
        $this->withToken($lecture)->getJson("/api/v1/tresorerie/comptes/{$bmce['id']}")
            ->assertOk()->assertJsonPath('data.rib', null)->assertJsonPath('data.rib_masque', '011 519 ••••5349 21');
        $this->assertStringNotContainsString(self::RIB_VALIDE, $this->withToken($lecture)->getJson('/api/v1/tresorerie/comptes')->getContent());

        // Écriture : le RIB complet, pour le modifier.
        $this->withToken($a['token'])->getJson("/api/v1/tresorerie/comptes/{$bmce['id']}")
            ->assertJsonPath('data.rib', self::RIB_VALIDE)
            ->assertJsonPath('data.rib_formate', '011 519 0000012050005349 21');
    }

    public function test_les_regles_du_defaut_se_relisent_sous_verrou_et_non_sur_une_fiche_perimee(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $bmce = $this->creerTresorerie($a['token'], ['type' => 'banque', 'libelle' => 'BMCE']);

        // La fiche telle que la lit une requête…
        $tenant = Tenant::find($a['tenant_id']);
        $perimee = app(TenantContext::class)->runAs($tenant, fn () => CompteTresorerie::find($bmce['id']));

        // … pendant qu'une autre la désactive.
        $this->withToken($a['token'])->putJson("/api/v1/tresorerie/comptes/{$bmce['id']}", ['actif' => false])->assertOk();

        // La première la désigne par défaut : refusé sur l'état RELU, pas sur
        // le sien — sinon le défaut des banques serait une fiche désactivée.
        try {
            app(TenantContext::class)->runAs($tenant, fn () => app(ComptesTresorerieService::class)->modifier($perimee, ['est_defaut' => true]));
            $this->fail('Une fiche désactivée est devenue le compte par défaut.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('est_defaut', $e->errors());
        }

        $mapping = collect($this->withToken($a['token'])->getJson('/api/v1/compta/mappings')->json('data'))->firstWhere('cle', 'banque');
        $this->assertSame('5141', $mapping['compte_code']);
    }
}
