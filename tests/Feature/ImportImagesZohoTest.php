<?php

namespace Tests\Feature;

use App\Core\Tenancy\TenantContext;
use App\Models\User;
use App\Modules\Catalogue\Models\Produit;
use App\Modules\Catalogue\Services\ImageProduitService;
use App\Modules\Integrations\Zoho\ImportArticlesZoho;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\Concerns\DisqueLocalIsole;
use Tests\TestCase;

/**
 * Reprise des images d'articles depuis Zoho Books.
 *
 * Zoho n'est jamais appelé pour de vrai : Http::fake rend la liste des
 * articles et les images. Ce qui compte ici : une image reprise, un rejeu qui
 * ne retélécharge rien, une image refusée qui n'arrête pas l'import.
 */
class ImportImagesZohoTest extends TestCase
{
    use DisqueLocalIsole, RefreshDatabase;

    private const API = 'https://www.zohoapis.eu/books/v3';

    /** @var array<string, array{0: string, 1: string}> item_id => [octets, Content-Type] */
    private array $images = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->isolerDisqueLocal();
        Cache::flush();

        config()->set('zoho.books', [
            'client_id' => '1000.TEST',
            'client_secret' => 'secret',
            'refresh_token' => '1000.refresh',
            'organization_id' => '20080363566',
            'accounts_url' => 'https://accounts.zoho.eu',
            'api_url' => self::API,
            'pause_entre_pages_ms' => 0,
            'pause_entre_images_ms' => 0,
        ]);

        $this->postJson('/api/v1/auth/register', [
            'company_name' => 'Media Desk', 'name' => 'Admin',
            'email' => 'admin@mediadesk.ma', 'password' => 'password123',
        ])->assertCreated();

        app(TenantContext::class)->set(User::withoutGlobalScopes()->firstWhere('email', 'admin@mediadesk.ma')->tenant);
    }

    private function png(): string
    {
        $image = imagecreatetruecolor(120, 80);
        imagefill($image, 0, 0, imagecolorallocate($image, 30, 60, 200));
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    /** @var list<array<string, mixed>> */
    private array $articles = [];

    private bool $simule = false;

    /**
     * Ce que la liste de Zoho rend. Le faux n'est posé qu'une fois : un second
     * Http::fake s'empilerait DERRIÈRE le premier, qui répondrait toujours.
     *
     * @param  list<array<string, mixed>>  $articles
     */
    private function zohoRend(array $articles): void
    {
        $this->articles = $articles;

        if ($this->simule) {
            return;
        }

        $this->simule = true;

        Http::fake(function (Request $requete) {
            $url = $requete->url();

            if (str_contains($url, 'accounts.zoho.eu')) {
                return Http::response(['access_token' => 'jeton-test']);
            }

            if (preg_match('#/items/([^/?]+)/image#', $url, $m)) {
                if (! isset($this->images[$m[1]])) {
                    return Http::response(['code' => 1001, 'message' => 'Aucune image'], 404);
                }

                [$octets, $type] = $this->images[$m[1]];

                return Http::response($octets, 200, ['Content-Type' => $type]);
            }

            return Http::response(['items' => $this->articles, 'page_context' => ['has_more_page' => false]]);
        });
    }

    private function article(string $id, array $valeurs = []): array
    {
        return array_merge([
            'item_id' => $id, 'name' => "Article {$id}", 'sku' => "SKU-{$id}",
            'rate' => 100, 'tax_percentage' => 20, 'product_type' => 'goods', 'status' => 'active',
        ], $valeurs);
    }

    private function appelsImage(): int
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), '/image'))->count();
    }

    /* ---------------------------------------------------------------- */

    public function test_l_image_d_un_article_est_reprise_et_le_rejeu_ne_retelecharge_rien(): void
    {
        $this->images['1'] = [$this->png(), 'image/png'];
        $this->zohoRend([
            $this->article('1', ['image_name' => 'toner.png', 'image_type' => 'png', 'image_document_id' => 'DOC-1']),
            $this->article('2'),
        ]);

        $rapport = app(ImportArticlesZoho::class)->executer();

        $this->assertSame(['reprises' => 1, 'a_jour' => 0, 'refusees' => 0, 'retirees' => 0], $rapport['images']);
        $this->assertSame(1, $this->appelsImage(), 'Seul l\'article qui a une image est téléchargé.');

        $produit = Produit::firstWhere('source_id', '1');
        $this->assertSame('DOC-1', $produit->image_source);
        Storage::disk('local')->assertExists($produit->image_chemin);
        $this->assertNull(Produit::firstWhere('source_id', '2')->image_chemin);

        // Rejeu : le document n'a pas changé, rien ne repart sur le réseau.
        $rapport = app(ImportArticlesZoho::class)->executer();

        $this->assertSame(['reprises' => 0, 'a_jour' => 1, 'refusees' => 0, 'retirees' => 0], $rapport['images']);
        $this->assertSame(1, $this->appelsImage());
        $this->assertSame($produit->image_chemin, $produit->fresh()->image_chemin);
    }

    public function test_une_image_changee_chez_books_remplace_l_ancienne(): void
    {
        $this->images['1'] = [$this->png(), 'image/png'];
        $this->zohoRend([$this->article('1', ['image_document_id' => 'DOC-1'])]);
        app(ImportArticlesZoho::class)->executer();
        $ancien = Produit::firstWhere('source_id', '1')->image_chemin;

        $this->zohoRend([$this->article('1', ['image_document_id' => 'DOC-2'])]);
        $rapport = app(ImportArticlesZoho::class)->executer();

        $this->assertSame(1, $rapport['images']['reprises']);
        $produit = Produit::firstWhere('source_id', '1');
        $this->assertSame('DOC-2', $produit->image_source);
        Storage::disk('local')->assertMissing($ancien);
        Storage::disk('local')->assertExists($produit->image_chemin);
    }

    public function test_une_image_refusee_est_comptee_et_n_arrete_pas_l_import(): void
    {
        $this->images['1'] = ['<svg xmlns="http://www.w3.org/2000/svg"/>', 'image/svg+xml'];
        $this->images['3'] = [$this->png(), 'image/png'];
        $this->zohoRend([
            $this->article('1', ['image_document_id' => 'DOC-1']),
            // Annoncée par la liste, mais Zoho répond 404.
            $this->article('2', ['image_document_id' => 'DOC-2']),
            $this->article('3', ['image_document_id' => 'DOC-3']),
        ]);

        $rapport = app(ImportArticlesZoho::class)->executer();

        $this->assertSame(3, $rapport['crees'], 'Les articles sont importés malgré leurs images.');
        $this->assertSame(['reprises' => 1, 'a_jour' => 0, 'refusees' => 2, 'retirees' => 0], $rapport['images']);
        $this->assertNull(Produit::firstWhere('source_id', '1')->image_chemin);
        $this->assertNotNull(Produit::firstWhere('source_id', '3')->image_chemin);
        $this->assertStringStartsWith('image refusée', $rapport['details'][0]['image']);

        // Rejeu : les deux documents refusés ne repartent pas sur le réseau.
        $appels = $this->appelsImage();
        $rapport = app(ImportArticlesZoho::class)->executer();

        $this->assertSame(['reprises' => 0, 'a_jour' => 1, 'refusees' => 2, 'retirees' => 0], $rapport['images']);
        $this->assertSame($appels, $this->appelsImage(), 'Un document refusé n\'est pas retéléchargé.');

        // Books change l'image de l'article 1 : elle est retentée.
        $this->images['1'] = [$this->png(), 'image/png'];
        $this->zohoRend([
            $this->article('1', ['image_document_id' => 'DOC-1b']),
            $this->article('2', ['image_document_id' => 'DOC-2']),
            $this->article('3', ['image_document_id' => 'DOC-3']),
        ]);
        $rapport = app(ImportArticlesZoho::class)->executer();

        $this->assertSame(['reprises' => 1, 'a_jour' => 1, 'refusees' => 1, 'retirees' => 0], $rapport['images']);
        $this->assertNotNull(Produit::firstWhere('source_id', '1')->image_chemin);
    }

    /** Une image retirée à la main ne revient pas au réimport. */
    public function test_une_image_retiree_dans_dolibarr_ne_revient_pas(): void
    {
        $this->images['1'] = [$this->png(), 'image/png'];
        $this->zohoRend([$this->article('1', ['image_document_id' => 'DOC-1'])]);
        app(ImportArticlesZoho::class)->executer();

        $produit = Produit::firstWhere('source_id', '1');
        app(ImageProduitService::class)->retirer($produit);
        $this->assertSame([], Storage::disk('local')->allFiles());

        $appels = $this->appelsImage();
        $rapport = app(ImportArticlesZoho::class)->executer();

        $this->assertSame(['reprises' => 0, 'a_jour' => 1, 'refusees' => 0, 'retirees' => 0], $rapport['images']);
        $this->assertSame($appels, $this->appelsImage());
        $this->assertNull($produit->fresh()->image_chemin);

        // Books change d'image : c'est une autre image, elle est reprise.
        $this->zohoRend([$this->article('1', ['image_document_id' => 'DOC-2'])]);
        $rapport = app(ImportArticlesZoho::class)->executer();

        $this->assertSame(1, $rapport['images']['reprises']);
        $this->assertNotNull($produit->fresh()->image_chemin);
    }

    /** Books n'a plus d'image pour l'article : celle qu'il avait fournie part aussi. */
    public function test_une_image_supprimee_chez_books_est_retiree(): void
    {
        $this->images['1'] = [$this->png(), 'image/png'];
        $this->zohoRend([$this->article('1', ['image_name' => 'toner.png', 'image_document_id' => 'DOC-1'])]);
        app(ImportArticlesZoho::class)->executer();
        $this->assertNotNull(Produit::firstWhere('source_id', '1')->image_chemin);

        // Une liste qui ne PARLE pas d'image (champs absents) n'efface rien.
        $this->zohoRend([$this->article('1')]);
        $rapport = app(ImportArticlesZoho::class)->executer();
        $this->assertSame(0, $rapport['images']['retirees']);
        $this->assertNotNull(Produit::firstWhere('source_id', '1')->image_chemin);

        // Simulation : annoncée, pas faite.
        $this->zohoRend([$this->article('1', ['image_name' => '', 'image_document_id' => ''])]);
        $rapport = app(ImportArticlesZoho::class)->executer(simulation: true);
        $this->assertSame(1, $rapport['images']['retirees']);
        $this->assertNotNull(Produit::firstWhere('source_id', '1')->image_chemin);

        $rapport = app(ImportArticlesZoho::class)->executer();

        $this->assertSame(['reprises' => 0, 'a_jour' => 0, 'refusees' => 0, 'retirees' => 1], $rapport['images']);
        $produit = Produit::firstWhere('source_id', '1');
        $this->assertNull($produit->image_chemin);
        $this->assertNull($produit->image_source, 'Pas une marque de retrait : si Books remet une image, elle sera reprise.');
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    /**
     * Une réponse plus lourde que 5 Mo est coupée à la lecture (flux), pas
     * chargée en entier en mémoire ; l'image est refusée et l'import continue.
     */
    public function test_une_image_trop_lourde_chez_books_est_refusee_sans_etre_lue_en_entier(): void
    {
        $this->images['1'] = [str_repeat('x', ImageProduitService::OCTETS_MAX + 10), 'image/jpeg'];
        $this->images['2'] = [$this->png(), 'image/png'];
        $this->zohoRend([
            $this->article('1', ['image_document_id' => 'DOC-1']),
            $this->article('2', ['image_document_id' => 'DOC-2']),
        ]);

        $rapport = app(ImportArticlesZoho::class)->executer();

        $this->assertSame(['reprises' => 1, 'a_jour' => 0, 'refusees' => 1, 'retirees' => 0], $rapport['images']);
        $this->assertStringContainsString('5 Mo', $rapport['details'][0]['image']);
        $this->assertSame(ImageProduitService::MARQUE_REFUS.'DOC-1', Produit::firstWhere('source_id', '1')->image_source);
    }

    /**
     * Le disque du serveur refuse d'écrire : ce n'est pas l'image qui est en
     * cause. Rien n'est retenu, le prochain import réessaie.
     */
    public function test_une_ecriture_impossible_n_est_pas_retenue_comme_refus(): void
    {
        $this->images['1'] = [$this->png(), 'image/png'];
        $this->zohoRend([$this->article('1', ['image_document_id' => 'DOC-1'])]);

        $reel = Storage::disk('local');
        $disque = Mockery::mock($reel)->makePartial();
        $disque->shouldReceive('put')->andReturn(false);
        Storage::set('local', $disque);

        $rapport = app(ImportArticlesZoho::class)->executer();

        $this->assertSame(1, $rapport['images']['refusees']);
        $this->assertNull(Produit::firstWhere('source_id', '1')->image_source);

        Storage::set('local', $reel);
        $rapport = app(ImportArticlesZoho::class)->executer();

        $this->assertSame(1, $rapport['images']['reprises']);
        $this->assertSame('DOC-1', Produit::firstWhere('source_id', '1')->image_source);
    }

    public function test_la_simulation_compte_sans_telecharger(): void
    {
        $this->images['1'] = [$this->png(), 'image/png'];
        $this->zohoRend([$this->article('1', ['image_document_id' => 'DOC-1'])]);

        $rapport = app(ImportArticlesZoho::class)->executer(simulation: true);

        $this->assertSame(1, $rapport['images']['reprises']);
        $this->assertSame(0, $this->appelsImage());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_sans_images_rien_n_est_telecharge(): void
    {
        $this->images['1'] = [$this->png(), 'image/png'];
        $this->zohoRend([$this->article('1', ['image_document_id' => 'DOC-1'])]);

        $this->artisan('zoho:import-articles', ['email' => 'admin@mediadesk.ma', '--sans-images' => true])
            ->assertSuccessful();

        $this->assertSame(0, $this->appelsImage());
        $this->assertNull(Produit::firstWhere('source_id', '1')->image_chemin);
    }

    public function test_la_commande_affiche_le_rapport_des_images(): void
    {
        $this->images['1'] = [$this->png(), 'image/png'];
        $this->zohoRend([$this->article('1', ['image_document_id' => 'DOC-1'])]);

        $this->artisan('zoho:import-articles', ['email' => 'admin@mediadesk.ma'])
            ->expectsTable(['Images reprises', 'Déjà à jour', 'Refusées', 'Retirées'], [[1, 0, 0, 0]])
            ->assertSuccessful();
    }

    /** Books ne remplace pas une image posée à la main dans Dolibarr. */
    public function test_une_image_posee_a_la_main_n_est_pas_ecrasee(): void
    {
        $jeton = User::withoutGlobalScopes()->firstWhere('email', 'admin@mediadesk.ma')->createToken('spa')->plainTextToken;
        $id = $this->withToken($jeton)->postJson('/api/v1/produits', [
            'name' => 'Article 1', 'type' => 'product', 'sell_price' => 100, 'tva_rate' => 20,
        ])->assertCreated()->json('data.id');
        $this->withToken($jeton)->post("/api/v1/produits/{$id}/image", [
            'image' => UploadedFile::fake()->createWithContent('main.png', $this->png()),
        ], ['Accept' => 'application/json'])->assertOk();
        $chemin = Produit::find($id)->image_chemin;

        $this->images['1'] = [$this->png(), 'image/png'];
        $this->zohoRend([$this->article('1', ['image_document_id' => 'DOC-1'])]);
        $rapport = app(ImportArticlesZoho::class)->executer();

        $this->assertSame(['reprises' => 0, 'a_jour' => 1, 'refusees' => 0, 'retirees' => 0], $rapport['images']);
        $this->assertSame(0, $this->appelsImage());
        $this->assertSame($chemin, Produit::find($id)->image_chemin);
    }
}
