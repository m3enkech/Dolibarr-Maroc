<?php

namespace App\Modules\Catalogue\Models;

use App\Core\Tenancy\BelongsToTenant;
use App\Modules\Stock\Models\Stock;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable([
    'code', 'name', 'description', 'type', 'categorie_produit_id',
    'sell_price', 'buy_price', 'tva_rate',
    'unit', 'stock_min', 'stock_reappro', 'barcode', 'is_active',
    'source_systeme', 'source_id',
])]
class Produit extends Model
{
    use BelongsToTenant, SoftDeletes;

    public const TVA_RATES = [0, 7, 10, 14, 20];

    public const TYPE_PRODUCT = 'product';
    public const TYPE_SERVICE = 'service';
    public const TYPE_KIT = 'kit';
    public const TYPES = [self::TYPE_PRODUCT, self::TYPE_SERVICE, self::TYPE_KIT];

    protected $table = 'produits';

    public function categorieProduit(): BelongsTo
    {
        return $this->belongsTo(CategorieProduit::class);
    }

    /** Composition du kit (vide pour un produit ou un service). */
    public function composants(): HasMany
    {
        return $this->hasMany(KitComposant::class, 'kit_id');
    }

    /** Quantités en stock, une ligne par entrepôt. */
    public function stocks(): HasMany
    {
        return $this->hasMany(Stock::class);
    }

    /** Colis de vente (carton, palette…), exprimés en unité de stock. */
    public function conditionnements(): HasMany
    {
        return $this->hasMany(ProduitConditionnement::class)->orderBy('quantite_base');
    }

    public function isKit(): bool
    {
        return $this->type === self::TYPE_KIT;
    }

    protected function casts(): array
    {
        return [
            'sell_price' => 'decimal:2',
            'buy_price' => 'decimal:2',
            'tva_rate' => 'decimal:2',
            'stock_min' => 'decimal:3',
            'stock_reappro' => 'decimal:3',
            'is_active' => 'boolean',
            'image_maj_at' => 'datetime',
        ];
    }

    /** Prix TTC calculé, formaté comme les casts decimal:2 ("1200.00"). */
    protected function sellPriceTtc(): Attribute
    {
        return Attribute::get(
            fn () => number_format(
                round((float) $this->sell_price * (1 + (float) $this->tva_rate / 100), 2),
                2, '.', '',
            ),
        );
    }
}
