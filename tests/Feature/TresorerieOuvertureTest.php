<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\MonteTresorerie;
use Tests\TestCase;

/**
 * Solde d'ouverture d'une banque ou d'une caisse : contre un compte d'attente
 * (4497 / 3497) au journal OD, une seule fois, jamais après des mouvements,
 * modifiable et annulable tant qu'il n'est pas pointé — et le refus
 * d'annuler une opération lettrée.
 */
class TresorerieOuvertureTest extends TestCase
{
    use MonteTresorerie, RefreshDatabase;

    private function jour(int $ilYA): string
    {
        return now()->subDays($ilYA)->toDateString();
    }

    /** @param  array<string, mixed>  $donnees */
    private function ouvrir(string $token, int $compte, array $donnees, string $methode = 'postJson'): TestResponse
    {
        return $this->withToken($token)->{$methode}("/api/v1/tresorerie/comptes/{$compte}/ouverture", $donnees);
    }

    /** @return array<string, string> libellé du compte de trésorerie => solde */
    private function soldes(string $token): array
    {
        return collect($this->withToken($token)->getJson('/api/v1/tresorerie/position')->assertOk()->json('data.comptes'))->pluck('solde', 'libelle')->all();
    }

    private function lignes(array $ecriture): array
    {
        return array_map(fn ($l) => [$l['compte']['code'], $l['debit'], $l['credit']], $ecriture['lignes']);
    }

    public function test_solde_d_ouverture_contre_le_compte_d_attente_une_seule_fois(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $banque = $this->principale($a['token'], 'banque');

        $contexte = $this->withToken($a['token'])->getJson("/api/v1/tresorerie/comptes/{$banque['id']}/ouverture")->assertOk()->json('data');
        $this->assertNull($contexte['ouverture']);
        $this->assertNull($contexte['premier_mouvement']);

        $ouverture = $this->ouvrir($a['token'], $banque['id'], ['date' => $this->jour(30), 'montant' => 25000])->assertCreated()->json('data');
        $this->assertSame(['ouverture', 'debiteur', '25000.00'], [$ouverture['type'], $ouverture['sens'], $ouverture['montant']]);
        $this->assertSame('OUV-'.substr($this->jour(30), 0, 4).'-00001', $ouverture['code']);
        $this->assertSame('4497', $ouverture['compte_contrepartie']['code']);
        $this->assertSame('OD', $ouverture['ecritures'][0]['journal']);
        $this->assertSame([['5141', '25000.00', '0.00'], ['4497', '0.00', '25000.00']], $this->lignes($ouverture['ecritures'][0]));
        $this->assertSame('25000.00', $this->soldes($a['token'])['Banque principale']);

        // Une seule fois.
        $this->ouvrir($a['token'], $banque['id'], ['date' => $this->jour(40), 'montant' => 1])
            ->assertUnprocessable()->assertJsonValidationErrors('ouverture');
        $this->assertSame($ouverture['id'], $this->withToken($a['token'])->getJson("/api/v1/tresorerie/comptes/{$banque['id']}/ouverture")->json('data.ouverture.id'));

        // Découvert d'ouverture d'une banque : D 3497 / C banque.
        $bmce = $this->creerTresorerie($a['token'], ['type' => 'banque', 'libelle' => 'BMCE']);
        $decouvert = $this->ouvrir($a['token'], $bmce['id'], ['date' => $this->jour(30), 'montant' => 800, 'sens' => 'crediteur'])->assertCreated()->json('data');
        $this->assertSame([['3497', '800.00', '0.00'], ['514101', '0.00', '800.00']], array_reverse($this->lignes($decouvert['ecritures'][0])));
        $this->assertSame('-800.00', $this->soldes($a['token'])['BMCE']);

        // Une caisse n'est jamais à découvert.
        $caisse = $this->principale($a['token'], 'caisse');
        $this->ouvrir($a['token'], $caisse['id'], ['date' => $this->jour(30), 'montant' => 100, 'sens' => 'crediteur'])
            ->assertUnprocessable()->assertJsonValidationErrors('sens');
        $this->ouvrir($a['token'], $caisse['id'], ['date' => $this->jour(30), 'montant' => 1500])->assertCreated();
        $this->assertSame(['Banque principale' => '25000.00', 'BMCE' => '-800.00', 'Caisse principale' => '1500.00'], $this->soldes($a['token']));
    }

    public function test_refuse_apres_un_mouvement_du_compte(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $banque = $this->principale($a['token'], 'banque');
        $facture = $this->pieceVente($a['token'], $this->client($a['token']), 'facture', 1000, $this->jour(10));
        $this->withToken($a['token'])->postJson("/api/v1/ventes/documents/{$facture['id']}/paiements", [
            'montant' => 1200, 'mode' => 'virement', 'date_paiement' => $this->jour(10),
        ])->assertOk();

        $contexte = $this->withToken($a['token'])->getJson("/api/v1/tresorerie/comptes/{$banque['id']}/ouverture")->json('data');
        $this->assertSame($this->jour(10), $contexte['premier_mouvement']);
        $this->assertSame($this->jour(11), $contexte['date_proposee']);

        $this->ouvrir($a['token'], $banque['id'], ['date' => $this->jour(9), 'montant' => 5000])
            ->assertUnprocessable()->assertJsonValidationErrors('date');
        // Le jour même du premier mouvement, ou avant : permis.
        $this->ouvrir($a['token'], $banque['id'], ['date' => $this->jour(11), 'montant' => 5000])->assertCreated();
        $this->assertSame('6200.00', $this->soldes($a['token'])['Banque principale']);
    }

    public function test_refuse_dans_le_futur_et_sur_un_compte_deja_ouvert_par_la_reprise_de_balance(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $banque = $this->principale($a['token'], 'banque');
        $bmce = $this->creerTresorerie($a['token'], ['type' => 'banque', 'libelle' => 'BMCE']);

        $this->ouvrir($a['token'], $bmce['id'], ['date' => now()->addDay()->toDateString(), 'montant' => 10])
            ->assertUnprocessable()->assertJsonValidationErrors('date');
        $this->assertSame(now()->toDateString(), $this->withToken($a['token'])->getJson("/api/v1/tresorerie/comptes/{$bmce['id']}/ouverture")->json('data.date_max'));

        // La reprise de balance ouvre 5141 au 01/01 : c'est SON solde d'ouverture.
        $annee = now()->year;
        $this->withToken($a['token'])->post('/api/v1/compta/ouverture/importer', [
            'fichier' => UploadedFile::fake()->createWithContent('balance.csv', "Compte,Libelle,Debit,Credit\n5141,Banque,25000,\n1111,Capital,,25000\n"),
        ])->assertCreated();

        $contexte = $this->withToken($a['token'])->getJson("/api/v1/tresorerie/comptes/{$banque['id']}/ouverture")->json('data');
        $this->assertSame("{$annee}-01-01", $contexte['reprise_de_balance']['date']);
        $this->assertStringStartsWith("AN-{$annee}-", $contexte['reprise_de_balance']['numero']);

        // Même daté AVANT la reprise : refusé, la banque compterait deux fois.
        $this->ouvrir($a['token'], $banque['id'], ['date' => ($annee - 1).'-12-31', 'montant' => 25000])
            ->assertUnprocessable()->assertJsonValidationErrors('ouverture');
        $this->assertSame('25000.00', $this->soldes($a['token'])['Banque principale']);

        // BMCE, que la reprise ne touche pas, s'ouvre.
        $this->assertNull($this->withToken($a['token'])->getJson("/api/v1/tresorerie/comptes/{$bmce['id']}/ouverture")->json('data.reprise_de_balance'));
        $this->ouvrir($a['token'], $bmce['id'], ['date' => $this->jour(5), 'montant' => 300])->assertCreated();
    }

    public function test_le_premier_releve_d_un_compte_ouvert_se_rapproche_sans_ecart(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $plan = $this->plan($a['token']);
        $banque = $this->principale($a['token'], 'banque');
        $this->ouvrir($a['token'], $banque['id'], ['date' => $this->jour(20), 'montant' => 25000])->assertCreated();
        $this->withToken($a['token'])->postJson('/api/v1/tresorerie/operations', [
            'type' => 'depense', 'date' => $this->jour(10), 'montant' => 75, 'mode' => 'prelevement', 'categorie' => 'frais_bancaires',
        ])->assertCreated();

        // Le relevé porte le solde de départ en EN-TÊTE, et ses seuls mouvements.
        $releve = $this->withToken($a['token'])->post('/api/v1/compta/rapprochement/import', [
            'compte_id' => $plan['5141'],
            'fichier' => UploadedFile::fake()->createWithContent('releve.csv', "Date,Libelle,Debit,Credit
{$this->jour(10)},Frais tenue de compte,75,
"),
            'date_debut' => $this->jour(20), 'date_fin' => $this->jour(0),
            'solde_initial' => 25000, 'solde_final' => 24925,
        ])->assertCreated()->json('data.statement.id');
        $this->withToken($a['token'])->postJson("/api/v1/compta/rapprochement/{$releve}/auto")->assertOk()->assertJsonPath('pointees', 1);

        // Le solde d'ouverture compte dans le solde comptable, pas dans ce qui
        // reste à pointer : aucune ligne de relevé ne lui répondra.
        $etat = $this->withToken($a['token'])->getJson("/api/v1/compta/rapprochement/{$releve}")->assertOk()->json('data');
        $this->assertSame(
            ['comptable' => '24925.00', 'releve' => '24925.00', 'rapproche' => '24925.00', 'ecart' => '0.00', 'releve_non_pointe' => '0.00', 'compta_non_pointe' => '0.00'],
            $etat['soldes'],
        );
        // Listé à part, pointable si un relevé portait son report en ligne.
        $this->assertSame([[true, '25000.00']], array_map(fn ($e) => [$e['solde_initial'], $e['montant']], $etat['ecritures_non_pointees']));
        $position = collect($this->withToken($a['token'])->getJson('/api/v1/tresorerie/position')->json('data.comptes'))->firstWhere('libelle', 'Banque principale');
        $this->assertSame(0, $position['lignes_non_pointees']);
    }

    public function test_la_reprise_de_balance_refuse_un_compte_deja_ouvert_en_tresorerie(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $b = $this->entreprise('Brik', 'b@brik.ma');
        $bmce = $this->creerTresorerie($a['token'], ['type' => 'banque', 'libelle' => 'BMCE']);
        $ouverture = $this->ouvrir($a['token'], $bmce['id'], ['date' => now()->startOfYear()->toDateString(), 'montant' => 25000])->assertCreated()->json('data');
        $code = $bmce['compte']['code'];
        $balance = fn () => UploadedFile::fake()->createWithContent('balance.csv', "Compte,Libelle,Debit,Credit
{$code},BMCE,25000,
1111,Capital,,25000
");

        // L'aperçu le signale, l'import le refuse en nommant la pièce.
        $apercu = $this->withToken($a['token'])->post('/api/v1/compta/ouverture/previsualiser', ['fichier' => $balance()])->assertOk()->json('lignes');
        $this->assertSame([$ouverture['code'], null], array_column($apercu, 'ouverture_tresorerie'));
        $refus = $this->withToken($a['token'])->post('/api/v1/compta/ouverture/importer', ['fichier' => $balance()])
            ->assertUnprocessable()->assertJsonValidationErrors('fichier');
        $this->assertStringContainsString($ouverture['code'], $refus->json('errors.fichier.0'));
        $this->assertSame('25000.00', $this->soldes($a['token'])['BMCE']);

        // Une autre entreprise, sans ouverture de trésorerie, importe la même balance.
        $this->withToken($b['token'])->post('/api/v1/compta/ouverture/importer', [
            'fichier' => UploadedFile::fake()->createWithContent('balance.csv', "Compte,Libelle,Debit,Credit
{$code},BMCE,25000,
1111,Capital,,25000
"),
        ])->assertCreated();

        // Annulée (contre-passation à sa date), l'ouverture laisse passer la reprise.
        $this->withToken($a['token'])->postJson("/api/v1/tresorerie/operations/{$ouverture['id']}/annuler")->assertOk();
        $this->withToken($a['token'])->post('/api/v1/compta/ouverture/importer', ['fichier' => $balance()])->assertCreated();
        $this->assertSame('25000.00', $this->soldes($a['token'])['BMCE']);
    }

    public function test_modifier_contre_passe_l_ancien_a_sa_date_puis_annuler_et_ressaisir(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $banque = $this->principale($a['token'], 'banque');
        $premiere = $this->ouvrir($a['token'], $banque['id'], ['date' => $this->jour(20), 'montant' => 1000])->assertCreated()->json('data');

        $seconde = $this->ouvrir($a['token'], $banque['id'], ['date' => $this->jour(25), 'montant' => 1300], 'putJson')->assertOk()->json('data');
        $this->assertNotSame($premiere['id'], $seconde['id']);
        $this->assertSame('1300.00', $this->soldes($a['token'])['Banque principale']);

        // L'ancienne est annulée, contre-passée À SA DATE (pas aujourd'hui).
        $ancienne = $this->withToken($a['token'])->getJson("/api/v1/tresorerie/operations/{$premiere['id']}")->json('data');
        $this->assertSame('annulee', $ancienne['statut']);
        $this->assertSame($this->jour(20), $ancienne['annulation']['date']);
        $this->assertSame([['5141', '0.00', '1000.00'], ['4497', '1000.00', '0.00']], $this->lignes($ancienne['ecritures'][1]));
        // Le grand livre garde les trois écritures.
        $this->assertSame(3, collect($this->withToken($a['token'])->getJson('/api/v1/compta/ecritures?journal=OD')->json('data'))->count());

        // Annulée par la voie commune, elle aussi à sa date ; puis ressaisie.
        $this->withToken($a['token'])->postJson("/api/v1/tresorerie/operations/{$seconde['id']}/annuler", ['date' => $this->jour(0)])
            ->assertOk()->assertJsonPath('data.annulation.date', $this->jour(25));
        $this->assertSame('0.00', $this->soldes($a['token'])['Banque principale']);
        $this->assertNull($this->withToken($a['token'])->getJson("/api/v1/tresorerie/comptes/{$banque['id']}/ouverture")->json('data.ouverture'));
        // Les ouvertures annulées ne comptent pas comme des mouvements.
        $this->ouvrir($a['token'], $banque['id'], ['date' => $this->jour(30), 'montant' => 700])->assertCreated();
        $this->assertSame('700.00', $this->soldes($a['token'])['Banque principale']);

        // Rien à modifier sur un compte qui n'a pas d'ouverture.
        $bmce = $this->creerTresorerie($a['token'], ['type' => 'banque', 'libelle' => 'BMCE']);
        $this->ouvrir($a['token'], $bmce['id'], ['date' => $this->jour(30), 'montant' => 1], 'putJson')
            ->assertUnprocessable()->assertJsonValidationErrors('ouverture');
    }

    public function test_une_ouverture_pointee_ne_se_modifie_plus(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $plan = $this->plan($a['token']);
        $banque = $this->principale($a['token'], 'banque');
        $ouverture = $this->ouvrir($a['token'], $banque['id'], ['date' => $this->jour(20), 'montant' => 900])->assertCreated()->json('data');

        $releve = $this->withToken($a['token'])->post('/api/v1/compta/rapprochement/import', [
            'compte_id' => $plan['5141'],
            'fichier' => UploadedFile::fake()->createWithContent('releve.csv', "Date,Libelle,Debit,Credit\n{$this->jour(20)},Solde reporte,,900\n"),
            'date_fin' => $this->jour(0),
            'solde_final' => 900,
        ])->assertCreated()->json('data.statement.id');
        $this->withToken($a['token'])->postJson("/api/v1/compta/rapprochement/{$releve}/auto")->assertOk()->assertJsonPath('pointees', 1);

        $this->ouvrir($a['token'], $banque['id'], ['date' => $this->jour(20), 'montant' => 950], 'putJson')
            ->assertUnprocessable()->assertJsonValidationErrors('operation');
        $this->withToken($a['token'])->postJson("/api/v1/tresorerie/operations/{$ouverture['id']}/annuler")
            ->assertUnprocessable()->assertJsonValidationErrors('operation');
        $this->assertSame('900.00', $this->soldes($a['token'])['Banque principale']);
    }

    public function test_annulation_refusee_tant_qu_une_ligne_est_lettree(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $associe = $this->client($a['token'], 'M. Alaoui');
        $apport = $this->withToken($a['token'])->postJson('/api/v1/tresorerie/operations', [
            'type' => 'recette', 'date' => $this->jour(5), 'montant' => 2000, 'mode' => 'virement', 'categorie' => 'apport_associe', 'tiers_id' => $associe,
        ])->assertCreated()->json('data');
        $retour = $this->withToken($a['token'])->postJson('/api/v1/tresorerie/operations', [
            'type' => 'depense', 'date' => $this->jour(2), 'montant' => 2000, 'mode' => 'virement', 'categorie' => 'remboursement_associe', 'tiers_id' => $associe,
        ])->assertCreated()->json('data');

        $ligne = fn (array $op) => collect($op['ecritures'][0]['lignes'])->firstWhere('compte.code', '4463')['id'];
        $this->withToken($a['token'])->postJson('/api/v1/compta/lettrage', ['ligne_ids' => [$ligne($apport), $ligne($retour)]])->assertOk();

        $this->withToken($a['token'])->postJson("/api/v1/tresorerie/operations/{$retour['id']}/annuler")
            ->assertUnprocessable()->assertJsonValidationErrors('operation');
        $this->assertStringContainsString('lettrée', $this->withToken($a['token'])->getJson("/api/v1/tresorerie/operations/{$retour['id']}")->json('data.raison_non_annulable'));
    }

    public function test_une_entreprise_ne_saisit_ni_ne_lit_l_ouverture_d_une_autre(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $b = $this->entreprise('Brik', 'b@brik.ma');
        $banqueA = $this->principale($a['token'], 'banque');
        $this->ouvrir($a['token'], $banqueA['id'], ['date' => $this->jour(5), 'montant' => 100])->assertCreated();

        $this->withToken($b['token'])->getJson("/api/v1/tresorerie/comptes/{$banqueA['id']}/ouverture")->assertNotFound();
        $this->ouvrir($b['token'], $banqueA['id'], ['date' => $this->jour(5), 'montant' => 100])->assertNotFound();
        $this->ouvrir($b['token'], $banqueA['id'], ['date' => $this->jour(5), 'montant' => 100], 'putJson')->assertNotFound();
        $this->assertSame('0.00', $this->withToken($b['token'])->getJson('/api/v1/tresorerie/position')->json('data.totaux.general'));

        // Lecture seule : lit le contexte, ne saisit pas.
        $lecture = $this->jetonPourRole($a['tenant_id'], 'lecture');
        $this->withToken($lecture)->getJson("/api/v1/tresorerie/comptes/{$banqueA['id']}/ouverture")->assertOk();
        $this->ouvrir($lecture, $banqueA['id'], ['date' => $this->jour(5), 'montant' => 100], 'putJson')->assertForbidden();
    }
}
