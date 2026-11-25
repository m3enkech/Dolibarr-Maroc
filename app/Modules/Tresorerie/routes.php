<?php

use App\Modules\Tresorerie\Http\Controllers\ComptesTresorerieController;
use App\Modules\Tresorerie\Http\Controllers\OperationsTresorerieController;
use App\Modules\Tresorerie\Http\Controllers\OuvertureTresorerieController;
use App\Modules\Tresorerie\Http\Controllers\PositionTresorerieController;
use Illuminate\Support\Facades\Route;

// Sous `permission:compta` (posé par le provider) : lecture pour la position
// et les mouvements, écriture pour la gestion des comptes et les opérations.
// Les identifiants sont numériques : `comptes/choix` (routes-reglement.php)
// ne peut pas être pris pour un compte, ni `operations/categories` pour une
// opération.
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

    // Solde d'ouverture d'une banque ou d'une caisse.
    Route::get('comptes/{compteTresorerie}/ouverture', [OuvertureTresorerieController::class, 'show'])->whereNumber('compteTresorerie');
    Route::post('comptes/{compteTresorerie}/ouverture', [OuvertureTresorerieController::class, 'store'])->whereNumber('compteTresorerie');
    Route::put('comptes/{compteTresorerie}/ouverture', [OuvertureTresorerieController::class, 'update'])->whereNumber('compteTresorerie');

    // Opérations : dépenses, recettes, virements, remises de chèques.
    Route::get('operations', [OperationsTresorerieController::class, 'index']);
    Route::get('operations/categories', [OperationsTresorerieController::class, 'categories']);
    Route::post('operations', [OperationsTresorerieController::class, 'store']);
    Route::get('operations/{operation}', [OperationsTresorerieController::class, 'show'])->whereNumber('operation');
    Route::post('operations/{operation}/annuler', [OperationsTresorerieController::class, 'annuler'])->whereNumber('operation');

    Route::post('virements', [OperationsTresorerieController::class, 'virement']);

    Route::get('remises/cheques', [OperationsTresorerieController::class, 'chequesARemettre']);
    Route::post('remises', [OperationsTresorerieController::class, 'remise']);
    // Constat, sans écriture, de chèques déjà sortis de 5111 à la main.
    Route::post('remises/hors-bordereau', [OperationsTresorerieController::class, 'horsBordereau']);
});
