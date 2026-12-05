<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Catalogue\Models\Produit;
use App\Modules\Catalogue\Services\ImageProduitService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Mockery;
use Tests\Concerns\DisqueLocalIsole;
use Tests\TestCase;

/**
 * L'image d'un produit : ce qui est accepté, ce qui en reste après
 * ré-encodage, où elle vit, et qui peut la lire.
 *
 * Le risque n°1 est la fuite entre entreprises : une image d'une autre
 * entreprise ne doit JAMAIS se lire, même par un lien fabriqué.
 */
class ImageProduitTest extends TestCase
{
    use DisqueLocalIsole, RefreshDatabase;

    private string $jeton;

    private int $entreprise;

    protected function setUp(): void
    {
        parent::setUp();

        $this->isolerDisqueLocal();

        [$this->jeton, $this->entreprise] = $this->inscrire('Media Desk', 'admin@mediadesk.ma');
    }

    /** @return array{0: string, 1: int} jeton et entreprise */
    private function inscrire(string $societe, string $email): array
    {
        $jeton = $this->postJson('/api/v1/auth/register', [
            'company_name' => $societe, 'name' => 'Admin', 'email' => $email, 'password' => 'password123',
        ])->assertCreated()->json('token');

        return [$jeton, User::withoutGlobalScopes()->firstWhere('email', $email)->tenant_id];
    }

    private function produit(?string $jeton = null): int
    {
        return $this->withToken($jeton ?? $this->jeton)->postJson('/api/v1/produits', [
            'name' => 'Toner TN211', 'type' => 'product', 'sell_price' => 150, 'tva_rate' => 20,
        ])->assertCreated()->json('data.id');
    }

    /** Une vraie image, fabriquée sur place. */
    private function png(int $largeur = 400, int $hauteur = 300): string
    {
        $image = imagecreatetruecolor($largeur, $hauteur);
        imagefill($image, 0, 0, imagecolorallocate($image, 16, 185, 129));
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    private function jpeg(int $largeur, int $hauteur): string
    {
        $image = imagecreatetruecolor($largeur, $hauteur);
        imagefill($image, 0, 0, imagecolorallocate($image, 200, 30, 30));
        ob_start();
        imagejpeg($image);

        return (string) ob_get_clean();
    }

    private function envoyer(int $produit, string $octets, string $nom = 'photo.png', ?string $jeton = null)
    {
        return $this->withToken($jeton ?? $this->jeton)->post(
            "/api/v1/produits/{$produit}/image",
            ['image' => UploadedFile::fake()->createWithContent($nom, $octets)],
            ['Accept' => 'application/json'],
        );
    }

    /* ---------------------------------------------------------------- */

    public function test_une_image_png_est_acceptee_reduite_et_stockee_en_prive(): void
    {
        $id = $this->produit();

        $reponse = $this->envoyer($id, $this->png(2400, 1200))->assertOk();

        $produit = Produit::withoutGlobalScopes()->find($id);
        $this->assertStringStartsWith("produits/{$this->entreprise}/", $produit->image_chemin);
        $this->assertNull($produit->image_source);
        $this->assertNotNull($produit->image_maj_at);

        Storage::disk('local')->assertExists($produit->image_chemin);
        Storage::disk('local')->assertExists(ImageProduitService::cheminPour($produit->image_chemin, 'mini'));

        // Le plus grand côté ramené à 1 600 px, la miniature à 320 px.
        $grande = getimagesizefromstring(Storage::disk('local')->get($produit->image_chemin));
        $mini = getimagesizefromstring(Storage::disk('local')->get(ImageProduitService::cheminPour($produit->image_chemin, 'mini')));
        $this->assertSame([1600, 800], [$grande[0], $grande[1]]);
        $this->assertSame([320, 160], [$mini[0], $mini[1]]);

        // Liens RELATIFS : ils ne dépendent pas de l'hôte vu par le proxy.
        $this->assertStringStartsWith("/api/v1/public/produits/{$id}/image/grande?", $reponse->json('data.image_url'));
        $this->assertStringStartsWith("/api/v1/public/produits/{$id}/image/mini?", $reponse->json('data.image_mini_url'));

        // Et la liste les expose aussi (catalogue, caisse, sélecteurs).
        $this->withToken($this->jeton)->getJson('/api/v1/produits')
            ->assertOk()
            ->assertJsonPath('data.0.image_mini_url', fn ($url) => is_string($url));
    }

    public function test_un_produit_sans_image_expose_des_liens_nuls(): void
    {
        $id = $this->produit();

        $this->withToken($this->jeton)->getJson("/api/v1/produits/{$id}")
            ->assertOk()
            ->assertJsonPath('data.image_url', null)
            ->assertJsonPath('data.image_mini_url', null);
    }

    public function test_un_svg_est_refuse(): void
    {
        $id = $this->produit();
        $svg = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';

        $this->envoyer($id, $svg, 'logo.svg')->assertUnprocessable()->assertJsonValidationErrors('image');
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_un_faux_jpeg_est_refuse_sur_son_contenu(): void
    {
        $id = $this->produit();

        // L'extension ment : ce sont des octets HTML.
        $this->envoyer($id, '<html><body>pas une image</body></html>', 'photo.jpg')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('image');

        $this->assertNull(Produit::withoutGlobalScopes()->find($id)->image_chemin);
    }

    public function test_un_fichier_de_plus_de_5_mo_est_refuse(): void
    {
        $id = $this->produit();

        $this->withToken($this->jeton)->post(
            "/api/v1/produits/{$id}/image",
            ['image' => UploadedFile::fake()->create('lourde.jpg', 6 * 1024, 'image/jpeg')],
            ['Accept' => 'application/json'],
        )->assertUnprocessable()->assertJsonValidationErrors('image');
    }

    /**
     * Rien de ce qui est reçu n'est conservé tel quel : ni l'EXIF (position
     * GPS, appareil), ni ce qui traîne derrière les pixels. Et l'orientation
     * EXIF est appliquée avant de disparaître.
     */
    public function test_le_reencodage_supprime_les_metadonnees_et_applique_l_orientation(): void
    {
        $id = $this->produit();
        $original = $this->jpeg(40, 20);

        // IFD0 big-endian avec une seule étiquette : Orientation = 6 (90° horaire).
        $ifd = pack('n', 1).pack('nnNnn', 0x0112, 3, 1, 6, 0).pack('N', 0);
        $exif = "Exif\0\0".'MM'.pack('n', 42).pack('N', 8).$ifd;
        $app1 = "\xFF\xE1".pack('n', strlen($exif) + 2).$exif;
        $commentaire = 'GPS 33.5731,-7.5898';
        $com = "\xFF\xFE".pack('n', strlen($commentaire) + 2).$commentaire;

        $photo = substr($original, 0, 2).$app1.$com.substr($original, 2).'PK'."\x03\x04".'CONTENU-CACHE';

        $this->envoyer($id, $photo, 'photo.jpg')->assertOk();

        $stocke = Storage::disk('local')->get(Produit::withoutGlobalScopes()->find($id)->image_chemin);
        $this->assertStringNotContainsString('Exif', $stocke);
        $this->assertStringNotContainsString('33.5731', $stocke);
        $this->assertStringNotContainsString('CONTENU-CACHE', $stocke);

        // 40 × 20 couché → 20 × 40 redressé.
        $dimensions = getimagesizefromstring($stocke);
        $this->assertSame([20, 40], [$dimensions[0], $dimensions[1]]);
    }

    public function test_remplacer_puis_retirer_supprime_les_fichiers(): void
    {
        $id = $this->produit();

        $this->envoyer($id, $this->png())->assertOk();
        $premier = Produit::withoutGlobalScopes()->find($id)->image_chemin;

        $this->envoyer($id, $this->jpeg(300, 300), 'autre.jpg')->assertOk();
        $second = Produit::withoutGlobalScopes()->find($id)->image_chemin;

        $this->assertNotSame($premier, $second);
        Storage::disk('local')->assertMissing($premier);
        Storage::disk('local')->assertMissing(ImageProduitService::cheminPour($premier, 'mini'));
        Storage::disk('local')->assertExists($second);

        $this->withToken($this->jeton)->deleteJson("/api/v1/produits/{$id}/image")
            ->assertOk()
            ->assertJsonPath('data.image_url', null);

        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertNull(Produit::withoutGlobalScopes()->find($id)->image_chemin);
    }

    public function test_supprimer_le_produit_supprime_son_image(): void
    {
        $id = $this->produit();
        $this->envoyer($id, $this->png())->assertOk();

        $this->withToken($this->jeton)->deleteJson("/api/v1/produits/{$id}")->assertOk();

        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_le_lien_signe_rend_l_image_avec_des_entetes_stricts(): void
    {
        $id = $this->produit();
        $liens = $this->envoyer($id, $this->png())->json('data');

        // Sans jeton : c'est ce que fait une <img>.
        $reponse = $this->get($liens['image_mini_url'])->assertOk();

        $type = imagetypes() & IMG_WEBP ? 'image/webp' : 'image/jpeg';
        $this->assertSame($type, $reponse->headers->get('Content-Type'));
        $this->assertSame('nosniff', $reponse->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('private', $reponse->headers->get('Cache-Control'));
        $this->assertNotFalse(getimagesizefromstring($reponse->getContent()));

        $this->get($liens['image_url'])->assertOk();
    }

    public function test_un_lien_expire_ou_altere_est_refuse(): void
    {
        $id = $this->produit();
        $autre = $this->produit();
        $liens = $this->envoyer($id, $this->png())->json('data');
        $this->envoyer($autre, $this->png())->assertOk();

        // Altéré : un autre produit, une autre taille, une autre entreprise.
        $this->get(str_replace("/produits/{$id}/", "/produits/{$autre}/", $liens['image_url']))->assertForbidden();
        $this->get(str_replace('/image/mini?', '/image/grande?', $liens['image_mini_url']))->assertForbidden();
        $this->get(str_replace("e={$this->entreprise}", 'e=999', $liens['image_url']))->assertForbidden();
        // Sans signature du tout.
        $this->get(strtok($liens['image_url'], '?'))->assertForbidden();

        // Expiré : un lien vit au plus douze heures. 410 et non 403 : il a été
        // correctement signé, ce n'est pas un tâtonnement (voir le limiteur).
        $this->travel(13)->hours();
        $this->get($liens['image_url'])->assertStatus(410);
    }

    /**
     * Une caisse ouverte depuis le matin redemande des dizaines de liens
     * expirés : ils ne doivent pas fermer les images de toute l'adresse.
     * Les signatures FAUSSES, elles, sont comptées.
     */
    public function test_les_liens_expires_ne_comptent_pas_dans_le_limiteur(): void
    {
        $id = $this->produit();
        $this->envoyer($id, $this->png())->assertOk();
        $perime = URL::temporarySignedRoute(ImageProduitService::ROUTE, now()->subMinute(), [
            'produit' => $id, 'taille' => 'mini', 'e' => $this->entreprise, 'v' => 0,
        ], absolute: false);

        for ($i = 0; $i < 70; $i++) {
            $this->get($perime)->assertStatus(410);
        }

        $frais = $this->withToken($this->jeton)->getJson("/api/v1/produits/{$id}")->json('data.image_mini_url');
        $this->app['auth']->forgetGuards();
        $this->get($frais)->assertOk();

        // Soixante signatures fausses, en revanche, ferment la porte.
        $faux = preg_replace('/signature=[0-9a-f]+/', 'signature='.str_repeat('0', 64), $frais);
        for ($i = 0; $i < 60; $i++) {
            $this->get($faux)->assertForbidden();
        }
        $this->get($frais)->assertStatus(429);
    }

    /**
     * Même un lien CORRECTEMENT signé (la clé fuit, un développeur se trompe)
     * ne sert pas le produit d'une autre entreprise que celle qu'il encode.
     */
    public function test_un_lien_signe_pour_une_autre_entreprise_ne_rend_rien(): void
    {
        $id = $this->produit();
        $this->envoyer($id, $this->png())->assertOk();

        [, $autreEntreprise] = $this->inscrire('Concurrent', 'admin@concurrent.ma');

        $lien = URL::temporarySignedRoute(ImageProduitService::ROUTE, now()->addHour(), [
            'produit' => $id, 'taille' => 'grande', 'e' => $autreEntreprise, 'v' => 0,
        ], absolute: false);

        $this->get($lien)->assertNotFound();
    }

    public function test_une_autre_entreprise_ne_peut_ni_poser_ni_retirer_l_image(): void
    {
        $id = $this->produit();
        $this->envoyer($id, $this->png())->assertOk();

        [$jetonConcurrent] = $this->inscrire('Concurrent', 'admin@concurrent.ma');

        $this->envoyer($id, $this->png(), 'photo.png', $jetonConcurrent)->assertNotFound();
        $this->withToken($jetonConcurrent)->deleteJson("/api/v1/produits/{$id}/image")->assertNotFound();

        $this->assertNotNull(Produit::withoutGlobalScopes()->find($id)->image_chemin);
    }

    /**
     * Un PNG uni de plusieurs mégapixels pèse quelques kilo-octets mais coûte
     * environ 8 octets par pixel à décoder. Au-delà de la mémoire restante,
     * c'est un REFUS lisible (422), pas l'erreur fatale « Allowed memory size
     * exhausted » qu'aucun catch ne rattrape.
     */
    public function test_une_image_trop_couteuse_a_decoder_est_refusee_avant_le_decodage(): void
    {
        $id = $this->produit();
        $png = $this->png(2500, 2500); // 6,25 Mpx : environ 50 Mo à décoder.
        $this->assertLessThan(200_000, strlen($png), 'Le fichier lui-même est léger.');

        $limite = ini_get('memory_limit');
        // 40 Mo de marge : assez pour la requête, pas pour décoder ce PNG.
        ini_set('memory_limit', (string) (memory_get_usage() + 40 * 1024 * 1024));

        try {
            $this->envoyer($id, $png)
                ->assertUnprocessable()
                ->assertJsonPath('errors.image.0', "Les dimensions de l'image sont trop grandes.");
        } finally {
            ini_set('memory_limit', $limite);
        }

        $this->assertNull(Produit::withoutGlobalScopes()->find($id)->image_chemin);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    /**
     * Deux poses qui se croisent : la seconde travaille sur un modèle lu AVANT
     * la première. Le fichier à effacer est celui que la base référence
     * vraiment, pas celui du modèle en mémoire — sinon la première image
     * resterait sur le disque sans que rien ne la référence.
     */
    public function test_deux_poses_croisees_ne_laissent_pas_de_fichier_orphelin(): void
    {
        $id = $this->produit();
        $perime = Produit::withoutGlobalScopes()->find($id); // lu avant la pose ci-dessous

        $this->envoyer($id, $this->png())->assertOk();

        app(ImageProduitService::class)->enregistrer($perime, $this->jpeg(200, 200));

        $chemin = Produit::withoutGlobalScopes()->find($id)->image_chemin;
        $this->assertEqualsCanonicalizing(
            [$chemin, ImageProduitService::cheminPour($chemin, 'mini')],
            Storage::disk('local')->allFiles(),
        );
    }

    /**
     * Le disque refuse d'écrire (dossier appartenant à root après une commande
     * lancée sans `-u www-data`) : `put()` rend false sans lever. L'API ne doit
     * pas annoncer un succès ni toucher à l'image en place.
     */
    public function test_une_ecriture_impossible_sur_le_disque_n_est_pas_un_succes(): void
    {
        $id = $this->produit();
        $this->envoyer($id, $this->png())->assertOk();
        $avant = Produit::withoutGlobalScopes()->find($id)->image_chemin;

        $disque = Mockery::mock(Storage::disk('local'))->makePartial();
        $disque->shouldReceive('put')->andReturn(false);
        Storage::set('local', $disque);

        $this->envoyer($id, $this->jpeg(100, 100), 'autre.jpg')
            ->assertStatus(500)
            ->assertJsonPath('message', "L'image n'a pas pu être enregistrée sur le serveur. Réessayez plus tard ou prévenez l'administrateur.");

        $this->assertSame($avant, Produit::withoutGlobalScopes()->find($id)->image_chemin);
        $disque->assertExists($avant);
    }

    public function test_un_role_en_lecture_seule_ne_pose_pas_d_image_mais_la_voit(): void
    {
        $id = $this->produit();
        $this->envoyer($id, $this->png())->assertOk();

        $lecteur = User::factory()->create([
            'tenant_id' => $this->entreprise, 'role' => 'lecture', 'is_active' => true,
        ])->createToken('spa')->plainTextToken;

        $this->envoyer($id, $this->png(), 'photo.png', $lecteur)->assertForbidden();
        $this->withToken($lecteur)->deleteJson("/api/v1/produits/{$id}/image")->assertForbidden();

        $lien = $this->withToken($lecteur)->getJson("/api/v1/produits/{$id}")->assertOk()->json('data.image_mini_url');
        $this->app['auth']->forgetGuards();
        $this->get($lien)->assertOk();
    }
}
