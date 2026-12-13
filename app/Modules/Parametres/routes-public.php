<?php

use App\Core\Tenancy\LogoEntrepriseService;
use App\Modules\Parametres\Http\Controllers\LogoEntrepriseController;
use Illuminate\Support\Facades\Route;

// Lecture du logo d'une entreprise par lien signé : sans session ni jeton.
// L'entreprise est dans le chemin SIGNÉ. Son limiteur nommé ne compte que les
// refus, comme celui des images de produits (voir LimitesDeDebit).
Route::get('entreprises/{entreprise}/logo', [LogoEntrepriseController::class, 'lire'])
    ->whereNumber('entreprise')
    ->middleware('throttle:logo-entreprise')
    ->name(LogoEntrepriseService::ROUTE);
