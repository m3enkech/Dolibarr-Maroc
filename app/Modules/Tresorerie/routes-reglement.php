<?php

use App\Modules\Tresorerie\Http\Controllers\ComptesTresorerieController;
use Illuminate\Support\Facades\Route;

// Pas de `permission:` ici : la liste des comptes de règlement s'ouvre à la
// lecture de ventes, achats, effets OU compta — garde posée dans le
// contrôleur. Voir ComptesTresorerieController::choix.
Route::get('tresorerie/comptes/choix', [ComptesTresorerieController::class, 'choix']);
