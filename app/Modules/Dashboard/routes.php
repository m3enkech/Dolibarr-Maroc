<?php

use App\Modules\Dashboard\Http\Controllers\DashboardController;
use Illuminate\Support\Facades\Route;

// Tableau de bord : accessible à tout utilisateur authentifié (pas de gate de
// domaine) — le contenu s'adapte aux permissions dans le service.
Route::get('dashboard', [DashboardController::class, 'index']);

// Le tableau de bord « 360 » (période, prévisionnel, à faire aujourd'hui,
// stock à surveiller) : même règle, chaque bloc filtré dans le service.
Route::get('dashboard/360', [DashboardController::class, 'vue360']);
