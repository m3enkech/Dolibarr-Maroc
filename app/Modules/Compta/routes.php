<?php

use App\Modules\Compta\Http\Controllers\ClotureController;
use App\Modules\Compta\Http\Controllers\ComptesController;
use App\Modules\Compta\Http\Controllers\EcrituresController;
use App\Modules\Compta\Http\Controllers\EtatsFinanciersController;
use App\Modules\Compta\Http\Controllers\ImmobilisationsController;
use App\Modules\Compta\Http\Controllers\LettrageController;
use App\Modules\Compta\Http\Controllers\OuvertureController;
use App\Modules\Compta\Http\Controllers\RapportsController;
use App\Modules\Compta\Http\Controllers\RapprochementController;
use App\Modules\Compta\Http\Controllers\SoldeOuvertureController;
use Illuminate\Support\Facades\Route;

// Solde d'ouverture d'un tiers : l'URL est celle de la fiche (/tiers/{id}/…),
// la GARDE celle de la compta — c'est une écriture au grand livre. Déclarée
// ici, hors du préfixe `compta`, pour n'avoir qu'UNE permission : posée dans
// le module Tiers, elle hériterait de `permission:tiers` en plus.
Route::get('tiers/{tiers}/solde-ouverture', [SoldeOuvertureController::class, 'show']);
Route::post('tiers/{tiers}/solde-ouverture', [SoldeOuvertureController::class, 'store']);

Route::prefix('compta')->group(function () {
    Route::get('lettrage', [LettrageController::class, 'index']);
    Route::post('lettrage', [LettrageController::class, 'lettrer']);
    Route::post('lettrage/auto', [LettrageController::class, 'auto']);
    Route::post('lettrage/delettrer', [LettrageController::class, 'delettrer']);

    Route::get('comptes', [ComptesController::class, 'index']);
    Route::post('comptes', [ComptesController::class, 'store']);
    Route::get('mappings', [ComptesController::class, 'mappings']);
    Route::put('mappings', [ComptesController::class, 'updateMapping']);

    Route::get('ecritures', [EcrituresController::class, 'index']);
    Route::post('ecritures', [EcrituresController::class, 'store']);

    Route::get('balance', [RapportsController::class, 'balance']);
    Route::get('balance-agee', [RapportsController::class, 'balanceAgee']);
    Route::get('etats-synthese', [RapportsController::class, 'etatsSynthese']);
    Route::get('tva', [RapportsController::class, 'tva']);
    Route::get('tva/export', [RapportsController::class, 'exportTva']);

    // États sur période (CPC, bilan, balance, grand livre, journaux, flux
    // réels) et leur export PDF / CSV / XLSX. Voir EtatsFinanciersController.
    Route::get('rapports/cpc', [EtatsFinanciersController::class, 'cpc']);
    Route::get('rapports/bilan', [EtatsFinanciersController::class, 'bilan']);
    Route::get('rapports/balance', [EtatsFinanciersController::class, 'balance']);
    Route::get('rapports/grand-livre', [EtatsFinanciersController::class, 'grandLivre']);
    Route::get('rapports/journaux', [EtatsFinanciersController::class, 'journaux']);
    Route::get('rapports/flux-tresorerie', [EtatsFinanciersController::class, 'flux']);
    Route::get('rapports/{etat}/export', [EtatsFinanciersController::class, 'export'])
        ->whereIn('etat', EtatsFinanciersController::ETATS);

    Route::get('ouverture/modele', [OuvertureController::class, 'modele']);
    Route::post('ouverture/previsualiser', [OuvertureController::class, 'previsualiser']);
    Route::post('ouverture/importer', [OuvertureController::class, 'importer']);

    // Rapprochement bancaire
    Route::get('rapprochement', [RapprochementController::class, 'index']);
    Route::post('rapprochement/import', [RapprochementController::class, 'importer']);
    Route::get('rapprochement/{statement}', [RapprochementController::class, 'show']);
    Route::delete('rapprochement/{statement}', [RapprochementController::class, 'destroy']);
    Route::post('rapprochement/{statement}/auto', [RapprochementController::class, 'auto']);
    Route::post('rapprochement/lignes/{ligne}/pointer', [RapprochementController::class, 'pointer']);
    Route::post('rapprochement/lignes/{ligne}/depointer', [RapprochementController::class, 'depointer']);

    Route::get('exercices', [ClotureController::class, 'index']);
    Route::post('exercices/cloturer', [ClotureController::class, 'cloturer']);
    // Réouverture d'exercice : réservée au superadmin plateforme.
    Route::delete('exercices/{annee}', [ClotureController::class, 'rouvrir'])->middleware('superadmin');

    Route::get('immobilisations/categories', [ImmobilisationsController::class, 'categories']);
    Route::post('immobilisations/dotations', [ImmobilisationsController::class, 'genererDotations']);
    Route::get('immobilisations', [ImmobilisationsController::class, 'index']);
    Route::post('immobilisations', [ImmobilisationsController::class, 'store']);
    Route::get('immobilisations/{immobilisation}', [ImmobilisationsController::class, 'show']);
    Route::delete('immobilisations/{immobilisation}', [ImmobilisationsController::class, 'destroy']);
    Route::post('immobilisations/{immobilisation}/ceder', [ImmobilisationsController::class, 'ceder']);
});
