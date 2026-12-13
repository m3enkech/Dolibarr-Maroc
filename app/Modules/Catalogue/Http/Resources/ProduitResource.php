<?php

namespace App\Modules\Catalogue\Http\Resources;

use App\Modules\Catalogue\Services\ImageProduitService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProduitResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'description' => $this->description,
            'type' => $this->type,
            'categorie_produit_id' => $this->categorie_produit_id,
            'categorie' => $this->whenLoaded('categorieProduit', fn () => $this->categorieProduit?->name),
            'composants' => $this->whenLoaded('composants', fn () => $this->composants->map(fn ($c) => [
                'produit_id' => $c->composant_id,
                'quantite' => $c->quantite,
                'name' => $c->composant?->name,
                'code' => $c->composant?->code,
                'type' => $c->composant?->type,
                'unit' => $c->composant?->unit,
            ])),
            'sell_price' => $this->sell_price,
            'sell_price_ttc' => $this->sell_price_ttc,
            'buy_price' => $this->buy_price,
            'tva_rate' => $this->tva_rate,
            'unit' => $this->unit,
            'stock_min' => $this->stock_min,
            'stock_reappro' => $this->stock_reappro,
            'barcode' => $this->barcode,
            'is_active' => $this->is_active,
            // À la demande du sélecteur d'articles seulement (`avec_stock`,
            // `avec_tarif`) : absents des autres réponses. Le stock n'a de
            // sens que pour un article stocké (ni service, ni kit).
            'stock_disponible' => $this->when(
                array_key_exists('stock_disponible', $this->resource->getAttributes()),
                fn () => $this->type === 'product' ? number_format((float) $this->stock_disponible, 3, '.', '') : null,
            ),
            'prix_tarif' => $this->when($this->resource->getAttribute('prix_tarif') !== null, fn () => $this->prix_tarif),
            'prix_tarif_origine' => $this->when(
                $this->resource->getAttribute('prix_tarif_origine') !== null,
                fn () => $this->prix_tarif_origine,
            ),
            // Liens signés, relatifs et temporaires (null sans image) : une <img>
            // ne peut pas envoyer le jeton Bearer de l'API.
            ...ImageProduitService::liens($this->resource),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }

    /**
     * L'article d'une ligne de document (vente ou achat), réduit à ce que le
     * formulaire de modification affiche dans son sélecteur : référence et nom.
     *
     * La clé est ABSENTE quand la relation n'a pas été chargée (listes, PDF…) :
     * la lire ici déclencherait une requête par ligne. Seul show() la charge.
     * `null` = ligne libre, ou article supprimé depuis — le formulaire le relit
     * alors et affiche « Article introuvable », que la validation confirmerait.
     *
     * @return array{produit?: array{id: int, code: string, name: string}|null}
     */
    public static function pourLigne(Model $ligne): array
    {
        if (! $ligne->relationLoaded('produit')) {
            return [];
        }

        $produit = $ligne->getRelation('produit');

        return ['produit' => $produit === null ? null : [
            'id' => $produit->id,
            'code' => $produit->code,
            'name' => $produit->name,
            // Miniature de la fiche de la pièce (lien signé, null sans image).
            'image_mini_url' => ImageProduitService::liens($produit)['image_mini_url'],
        ]];
    }
}
