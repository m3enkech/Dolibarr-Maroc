<?php

namespace App\Modules\Tresorerie\Models;

use App\Core\Tenancy\BelongsToTenant;
use App\Models\User;
use App\Modules\Compta\Models\Compte;
use App\Modules\Tiers\Models\Tiers;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Charge (ou recette) qui revient à date fixe : loyer, abonnement, prime
 * d'assurance, loyer perçu… Ses échéances se CALCULENT (EcheancierCharges),
 * aucune n'est stockée : l'utilisateur les paie d'un geste — une dépense ou
 * une recette du lot 2, liée par `charge_recurrente_id` + `periode` — ou les
 * ignore (`echeances_ignorees`).
 *
 * `statut` et `suspensions` hors `fillable` : seuls suspendre / reprendre
 * (ChargesRecurrentesService) les posent.
 */
#[Fillable([
    'type', 'libelle', 'categorie', 'compte_contrepartie_id', 'montant', 'taux_tva',
    'compte_tresorerie_id', 'mode', 'tiers_id', 'periodicite', 'jour_echeance',
    'date_debut', 'date_fin', 'notes', 'user_id',
])]
class ChargeRecurrente extends Model
{
    use BelongsToTenant;

    public const STATUT_ACTIVE = 'active';

    public const STATUT_SUSPENDUE = 'suspendue';

    protected $table = 'charges_recurrentes';

    protected function casts(): array
    {
        return [
            'montant' => 'decimal:2',
            'taux_tva' => 'decimal:2',
            'jour_echeance' => 'integer',
            'date_debut' => 'date:Y-m-d',
            'date_fin' => 'date:Y-m-d',
            'suspensions' => 'array',
        ];
    }

    public function compteContrepartie(): BelongsTo
    {
        return $this->belongsTo(Compte::class, 'compte_contrepartie_id');
    }

    public function compteTresorerie(): BelongsTo
    {
        return $this->belongsTo(CompteTresorerie::class);
    }

    public function tiers(): BelongsTo
    {
        return $this->belongsTo(Tiers::class)->withTrashed();
    }

    public function auteur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** Les opérations qui ont payé (ou payé puis été annulées) ses échéances. */
    public function operations(): HasMany
    {
        return $this->hasMany(OperationTresorerie::class);
    }

    public function ignorees(): HasMany
    {
        return $this->hasMany(EcheanceIgnoree::class);
    }

    public function estSuspendue(): bool
    {
        return $this->statut === self::STATUT_SUSPENDUE;
    }
}
