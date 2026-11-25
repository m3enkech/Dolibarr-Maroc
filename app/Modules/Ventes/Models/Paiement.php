<?php

namespace App\Modules\Ventes\Models;

use App\Core\Tenancy\BelongsToTenant;
use App\Modules\Tresorerie\Models\CompteTresorerie;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['document_vente_id', 'pos_session_id', 'compte_tresorerie_id', 'date_paiement', 'montant', 'mode', 'reference', 'note'])]
class Paiement extends Model
{
    use BelongsToTenant;

    public const MODES = ['especes', 'cheque', 'virement', 'carte', 'autre'];

    protected function casts(): array
    {
        return [
            'date_paiement' => 'date:Y-m-d',
            'montant' => 'decimal:2',
            'compte_tresorerie_id' => 'integer',
            // Chèque reçu sorti de 5111 par une écriture manuelle (remise passée
            // en OD avant les bordereaux) : posé par la trésorerie, jamais saisi.
            'remis_hors_bordereau_at' => 'datetime',
        ];
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(DocumentVente::class, 'document_vente_id');
    }

    /** Banque ou caisse choisie ; null = compte par défaut du mode. */
    public function compteTresorerie(): BelongsTo
    {
        return $this->belongsTo(CompteTresorerie::class);
    }
}
