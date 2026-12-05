<?php

namespace App\Modules\Integrations\Zoho;

use App\Core\Format\CleDeRapprochement;
use App\Modules\Catalogue\Models\Produit;
use App\Modules\Catalogue\Services\ImageProduitService;
use App\Modules\Catalogue\Services\ImageRefusee;
use App\Modules\Catalogue\Services\ProduitService;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Rapatrie le catalogue de Zoho Books dans les produits Dolibarr.
 *
 * Les articles précèdent les factures, et pas l'inverse : une ligne de facture
 * sans `produit_id` est un libellé mort — elle s'affiche, mais elle ne compte
 * ni dans l'état du stock, ni dans le réappro fondé sur les ventes, ni dans le
 * détail par dépôt. Reprendre d'abord le catalogue, c'est ce qui donne quatre
 * ans d'historique de ventes exploitable.
 *
 * QUATRE PARTIS PRIS.
 *
 * 1. LE SKU DEVIENT LA RÉFÉRENCE DOLIBARR quand il tient dans la colonne et
 *    qu'il est libre. « T-TN211 » est ce que les équipes cherchent et dictent
 *    au téléphone ; leur servir « PR-0042 » à la place leur ferait perdre leur
 *    catalogue. À défaut — SKU vide, trop long, ou déjà pris — la séquence
 *    maison reprend la main, et le rapport le dit.
 *
 * 2. LE TYPE SUIT `product_type`, PAS `track_inventory`. Books ne suit AUCUN
 *    stock dans cette organisation : tous les articles y sont à
 *    `track_inventory: false`. S'y fier ferait de tout le catalogue des
 *    services, c'est-à-dire des articles sans stock — et le type d'un produit
 *    ne se change plus ensuite. `product_type` dit ce que l'article EST
 *    (« goods » ou « service »), indépendamment de ce que Books comptait.
 *
 * 3. UN TAUX DE TVA HORS BARÈME MAROCAIN EST RAMENÉ À 20 %, avec mention au
 *    rapport. Un taux exotique passerait à l'écriture mais rendrait la fiche
 *    produit impossible à enregistrer ensuite : la validation n'accepte que
 *    0, 7, 10, 14 et 20.
 *
 * 4. ON N'ÉCRASE JAMAIS UNE DONNÉE EXISTANTE, et on rapproche d'abord sur
 *    l'identifiant Zoho — mêmes règles que pour les tiers.
 *
 * Et l'IMAGE de l'article suit le produit (voir reprendreImage()) : une
 * centaine d'articles sur 1 700 en ont une chez Books.
 */
class ImportArticlesZoho
{
    /** Longueur de la colonne `code`. */
    private const LONGUEUR_CODE = 20;

    /** Instant du dernier téléchargement d'image, pour respirer entre deux. */
    private ?float $dernierTelechargement = null;

    private ImageProduitService $imagesProduit;

    public function __construct(
        private ZohoBooksClient $zoho,
        private ProduitService $produits,
        ?ImageProduitService $imagesProduit = null,
    ) {
        $this->imagesProduit = $imagesProduit ?? app(ImageProduitService::class);
    }

    /**
     * @param  bool  $simulation  n'écrit rien et ne télécharge rien, mais rend le même rapport
     * @param  bool  $images  reprendre aussi les images des articles (option --sans-images pour s'en passer)
     * @return array{crees: int, mis_a_jour: int, inchanges: int, details: list<array<string, string>>, images: array{reprises: int, a_jour: int, refusees: int, retirees: int}}
     */
    public function executer(bool $simulation = false, ?callable $progression = null, bool $images = true): array
    {
        $rapport = [
            'crees' => 0, 'mis_a_jour' => 0, 'inchanges' => 0, 'details' => [],
            'images' => ['reprises' => 0, 'a_jour' => 0, 'refusees' => 0, 'retirees' => 0],
        ];
        $this->dernierTelechargement = null;

        // Trois index chargés une fois : une requête par article ferait quinze
        // cents requêtes pour un catalogue de quinze cents références.
        //
        // Les entrées sont des repères `[id, source_id]` et non des modèles :
        // une création SIMULÉE n'a pas d'identifiant, et c'est justement ce qui
        // la distingue. `source_id` dit à qui le produit appartient déjà.
        $tous = Produit::query()->get(['id', 'code', 'name', 'source_id']);
        $repere = fn (Produit $p) => ['id' => $p->id, 'source_id' => $p->source_id];

        $parSource = $tous->filter(fn (Produit $p) => filled($p->source_id))->keyBy('source_id')->map($repere);
        $parCode = $tous->keyBy(fn (Produit $p) => Str::lower($p->code))->map($repere);
        // `forget('')` : un nom qui ne donne aucune clé exploitable n'entre pas
        // dans l'index, sinon tous ces articles se ramassent dans la même case.
        $parNom = $tous->keyBy(fn (Produit $p) => $this->normaliserNom($p->name))->forget('')->map($repere);

        foreach ($this->zoho->articles() as $article) {
            $resultat = $this->traiter($article, $parSource, $parCode, $parNom, $simulation);

            $rapport[$resultat['issue']]++;

            // L'image suit le produit, une fois celui-ci établi. Un article écarté
            // ou déjà vu dans cet import n'a pas de produit à illustrer.
            $resultat['detail']['image'] = '';
            if ($images && $resultat['illustrable']) {
                [$issueImage, $texte] = $this->reprendreImage($article, $resultat['produit'], $simulation);

                if ($issueImage !== null) {
                    $rapport['images'][$issueImage]++;
                    $resultat['detail']['image'] = $texte;
                }
            }

            $rapport['details'][] = $resultat['detail'];

            if ($progression !== null) {
                $progression($resultat['detail']);
            }
        }

        return $rapport;
    }

    /* ------------------------------------------------------------------ */

    /**
     * `illustrable` : l'article a (ou aura, en simulation) un produit auquel
     * l'image peut se rattacher ; `produit` est null pour une création simulée.
     *
     * @return array{illustrable: bool, produit: ?Produit, issue: string, detail: array<string, string>}
     */
    private function traiter(array $article, $parSource, $parCode, $parNom, bool $simulation): array
    {
        $nom = trim((string) ($article['name'] ?? ''));
        $zohoId = (string) ($article['item_id'] ?? '');
        $sku = trim((string) ($article['sku'] ?? ''));

        $detail = [
            'zoho_id' => $zohoId,
            'sku' => $sku,
            'nom' => $nom,
        ];

        if ($nom === '') {
            return ['illustrable' => false, 'produit' => null, 'issue' => 'inchanges', 'detail' => $detail + [
                'action' => 'ecarte',
                'raison' => 'article sans nom',
            ]];
        }

        $existant = $this->rapprocher($zohoId, $sku, $nom, $parSource, $parCode, $parNom);

        // Rencontré plus tôt DANS CET IMPORT, alors qu'on ne l'a pas écrit :
        // c'est une création simulée, qui n'a donc pas d'identifiant. Le vrai
        // import rapprochera les deux articles sans rien changer — la
        // simulation doit annoncer le même compte, sans quoi elle promet des
        // créations qui n'auront pas lieu.
        if ($existant !== null && $existant['id'] === null) {
            return ['illustrable' => false, 'produit' => null, 'issue' => 'inchanges', 'detail' => $detail + [
                'action' => 'inchange',
                'raison' => 'même article déjà vu dans cet import',
            ]];
        }

        if ($existant !== null) {
            $produit = Produit::find($existant['id']);

            if ($produit === null) {
                return ['illustrable' => false, 'produit' => null, 'issue' => 'inchanges', 'detail' => $detail + [
                    'action' => 'ecarte', 'raison' => 'produit introuvable après rapprochement',
                ]];
            }

            $changements = $this->champsACompleter($produit, $article, $zohoId);

            if ($changements === []) {
                return ['illustrable' => true, 'produit' => $produit, 'issue' => 'inchanges', 'detail' => $detail + [
                    'action' => 'inchange', 'raison' => 'déjà présent',
                ]];
            }

            if (! $simulation) {
                $this->produits->update($produit, $changements);
            }

            return ['illustrable' => true, 'produit' => $produit, 'issue' => 'mis_a_jour', 'detail' => $detail + [
                'action' => 'complete',
                'raison' => implode(', ', array_keys($changements)),
            ]];
        }

        [$code, $raisonCode] = $this->codeALui($sku, $parCode);
        [$tva, $raisonTva] = $this->tvaLegale($article);

        $produit = $simulation
            ? null
            : $this->produits->create($this->donneesDeCreation($article, $nom, $code, $tva, $zohoId));

        // En simulation il n'y a pas d'identifiant à retenir, et c'est ce vide
        // qui trahira le doublon au passage suivant.
        $cree = ['id' => $produit?->id, 'source_id' => $zohoId ?: null];

        if ($zohoId !== '') {
            $parSource->put($zohoId, $cree);
        }
        // La référence réellement attribuée, quand il y en a une : c'est elle
        // qui doit bloquer le SKU du prochain article qui voudrait la même.
        if ($reference = $produit?->code ?? $code) {
            $parCode->put(Str::lower($reference), $cree);
        }

        $parNom->put($this->normaliserNom($nom), $cree);

        return ['illustrable' => true, 'produit' => $produit, 'issue' => 'crees', 'detail' => $detail + [
            'action' => 'cree',
            'raison' => trim($raisonCode.' '.$raisonTva),
        ]];
    }

    /**
     * Reprend l'image de l'article, si Books en a une et qu'elle a changé.
     *
     * REJOUABLE SANS APPEL INUTILE : le produit retient l'`image_document_id`
     * de Books (`image_source`). Tant qu'il est le même, rien ne part sur le
     * réseau — un second import des 1 698 articles ne télécharge rien. Un
     * document REFUSÉ est retenu lui aussi (marque « refus: ») : il n'est pas
     * retéléchargé à chaque passage, seulement quand Books en change.
     *
     * JAMAIS D'ÉCRASEMENT D'UN CHOIX FAIT DANS DOLIBARR : une image posée à
     * la main (image sans `image_source`) n'est pas remplacée ; une image
     * RETIRÉE à la main (marque « retiree: ») ne revient pas, sauf si Books
     * change d'image pour cet article.
     *
     * BOOKS N'A PLUS D'IMAGE : celle qu'il avait fournie est retirée aussi.
     * Seulement quand la liste PARLE d'image (champ présent mais vide) : une
     * réponse qui ne porterait pas du tout ces champs ne doit pas effacer la
     * centaine d'images déjà reprises.
     *
     * UNE IMAGE REFUSÉE N'ARRÊTE RIEN : type hors liste, fichier trop lourd,
     * réponse en erreur de Zoho — l'article est compté, journalisé, et l'import
     * continue. Le produit, lui, est déjà écrit.
     *
     * @return array{0: 'reprises'|'a_jour'|'refusees'|'retirees'|null, 1: string}
     */
    private function reprendreImage(array $article, ?Produit $produit, bool $simulation): array
    {
        $document = trim((string) ($article['image_document_id'] ?? ''));

        // Sans identifiant de document, le nom du fichier sert de repère : moins
        // sûr (deux images peuvent porter le même nom), mais mieux que de
        // retélécharger à chaque passage. 80 caractères : la colonne en a 100,
        // et une marque (« retiree: », « refus: ») peut précéder.
        if ($document === '' && filled($article['image_name'] ?? null)) {
            $document = 'nom:'.Str::limit(trim((string) $article['image_name']), 80, '');
        }

        $source = $produit?->image_source;

        if ($document === '') {
            $parleDImage = array_key_exists('image_document_id', $article) || array_key_exists('image_name', $article);

            // Une image et une source : elle vient de Books (une image posée à
            // la main n'a pas de source).
            if ($parleDImage && $produit !== null && $produit->image_chemin !== null && $source !== null) {
                if ($simulation) {
                    return ['retirees', 'image à retirer (plus d\'image chez Books)'];
                }

                $this->imagesProduit->retirer($produit, memoriser: false);

                return ['retirees', 'image retirée (plus d\'image chez Books)'];
            }

            return [null, ''];
        }

        if ($source === $document) {
            return ['a_jour', 'image déjà à jour'];
        }

        if ($produit !== null && $produit->image_chemin !== null && $source === null) {
            return ['a_jour', 'image posée dans Dolibarr, conservée'];
        }

        // Retirée sans source (image posée puis retirée à la main), ou retirée
        // alors qu'elle venait de CE document : l'utilisateur n'en veut pas.
        if ($source === ImageProduitService::MARQUE_RETIREE
            || $source === ImageProduitService::MARQUE_RETIREE.$document) {
            return ['a_jour', 'image retirée dans Dolibarr, non reprise'];
        }

        if ($source === ImageProduitService::MARQUE_REFUS.$document) {
            return ['refusees', 'image déjà refusée pour ce document, non retéléchargée'];
        }

        // La simulation compte, elle ne télécharge pas : c'est le réseau et le
        // quota de Zoho qu'elle doit épargner.
        if ($simulation || $produit === null) {
            return ['reprises', 'image à reprendre'];
        }

        $this->respirer();

        try {
            $image = $this->zoho->imageArticle((string) ($article['item_id'] ?? ''));

            if ($image === null) {
                throw new ImageRefusee('Zoho ne rend pas d\'image pour cet article.');
            }

            $this->imagesProduit->enregistrer($produit, $image['octets'], $document);
        } catch (ImageRefusee $e) {
            // Le CONTENU est en cause : retenu, pour ne pas le retélécharger
            // tant que Books ne change pas d'image.
            $this->imagesProduit->memoriserRefus($produit, $document);

            return $this->refus($article, $produit, $e);
        } catch (HttpClientException|RuntimeException $e) {
            // Le réseau, Zoho ou le disque du serveur : rien n'est retenu, le
            // prochain import réessaiera.
            return $this->refus($article, $produit, $e);
        }

        return ['reprises', 'image reprise'];
    }

    /** @return array{0: 'refusees', 1: string} */
    private function refus(array $article, Produit $produit, \Throwable $e): array
    {
        Log::warning('Reprise Zoho : image refusée', [
            'zoho_id' => $article['item_id'] ?? null,
            'produit_id' => $produit->id,
            'raison' => $e->getMessage(),
        ]);

        return ['refusees', 'image refusée : '.$e->getMessage()];
    }

    /**
     * Zoho borne ses appels à une centaine par minute : on espace les
     * téléchargements d'image (ZOHO_PAUSE_IMAGES_MS) plutôt que de se faire
     * couper au milieu du catalogue.
     */
    private function respirer(): void
    {
        $pause = (int) config('zoho.books.pause_entre_images_ms', 700) / 1000;

        if ($this->dernierTelechargement !== null && $pause > 0) {
            $attente = $pause - (microtime(true) - $this->dernierTelechargement);

            if ($attente > 0) {
                usleep((int) ($attente * 1_000_000));
            }
        }

        $this->dernierTelechargement = microtime(true);
    }

    /**
     * Le produit qui correspond à cet article, s'il existe.
     *
     * L'identifiant Zoho d'abord — une certitude. Puis le SKU, puis le nom, qui
     * ne sont que des ressemblances : elles ne servent qu'à reconnaître un
     * produit saisi À LA MAIN dans Dolibarr. Un produit qui appartient DÉJÀ à
     * un AUTRE article de Books n'est pas un candidat : deux articles distincts
     * chez Books doivent rester deux produits distincts ici, même s'ils
     * partagent un SKU ou un libellé. Sans ce garde-fou, le second disparaîtrait
     * dans le premier et ses ventes iraient au mauvais article.
     *
     * @return array{id: ?int, source_id: ?string}|null
     */
    private function rapprocher(string $zohoId, string $sku, string $nom, $parSource, $parCode, $parNom): ?array
    {
        if ($zohoId !== '' && ($parSource->get($zohoId) !== null)) {
            return $parSource->get($zohoId);
        }

        $pistes = [
            $sku !== '' ? $parCode->get(Str::lower($sku)) : null,
            $parNom->get($this->normaliserNom($nom)),
        ];

        foreach ($pistes as $piste) {
            if ($piste !== null && (blank($piste['source_id']) || $piste['source_id'] === $zohoId)) {
                return $piste;
            }
        }

        return null;
    }

    /**
     * La référence du produit : le SKU quand c'est possible, la séquence sinon.
     *
     * @return array{0: ?string, 1: string} le code (null = séquence), et sa raison
     */
    private function codeALui(string $sku, $parCode): array
    {
        if ($sku === '') {
            return [null, 'référence attribuée (pas de SKU chez Books)'];
        }

        if (mb_strlen($sku) > self::LONGUEUR_CODE) {
            return [null, 'référence attribuée (SKU trop long)'];
        }

        if ($parCode->has(Str::lower($sku))) {
            return [null, 'référence attribuée (SKU déjà utilisé)'];
        }

        return [$sku, 'référence reprise du SKU'];
    }

    /**
     * Le barème marocain n'admet que 0, 7, 10, 14 et 20. Tout le reste est
     * ramené au taux normal, faute de quoi la fiche produit deviendrait
     * inenregistrable par l'interface.
     *
     * @return array{0: float, 1: string}
     */
    private function tvaLegale(array $article): array
    {
        $taux = (float) ($article['tax_percentage'] ?? 20);

        if (in_array($taux, array_map('floatval', Produit::TVA_RATES), true)) {
            return [$taux, ''];
        }

        return [20.0, sprintf('— TVA %s %% hors barème, ramenée à 20 %%', rtrim(rtrim((string) $taux, '0'), '.'))];
    }

    /**
     * @return array<string, mixed>
     */
    private function donneesDeCreation(array $article, string $nom, ?string $code, float $tva, string $zohoId): array
    {
        $donnees = [
            'name' => Str::limit($nom, 250, ''),
            'description' => ($article['description'] ?? '') ?: null,
            'type' => ($article['product_type'] ?? 'goods') === 'service'
                ? Produit::TYPE_SERVICE
                : Produit::TYPE_PRODUCT,
            'sell_price' => round((float) ($article['rate'] ?? 0), 2),
            'buy_price' => ($article['purchase_rate'] ?? 0) > 0
                ? round((float) $article['purchase_rate'], 2)
                : null,
            'tva_rate' => $tva,
            'unit' => Str::limit(trim((string) ($article['unit'] ?? '')), 20, '') ?: null,
            'barcode' => $this->codeBarres($article),
            'is_active' => ($article['status'] ?? 'active') === 'active',
            'source_systeme' => ImportTiersZoho::SOURCE,
            'source_id' => $zohoId ?: null,
        ];

        if ($code !== null) {
            $donnees['code'] = $code;
        }

        return $donnees;
    }

    /**
     * Ce qu'on peut compléter sans rien écraser.
     *
     * Le TYPE et le CODE n'y figurent pas : ils sont immuables une fois posés,
     * et le service les écarte de toute façon.
     *
     * @return array<string, mixed>
     */
    private function champsACompleter(Produit $produit, array $article, string $zohoId): array
    {
        $changements = [];

        if ($zohoId !== '' && blank($produit->source_id)) {
            $changements['source_systeme'] = ImportTiersZoho::SOURCE;
            $changements['source_id'] = $zohoId;
        }

        $candidats = [
            'description' => ($article['description'] ?? '') ?: null,
            'unit' => Str::limit(trim((string) ($article['unit'] ?? '')), 20, '') ?: null,
            'barcode' => $this->codeBarres($article),
            'buy_price' => ($article['purchase_rate'] ?? 0) > 0 ? round((float) $article['purchase_rate'], 2) : null,
        ];

        foreach ($candidats as $champ => $valeur) {
            if (blank($produit->{$champ}) && filled($valeur)) {
                $changements[$champ] = $valeur;
            }
        }

        // Un prix de vente à zéro n'est pas une décision, c'est un champ vide.
        if ((float) $produit->sell_price <= 0 && (float) ($article['rate'] ?? 0) > 0) {
            $changements['sell_price'] = round((float) $article['rate'], 2);
        }

        return $changements;
    }

    private function codeBarres(array $article): ?string
    {
        foreach (['ean', 'upc', 'isbn'] as $champ) {
            $valeur = trim((string) ($article[$champ] ?? ''));

            if ($valeur !== '' && mb_strlen($valeur) <= 30) {
                return $valeur;
            }
        }

        return null;
    }

    /** Casse, accents et espaces neutralisés — repli quand le SKU manque. */
    private function normaliserNom(?string $nom): string
    {
        return CleDeRapprochement::nom($nom);
    }
}
