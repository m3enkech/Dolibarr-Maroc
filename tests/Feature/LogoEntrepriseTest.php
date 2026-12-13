<?php

namespace Tests\Feature;

use App\Core\Tenancy\LogoEntrepriseService;
use App\Core\Tenancy\Tenant;
use App\Core\Tenancy\TenantContext;
use App\Models\User;
use App\Modules\Ventes\Models\DocumentVente;
use App\Modules\Ventes\Services\DocumentPdfService;
use App\Modules\Ventes\Services\VenteService;
use Barryvdh\DomPDF\PDF;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Mockery;
use Tests\Concerns\DisqueLocalIsole;
use Tests\TestCase;

/**
 * Le logo d'une entreprise : ce qui est accepté, ce qui en reste après
 * ré-encodage (la transparence !), où il vit, qui peut le lire, et sur quels
 * documents il s'imprime.
 *
 * Le risque n°1 est la fuite entre entreprises : le logo de A ne se lit pas
 * par un lien retouché vers B, et ne s'imprime jamais sur un document de B.
 */
class LogoEntrepriseTest extends TestCase
{
    use DisqueLocalIsole, RefreshDatabase;

    private string $jeton;

    private Tenant $entreprise;

    protected function setUp(): void
    {
        parent::setUp();

        $this->isolerDisqueLocal();

        [$this->jeton, $this->entreprise] = $this->inscrire('Atlas Bureautique', 'admin@atlas.test');
    }

    /** @return array{0: string, 1: Tenant} jeton et entreprise */
    private function inscrire(string $societe, string $email): array
    {
        $jeton = $this->postJson('/api/v1/auth/register', [
            'company_name' => $societe, 'name' => 'Admin', 'email' => $email, 'password' => 'password123',
        ])->assertCreated()->json('token');

        return [$jeton, User::withoutGlobalScopes()->firstWhere('email', $email)->tenant];
    }

    /** Un logo PNG au fond TRANSPARENT, un rectangle opaque au centre. */
    private function pngTransparent(int $largeur = 1600, int $hauteur = 600): string
    {
        $image = imagecreatetruecolor($largeur, $hauteur);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        imagefilledrectangle($image, (int) ($largeur / 4), (int) ($hauteur / 4), (int) ($largeur * 3 / 4), (int) ($hauteur * 3 / 4),
            imagecolorallocatealpha($image, 4, 120, 87, 0));
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    private function jpeg(int $largeur = 300, int $hauteur = 120): string
    {
        $image = imagecreatetruecolor($largeur, $hauteur);
        imagefill($image, 0, 0, imagecolorallocate($image, 200, 30, 30));
        ob_start();
        imagejpeg($image);

        return (string) ob_get_clean();
    }

    private function envoyer(string $octets, string $nom = 'logo.png', ?string $jeton = null)
    {
        return $this->withToken($jeton ?? $this->jeton)->post(
            '/api/v1/parametres/logo',
            ['logo' => UploadedFile::fake()->createWithContent($nom, $octets)],
            ['Accept' => 'application/json'],
        );
    }

    private function cheminEnBase(?Tenant $entreprise = null): ?string
    {
        return (($entreprise ?? $this->entreprise)->fresh()->settings ?? [])['logo'] ?? null;
    }

    /** Une facture validée de l'entreprise donnée. */
    private function facture(string $jeton, Tenant $entreprise): DocumentVente
    {
        $client = $this->withToken($jeton)->postJson('/api/v1/tiers', ['name' => 'Clinique Atlas', 'is_client' => true])
            ->assertCreated()->json('data.id');

        app(TenantContext::class)->set($entreprise);
        $ventes = app(VenteService::class);

        return $ventes->valider($ventes->create([
            'type' => 'facture', 'tiers_id' => $client, 'date_document' => now()->subDays(60)->toDateString(),
            'date_echeance' => now()->subDays(30)->toDateString(),
            'lignes' => [['designation' => 'Toner', 'quantite' => 2, 'prix_unitaire' => 100, 'tva_rate' => 20]],
        ]));
    }

    private function htmlVente(DocumentVente $document): string
    {
        // Les relations du document se lisent dans SON entreprise.
        app(TenantContext::class)->set(Tenant::find($document->tenant_id));

        return view('pdf.document-vente', app(DocumentPdfService::class)->donneesVue($document->fresh()))->render();
    }

    /** Un PDF de DomPDF contient un objet image dès qu'il imprime une <img>. */
    private function assertPdfAvecImage(string $pdf, bool $attendu, string $message = ''): void
    {
        $this->assertStringStartsWith('%PDF', $pdf, $message);
        $this->assertSame($attendu, str_contains($pdf, '/Subtype /Image'), $message);
    }

    /* ---------------------------------------------------------------- */

    public function test_un_png_transparent_est_accepte_reduit_et_garde_sa_transparence(): void
    {
        $reponse = $this->envoyer($this->pngTransparent())->assertOk();

        $chemin = $this->cheminEnBase();
        $this->assertMatchesRegularExpression("#^tenants/{$this->entreprise->id}/logo-[0-9a-f-]{36}\\.png$#", $chemin);
        Storage::disk('local')->assertExists($chemin);

        // Plus grand côté ramené à 800 px, proportions gardées.
        $image = imagecreatefromstring(Storage::disk('local')->get($chemin));
        $this->assertSame([800, 300], [imagesx($image), imagesy($image)]);

        // Le coin reste TRANSPARENT (alpha 127), le centre reste opaque.
        $this->assertSame(127, (imagecolorat($image, 2, 2) >> 24) & 0x7F);
        $this->assertSame(0, (imagecolorat($image, 400, 150) >> 24) & 0x7F);

        // Lien RELATIF, signé, qui nomme l'entreprise.
        $this->assertStringStartsWith("/api/v1/public/entreprises/{$this->entreprise->id}/logo?", $reponse->json('data.logo_url'));
        $this->withToken($this->jeton)->getJson('/api/v1/parametres')
            ->assertOk()
            ->assertJsonPath('data.logo_url', fn ($url) => is_string($url));
        // Et le profil le donne à la barre latérale.
        $this->withToken($this->jeton)->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('tenant.logo_url', fn ($url) => is_string($url));
    }

    public function test_un_jpeg_reste_un_jpeg_et_un_webp_devient_un_png(): void
    {
        $this->envoyer($this->jpeg(), 'logo.jpg')->assertOk();
        $this->assertStringEndsWith('.jpg', $this->cheminEnBase());
        $this->assertSame(IMAGETYPE_JPEG, getimagesizefromstring(Storage::disk('local')->get($this->cheminEnBase()))[2]);

        if (imagetypes() & IMG_WEBP) {
            $image = imagecreatetruecolor(200, 100);
            ob_start();
            imagewebp($image);
            $this->envoyer((string) ob_get_clean(), 'logo.webp')->assertOk();
            $this->assertStringEndsWith('.png', $this->cheminEnBase());
        }
    }

    public function test_les_fichiers_refuses_ne_laissent_rien(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';

        $this->envoyer($svg, 'logo.svg')->assertUnprocessable()->assertJsonValidationErrors('logo');
        // Un faux JPEG : l'extension ment, le contenu tranche.
        $this->envoyer('<html><body>pas une image</body></html>', 'logo.jpg')
            ->assertUnprocessable()
            ->assertJsonPath('errors.logo.0', 'Seules les images JPEG, PNG ou WebP sont acceptées.');
        // Plus de 2 Mo.
        $this->envoyer(str_repeat('x', 2 * 1024 * 1024 + 10), 'logo.png')
            ->assertUnprocessable()
            ->assertJsonPath('errors.logo.0', 'Le logo dépasse 2 Mo.');
        // Pas de fichier du tout.
        $this->withToken($this->jeton)->postJson('/api/v1/parametres/logo', [])->assertUnprocessable()->assertJsonValidationErrors('logo');

        $this->assertNull($this->cheminEnBase());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_remplacer_puis_retirer_supprime_les_fichiers(): void
    {
        $this->envoyer($this->pngTransparent())->assertOk();
        $premier = $this->cheminEnBase();
        $lienAvant = $this->withToken($this->jeton)->getJson('/api/v1/parametres')->json('data.logo_url');

        $lienApres = $this->envoyer($this->jpeg(), 'logo.jpg')->assertOk()->json('data.logo_url');
        $second = $this->cheminEnBase();

        $this->assertNotSame($premier, $second);
        $this->assertNotSame($lienAvant, $lienApres, 'Un logo remplacé change d\'adresse (cache).');
        $this->assertSame([$second], Storage::disk('local')->allFiles());

        $this->withToken($this->jeton)->deleteJson('/api/v1/parametres/logo')
            ->assertOk()
            ->assertJsonPath('data.logo_url', null);

        $this->assertNull($this->cheminEnBase());
        $this->assertSame([], Storage::disk('local')->allFiles());

        // Retirer sans logo : rien à faire, pas d'erreur.
        $this->withToken($this->jeton)->deleteJson('/api/v1/parametres/logo')->assertOk();
    }

    /** Le logo et les autres écrans écrivent le MÊME JSON : aucun n'efface l'autre. */
    public function test_les_autres_reglages_ne_sont_pas_ecrases(): void
    {
        Tenant::modifierReglages($this->entreprise->id, fn (array $s) => array_merge($s, [
            'ice' => '001234567000089', 'address' => '25, boulevard Zerktouni', 'tresorerie' => ['seuil_alerte' => 5000],
        ]));
        $this->withToken($this->jeton)->putJson('/api/v1/parametres', ['features' => ['crm' => true]])->assertOk();

        $this->envoyer($this->pngTransparent())->assertOk();

        $reglages = $this->entreprise->fresh()->settings;
        $this->assertSame('001234567000089', $reglages['ice']);
        $this->assertSame('25, boulevard Zerktouni', $reglages['address']);
        $this->assertSame(['seuil_alerte' => 5000], $reglages['tresorerie']);
        $this->assertTrue($reglages['features']['crm']);

        // Et l'inverse : enregistrer l'identité de la société garde le logo.
        $logo = $this->cheminEnBase();
        $this->withToken($this->jeton)->putJson('/api/v1/parametres/societe', ['name' => 'Atlas SARL', 'city' => 'Rabat'])->assertOk();
        $this->withToken($this->jeton)->putJson('/api/v1/parametres', ['features' => ['crm' => false]])->assertOk();
        $this->assertSame($logo, $this->cheminEnBase());

        $this->withToken($this->jeton)->deleteJson('/api/v1/parametres/logo')->assertOk();
        $this->assertSame('Rabat', $this->entreprise->fresh()->settings['city']);
    }

    public function test_le_lien_signe_rend_le_logo_avec_des_entetes_stricts(): void
    {
        $lien = $this->envoyer($this->pngTransparent())->json('data.logo_url');

        // Sans jeton : c'est ce que fait une <img>.
        $this->app['auth']->forgetGuards();
        $reponse = $this->get($lien)->assertOk();

        $this->assertSame('image/png', $reponse->headers->get('Content-Type'));
        $this->assertSame('nosniff', $reponse->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('private', $reponse->headers->get('Cache-Control'));
        $this->assertSame(Storage::disk('local')->get($this->cheminEnBase()), $reponse->getContent());
    }

    /** Le lien du logo de A, retouché, ne mène jamais à B ; ni par jeton, ni par lien. */
    public function test_le_logo_d_une_entreprise_n_est_pas_lisible_par_une_autre(): void
    {
        $lienA = $this->envoyer($this->pngTransparent())->json('data.logo_url');
        [$jetonB, $b] = $this->inscrire('Concurrent', 'admin@concurrent.test');
        $lienB = $this->envoyer($this->jpeg(), 'logo.jpg', $jetonB)->json('data.logo_url');

        // B ne voit que le sien.
        $this->assertStringStartsWith("/api/v1/public/entreprises/{$b->id}/logo?", $lienB);
        $this->withToken($jetonB)->getJson('/api/v1/parametres')
            ->assertJsonPath('data.logo_url', fn ($url) => str_starts_with($url, "/api/v1/public/entreprises/{$b->id}/"));

        $this->app['auth']->forgetGuards();

        // Le lien de A retouché pour viser B : la signature couvre le chemin.
        $this->get(str_replace("/entreprises/{$this->entreprise->id}/", "/entreprises/{$b->id}/", $lienA))->assertForbidden();
        // Sans signature.
        $this->get(strtok($lienA, '?'))->assertForbidden();
        // Expiré : 410 (bien signé, donc remis par l'application).
        $this->travel(13)->hours();
        $this->get($lienA)->assertStatus(410);
        $this->travelBack();

        // Correctement signé pour une entreprise SANS logo : rien.
        [, $c] = $this->inscrire('Sans Logo', 'admin@sanslogo.test');
        $lienC = URL::temporarySignedRoute(LogoEntrepriseService::ROUTE, now()->addHour(), ['entreprise' => $c->id, 'v' => 'x'], absolute: false);
        $this->get($lienC)->assertNotFound();

        // Même un réglage altéré à la main pour pointer vers le fichier de A
        // n'est ni lu ni effacé au titre de C.
        Tenant::modifierReglages($c->id, fn (array $s) => [...$s, 'logo' => $this->cheminEnBase()]);
        $this->get($lienC)->assertNotFound();
        $this->assertNull(LogoEntrepriseService::pourPdf($c->fresh()));
    }

    public function test_un_role_en_lecture_seule_voit_le_logo_sans_pouvoir_le_changer(): void
    {
        $this->envoyer($this->pngTransparent())->assertOk();
        $lecteur = User::factory()->create([
            'tenant_id' => $this->entreprise->id, 'role' => 'lecture', 'is_active' => true,
        ])->createToken('spa')->plainTextToken;

        $this->envoyer($this->jpeg(), 'logo.jpg', $lecteur)->assertForbidden();
        $this->withToken($lecteur)->deleteJson('/api/v1/parametres/logo')->assertForbidden();

        $lien = $this->withToken($lecteur)->getJson('/api/v1/parametres')->assertOk()->json('data.logo_url');
        $this->assertIsString($lien);
        $this->assertStringEndsWith('.png', $this->cheminEnBase());
    }

    public function test_une_ecriture_impossible_sur_le_disque_n_est_pas_un_succes(): void
    {
        $this->envoyer($this->pngTransparent())->assertOk();
        $avant = $this->cheminEnBase();

        $disque = Mockery::mock(Storage::disk('local'))->makePartial();
        $disque->shouldReceive('put')->andReturn(false);
        Storage::set('local', $disque);

        $this->envoyer($this->jpeg(), 'logo.jpg')
            ->assertStatus(500)
            ->assertJsonPath('message', "Le logo n'a pas pu être enregistré sur le serveur. Réessayez plus tard ou prévenez l'administrateur.");

        $this->assertSame($avant, $this->cheminEnBase());
        $disque->assertExists($avant);
    }

    /**
     * Le logo s'imprime sur les documents de A — vente, achat, relance,
     * relevé — et jamais sur ceux de B, qui n'en a pas : le rendu de B reste
     * celui d'avant, sans image.
     */
    public function test_les_pdf_portent_le_logo_de_l_entreprise_du_document_et_seulement_elle(): void
    {
        $this->envoyer($this->pngTransparent())->assertOk();
        $base64 = base64_encode(Storage::disk('local')->get($this->cheminEnBase()));
        [$jetonB, $b] = $this->inscrire('Concurrent', 'admin@concurrent.test');

        $factureA = $this->facture($this->jeton, $this->entreprise);
        $factureB = $this->facture($jetonB, $b);

        // Le HTML que DomPDF met en page : l'image EXACTE du fichier, dans la
        // boîte de 50 × 20 mm (800 × 300 px → 50 × 18,75 mm).
        $htmlA = $this->htmlVente($factureA);
        $this->assertStringContainsString('src="data:image/png;base64,'.$base64.'"', $htmlA);
        $this->assertStringContainsString('width: 50mm; height: 18.75mm;', $htmlA);
        $htmlB = $this->htmlVente($factureB);
        $this->assertStringNotContainsString('<img', $htmlB);
        $this->assertStringNotContainsString($base64, $htmlB);

        // Les PDF réels, par les routes de l'application.
        $pdf = fn (string $jeton, string $url) => $this->withToken($jeton)->get($url)->assertOk()->getContent();

        $this->assertPdfAvecImage($pdf($this->jeton, "/api/v1/ventes/documents/{$factureA->id}/pdf"), true, 'facture A');
        $this->assertPdfAvecImage($pdf($jetonB, "/api/v1/ventes/documents/{$factureB->id}/pdf"), false, 'facture B');
        $this->assertPdfAvecImage($pdf($this->jeton, "/api/v1/relances/{$factureA->id}/lettre?niveau=1"), true, 'relance A');
        $this->assertPdfAvecImage($pdf($jetonB, "/api/v1/relances/{$factureB->id}/lettre?niveau=1"), false, 'relance B');
        $this->assertPdfAvecImage($pdf($this->jeton, "/api/v1/tiers/{$factureA->tiers_id}/releve?format=pdf"), true, 'relevé A');
        $this->assertPdfAvecImage($pdf($jetonB, "/api/v1/tiers/{$factureB->tiers_id}/releve?format=pdf"), false, 'relevé B');

        foreach ([[$this->jeton, true], [$jetonB, false]] as [$jeton, $attendu]) {
            $fournisseur = $this->withToken($jeton)->postJson('/api/v1/tiers', ['name' => 'Fournisseur', 'is_client' => false, 'is_supplier' => true])->json('data.id');
            $entrepot = $this->withToken($jeton)->postJson('/api/v1/stock/entrepots', ['name' => 'Dépôt'])->json('data.id');
            $commande = $this->withToken($jeton)->postJson('/api/v1/achats/documents', [
                'type' => 'commande', 'tiers_id' => $fournisseur, 'entrepot_id' => $entrepot,
                'lignes' => [['designation' => 'Papier', 'quantite' => 10, 'prix_unitaire' => 30, 'tva_rate' => 20]],
            ])->assertCreated()->json('data.id');

            $this->assertPdfAvecImage($pdf($jeton, "/api/v1/achats/documents/{$commande}/pdf"), $attendu, 'achat');
        }
    }

    /**
     * A ET B ont chacun LEUR logo : chaque document s'imprime avec celui de
     * son entreprise, jamais avec celui de l'autre. Le cas « B sans logo »
     * ci-dessus ne verrait pas un logo pris chez l'utilisateur connecté ou
     * servi par un cache partagé : ici, chaque HTML remis à DomPDF par les
     * routes réelles doit contenir le base64 EXACT de son entreprise et pas
     * celui de l'autre.
     */
    public function test_quand_a_et_b_ont_chacun_un_logo_chaque_pdf_porte_le_sien(): void
    {
        $this->envoyer($this->pngTransparent())->assertOk();
        $base64A = base64_encode(Storage::disk('local')->get($this->cheminEnBase()));
        [$jetonB, $b] = $this->inscrire('Concurrent', 'admin@concurrent.test');
        $this->envoyer($this->jpeg(), 'logo.jpg', $jetonB)->assertOk();
        $base64B = base64_encode(Storage::disk('local')->get($this->cheminEnBase($b)));
        $this->assertNotSame($base64A, $base64B);

        $factureA = $this->facture($this->jeton, $this->entreprise);
        $factureB = $this->facture($jetonB, $b);

        // Chaque HTML que l'application remet à DomPDF, capturé au passage.
        $captures = new \ArrayObject;
        $this->app->bind('dompdf.wrapper', fn ($app) => new class($app['dompdf'], $app['config'], $app['files'], $app['view'], $captures) extends PDF
        {
            public function __construct($dompdf, $config, $files, $view, private \ArrayObject $captures)
            {
                parent::__construct($dompdf, $config, $files, $view);
            }

            public function loadHTML(string $string, ?string $encoding = null): self
            {
                $this->captures[] = $string;

                return parent::loadHTML($string, $encoding);
            }
        });

        $html = function (string $jeton, string $url) use ($captures): string {
            $avant = count($captures);
            $this->withToken($jeton)->get($url)->assertOk();
            $this->assertCount($avant + 1, $captures, $url);

            return $captures[$avant];
        };

        // Alterner A, B, A, B : un état gardé d'une requête à l'autre se verrait.
        foreach ([
            'facture' => fn ($f) => "/api/v1/ventes/documents/{$f->id}/pdf",
            'relance' => fn ($f) => "/api/v1/relances/{$f->id}/lettre?niveau=1",
            'relevé' => fn ($f) => "/api/v1/tiers/{$f->tiers_id}/releve?format=pdf",
        ] as $quoi => $url) {
            foreach ([[$this->jeton, $factureA, $base64A, $base64B, 'png', 'A'], [$jetonB, $factureB, $base64B, $base64A, 'jpeg', 'B']] as [$jeton, $facture, $sien, $autre, $type, $qui]) {
                $rendu = $html($jeton, $url($facture));
                $this->assertStringContainsString('src="data:image/'.$type.';base64,'.$sien.'"', $rendu, "{$quoi} {$qui} : son logo");
                $this->assertStringNotContainsString($autre, $rendu, "{$quoi} {$qui} : jamais le logo de l'autre");
                $this->assertSame(1, substr_count($rendu, '<img'), "{$quoi} {$qui} : une seule image");
            }
        }
    }

    /**
     * Facture d'abonnement : l'opérateur (superadmin) encaisse, l'abonné
     * télécharge le PDF. Rend le PDF tel que l'ABONNÉ le reçoit.
     *
     * Une seule ouverture du PDF par test : le contrôleur, mis en cache par la
     * route au sein d'une même application de test, garderait le contexte
     * d'entreprise de la première requête.
     */
    private function factureAbonnement(bool $logoOperateur, bool $logoAbonne): string
    {
        $this->entreprise->users()->first()->update(['is_superadmin' => true]);
        [$jetonAbonne, $abonne] = $this->inscrire('Client Beta', 'beta@client.test');
        $abonne->update(['plan' => 'essentiel']);

        if ($logoOperateur) {
            $this->envoyer($this->pngTransparent())->assertOk();
        }
        if ($logoAbonne) {
            $this->envoyer($this->jpeg(), 'logo.jpg', $jetonAbonne)->assertOk();
        }

        $this->withToken($this->jeton)->postJson("/api/v1/superadmin/tenants/{$abonne->id}/paiements", [
            'amount' => 118.80, 'method' => 'virement',
        ])->assertOk();
        $paiement = $this->withToken($jetonAbonne)->getJson('/api/v1/abonnement')->json('data.factures.0.id');

        return $this->withToken($jetonAbonne)->get("/api/v1/abonnement/factures/{$paiement}/pdf")->assertOk()->getContent();
    }

    /**
     * La facture d'abonnement est ÉMISE par l'opérateur de la plateforme : elle
     * porte SON logo, même téléchargée par l'abonné…
     */
    public function test_la_facture_d_abonnement_porte_le_logo_de_l_operateur(): void
    {
        $this->assertPdfAvecImage($this->factureAbonnement(logoOperateur: true, logoAbonne: false), true);
    }

    /** …et jamais celui de l'abonné, l'utilisateur connecté qui la télécharge. */
    public function test_la_facture_d_abonnement_ne_porte_pas_le_logo_de_l_abonne(): void
    {
        $this->assertPdfAvecImage($this->factureAbonnement(logoOperateur: false, logoAbonne: true), false);
    }
}
