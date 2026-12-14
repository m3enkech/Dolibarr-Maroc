<?php

use App\Modules\Ventes\Http\Controllers\AnalyseVentesController;
use App\Modules\Ventes\Http\Controllers\PrixController;
use App\Modules\Ventes\Http\Controllers\VentesController;
use Illuminate\Support\Facades\Route;

Route::prefix('ventes')->group(function () {
    // Tarif du client pour les lignes en cours de saisie. Sous `permission:ventes`
    // (celle du module) et non `catalogue` comme /tarifs/grille : c'est le
    // vendeur qui en a besoin, et une seule permission par route.
    Route::get('prix', [PrixController::class, 'index']);

    // Analyse des ventes (factures − avoirs HT) sur période, et son export.
    Route::get('analyse', [AnalyseVentesController::class, 'index']);
    Route::get('analyse/export', [AnalyseVentesController::class, 'export']);

    Route::get('documents', [VentesController::class, 'index']);
    // Déclarée AVANT `documents/{document}`, sinon « annees » serait pris pour
    // un identifiant et la route ne répondrait jamais.
    Route::get('documents/annees', [VentesController::class, 'annees']);
    Route::post('documents', [VentesController::class, 'store']);
    Route::get('documents/{document}', [VentesController::class, 'show']);
    Route::put('documents/{document}', [VentesController::class, 'update']);
    Route::delete('documents/{document}', [VentesController::class, 'destroy']);

    Route::post('documents/{document}/valider', [VentesController::class, 'valider']);
    Route::post('documents/{document}/statut', [VentesController::class, 'changerStatut']);
    Route::post('documents/{document}/transformer', [VentesController::class, 'transformer']);
    Route::post('documents/{document}/livrer', [VentesController::class, 'livrer']);
    Route::post('documents/{document}/paiements', [VentesController::class, 'ajouterPaiement']);
    Route::get('documents/{document}/pdf', [VentesController::class, 'pdf']);
    // Le même document en HTML, pour la page d'impression du navigateur.
    Route::get('documents/{document}/impression', [VentesController::class, 'impression']);
    Route::get('documents/{document}/efacture', [VentesController::class, 'efacture']);

    // Vue 360 de la pièce : disponibilité du stock par ligne, rentabilité,
    // parcours et historique. Et l'historique seul, pour qui n'a besoin que
    // du journal. La garde du module (`ventes`), aucune autre.
    Route::get('documents/{document}/vue-360', [VentesController::class, 'vue360']);
    Route::get('documents/{document}/historique', [VentesController::class, 'historique']);
});
