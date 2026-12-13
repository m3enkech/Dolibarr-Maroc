<?php

namespace App\Modules\Parametres;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class ParametresServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Lecture du logo par lien signé : sans `auth:sanctum` ni `tenant`
        // (une <img> n'envoie pas de jeton), c'est la signature qui autorise.
        Route::middleware('api')
            ->prefix('api/v1/public')
            ->group(__DIR__.'/routes-public.php');

        Route::middleware(['api', 'auth:sanctum', 'tenant', 'permission:parametres'])
            ->prefix('api/v1')
            ->group(__DIR__.'/routes.php');
    }
}
