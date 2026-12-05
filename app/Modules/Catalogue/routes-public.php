<?php

use App\Modules\Catalogue\Http\Controllers\ImageProduitController;
use App\Modules\Catalogue\Services\ImageProduitService;
use Illuminate\Support\Facades\Route;

// Lecture d'une image de produit par lien signé : sans session ni jeton (une
// <img> n'en envoie pas). Pas de résolution automatique du modèle : elle
// chercherait le produit dans une entreprise courante qui n'existe pas ici.
// SON limiteur nommé, qui ne compte que les refus (voir LimitesDeDebit) : une
// grille de caisse charge des dizaines de miniatures d'un coup.
Route::get('produits/{produit}/image/{taille}', [ImageProduitController::class, 'lire'])
    ->whereNumber('produit')
    ->whereIn('taille', ImageProduitService::TAILLES)
    ->middleware('throttle:image-produit')
    ->name(ImageProduitService::ROUTE);
