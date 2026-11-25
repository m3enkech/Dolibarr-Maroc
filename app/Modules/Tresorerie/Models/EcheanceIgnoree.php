<?php

namespace App\Modules\Tresorerie\Models;

use App\Core\Tenancy\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Échéance d'une charge récurrente que l'utilisateur a décidé de ne pas
 * payer (mois offert, facture qui ne viendra pas…) : elle quitte le
 * prévisionnel et la liste des retards. Supprimer la ligne la rend de nouveau
 * due.
 */
#[Fillable(['charge_recurrente_id', 'periode', 'motif', 'user_id'])]
class EcheanceIgnoree extends Model
{
    use BelongsToTenant;

    protected $table = 'echeances_ignorees';

    public function charge(): BelongsTo
    {
        return $this->belongsTo(ChargeRecurrente::class, 'charge_recurrente_id');
    }

    public function auteur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
