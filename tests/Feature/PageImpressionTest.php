<?php

namespace Tests\Feature;

use App\Core\Tenancy\Tenant;
use App\Core\Tenancy\TenantContext;
use App\Models\User;
use App\Modules\Ventes\Models\DocumentVente;
use App\Modules\Ventes\Services\DocumentPdfService;
use App\Modules\Ventes\Services\VenteService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Page d'impression du navigateur (/ventes/{id}/impression, /achats/{id}/impression) :
 * l'API rend la pièce en HTML avec le MÊME modèle que le PDF, pour l'entreprise
 * du document seulement, sous les mêmes droits que le PDF.
 */
class PageImpressionTest extends TestCase
{
    use RefreshDatabase;

    private string $jeton;

    private Tenant $entreprise;

    private int $clientId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->jeton = $this->inscrire('Atlas Bureautique', 'admin@atlas.test');
        $this->entreprise = User::withoutGlobalScopes()->firstWhere('email', 'admin@atlas.test')->tenant;

        Tenant::modifierReglages($this->entreprise->id, fn (array $s) => array_merge($s, [
            'ice' => '001234567000089', 'rc' => 'Casablanca 456789', 'address' => '25, boulevard Zerktouni', 'city' => 'Casablanca',
        ]));

        $this->clientId = $this->withToken($this->jeton)->postJson('/api/v1/tiers', [
            'name' => 'Clinique Atlas', 'is_client' => true,
        ])->assertCreated()->json('data.id');
    }

    private function inscrire(string $societe, string $email): string
    {
        return $this->postJson('/api/v1/auth/register', [
            'company_name' => $societe, 'name' => 'Admin', 'email' => $email, 'password' => 'password123',
        ])->assertCreated()->json('token');
    }

    private function facture(bool $valider = true): DocumentVente
    {
        app(TenantContext::class)->set($this->entreprise);
        $ventes = app(VenteService::class);

        $facture = $ventes->create([
            'type' => 'facture', 'tiers_id' => $this->clientId, 'date_document' => now()->toDateString(),
            'lignes' => [['designation' => 'Toner', 'quantite' => 2, 'prix_unitaire' => 100, 'tva_rate' => 20]],
        ]);

        return $valider ? $ventes->valider($facture) : $facture;
    }

    private function bonDeCommandeFournisseur(): int
    {
        $fournisseur = $this->withToken($this->jeton)->postJson('/api/v1/tiers', [
            'name' => 'Sotrama', 'is_client' => false, 'is_supplier' => true,
        ])->json('data.id');
        $produit = $this->withToken($this->jeton)->postJson('/api/v1/produits', [
            'name' => 'Ciment 50kg', 'type' => 'product', 'sell_price' => 85, 'buy_price' => 60, 'tva_rate' => 20,
        ])->json('data.id');
        $entrepot = $this->withToken($this->jeton)->postJson('/api/v1/stock/entrepots', ['name' => 'Dépôt'])->json('data.id');

        return $this->withToken($this->jeton)->postJson('/api/v1/achats/documents', [
            'type' => 'commande', 'tiers_id' => $fournisseur, 'entrepot_id' => $entrepot, 'ref_fournisseur' => 'BC-FRS-77',
            'lignes' => [['produit_id' => $produit, 'quantite' => 10]],
        ])->assertCreated()->json('data.id');
    }

    public function test_la_vente_est_rendue_en_html_avec_le_modele_du_pdf(): void
    {
        $facture = $this->facture();

        $reponse = $this->withToken($this->jeton)->get("/api/v1/ventes/documents/{$facture->id}/impression")->assertOk();
        $html = $reponse->getContent();

        $this->assertStringStartsWith('text/html', $reponse->headers->get('content-type'));
        $this->assertStringContainsString("default-src 'none'", $reponse->headers->get('content-security-policy'));
        $this->assertStringContainsString('no-store', $reponse->headers->get('cache-control'));

        // Le modèle du PDF : titre, numéro, émetteur, client, mentions légales, montant en lettres.
        $this->assertStringContainsString('<div class="type">FACTURE</div>', $html);
        $this->assertStringContainsString($facture->fresh()->code, $html);
        $this->assertStringContainsString('Atlas Bureautique', $html);
        $this->assertStringContainsString('Clinique Atlas', $html);
        $this->assertStringContainsString('ICE : 001234567000089', $html);
        $this->assertStringContainsString('Arrêtée la présente facture à la somme de', $html);
        $this->assertStringContainsString('#047857', $html);

        // Les seules règles du navigateur : A4, fonds imprimés, aucune ressource
        // externe, aucun script, pas de « Page 0 ».
        $this->assertStringContainsString('size: A4 portrait', $html);
        $this->assertStringContainsString('print-color-adjust: exact', $html);
        $this->assertStringContainsString('http-equiv="Content-Security-Policy"', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('class="pagination"', $html);
    }

    public function test_le_bandeau_legal_imprime_est_une_chaine_css_echappee(): void
    {
        Tenant::modifierReglages($this->entreprise->id, fn (array $s) => array_merge($s, ['rc' => 'Casa "4" </style><b>x']));
        $facture = $this->facture();

        $html = $this->withToken($this->jeton)->get("/api/v1/ventes/documents/{$facture->id}/impression")->assertOk()->getContent();

        // Dans la boîte de marge de chaque page, numérotée…
        $this->assertStringContainsString('@bottom-center', $html);
        $this->assertStringContainsString('counter(pages)', $html);
        // … sans qu'une mention ne puisse refermer la feuille de style.
        $this->assertStringContainsString('R.C : Casa \22 4\22  \3C /style\3E \3C b\3E x', $html);
        $this->assertStringNotContainsString('<b>x', $html);
    }

    public function test_le_pdf_ne_recoit_pas_les_regles_du_navigateur(): void
    {
        $facture = $this->facture();

        $html = view('pdf.document-vente', app(DocumentPdfService::class)->donneesVue($facture->fresh()))->render();

        $this->assertStringNotContainsString('Content-Security-Policy', $html);
        $this->assertStringNotContainsString('size: A4 portrait', $html);
        $this->assertStringContainsString('class="pagination"', $html);
    }

    public function test_un_brouillon_porte_son_filigrane(): void
    {
        $brouillon = $this->facture(valider: false);

        $html = $this->withToken($this->jeton)->get("/api/v1/ventes/documents/{$brouillon->id}/impression")->assertOk()->getContent();

        $this->assertStringContainsString('<div class="filigrane">BROUILLON</div>', $html);
    }

    public function test_l_achat_est_rendu_en_html_avec_le_modele_du_pdf(): void
    {
        $id = $this->bonDeCommandeFournisseur();

        $html = $this->withToken($this->jeton)->get("/api/v1/achats/documents/{$id}/impression")->assertOk()->getContent();

        $this->assertStringContainsString('<div class="type">BON DE COMMANDE</div>', $html);
        $this->assertStringContainsString('Sotrama', $html);
        $this->assertStringContainsString('BC-FRS-77', $html);
        $this->assertStringContainsString('Atlas Bureautique', $html);
        // Le suffixe du bandeau reste, sans séparateur orphelin.
        $this->assertStringContainsString('Document généré par', $html);
        $this->assertStringNotContainsString('class="pagination"', $html);
    }

    public function test_une_autre_entreprise_recoit_un_404(): void
    {
        $facture = $this->facture();
        $achat = $this->bonDeCommandeFournisseur();
        $autre = $this->inscrire('Concurrent', 'admin@concurrent.test');

        $this->withToken($autre)->get("/api/v1/ventes/documents/{$facture->id}/impression")->assertNotFound();
        $this->withToken($autre)->get("/api/v1/achats/documents/{$achat}/impression")->assertNotFound();
        // Comme le PDF.
        $this->withToken($autre)->get("/api/v1/ventes/documents/{$facture->id}/pdf")->assertNotFound();
        $this->withToken($autre)->get("/api/v1/achats/documents/{$achat}/pdf")->assertNotFound();
    }

    public function test_sans_connexion_rien_n_est_rendu(): void
    {
        $facture = $this->facture();

        // Les requêtes de setUp ont laissé un jeton et un utilisateur résolu.
        app('auth')->forgetGuards();
        $this->withoutToken()->getJson("/api/v1/ventes/documents/{$facture->id}/impression")->assertUnauthorized();
    }

    public function test_les_droits_sont_ceux_du_pdf(): void
    {
        $facture = $this->facture();
        $achat = $this->bonDeCommandeFournisseur();

        foreach (['manager', 'comptable', 'commercial', 'caissier', 'lecture'] as $role) {
            $jeton = User::factory()->create([
                'tenant_id' => $this->entreprise->id, 'role' => $role, 'is_active' => true,
            ])->createToken('spa')->plainTextToken;

            foreach (["ventes/documents/{$facture->id}", "achats/documents/{$achat}"] as $piece) {
                $pdf = $this->withToken($jeton)->get("/api/v1/{$piece}/pdf")->getStatusCode();
                $impression = $this->withToken($jeton)->get("/api/v1/{$piece}/impression")->getStatusCode();

                $this->assertSame($pdf, $impression, "{$role} sur {$piece}");
            }
        }

        // Et les refus attendus existent bien : le caissier ne voit pas les
        // ventes, le commercial pas les achats.
        $caissier = User::factory()->create(['tenant_id' => $this->entreprise->id, 'role' => 'caissier', 'is_active' => true])
            ->createToken('spa')->plainTextToken;
        $this->withToken($caissier)->get("/api/v1/ventes/documents/{$facture->id}/impression")->assertForbidden();
        $commercial = User::factory()->create(['tenant_id' => $this->entreprise->id, 'role' => 'commercial', 'is_active' => true])
            ->createToken('spa')->plainTextToken;
        $this->withToken($commercial)->get("/api/v1/achats/documents/{$achat}/impression")->assertForbidden();
        $this->withToken($commercial)->get("/api/v1/ventes/documents/{$facture->id}/impression")->assertOk();
    }
}
