<?php

namespace App\Core\Http;

use Illuminate\Http\Response;

/**
 * Réponse d'une page d'impression : le HTML complet d'une pièce, que la SPA
 * affiche dans une <iframe srcdoc> sandboxée (page /ventes/{id}/impression).
 *
 * Servie derrière l'API (jeton Bearer), elle n'est jamais ouverte telle quelle
 * dans un onglet ; les en-têtes la verrouillent tout de même si elle l'était :
 * aucun script, aucune ressource distante (le logo est une data URI, les styles
 * sont en ligne), pas de mise en cache d'un document commercial, pas de
 * reniflage du type.
 */
final class PageImpression
{
    public const POLITIQUE = "default-src 'none'; img-src data:; style-src 'unsafe-inline'; font-src data:; base-uri 'none'; form-action 'none'";

    public static function reponse(string $html): Response
    {
        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Content-Security-Policy' => self::POLITIQUE."; frame-ancestors 'none'",
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
