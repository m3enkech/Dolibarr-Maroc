<?php

namespace Tests\Feature;

use App\Core\Tenancy\Tenant;
use App\Core\Tenancy\TenantContext;
use App\Modules\Tresorerie\Services\PositionTresorerieService;
use App\Modules\Tresorerie\Services\SoldesTresorerieService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\MonteTresorerie;
use Tests\TestCase;

/**
 * Position de trésorerie : soldes par compte sur SON compte_id (5141 n'avale
 * pas 514101), découverts, transit des chèques, rapprochement, mouvements
 * paginés au solde cumulé juste, séries d'évolution, à-nouveaux de clôture,
 * et états de synthèse inchangés.
 */
class TresoreriePositionTest extends TestCase
{
    use MonteTresorerie, RefreshDatabase;

    private function jour(int $decalage): string
    {
        return now()->subDays($decalage)->toDateString();
    }

    private function position(string $token, ?string $au = null): array
    {
        return $this->withToken($token)->getJson('/api/v1/tresorerie/position'.($au ? "?au={$au}" : ''))->assertOk()->json('data');
    }

    private function ligne(array $position, string $libelle): array
    {
        return collect($position['comptes'])->firstWhere('libelle', $libelle);
    }

    public function test_soldes_exacts_par_compte_sans_que_5141_avale_son_sous_compte(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $this->creerTresorerie($a['token'], ['type' => 'banque', 'libelle' => 'BMCE']);

        // Données « réelles » simulées : l'historique repris est sur 5141 et
        // 5161, la nouvelle banque sur son sous-compte 514101.
        $this->ecriture($a['token'], $this->jour(60), ['5141' => 10000], ['1111' => 10000], 'Apport');
        $this->ecriture($a['token'], $this->jour(10), ['6131' => 2500], ['5141' => 2500], 'Loyer');
        $this->ecriture($a['token'], $this->jour(5), ['514101' => 4000], ['1111' => 4000], 'Apport BMCE');
        $this->ecriture($a['token'], $this->jour(3), ['5161' => 800], ['7124' => 800], 'Vente comptant');
        $this->ecriture($a['token'], $this->jour(2), ['5111' => 300], ['3421' => 300], 'Chèque reçu');

        $p = $this->position($a['token']);
        $principale = $this->ligne($p, 'Banque principale');
        $bmce = $this->ligne($p, 'BMCE');

        $this->assertSame('7500.00', $principale['solde']);
        $this->assertSame('10000.00', $principale['solde_il_y_a_30_jours']);
        $this->assertSame('-2500.00', $principale['variation_30_jours']);
        $this->assertTrue($principale['est_defaut']);
        $this->assertSame('4000.00', $bmce['solde']);
        $this->assertSame('4000.00', $bmce['variation_30_jours']);
        $this->assertSame('514101', $bmce['compte']['code']);
        $this->assertSame('800.00', $this->ligne($p, 'Caisse principale')['solde']);

        $this->assertSame([
            'banques' => '11500.00', 'caisses' => '800.00', 'general' => '12300.00',
            'decouverts' => 0, 'montant_decouverts' => '0.00',
        ], $p['totaux']);

        // Les chèques reçus sont à côté, jamais dans le disponible.
        $this->assertCount(1, $p['hors_comptes']);
        $this->assertSame('5111', $p['hors_comptes'][0]['compte']['code']);
        $this->assertSame('cheques_a_encaisser', $p['hors_comptes'][0]['nature']);
        $this->assertSame('300.00', $p['hors_comptes'][0]['solde']);
        $this->assertSame('12600.00', $p['total_classe_5']);

        // À une date passée : avant le loyer et avant BMCE.
        $passe = $this->position($a['token'], $this->jour(20));
        $this->assertSame('10000.00', $this->ligne($passe, 'Banque principale')['solde']);
        $this->assertSame('0.00', $this->ligne($passe, 'BMCE')['solde']);
        $this->assertSame('10000.00', $passe['totaux']['general']);

        // Découvert : signalé, compté, et rangé au passif du bilan.
        $this->ecriture($a['token'], $this->jour(0), ['6147' => 6000], ['514101' => 6000], 'Agios');
        $p = $this->position($a['token']);
        $bmce = $this->ligne($p, 'BMCE');
        $this->assertSame('-2000.00', $bmce['solde']);
        $this->assertTrue($bmce['decouvert']);
        $this->assertSame('decouvert', $bmce['alerte']);
        $this->assertSame(1, $p['totaux']['decouverts']);
        $this->assertSame('-2000.00', $p['totaux']['montant_decouverts']);
        $this->assertSame('5500.00', $p['totaux']['banques']);

        $bilan = $this->withToken($a['token'])->getJson('/api/v1/compta/etats-synthese')->assertOk()->json('bilan');
        $this->assertSame('8600.00', $bilan['tresorerie_actif']); // 7500 + 800 + 300
        $this->assertSame('2000.00', $bilan['tresorerie_passif']);

        $balance = collect($this->withToken($a['token'])->getJson('/api/v1/compta/balance')->json('data'))->keyBy('code');
        $this->assertSame('7500.00', $balance['5141']['solde_debiteur']);
        $this->assertSame('2000.00', $balance['514101']['solde_crediteur']);
    }

    public function test_lignes_non_pointees_et_dernier_releve(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $bmce = $this->creerTresorerie($a['token'], ['type' => 'banque', 'libelle' => 'BMCE']);
        $this->ecriture($a['token'], $this->jour(40), ['5141' => 10000], ['1111' => 10000]);
        $this->ecriture($a['token'], $this->jour(10), ['6131' => 2500], ['5141' => 2500]);

        $plan = $this->plan($a['token']);
        $importer = fn (int $compteId, string $csv, string $fin, float $solde) => $this->withToken($a['token'])
            ->post('/api/v1/compta/rapprochement/import', [
                'compte_id' => $compteId,
                'fichier' => UploadedFile::fake()->createWithContent('releve.csv', $csv),
                'date_fin' => $fin, 'solde_final' => $solde,
            ])->assertCreated()->json('data.statement.id');

        $premier = $importer($plan['5141'], "Date,Libelle,Debit,Credit\n{$this->jour(40)},Apport,,10000\n", $this->jour(30), 10000);
        $this->withToken($a['token'])->postJson("/api/v1/compta/rapprochement/{$premier}/auto")->assertOk()->assertJsonPath('pointees', 1);

        $principale = $this->ligne($this->position($a['token']), 'Banque principale');
        $this->assertSame(1, $principale['lignes_non_pointees']);
        $this->assertSame([
            'id' => $premier, 'libelle' => 'Relevé Banques', 'date' => $this->jour(30), 'solde' => '10000.00',
            'lignes' => 1, 'lignes_rapprochees' => 1, 'complet' => true,
        ], $principale['dernier_releve']);

        // Un relevé plus récent, pas encore pointé, devient « le dernier ».
        $second = $importer($plan['5141'], "Date,Libelle,Debit,Credit\n{$this->jour(10)},Loyer,2500,\n", $this->jour(1), 7500);
        $principale = $this->ligne($this->position($a['token']), 'Banque principale');
        $this->assertSame($second, $principale['dernier_releve']['id']);
        $this->assertFalse($principale['dernier_releve']['complet']);
        $this->assertSame('7500.00', $principale['dernier_releve']['solde']);

        // Le sous-compte neuf est proposé au rapprochement avant toute écriture.
        $comptes = $this->withToken($a['token'])->getJson('/api/v1/compta/rapprochement')->assertOk()->json('data.comptes');
        $this->assertContains('514101', array_column($comptes, 'code'));
        $this->assertNull($this->ligne($this->position($a['token']), 'BMCE')['dernier_releve']);
        $this->assertSame(0, $this->ligne($this->position($a['token']), 'BMCE')['lignes_non_pointees']);
        $importer($bmce['compte']['id'], "Date,Libelle,Debit,Credit\n{$this->jour(1)},Frais,10,\n", $this->jour(1), -10);
        $this->assertSame('-10.00', $this->ligne($this->position($a['token']), 'BMCE')['dernier_releve']['solde']);
    }

    public function test_mouvements_pagines_au_solde_cumule_juste_d_une_page_a_l_autre(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $principale = $this->principale($a['token'], 'banque');

        // Deux écritures le même jour : l'ordre de saisie les départage.
        $this->ecriture($a['token'], $this->jour(40), ['5141' => 1000], ['1111' => 1000], 'E1');
        $this->ecriture($a['token'], $this->jour(20), ['6131' => 300], ['5141' => 300], 'E2');
        $this->ecriture($a['token'], $this->jour(20), ['5141' => 500], ['7124' => 500], 'E3');
        $this->ecriture($a['token'], $this->jour(10), ['6131' => 200], ['5141' => 200], 'E4');
        $this->ecriture($a['token'], $this->jour(5), ['5141' => 700], ['7124' => 700], 'E5');
        // Les mouvements d'un autre compte ne s'y mêlent pas.
        $this->ecriture($a['token'], $this->jour(5), ['5161' => 99], ['7124' => 99], 'Caisse');

        $url = "/api/v1/tresorerie/comptes/{$principale['id']}/mouvements";
        $page = fn (string $query) => $this->withToken($a['token'])->getJson($url.'?'.$query)->assertOk();

        // Récents d'abord (défaut), 2 par page.
        $lus = [];
        foreach ([1, 2, 3] as $n) {
            $r = $page("per_page=2&page={$n}");
            foreach ($r->json('data') as $m) {
                $lus[] = [$m['libelle'], $m['solde']];
            }
        }
        $this->assertSame([
            ['E5', '1700.00'], ['E4', '1000.00'], ['E3', '1200.00'], ['E2', '700.00'], ['E1', '1000.00'],
        ], $lus);
        $r->assertJsonPath('meta.total', 5)->assertJsonPath('meta.last_page', 3)->assertJsonPath('meta.from', 5);

        // Chronologique, même découpage.
        $lus = [];
        foreach ([1, 2, 3] as $n) {
            foreach ($page("per_page=2&page={$n}&ordre=asc")->json('data') as $m) {
                $lus[] = [$m['libelle'], $m['solde']];
            }
        }
        $this->assertSame([
            ['E1', '1000.00'], ['E2', '700.00'], ['E3', '1200.00'], ['E4', '1000.00'], ['E5', '1700.00'],
        ], $lus);

        // Une période restreint ce qu'on montre, pas le solde.
        $periode = $page("per_page=2&page=2&ordre=asc&du={$this->jour(20)}&au={$this->jour(6)}");
        $this->assertSame([['E4', '1000.00']], array_map(fn ($m) => [$m['libelle'], $m['solde']], $periode->json('data')));
        $periode->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.solde_debut', '1000.00')
            ->assertJsonPath('meta.solde_fin', '1000.00');

        // Une borne de fin seule suffit (sans début).
        $page("au={$this->jour(6)}")->assertJsonPath('meta.total', 4)->assertJsonPath('data.0.solde', '1000.00');

        $premiere = $page('per_page=1')->json('data.0');
        $this->assertSame(['OD', '700.00', '0.00', false], [$premiere['journal'], $premiere['debit'], $premiere['credit'], $premiere['pointee']]);
        $this->assertStringStartsWith('OD-', $premiere['numero']);
    }

    public function test_un_mouvement_ouvre_sa_piece_et_nomme_son_tiers(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $this->withToken($a['token'])->putJson('/api/v1/parametres', ['features' => ['effets' => true]])->assertOk();
        $bmce = $this->creerTresorerie($a['token'], ['type' => 'banque', 'libelle' => 'BMCE']);

        $client = $this->client($a['token'], 'Client Sabra');
        $facture = $this->pieceVente($a['token'], $client);
        $this->withToken($a['token'])->postJson("/api/v1/ventes/documents/{$facture['id']}/paiements", [
            'montant' => 1200, 'mode' => 'virement', 'compte_tresorerie_id' => $bmce['id'],
        ])->assertOk();

        $achat = $this->factureAchat($a['token'], $this->fournisseur($a['token'], 'Papeterie Nour'));
        $this->withToken($a['token'])->postJson("/api/v1/achats/documents/{$achat['id']}/paiements", [
            'montant' => 500, 'mode' => 'virement', 'compte_tresorerie_id' => $bmce['id'],
        ])->assertOk();

        $effet = $this->withToken($a['token'])->postJson('/api/v1/effets', [
            'type' => 'recevoir', 'facture_id' => $this->pieceVente($a['token'], $client)['id'],
            'date_echeance' => now()->addDays(30)->toDateString(),
        ])->assertCreated()->json('data');
        $this->withToken($a['token'])->postJson("/api/v1/effets/{$effet['id']}/encaisser", ['compte_tresorerie_id' => $bmce['id']])->assertOk();

        $mouvements = collect($this->withToken($a['token'])->getJson("/api/v1/tresorerie/comptes/{$bmce['id']}/mouvements")->json('data'));
        $this->assertCount(3, $mouvements);

        $parType = $mouvements->keyBy(fn ($m) => $m['piece']['type']);
        $this->assertSame(['type' => 'vente', 'id' => $facture['id'], 'code' => $facture['code'], 'nature' => 'facture'], $parType['vente']['piece']);
        $this->assertSame('Client Sabra', $parType['vente']['tiers']['name']);
        $this->assertSame(['type' => 'achat', 'id' => $achat['id'], 'code' => $achat['code'], 'nature' => 'facture'], $parType['achat']['piece']);
        $this->assertSame('Papeterie Nour', $parType['achat']['tiers']['name']);
        $this->assertSame('500.00', $parType['achat']['credit']);
        $this->assertSame($effet['id'], $parType['effet']['piece']['id']);
        $this->assertSame('Client Sabra', $parType['effet']['tiers']['name']);
    }

    public function test_series_d_evolution_un_point_par_periode(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $principale = $this->principale($a['token'], 'banque');
        $caisse = $this->principale($a['token'], 'caisse');

        $mouvements = [[100, 1000], [50, 500], [10, -200], [0, 100]];
        foreach ($mouvements as [$il, $montant]) {
            $montant > 0
                ? $this->ecriture($a['token'], $this->jour($il), ['5141' => $montant], ['1111' => $montant])
                : $this->ecriture($a['token'], $this->jour($il), ['6131' => -$montant], ['5141' => -$montant]);
        }
        $this->ecriture($a['token'], $this->jour(3), ['5161' => 40], ['7124' => 40]);

        // Solde attendu à une date : la somme de ce qui la précède.
        $attendu = fn (string $date) => number_format(collect($mouvements)
            ->filter(fn ($m) => $this->jour($m[0]) <= $date)->sum(fn ($m) => $m[1]), 2, '.', '');

        foreach (['jour' => 90, 'semaine' => 13, 'mois' => 12] as $pas => $nombre) {
            $points = $this->withToken($a['token'])
                ->getJson("/api/v1/tresorerie/comptes/{$principale['id']}/evolution?pas={$pas}")
                ->assertOk()->assertJsonPath('data.pas', $pas)->json('data.points');

            $this->assertCount($nombre, $points, $pas);
            $this->assertSame(now()->toDateString(), end($points)['fin']);
            foreach ($points as $point) {
                $this->assertSame($attendu($point['fin']), $point['solde'], "{$pas} {$point['periode']}");
            }
        }

        $jours = $this->withToken($a['token'])->getJson("/api/v1/tresorerie/comptes/{$principale['id']}/evolution")->json('data.points');
        $this->assertSame($this->jour(89), $jours[0]['periode']);
        $this->assertSame('1000.00', $jours[0]['solde']); // l'apport d'il y a 100 jours est dans le départ
        $dix = collect($jours)->firstWhere('periode', $this->jour(10));
        $this->assertSame(['0.00', '200.00', '1300.00'], [$dix['entrees'], $dix['sorties'], $dix['solde']]);

        $mois = $this->withToken($a['token'])->getJson("/api/v1/tresorerie/comptes/{$principale['id']}/evolution?pas=mois")->json('data.points');
        $this->assertSame(now()->format('Y-m'), end($mois)['periode']);
        $this->assertSame(now()->startOfMonth()->subMonthsNoOverflow(11)->format('Y-m'), $mois[0]['periode']);

        // Le total : banques et caisses ; puis un seul type.
        $global = $this->withToken($a['token'])->getJson('/api/v1/tresorerie/evolution?pas=mois')->assertOk()->json('data.points');
        $this->assertSame('1440.00', end($global)['solde']);
        $this->assertSame($this->position($a['token'])['totaux']['general'], end($global)['solde']);
        $caisses = $this->withToken($a['token'])->getJson('/api/v1/tresorerie/evolution?pas=jour&type=caisse')->json('data.points');
        $this->assertSame('40.00', end($caisses)['solde']);
        $this->withToken($a['token'])->getJson("/api/v1/tresorerie/comptes/{$caisse['id']}/evolution?pas=jour&au={$this->jour(4)}")
            ->assertOk()->assertJsonPath('data.points.89.solde', '0.00');
    }

    public function test_les_flux_de_la_courbe_ignorent_les_virements_internes_et_les_annulations(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $banque = $this->principale($a['token'], 'banque');
        $caisse = $this->principale($a['token'], 'caisse');
        $this->ecriture($a['token'], $this->jour(4), ['5141' => 10000], ['1111' => 10000], 'Apport');
        $loyer = $this->withToken($a['token'])->postJson('/api/v1/tresorerie/operations', [
            'type' => 'depense', 'date' => $this->jour(2), 'montant' => 300, 'mode' => 'virement', 'categorie' => 'loyer',
        ])->assertCreated()->json('data');
        $this->withToken($a['token'])->postJson('/api/v1/tresorerie/virements', [
            'compte_source_id' => $banque['id'], 'compte_destination_id' => $caisse['id'], 'montant' => 2000, 'date' => $this->jour(1),
        ])->assertCreated();
        $this->withToken($a['token'])->postJson("/api/v1/tresorerie/operations/{$loyer['id']}/annuler", ['date' => $this->jour(0)])->assertOk();

        $points = fn (string $url) => collect($this->withToken($a['token'])->getJson($url)->assertOk()->json('data.points'))
            ->keyBy('periode')
            ->map(fn ($p) => [$p['entrees'], $p['sorties'], $p['solde']]);

        // Banques et caisses ensemble : le virement ne fait rien entrer ni
        // sortir ; le loyer annulé non plus — mais le solde, lui, a bien
        // manqué de 300 entre la dépense et son annulation.
        $global = $points('/api/v1/tresorerie/evolution?pas=jour');
        $this->assertSame(['10000.00', '0.00', '10000.00'], $global[$this->jour(4)]);
        $this->assertSame(['0.00', '0.00', '9700.00'], $global[$this->jour(2)]);
        $this->assertSame(['0.00', '0.00', '9700.00'], $global[$this->jour(1)]);
        $this->assertSame(['0.00', '0.00', '10000.00'], $global[$this->jour(0)]);

        // La banque seule voit le virement sortir.
        $seule = $points("/api/v1/tresorerie/comptes/{$banque['id']}/evolution?pas=jour");
        $this->assertSame(['0.00', '2000.00', '7700.00'], $seule[$this->jour(1)]);
        $this->assertSame(['0.00', '0.00', '8000.00'], $seule[$this->jour(0)]);

        // Par mois : 10 000 entrés, rien de sorti, le solde au centime.
        $mois = $points('/api/v1/tresorerie/evolution?pas=mois');
        $this->assertSame('10000.00', $mois->last()[2]);
        $this->assertSame('0.00', $mois->last()[1]);
    }

    public function test_sans_n_plus_1_series_et_position_a_nombre_de_requetes_constant(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $this->ecriture($a['token'], $this->jour(30), ['5141' => 1000], ['1111' => 1000]);
        $tenant = Tenant::find($a['tenant_id']);
        $contexte = app(TenantContext::class);

        $compter = function (\Closure $f) use ($contexte, $tenant): int {
            return $contexte->runAs($tenant, function () use ($f) {
                $n = 0;
                DB::listen(function () use (&$n) {
                    $n++;
                });
                $f();

                return $n;
            });
        };

        $compteId = $this->plan($a['token'])['5141'];
        $requetes = [];
        foreach (['jour', 'semaine', 'mois'] as $pas) {
            $requetes[$pas] = $compter(fn () => app(SoldesTresorerieService::class)->serie([$compteId], $pas, now()->toDateString()));
        }
        // Mêmes requêtes pour 90 jours que pour 12 mois : aucune par point.
        $this->assertSame($requetes['jour'], $requetes['mois']);
        $this->assertSame($requetes['jour'], $requetes['semaine']);
        $this->assertLessThanOrEqual(3, $requetes['jour']);

        $this->position($a['token']);
        $avant = $compter(fn () => app(PositionTresorerieService::class)->position(now()->toDateString()));
        foreach (['BMCE', 'CIH', 'Attijari'] as $nom) {
            $t = $this->creerTresorerie($a['token'], ['type' => 'banque', 'libelle' => $nom]);
            $this->ecriture($a['token'], $this->jour(2), [$t['compte']['code'] => 100], ['1111' => 100]);
        }
        $apres = $compter(fn () => app(PositionTresorerieService::class)->position(now()->toDateString()));
        $this->assertSame($avant, $apres);
    }

    public function test_les_a_nouveaux_de_cloture_ne_doublent_pas_le_solde(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $principale = $this->principale($a['token'], 'banque');
        $an = now()->year - 1;

        $this->ecriture($a['token'], "{$an}-03-10", ['5141' => 5000], ['1111' => 5000], 'Apport');
        $this->ecriture($a['token'], "{$an}-08-10", ['6131' => 1000], ['5141' => 1000], 'Loyer');
        $this->withToken($a['token'])->postJson('/api/v1/compta/exercices/cloturer', ['annee' => $an])->assertCreated();
        $this->ecriture($a['token'], $this->jour(0), ['5141' => 250], ['7124' => 250], 'Vente');

        // L'à-nouveau du 01/01 recopie 4 000 : compté une fois, pas deux.
        $this->assertSame('4250.00', $this->ligne($this->position($a['token']), 'Banque principale')['solde']);
        $this->assertSame('4000.00', $this->ligne($this->position($a['token'], "{$an}-12-31"), 'Banque principale')['solde']);

        $mouvements = $this->withToken($a['token'])->getJson("/api/v1/tresorerie/comptes/{$principale['id']}/mouvements")->json();
        $this->assertSame(3, $mouvements['meta']['total']);
        $this->assertSame(['Vente', 'Loyer', 'Apport'], array_column($mouvements['data'], 'libelle'));
        $this->assertSame(['4250.00', '4000.00', '5000.00'], array_column($mouvements['data'], 'solde'));

        // Même chiffre que le bilan (qui part de la période ouverte, AN compris).
        $this->assertSame('4250.00', $this->withToken($a['token'])->getJson('/api/v1/compta/etats-synthese')->json('bilan.tresorerie_actif'));
    }

    public function test_etats_de_synthese_et_tableau_de_bord_inchanges_pour_une_banque_unique(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $facture = $this->pieceVente($a['token'], $this->client($a['token']));
        $this->withToken($a['token'])->postJson("/api/v1/ventes/documents/{$facture['id']}/paiements", ['montant' => 700, 'mode' => 'virement'])->assertOk();
        $this->withToken($a['token'])->postJson("/api/v1/ventes/documents/{$facture['id']}/paiements", ['montant' => 200, 'mode' => 'especes'])->assertOk();

        $lire = fn () => [
            $this->withToken($a['token'])->getJson('/api/v1/compta/etats-synthese')->assertOk()->json(),
            $this->withToken($a['token'])->getJson('/api/v1/dashboard')->assertOk()->json('data.kpis.tresorerie'),
            $this->withToken($a['token'])->getJson('/api/v1/compta/balance')->assertOk()->json('data'),
        ];

        $avant = $lire();
        $p = $this->position($a['token']); // crée banque et caisse principales
        $this->assertSame($avant, $lire());

        $this->assertSame('900.00', $avant[0]['bilan']['tresorerie_actif']);
        $this->assertSame($avant[0]['bilan']['tresorerie_actif'], $p['totaux']['general']);
        $this->assertSame('700.00', $p['totaux']['banques']);
        $this->assertSame('200.00', $p['totaux']['caisses']);
    }

    public function test_le_transit_des_cheques_distingue_recus_et_emis(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $this->ecriture($a['token'], $this->jour(10), ['5141' => 50000], ['1111' => 50000], 'Apport');

        // Chèque client reçu : D 5111 5 000.
        $facture = $this->pieceVente($a['token'], $this->client($a['token']), 'facture', 5000);
        $this->withToken($a['token'])->postJson("/api/v1/ventes/documents/{$facture['id']}/paiements", ['montant' => 5000, 'mode' => 'cheque', 'date_paiement' => $this->jour(2)])->assertOk();
        // Chèque fournisseur émis SANS banque AVANT le 24/11/2026 : C 5111
        // 3 000. Ces écritures-là ne sont pas réécrites ; un règlement d'après
        // irait en banque (TresorerieReglementsTest), on rejoue donc l'ancienne.
        $this->ecriture($a['token'], $this->jour(2), ['4411' => 3000], ['5111' => 3000], 'Chèque fournisseur (ancien)');
        // Remise de 1 000 de chèques reçus, puis débit constaté de 500 du chèque émis.
        $this->ecriture($a['token'], $this->jour(0), ['5141' => 1000], ['5111' => 1000], 'Remise');
        $this->ecriture($a['token'], $this->jour(0), ['5111' => 500], ['5141' => 500], 'Chèque débité');

        $p = $this->position($a['token']);
        $transit = collect($p['hors_comptes'])->firstWhere('nature', 'cheques_a_encaisser');

        // Le net (1 500) n'est pas « des chèques reçus » : 4 000 restent à
        // remettre, 2 500 émis n'ont encore touché aucune banque.
        $this->assertSame('1500.00', $transit['solde']);
        $this->assertSame(['recus' => '4000.00', 'emis' => '2500.00'], $transit['cheques']);
        $this->assertSame('50500.00', $p['totaux']['banques']);
        $this->assertSame('52000.00', $p['total_classe_5']);

        // À une date passée : avant la remise et le débit.
        $hier = collect($this->position($a['token'], $this->jour(1))['hors_comptes'])->firstWhere('nature', 'cheques_a_encaisser');
        $this->assertSame(['recus' => '5000.00', 'emis' => '3000.00'], $hier['cheques']);
    }

    public function test_le_kpi_tresorerie_du_tableau_de_bord_est_le_total_de_la_position(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $this->creerTresorerie($a['token'], ['type' => 'banque', 'libelle' => 'BMCE']);
        // 5141 à 10 000, BMCE à découvert de 3 000, 5111 à 500 : l'actif de
        // trésorerie du bilan dirait 10 500 ; la position, 7 000.
        $this->ecriture($a['token'], $this->jour(5), ['5141' => 10000], ['1111' => 10000]);
        $this->ecriture($a['token'], $this->jour(4), ['6131' => 3000], ['514101' => 3000]);
        $this->ecriture($a['token'], $this->jour(3), ['5111' => 500], ['3421' => 500]);

        $general = $this->position($a['token'])['totaux']['general'];
        $this->assertSame('7000.00', $general);
        $this->assertEquals((float) $general, $this->withToken($a['token'])->getJson('/api/v1/dashboard')->assertOk()->json('data.kpis.tresorerie.value'));
    }

    public function test_une_entreprise_ne_voit_que_sa_position(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $b = $this->entreprise('Brik', 'b@brik.ma');
        $this->creerTresorerie($a['token'], ['type' => 'banque', 'libelle' => 'BMCE Atlas']);
        $this->ecriture($a['token'], $this->jour(3), ['5141' => 5000, '514101' => 700], ['1111' => 5700]);
        $this->ecriture($a['token'], $this->jour(3), ['5111' => 90], ['3421' => 90]);

        $p = $this->position($b['token']);
        $this->assertSame(['Banque principale', 'Caisse principale'], array_column($p['comptes'], 'libelle'));
        $this->assertSame('0.00', $p['totaux']['general']);
        $this->assertSame('0.00', $p['total_classe_5']);
        $this->assertSame('0.00', $p['hors_comptes'][0]['solde']);

        $principaleB = $this->principale($b['token'], 'banque');
        $this->withToken($b['token'])->getJson("/api/v1/tresorerie/comptes/{$principaleB['id']}/mouvements")
            ->assertOk()->assertJsonPath('meta.total', 0);
        $this->assertSame('0.00', collect($this->withToken($b['token'])->getJson('/api/v1/tresorerie/evolution')->json('data.points'))->last()['solde']);

        $this->assertSame('5700.00', $this->position($a['token'])['totaux']['general']);
    }
}
