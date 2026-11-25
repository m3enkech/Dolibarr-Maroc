<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MonteTresorerie;
use Tests\TestCase;

/**
 * Règlements et comptes de trésorerie : sans compte choisi, l'écriture va sur
 * le mapping du mode (modifié ou non) — un chèque REÇU en 5111, un chèque
 * ÉMIS sur la banque par défaut depuis le 24/11/2026 ; avec un compte choisi,
 * sur son compte comptable — s'il est de l'entreprise, actif et compatible
 * avec le mode.
 */
class TresorerieReglementsTest extends TestCase
{
    use MonteTresorerie, RefreshDatabase;

    private function encaisser(string $token, int $documentId, float $montant, string $mode, ?int $compte = null)
    {
        return $this->withToken($token)->postJson("/api/v1/ventes/documents/{$documentId}/paiements", array_filter([
            'montant' => $montant, 'mode' => $mode, 'compte_tresorerie_id' => $compte,
        ], fn ($v) => $v !== null));
    }

    private function regler(string $token, int $documentId, float $montant, string $mode, ?int $compte = null)
    {
        return $this->withToken($token)->postJson("/api/v1/achats/documents/{$documentId}/paiements", array_filter([
            'montant' => $montant, 'mode' => $mode, 'compte_tresorerie_id' => $compte,
        ], fn ($v) => $v !== null));
    }

    /** Montant porté au débit (ou au crédit) d'un compte par les écritures BQ. */
    private function surCompte(string $token, string $code, string $sens = 'debit'): string
    {
        return number_format($this->lignesBq($token)->where('compte_code', $code)->sum(fn ($l) => (float) $l[$sens]), 2, '.', '');
    }

    public function test_encaissement_sans_compte_choisi_inchange(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        // La trésorerie existe déjà (création paresseuse) : elle ne change rien.
        $this->tresoreries($a['token']);
        $facture = $this->pieceVente($a['token'], $this->client($a['token']));

        $this->encaisser($a['token'], $facture['id'], 100, 'virement')->assertOk()
            ->assertJsonPath('data.paiements.0.compte_tresorerie_id', null);
        $this->encaisser($a['token'], $facture['id'], 200, 'carte')->assertOk();
        $this->encaisser($a['token'], $facture['id'], 300, 'especes')->assertOk();
        $this->encaisser($a['token'], $facture['id'], 400, 'cheque')->assertOk();
        $this->encaisser($a['token'], $facture['id'], 50, 'autre')->assertOk();

        $this->assertSame('350.00', $this->surCompte($a['token'], '5141'));
        $this->assertSame('300.00', $this->surCompte($a['token'], '5161'));
        $this->assertSame('400.00', $this->surCompte($a['token'], '5111'));
    }

    public function test_sans_choix_le_mapping_modifie_par_l_entreprise_est_respecte(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $this->plan($a['token']);
        $bmce = $this->compteDuPlan($a['token'], '5142', 'BMCE');
        $caisse2 = $this->compteDuPlan($a['token'], '5162', 'Caisse 2');
        $this->withToken($a['token'])->putJson('/api/v1/compta/mappings', ['cle' => 'banque', 'compte_id' => $bmce])->assertOk();
        $this->withToken($a['token'])->putJson('/api/v1/compta/mappings', ['cle' => 'caisse', 'compte_id' => $caisse2])->assertOk();

        $facture = $this->pieceVente($a['token'], $this->client($a['token']));
        $this->encaisser($a['token'], $facture['id'], 100, 'virement')->assertOk();
        $this->encaisser($a['token'], $facture['id'], 30, 'especes')->assertOk();

        $achat = $this->factureAchat($a['token'], $this->fournisseur($a['token']));
        $this->regler($a['token'], $achat['id'], 70, 'virement')->assertOk();

        $this->assertSame('100.00', $this->surCompte($a['token'], '5142'));
        $this->assertSame('30.00', $this->surCompte($a['token'], '5162'));
        $this->assertSame('70.00', $this->surCompte($a['token'], '5142', 'credit'));
        $this->assertSame('0.00', $this->surCompte($a['token'], '5141'));
    }

    public function test_encaissement_sur_la_banque_ou_la_caisse_choisie(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $bmce = $this->creerTresorerie($a['token'], ['type' => 'banque', 'libelle' => 'BMCE']);
        $magasin = $this->creerTresorerie($a['token'], ['type' => 'caisse', 'libelle' => 'Caisse magasin']);
        $facture = $this->pieceVente($a['token'], $this->client($a['token']));

        $reponse = $this->encaisser($a['token'], $facture['id'], 500, 'virement', $bmce['id'])->assertOk();
        $this->assertSame(['id' => $bmce['id'], 'libelle' => 'BMCE', 'type' => 'banque'], $reponse->json('data.paiements.0.compte_tresorerie'));
        $this->encaisser($a['token'], $facture['id'], 120, 'especes', $magasin['id'])->assertOk();

        $this->assertSame('500.00', $this->surCompte($a['token'], '514101'));
        $this->assertSame('120.00', $this->surCompte($a['token'], '516101'));
        $this->assertSame('0.00', $this->surCompte($a['token'], '5141'));
        $this->assertSame('0.00', $this->surCompte($a['token'], '5161'));

        // La fiche de la facture relit le compte choisi.
        $paiements = collect($this->withToken($a['token'])->getJson("/api/v1/ventes/documents/{$facture['id']}")->json('data.paiements'));
        $this->assertSame('BMCE', $paiements->firstWhere('montant', '500.00')['compte_tresorerie']['libelle']);
        $this->assertSame('caisse', $paiements->firstWhere('montant', '120.00')['compte_tresorerie']['type']);
    }

    public function test_compte_incompatible_desactive_ou_etranger_refuse_sans_rien_ecrire(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $b = $this->entreprise('Brik', 'b@brik.ma');
        $bmce = $this->creerTresorerie($a['token'], ['type' => 'banque', 'libelle' => 'BMCE']);
        $caisse = $this->principale($a['token'], 'caisse');
        $ferme = $this->creerTresorerie($a['token'], ['type' => 'banque', 'libelle' => 'Fermé']);
        $this->withToken($a['token'])->putJson("/api/v1/tresorerie/comptes/{$ferme['id']}", ['actif' => false])->assertOk();
        $banqueB = $this->creerTresorerie($b['token'], ['type' => 'banque', 'libelle' => 'Banque de B']);
        $facture = $this->pieceVente($a['token'], $this->client($a['token']));

        $refus = fn (string $mode, int $compte) => $this->encaisser($a['token'], $facture['id'], 100, $mode, $compte)
            ->assertUnprocessable()->assertJsonValidationErrors('compte_tresorerie_id');

        $refus('especes', $bmce['id']);        // des espèces ne vont pas en banque
        $refus('virement', $caisse['id']);     // un virement ne va pas en caisse
        $refus('carte', $caisse['id']);
        $refus('cheque', $bmce['id']);         // un chèque reçu transite par 5111
        $refus('virement', $ferme['id']);      // désactivé
        $refus('virement', $banqueB['id']);    // autre entreprise
        $refus('virement', 999999);            // inexistant

        $this->assertSame(0, $this->lignesBq($a['token'])->count());
        $this->withToken($a['token'])->getJson("/api/v1/ventes/documents/{$facture['id']}")
            ->assertJsonPath('data.reste_a_payer', '1200.00');
        // Et la banque de B n'a rien reçu.
        $this->assertSame(0, $this->lignesBq($b['token'])->count());
    }

    public function test_remboursement_d_avoir_par_cheque_tire_sur_la_banque_choisie(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $bmce = $this->creerTresorerie($a['token'], ['type' => 'banque', 'libelle' => 'BMCE']);
        $avoir = $this->pieceVente($a['token'], $this->client($a['token']), 'avoir', 100);

        // Un chèque ÉMIS (remboursement) est tiré sur une banque : permis.
        $this->encaisser($a['token'], $avoir['id'], 120, 'cheque', $bmce['id'])->assertOk();
        $this->assertSame('120.00', $this->surCompte($a['token'], '514101', 'credit'));
    }

    public function test_reglement_fournisseur_avec_et_sans_compte(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $bmce = $this->creerTresorerie($a['token'], ['type' => 'banque', 'libelle' => 'BMCE']);
        $caisse = $this->principale($a['token'], 'caisse');
        $achat = $this->factureAchat($a['token'], $this->fournisseur($a['token']));

        // Sans choix : la banque par défaut, pour le virement comme pour le
        // chèque émis (plus 5111 depuis le 24/11/2026).
        $this->regler($a['token'], $achat['id'], 100, 'virement')->assertOk()
            ->assertJsonPath('data.paiements.0.compte_tresorerie_id', null);
        $this->regler($a['token'], $achat['id'], 200, 'cheque')->assertOk();

        // Choisi : le chèque émis est tiré sur la banque désignée.
        $this->regler($a['token'], $achat['id'], 300, 'virement', $bmce['id'])->assertOk();
        $paiements = collect($this->regler($a['token'], $achat['id'], 400, 'cheque', $bmce['id'])->assertOk()->json('data.paiements'));
        $this->assertSame('BMCE', $paiements->firstWhere('montant', '400.00')['compte_tresorerie']['libelle']);
        $this->assertNull($paiements->firstWhere('montant', '200.00')['compte_tresorerie']);
        $this->regler($a['token'], $achat['id'], 50, 'especes', $caisse['id'])->assertOk();

        $this->assertSame('300.00', $this->surCompte($a['token'], '5141', 'credit'));
        $this->assertSame('0.00', $this->surCompte($a['token'], '5111', 'credit'));
        $this->assertSame('700.00', $this->surCompte($a['token'], '514101', 'credit'));
        $this->assertSame('50.00', $this->surCompte($a['token'], '5161', 'credit'));

        $this->regler($a['token'], $achat['id'], 10, 'especes', $bmce['id'])
            ->assertUnprocessable()->assertJsonValidationErrors('compte_tresorerie_id');
        $this->regler($a['token'], $achat['id'], 10, 'cheque', $caisse['id'])
            ->assertUnprocessable()->assertJsonValidationErrors('compte_tresorerie_id');
    }

    public function test_effets_a_l_echeance_sur_la_banque_choisie_ou_par_defaut(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $this->withToken($a['token'])->putJson('/api/v1/parametres', ['features' => ['effets' => true]])->assertOk();
        $bmce = $this->creerTresorerie($a['token'], ['type' => 'banque', 'libelle' => 'BMCE']);
        $caisse = $this->principale($a['token'], 'caisse');
        $client = $this->client($a['token']);
        $echeance = now()->addDays(30)->toDateString();

        $effet = fn (int $factureId, string $type) => $this->withToken($a['token'])->postJson('/api/v1/effets', [
            'type' => $type, 'facture_id' => $factureId, 'date_echeance' => $echeance,
        ])->assertCreated()->json('data');

        $choisi = $effet($this->pieceVente($a['token'], $client)['id'], 'recevoir');
        $defaut = $effet($this->pieceVente($a['token'], $client)['id'], 'recevoir');
        $aPayer = $effet($this->factureAchat($a['token'], $this->fournisseur($a['token']))['id'], 'payer');

        // Une traite est domiciliée : jamais une caisse.
        $this->withToken($a['token'])->postJson("/api/v1/effets/{$choisi['id']}/encaisser", ['compte_tresorerie_id' => $caisse['id']])
            ->assertUnprocessable()->assertJsonValidationErrors('compte_tresorerie_id');
        $this->withToken($a['token'])->getJson('/api/v1/effets')->assertJsonPath('data.0.statut', 'portefeuille');

        $this->withToken($a['token'])->postJson("/api/v1/effets/{$choisi['id']}/encaisser", ['compte_tresorerie_id' => $bmce['id']])
            ->assertOk()->assertJsonPath('data.compte_tresorerie.libelle', 'BMCE')->assertJsonPath('data.statut', 'encaisse');
        $this->withToken($a['token'])->postJson("/api/v1/effets/{$defaut['id']}/encaisser")
            ->assertOk()->assertJsonPath('data.compte_tresorerie_id', null);
        $this->withToken($a['token'])->postJson("/api/v1/effets/{$aPayer['id']}/payer", ['compte_tresorerie_id' => $bmce['id']])
            ->assertOk();

        $this->assertSame('1200.00', $this->surCompte($a['token'], '514101'));
        $this->assertSame('1200.00', $this->surCompte($a['token'], '5141'));
        $this->assertSame('1200.00', $this->surCompte($a['token'], '514101', 'credit'));
    }

    public function test_le_commercial_regle_sur_une_banque_sans_droit_compta(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $bmce = $this->creerTresorerie($a['token'], ['type' => 'banque', 'libelle' => 'BMCE']);
        $facture = $this->pieceVente($a['token'], $this->client($a['token']));
        $commercial = $this->jetonPourRole($a['tenant_id'], 'commercial');

        $id = collect($this->withToken($commercial)->getJson('/api/v1/tresorerie/comptes/choix?mode=virement')->json('data'))
            ->firstWhere('libelle', 'BMCE')['id'];
        $this->assertSame($bmce['id'], $id);

        $this->encaisser($commercial, $facture['id'], 1200, 'virement', $id)->assertOk()->assertJsonPath('data.statut', 'paye');
        $this->assertSame('1200.00', $this->surCompte($a['token'], '514101'));
    }

    public function test_cheque_emis_sans_compte_choisi_credite_la_banque_par_defaut(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        $this->withToken($a['token'])->putJson('/api/v1/parametres', ['features' => ['effets' => true]])->assertOk();
        // La banque par défaut n'est pas 5141 : c'est le MAPPING qui décide.
        $bmce = $this->creerTresorerie($a['token'], ['type' => 'banque', 'libelle' => 'BMCE', 'est_defaut' => true]);
        $fournisseur = $this->fournisseur($a['token']);

        // Règlement fournisseur par chèque, sans banque choisie.
        $achat = $this->factureAchat($a['token'], $fournisseur);
        $this->regler($a['token'], $achat['id'], 700, 'cheque')->assertOk()
            ->assertJsonPath('data.paiements.0.compte_tresorerie_id', null);

        // Remboursement d'avoir client par chèque, sans banque choisie.
        $avoir = $this->pieceVente($a['token'], $this->client($a['token']), 'avoir', 100);
        $this->encaisser($a['token'], $avoir['id'], 120, 'cheque')->assertOk();

        // Effet à payer à l'échéance, sans banque choisie.
        $effet = $this->withToken($a['token'])->postJson('/api/v1/effets', [
            'type' => 'payer', 'facture_id' => $this->factureAchat($a['token'], $fournisseur)['id'],
            'date_echeance' => now()->addDays(30)->toDateString(),
        ])->assertCreated()->json('data');
        $this->withToken($a['token'])->postJson("/api/v1/effets/{$effet['id']}/payer")->assertOk();

        $this->assertSame('2020.00', $this->surCompte($a['token'], $bmce['compte']['code'], 'credit'));
        $this->assertSame('0.00', $this->surCompte($a['token'], '5111', 'credit'));
        $this->assertSame('0.00', $this->surCompte($a['token'], '5141', 'credit'));

        // Le chèque REÇU d'un client, lui, attend toujours en 5111.
        $facture = $this->pieceVente($a['token'], $this->client($a['token'], 'Client Z'));
        $this->encaisser($a['token'], $facture['id'], 450, 'cheque')->assertOk();
        $this->assertSame('450.00', $this->surCompte($a['token'], '5111'));
        $this->assertSame('0.00', $this->surCompte($a['token'], $bmce['compte']['code']));

        // L'écran sait ce que fera le serveur, par sens.
        $choix = $this->withToken($a['token'])->getJson('/api/v1/tresorerie/comptes/choix?sens=decaissement')->assertOk();
        $choix->assertJsonPath('sans_choix.cheque', 'banque')
            ->assertJsonPath('sans_choix.especes', 'caisse')
            ->assertJsonPath('sans_choix_par_sens.encaissement.cheque', 'cheques')
            ->assertJsonPath('sans_choix_par_sens.decaissement.cheque', 'banque')
            ->assertJsonPath('sans_choix_par_sens.decaissement.effet', 'banque');
        $this->withToken($a['token'])->getJson('/api/v1/tresorerie/comptes/choix')
            ->assertJsonPath('sans_choix.cheque', 'cheques');
    }

    public function test_les_cheques_emis_d_avant_restent_en_5111_et_au_transit(): void
    {
        $a = $this->entreprise('Atlas', 'a@atlas.ma');
        // Ce qu'un règlement fournisseur par chèque passait AVANT le
        // 24/11/2026 : D 4411 / C 5111.
        $this->ecriture($a['token'], now()->subDays(10)->toDateString(), ['4411' => 300], ['5111' => 300], 'Chèque fournisseur (ancien)');
        $avant = collect($this->withToken($a['token'])->getJson('/api/v1/compta/ecritures?journal=OD')->json('data'));

        $achat = $this->factureAchat($a['token'], $this->fournisseur($a['token']));
        $this->regler($a['token'], $achat['id'], 500, 'cheque')->assertOk();

        // L'ancienne écriture n'a pas bougé…
        $this->assertSame($avant->toArray(), collect($this->withToken($a['token'])->getJson('/api/v1/compta/ecritures?journal=OD')->json('data'))->toArray());
        // … et la position la montre toujours comme un chèque émis en transit ;
        // le nouveau est déjà sorti de la banque.
        $p = $this->withToken($a['token'])->getJson('/api/v1/tresorerie/position')->assertOk()->json('data');
        $transit = collect($p['hors_comptes'])->firstWhere('nature', 'cheques_a_encaisser');
        $this->assertSame(['recus' => '0.00', 'emis' => '300.00'], $transit['cheques']);
        $this->assertSame('-300.00', $transit['solde']);
        $this->assertSame('-500.00', $p['totaux']['banques']);
    }
}
