<?php

namespace App\Modules\Catalogue\Services;

use RuntimeException;

/**
 * Une image que l'on n'accepte pas : type hors liste, contenu qui ment sur son
 * extension, fichier trop lourd, dimensions démesurées, octets illisibles.
 *
 * Le message est destiné à l'utilisateur (il s'affiche sous le champ) et à la
 * reprise Zoho (il remplit la colonne « raison » du journal) : il dit QUOI
 * corriger, jamais de détail technique.
 */
class ImageRefusee extends RuntimeException {}
