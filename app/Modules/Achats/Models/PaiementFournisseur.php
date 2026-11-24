<?php

namespace App\Modules\Achats\Models;

use App\Core\Tenancy\BelongsToTenant;
use App\Modules\Tresorerie\Models\CompteTresorerie;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['document_achat_id', 'compte_tresorerie_id', 'date_paiement', 'montant', 'mode', 'reference', 'note'])]
class PaiementFournisseur extends Model
{
    use BelongsToTenant;

    public const MODES = ['especes', 'cheque', 'virement', 'carte', 'autre'];

    protected $table = 'paiements_fournisseur';

    protected function casts(): array
    {
        return [
            'date_paiement' => 'date:Y-m-d',
            'montant' => 'decimal:2',
            'compte_tresorerie_id' => 'integer',
        ];
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(DocumentAchat::class, 'document_achat_id');
    }

    /** Banque ou caisse choisie ; null = compte par défaut du mode. */
    public function compteTresorerie(): BelongsTo
    {
        return $this->belongsTo(CompteTresorerie::class);
    }
}
