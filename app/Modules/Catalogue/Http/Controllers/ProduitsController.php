<?php

namespace App\Modules\Catalogue\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Catalogue\Http\Requests\StoreProduitRequest;
use App\Modules\Catalogue\Http\Requests\UpdateProduitRequest;
use App\Modules\Catalogue\Http\Resources\ProduitResource;
use App\Modules\Catalogue\Models\Produit;
use App\Modules\Catalogue\Services\ImageProduitService;
use App\Modules\Catalogue\Services\ProduitService;
use App\Modules\Catalogue\Services\TarifApplique;
use App\Modules\Catalogue\Services\TarifService;
use App\Modules\Catalogue\Services\Vue360ProduitService;
use App\Modules\Tiers\Models\Tiers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ProduitsController extends Controller
{
    public function __construct(private ProduitService $service) {}

    public function index(Request $request, TarifService $tarifs): AnonymousResourceCollection
    {
        // `type` accepte une liste (`product,service`) : la composition d'un kit
        // cherche parmi les produits ET les services, jamais les kits. Filtrée
        // côté client, une page de vingt résultats pourrait n'être que des kits
        // écartés — la liste se viderait alors que des articles correspondent.
        // Un type inconnu est ignoré, comme avant.
        $types = array_values(array_intersect(
            explode(',', $request->string('type')->toString()),
            Produit::TYPES,
        ));

        $produits = Produit::query()
            ->when($request->string('search')->isNotEmpty(), function ($query) use ($request) {
                // whereLike, et non where(..., 'like', ...) : `LIKE` est SENSIBLE
                // à la casse sur PostgreSQL — ce que fait tourner la production —
                // et insensible sur SQLite, où tournent les tests. Chercher
                // « bouteille » ne trouvait donc pas « Bouteille » en ligne, et
                // aucun test ne pouvait l'attraper. whereLike compile en `ilike`
                // sur PostgreSQL et en `like` sur SQLite : une seule écriture,
                // juste sur les deux moteurs.
                $search = '%'.$request->string('search').'%';
                $query->where(fn ($q) => $q
                    ->whereLike('name', $search)
                    ->orWhereLike('code', $search)
                    ->orWhereLike('barcode', $search));
            })
            ->when($types !== [], fn ($q) => $q->whereIn('type', $types))
            // Une recherche qui EST une référence ou un code-barres met cet
            // article en tête. Le `like` trouve aussi tout ce qui le contient :
            // « 1001 » ramène « Adaptateur » (code-barres 10015) avant « Câble »
            // (1001), par ordre alphabétique — et le sélecteur, qui prend le
            // premier résultat quand Entrée précède la réponse (douchette,
            // frappe rapide), mettait le mauvais article sur la ligne. La caisse
            // cherche déjà le code-barres exact d'abord. Sans égard à la casse,
            // comme le `like`. Sans recherche (parcours complet de la caisse),
            // l'ordre reste nom puis identifiant.
            ->when($request->string('search')->trim()->isNotEmpty(), function ($query) use ($request) {
                $exact = mb_strtolower($request->string('search')->trim()->toString());
                $query->orderByRaw(
                    'CASE WHEN LOWER(code) = ? OR LOWER(barcode) = ? THEN 0 ELSE 1 END',
                    [$exact, $exact],
                );
                // Puis, pour les sélecteurs (`tri=pertinence`), les noms qui
                // COMMENCENT par le texte avant ceux qui le contiennent :
                // « toner » montre les « Toner … » avant « Cartouche toner ».
                // LOWER des deux côtés, calculé par le moteur.
                if ($request->string('tri')->toString() === 'pertinence') {
                    $query->orderByRaw(
                        'CASE WHEN LOWER(name) LIKE LOWER(?) THEN 0 ELSE 1 END',
                        [$request->string('search')->trim()->toString().'%'],
                    );
                }
            })
            // Stock disponible (tous entrepôts), pour départager deux articles
            // homonymes dans un sélecteur. À la demande seulement : la liste du
            // catalogue n'en a pas besoin. La somme passe par le scope
            // d'entreprise du modèle Stock.
            ->when($request->boolean('avec_stock'), fn ($q) => $q->withSum('stocks as stock_disponible', 'quantite'))
            // L'identifiant départage les homonymes. Sans lui, PostgreSQL ne
            // garantit aucun ordre entre deux « Ramette A4 » : parcouru page à
            // page (catalogue complet de la caisse), un article pouvait
            // apparaître sur deux pages et un autre sur aucune — introuvable
            // alors à la douchette.
            ->orderBy('name')
            ->orderBy('id')
            ->paginate($request->integer('per_page', 15));

        // Prix de VENTE au tarif du client (ou de la catégorie par défaut) :
        // celui que le choix posera sur la ligne. La règle reste celle de
        // TarifService, lue en un seul appel pour toute la page. Un tiers
        // d'une autre entreprise est introuvable sous le scope : ignoré.
        // `quantite` : celle de la ligne, pour qu'un prix dégressif (« dès
        // 10 ») soit celui affiché ET celui posé ; 1 à défaut ou si invalide.
        if ($request->boolean('avec_tarif')) {
            $client = $request->integer('tiers_id') > 0 ? Tiers::query()->find($request->integer('tiers_id')) : null;
            $quantite = $request->float('quantite', 1.0);
            $quantite = is_finite($quantite) && $quantite > 0 ? $quantite : 1.0;
            $page = $produits->getCollection()->values();
            $appliques = $tarifs->tarifsPour($client, $page->map(fn (Produit $p) => [$p, $quantite])->all());
            foreach ($page as $i => $produit) {
                $produit->setAttribute('prix_tarif', number_format($appliques[$i]->prix, 2, '.', ''));
                // « defaut » : catégorie par défaut de l'entreprise (pas de
                // client, ou client sans catégorie) — pas un tarif PROPRE au
                // client, l'écran ne l'annonce pas comme tel.
                $produit->setAttribute('prix_tarif_origine', $appliques[$i]->origine === TarifApplique::CATEGORIE && $appliques[$i]->categorieParDefaut
                    ? 'defaut'
                    : $appliques[$i]->origine);
            }
        }

        return ProduitResource::collection($produits);
    }

    public function store(StoreProduitRequest $request): ProduitResource
    {
        return new ProduitResource($this->service->create($request->validated()));
    }

    /** La fiche produit « 360 », en lecture : chaque bloc sous son droit. */
    public function vue360(Request $request, Produit $produit, Vue360ProduitService $service): JsonResponse
    {
        return response()->json($service->pour($produit, $request->user()));
    }

    public function show(Produit $produit): ProduitResource
    {
        return new ProduitResource($produit->load('composants.composant'));
    }

    public function update(UpdateProduitRequest $request, Produit $produit): ProduitResource
    {
        return new ProduitResource($this->service->update($produit, $request->validated()));
    }

    public function destroy(Produit $produit, ImageProduitService $images): JsonResponse
    {
        // Le produit est archivé (suppression douce) mais plus jamais affiché :
        // son image n'a plus de raison d'occuper le disque.
        $images->retirer($produit);
        $produit->delete();

        return response()->json(['message' => 'Produit supprimé.']);
    }
}
