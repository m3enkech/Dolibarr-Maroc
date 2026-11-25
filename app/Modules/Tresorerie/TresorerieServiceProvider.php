<?php

namespace App\Modules\Tresorerie;

use App\Modules\Compta\Models\Ecriture;
use App\Modules\Tresorerie\Models\ChargeRecurrente;
use App\Modules\Tresorerie\Models\EcheanceIgnoree;
use App\Modules\Tresorerie\Services\PrevisionnelService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Trésorerie : banques et caisses, position, mouvements, opérations,
 * prévisionnel et charges récurrentes.
 *
 * Domaine `compta` — pas de domaine propre : la position est une lecture du
 * grand livre, et sa gestion déplace les comptes par défaut de la compta.
 *
 * Deux piles de routes : la trésorerie elle-même (`permission:compta`), et la
 * liste des comptes proposés à un règlement, ouverte à quiconque règle
 * (ventes, achats, effets) sans pour autant voir les soldes.
 */
class TresorerieServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware(['api', 'auth:sanctum', 'tenant'])
            ->prefix('api/v1')
            ->group(__DIR__.'/routes-reglement.php');

        Route::middleware(['api', 'auth:sanctum', 'tenant', 'permission:compta'])
            ->prefix('api/v1')
            ->group(__DIR__.'/routes.php');

        // L'alerte de découvert du tableau de bord est gardée quelques
        // minutes (PrevisionnelService::alerteDuTableauDeBord) : toute
        // écriture — facture, règlement, effet, dépense — et tout changement
        // d'une charge récurrente l'effacent pour son entreprise. Écouté
        // d'ici pour que la compta n'ait pas à connaître la trésorerie.
        $oublier = fn (Model $modele) => PrevisionnelService::oublierAlerte($modele->tenant_id !== null ? (int) $modele->tenant_id : null);
        Ecriture::created($oublier);
        Ecriture::deleted($oublier);
        ChargeRecurrente::saved($oublier);
        ChargeRecurrente::deleted($oublier);
        EcheanceIgnoree::saved($oublier);
        EcheanceIgnoree::deleted($oublier);
    }
}
