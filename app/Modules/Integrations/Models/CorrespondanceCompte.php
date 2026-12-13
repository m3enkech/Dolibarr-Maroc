<?php

namespace App\Modules\Integrations\Models;

use App\Core\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Ce qu'une entreprise a décidé pour un compte d'un logiciel repris : le code
 * CGNC qui lui répond, ou NULL pour « aucun, refusez ces pièces ».
 *
 * Elle l'emporte sur la proposition versionnée (config/zoho.php). Voir
 * CorrespondanceComptesZoho.
 */
#[Fillable(['source_systeme', 'famille', 'compte_externe', 'cle', 'compte_code'])]
class CorrespondanceCompte extends Model
{
    use BelongsToTenant;

    protected $table = 'correspondances_comptes';
}
