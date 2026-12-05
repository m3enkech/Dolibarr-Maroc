<?php

namespace App\Modules\Catalogue;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class CatalogueServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Lecture des images par lien signé : sans `auth:sanctum` ni `tenant`,
        // c'est la signature qui autorise et le contrôleur qui vérifie
        // l'entreprise du produit.
        Route::middleware('api')
            ->prefix('api/v1/public')
            ->group(__DIR__.'/routes-public.php');

        Route::middleware(['api', 'auth:sanctum', 'tenant', 'permission:catalogue'])
            ->prefix('api/v1')
            ->group(__DIR__.'/routes.php');
    }
}
