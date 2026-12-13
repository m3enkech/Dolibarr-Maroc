<?php

namespace App\Core\Images;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

/**
 * La lecture d'une image privée par LIEN SIGNÉ RELATIF — image de produit,
 * logo d'entreprise.
 *
 * Une <img> n'envoie pas le jeton Bearer : c'est la signature qui autorise,
 * et le contrôleur qui vérifie ensuite que l'objet appartient bien à
 * l'entreprise SIGNÉE dans le lien. Ce qui est commun vit ici :
 *
 * - l'ÉCHÉANCE, arrondie à une fenêtre de six heures pour que l'adresse reste
 *   stable (sinon chaque rechargement fabriquerait de nouvelles URL et le
 *   cache du navigateur ne servirait jamais), avec au moins une fenêtre
 *   entière devant soi : un lien obtenu à 5 h 59 ne meurt pas à 6 h ;
 * - le CONTRÔLE : signature fausse → 403, lien bien signé mais expiré → 410
 *   (le limiteur ne compte pas les seconds : seule l'application a pu les
 *   produire) ;
 * - les EN-TÊTES stricts de la réponse.
 */
final class LectureSignee
{
    /** Fenêtre d'arrondi de l'échéance des liens, en secondes. */
    public const FENETRE = 6 * 3600;

    public static function echeance(): Carbon
    {
        return Carbon::createFromTimestamp((intdiv(time(), self::FENETRE) + 2) * self::FENETRE);
    }

    /**
     * Le refus à rendre, ou null si le lien est valable. Vérifié AVANT toute
     * lecture en base.
     */
    public static function refusDe(Request $request): ?Response
    {
        if (! is_string($request->query('expires')) || ! URL::hasCorrectSignature($request, absolute: false)) {
            return self::refus(Response::HTTP_FORBIDDEN);
        }

        if (! URL::signatureHasNotExpired($request)) {
            return self::refus(Response::HTTP_GONE);
        }

        return null;
    }

    /**
     * L'image. Le navigateur la garde tant que le lien vit, pas au-delà ; une
     * image remplacée a une autre adresse (paramètre `v`).
     */
    public static function image(Request $request, string $contenu, string $type): Response
    {
        $restant = max(0, (int) $request->query('expires') - time());

        return response($contenu, Response::HTTP_OK, [
            'Content-Type' => $type,
            'Content-Length' => (string) strlen($contenu),
            'Cache-Control' => 'private, max-age='.min($restant, self::FENETRE),
            'Content-Disposition' => 'inline',
        ] + self::entetesCommuns());
    }

    public static function refus(int $statut): Response
    {
        return response('', $statut, ['Cache-Control' => 'no-store'] + self::entetesCommuns());
    }

    /** @return array<string, string> */
    private static function entetesCommuns(): array
    {
        return [
            // Le navigateur ne doit JAMAIS deviner un autre type que celui
            // annoncé : un octet mal interprété ne devient pas du HTML.
            'X-Content-Type-Options' => 'nosniff',
            // Ouverte seule dans un onglet, l'image n'exécute rien.
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            // Seule l'application elle-même affiche ces images.
            'Cross-Origin-Resource-Policy' => 'same-origin',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow',
        ];
    }
}
