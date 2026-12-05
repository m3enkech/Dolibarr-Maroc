<?php

namespace App\Modules\Catalogue\Services;

use RuntimeException;

/**
 * Une image ACCEPTÉE mais que le serveur n'a pas pu écrire sur son disque
 * (dossier non inscriptible, disque plein).
 *
 * Distincte d'ImageRefusee à dessein : ce n'est pas l'image qui est en cause,
 * c'est le serveur. L'utilisateur ne doit pas croire qu'il a envoyé un mauvais
 * fichier, et la reprise Zoho ne doit pas retenir ce document comme « refusé »
 * — il sera retenté au prochain import.
 */
class ImageNonStockee extends RuntimeException {}
