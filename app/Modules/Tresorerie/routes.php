<?php

use App\Modules\Tresorerie\EcheancierCharges;
use App\Modules\Tresorerie\Http\Controllers\ChargesRecurrentesController;
use App\Modules\Tresorerie\Http\Controllers\ComptesTresorerieController;
use App\Modules\Tresorerie\Http\Controllers\OperationsTresorerieController;
use App\Modules\Tresorerie\Http\Controllers\OuvertureTresorerieController;
use App\Modules\Tresorerie\Http\Controllers\PositionTresorerieController;
use App\Modules\Tresorerie\Http\Controllers\PrevisionnelController;
use Illuminate\Support\Facades\Route;

// Sous `permission:compta` (posé par le provider) : lecture pour la position,
// les mouvements et le prévisionnel, écriture pour la gestion des comptes, les
// opérations, les charges récurrentes et les réglages.
// Les identifiants sont numériques : `comptes/choix` (routes-reglement.php)
// ne peut pas être pris pour un compte, ni `operations/categories` pour une
// opération, ni `charges/echeances` pour une charge.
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

    // Prévisionnel sur 13 semaines, détail d'une case, réglages.
    Route::get('previsionnel', [PrevisionnelController::class, 'previsionnel']);
    Route::get('previsionnel/detail', [PrevisionnelController::class, 'detail']);
    Route::get('parametres', [PrevisionnelController::class, 'parametres']);
    Route::put('parametres', [PrevisionnelController::class, 'modifierParametres']);

    // Charges et recettes récurrentes ; leurs échéances, calculées, se paient
    // ou s'ignorent par leur période (« 2026-12 », « 2026-T4 », « 2026-W48 »…).
    Route::get('charges', [ChargesRecurrentesController::class, 'index']);
    Route::post('charges', [ChargesRecurrentesController::class, 'store']);
    Route::get('charges/echeances', [ChargesRecurrentesController::class, 'echeances']);
    Route::get('charges/{charge}', [ChargesRecurrentesController::class, 'show'])->whereNumber('charge');
    Route::put('charges/{charge}', [ChargesRecurrentesController::class, 'update'])->whereNumber('charge');
    Route::delete('charges/{charge}', [ChargesRecurrentesController::class, 'destroy'])->whereNumber('charge');
    Route::post('charges/{charge}/suspendre', [ChargesRecurrentesController::class, 'suspendre'])->whereNumber('charge');
    Route::post('charges/{charge}/reprendre', [ChargesRecurrentesController::class, 'reprendre'])->whereNumber('charge');
    Route::post('charges/{charge}/echeances/{periode}/payer', [ChargesRecurrentesController::class, 'payer'])
        ->whereNumber('charge')->where('periode', EcheancierCharges::MOTIF_PERIODE);
    Route::post('charges/{charge}/echeances/{periode}/ignorer', [ChargesRecurrentesController::class, 'ignorer'])
        ->whereNumber('charge')->where('periode', EcheancierCharges::MOTIF_PERIODE);
    Route::delete('charges/{charge}/echeances/{periode}/ignorer', [ChargesRecurrentesController::class, 'annulerIgnorance'])
        ->whereNumber('charge')->where('periode', EcheancierCharges::MOTIF_PERIODE);
});
