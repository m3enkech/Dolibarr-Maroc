<?php

use App\Modules\Tresorerie\Http\Controllers\ComptesTresorerieController;
use App\Modules\Tresorerie\Http\Controllers\PositionTresorerieController;
use Illuminate\Support\Facades\Route;

// Sous `permission:compta` (posé par le provider) : lecture pour la position
// et les mouvements, écriture pour la gestion des comptes. Les identifiants
// sont numériques : `comptes/choix` (routes-reglement.php) ne peut pas être
// pris pour un compte.
Route::prefix('tresorerie')->group(function () {
    Route::get('position', [PositionTresorerieController::class, 'position']);
    Route::get('evolution', [PositionTresorerieController::class, 'evolutionGlobale']);

    Route::get('comptes', [ComptesTresorerieController::class, 'index']);
    Route::post('comptes', [ComptesTresorerieController::class, 'store']);
    Route::get('comptes/{compteTresorerie}', [ComptesTresorerieController::class, 'show'])->whereNumber('compteTresorerie');
    Route::put('comptes/{compteTresorerie}', [ComptesTresorerieController::class, 'update'])->whereNumber('compteTresorerie');
    Route::delete('comptes/{compteTresorerie}', [ComptesTresorerieController::class, 'destroy'])->whereNumber('compteTresorerie');
    Route::get('comptes/{compteTresorerie}/mouvements', [PositionTresorerieController::class, 'mouvements'])->whereNumber('compteTresorerie');
    Route::get('comptes/{compteTresorerie}/evolution', [PositionTresorerieController::class, 'evolution'])->whereNumber('compteTresorerie');
});
