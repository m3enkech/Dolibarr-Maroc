<?php

namespace App\Modules\Compta\Models;

use App\Core\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['code', 'label', 'classe', 'is_system', 'is_active'])]
class Compte extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return [
            'classe' => 'integer',
            'is_system' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /**
     * 4463 « comptes courants des associés créditeurs », ou l'un de ses
     * sous-comptes (44631 par associé…) : ce qu'un associé avance à
     * l'entreprise, et en particulier ce qu'il paie de sa poche pour elle.
     */
    public static function estCompteCourantAssocie(string $code): bool
    {
        return str_starts_with(trim($code), '4463');
    }

    public function lignesViaEcriture(): HasMany
    {
        return $this->hasMany(EcritureLigne::class);
    }
}
