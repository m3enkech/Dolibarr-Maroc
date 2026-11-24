<?php

namespace App\Modules\Tresorerie\Models;

use App\Core\Tenancy\BelongsToTenant;
use App\Modules\Compta\Models\Compte;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Banque ou caisse de l'entreprise, adossée à son compte comptable de classe 5.
 *
 * Le solde se lit au grand livre, sur `compte_id` (SoldesTresorerieService) ;
 * le compte par défaut d'un type est le mapping banque/caisse
 * (ComptesTresorerieService::defauts) : aucun des deux n'est stocké ici.
 */
#[Fillable([
    'type', 'libelle', 'etablissement', 'rib', 'swift',
    'compte_id', 'compte_genere', 'actif', 'ordre',
])]
class CompteTresorerie extends Model
{
    use BelongsToTenant;

    public const TYPE_BANQUE = 'banque';

    public const TYPE_CAISSE = 'caisse';

    public const TYPES = [self::TYPE_BANQUE, self::TYPE_CAISSE];

    protected $table = 'comptes_tresorerie';

    protected function casts(): array
    {
        return [
            'compte_genere' => 'boolean',
            'actif' => 'boolean',
            'ordre' => 'integer',
        ];
    }

    public function compte(): BelongsTo
    {
        return $this->belongsTo(Compte::class);
    }

    public function estBanque(): bool
    {
        return $this->type === self::TYPE_BANQUE;
    }
}
