<?php

namespace App\Core\Activite;

use App\Core\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Une ligne du journal d'activité d'une pièce de vente ou d'achat.
 */
#[Fillable([
    'tenant_id', 'document_type', 'document_id', 'action', 'detail', 'user_id', 'auteur_nom',
])]
class EntreeJournal extends Model
{
    use BelongsToTenant;

    /** Une ligne de journal ne se modifie pas. */
    public const UPDATED_AT = null;

    public const VENTE = 'vente';

    public const ACHAT = 'achat';

    protected $table = 'journal_activite';

    protected function casts(): array
    {
        return [
            'detail' => 'array',
            'created_at' => 'datetime',
        ];
    }
}
