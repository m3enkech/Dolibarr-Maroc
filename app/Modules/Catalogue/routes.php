<?php

use App\Modules\Catalogue\Http\Controllers\CategoriesProduitController;
use App\Modules\Catalogue\Http\Controllers\ConditionnementsController;
use App\Modules\Catalogue\Http\Controllers\ImageProduitController;
use App\Modules\Catalogue\Http\Controllers\ProduitsController;
use App\Modules\Catalogue\Http\Controllers\TarifsController;
use Illuminate\Support\Facades\Route;

// Tarifs de la vente en gros : catégories, grille par article, grille client.
Route::get('categories-tarifaires', [TarifsController::class, 'categories']);
Route::post('categories-tarifaires', [TarifsController::class, 'storeCategorie']);
Route::put('categories-tarifaires/{categorie}', [TarifsController::class, 'updateCategorie']);
Route::delete('categories-tarifaires/{categorie}', [TarifsController::class, 'destroyCategorie']);

// Conditionnements (carton, palette…) : saisie au colis, stock en unité de base.
Route::get('conditionnements/barcode', [ConditionnementsController::class, 'parBarcode']);
Route::get('produits/{produit}/conditionnements', [ConditionnementsController::class, 'index']);
Route::post('produits/{produit}/conditionnements', [ConditionnementsController::class, 'store']);
Route::delete('conditionnements/{conditionnement}', [ConditionnementsController::class, 'destroy']);

Route::get('tarifs/grille', [TarifsController::class, 'grilleClient']);
Route::get('produits/{produit}/tarifs', [TarifsController::class, 'parProduit']);
Route::post('produits/{produit}/tarifs', [TarifsController::class, 'storeTarif']);
Route::delete('tarifs/{tarif}', [TarifsController::class, 'destroyTarif']);

Route::get('categories-produit', [CategoriesProduitController::class, 'index']);
Route::post('categories-produit', [CategoriesProduitController::class, 'store']);
Route::put('categories-produit/{categorie}', [CategoriesProduitController::class, 'update']);
Route::delete('categories-produit/{categorie}', [CategoriesProduitController::class, 'destroy']);

// L'image du produit : POST la pose ou la remplace, DELETE la retire. Écriture
// sur le catalogue, comme le reste de la fiche (permission du groupe).
Route::post('produits/{produit}/image', [ImageProduitController::class, 'store']);
Route::delete('produits/{produit}/image', [ImageProduitController::class, 'destroy']);

// Fiche produit « 360 » en lecture : une garde (`catalogue`), les blocs
// stock, ventes et achats filtrés dans le service selon les droits.
Route::get('produits/{produit}/vue-360', [ProduitsController::class, 'vue360']);

Route::apiResource('produits', ProduitsController::class);
