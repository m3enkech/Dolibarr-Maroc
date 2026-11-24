<?php

namespace Tests\Concerns;

use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Décor commun aux tests de trésorerie : entreprises, plan comptable, pièces
 * et écritures — montés par les VRAIES routes, pour que le cloisonnement
 * entre entreprises soit celui de la production.
 */
trait MonteTresorerie
{
    /** @return array{token: string, tenant_id: int} */
    protected function entreprise(string $nom, string $email): array
    {
        $r = $this->postJson('/api/v1/auth/register', [
            'company_name' => $nom, 'name' => 'Patron '.$nom, 'email' => $email, 'password' => 'password123',
        ])->assertCreated();

        return ['token' => $r->json('token'), 'tenant_id' => (int) $r->json('tenant.id')];
    }

    protected function jetonPourRole(int $tenantId, string $role): string
    {
        return User::factory()->create(['tenant_id' => $tenantId, 'role' => $role, 'is_active' => true])
            ->createToken('spa')->plainTextToken;
    }

    /** @return array<string, int> code → id du plan comptable de l'entreprise */
    protected function plan(string $token): array
    {
        return collect($this->withToken($token)->getJson('/api/v1/compta/comptes')->assertOk()->json('data'))
            ->mapWithKeys(fn ($c) => [$c['code'] => $c['id']])
            ->all();
    }

    protected function compteDuPlan(string $token, string $code, string $libelle): int
    {
        return $this->withToken($token)->postJson('/api/v1/compta/comptes', ['code' => $code, 'label' => $libelle])
            ->assertCreated()->json('data.id');
    }

    /**
     * Écriture manuelle (OD) : [code => montant] au débit puis au crédit.
     *
     * @param  array<string, float>  $debits
     * @param  array<string, float>  $credits
     */
    protected function ecriture(string $token, string $date, array $debits, array $credits, string $libelle = 'Mouvement'): void
    {
        $plan = $this->plan($token);
        $lignes = [];

        foreach ($debits as $code => $montant) {
            $lignes[] = ['compte_id' => $plan[$code], 'debit' => $montant, 'credit' => 0];
        }
        foreach ($credits as $code => $montant) {
            $lignes[] = ['compte_id' => $plan[$code], 'debit' => 0, 'credit' => $montant];
        }

        $this->withToken($token)->postJson('/api/v1/compta/ecritures', [
            'date_ecriture' => $date, 'libelle' => $libelle, 'lignes' => $lignes,
        ])->assertCreated();
    }

    /** @return list<array<string, mixed>> les banques et caisses (gestion) */
    protected function tresoreries(string $token): array
    {
        return $this->withToken($token)->getJson('/api/v1/tresorerie/comptes')->assertOk()->json('data');
    }

    protected function principale(string $token, string $type): array
    {
        return collect($this->tresoreries($token))->first(fn ($t) => $t['type'] === $type && $t['compte']['code'] === ($type === 'banque' ? '5141' : '5161'));
    }

    /** @param  array<string, mixed>  $donnees */
    protected function creerTresorerie(string $token, array $donnees): array
    {
        return $this->withToken($token)->postJson('/api/v1/tresorerie/comptes', $donnees)->assertCreated()->json('data');
    }

    protected function client(string $token, string $nom = 'Client X'): int
    {
        return $this->withToken($token)->postJson('/api/v1/tiers', ['name' => $nom])->assertCreated()->json('data.id');
    }

    protected function fournisseur(string $token, string $nom = 'Fournisseur Y'): int
    {
        return $this->withToken($token)->postJson('/api/v1/tiers', ['name' => $nom, 'is_client' => false, 'is_supplier' => true])
            ->assertCreated()->json('data.id');
    }

    /** Facture (ou avoir) de vente validée : 1 000 HT, TVA 20 % = 1 200 TTC. */
    protected function pieceVente(string $token, int $tiersId, string $type = 'facture', float $ht = 1000, ?string $date = null): array
    {
        $piece = $this->withToken($token)->postJson('/api/v1/ventes/documents', [
            'type' => $type, 'tiers_id' => $tiersId, 'date_document' => $date ?? now()->toDateString(),
            'lignes' => [['designation' => 'Prestation', 'quantite' => 1, 'prix_unitaire' => $ht, 'tva_rate' => 20]],
        ])->assertCreated()->json('data');

        return $this->withToken($token)->postJson("/api/v1/ventes/documents/{$piece['id']}/valider")->assertOk()->json('data');
    }

    /** Facture fournisseur validée : 1 000 HT, TVA 20 % = 1 200 TTC. */
    protected function factureAchat(string $token, int $fournisseurId, float $ht = 1000): array
    {
        $facture = $this->withToken($token)->postJson('/api/v1/achats/documents', [
            'type' => 'facture', 'tiers_id' => $fournisseurId,
            'lignes' => [['designation' => 'Fournitures', 'quantite' => 1, 'prix_unitaire' => $ht, 'tva_rate' => 20]],
        ])->assertCreated()->json('data');

        return $this->withToken($token)->postJson("/api/v1/achats/documents/{$facture['id']}/valider")->assertOk()->json('data');
    }

    /** Lignes des écritures de trésorerie (journal BQ), toutes écritures confondues. */
    protected function lignesBq(string $token): Collection
    {
        return collect($this->withToken($token)->getJson('/api/v1/compta/ecritures?journal=BQ&per_page=100')->assertOk()->json('data'))
            ->flatMap(fn ($e) => $e['lignes']);
    }
}
