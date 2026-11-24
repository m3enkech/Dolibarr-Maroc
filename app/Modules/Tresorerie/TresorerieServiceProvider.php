<?php

namespace App\Modules\Tresorerie;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Trésorerie : banques et caisses, position, mouvements.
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
    }
}
