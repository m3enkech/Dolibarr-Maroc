<?php

namespace App\Core\Tenancy;

use App\Core\Images\ImageNonStockee;
use App\Core\Images\ImageRefusee;
use App\Core\Images\LectureSignee;
use App\Core\Images\TraitementImage;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * Le logo d'une entreprise : envoi, retrait, lien signé pour l'écran, image
 * prête pour les PDF.
 *
 * LE RISQUE N°1 EST LA FUITE ENTRE ENTREPRISES : le logo de A ne doit jamais
 * être lisible par B, ni imprimé sur un document de B.
 *
 * - Le fichier suit les règles de toute image reçue (TraitementImage :
 *   contenu réel, jamais de SVG, garde de mémoire, ré-encodage). Un PNG ou un
 *   WebP devient un PNG — la transparence d'un logo est CONSERVÉE, c'est elle
 *   qui le pose proprement sur l'en-tête ; un JPEG reste un JPEG.
 * - Stockage PRIVÉ (disque `local`), sous `tenants/<id>/logo-<uuid>.<ext>` :
 *   aucun nom fourni par l'utilisateur n'entre dans le chemin.
 * - Le chemin vit dans `settings.logo`, écrit par Tenant::modifierReglages —
 *   le seul chemin d'écriture des réglages, qui relit sous verrou : l'identité
 *   de la société, les modules et la trésorerie ne sont pas écrasés. L'ancien
 *   chemin est lu SOUS CE VERROU, et son fichier effacé APRÈS l'écriture en
 *   base : deux envois croisés ne laissent pas de fichier orphelin, un
 *   enregistrement raté ne casse pas le logo en place.
 * - Le chemin relu est REVALIDÉ (préfixe de l'entreprise, forme exacte) avant
 *   toute lecture ou suppression : même un réglage altéré à la main ne mène
 *   pas au fichier d'une autre entreprise.
 * - Les PDF reçoivent l'image en DATA URI : DomPDF n'a besoin ni du réseau
 *   (le distant reste désactivé) ni d'un accès au dossier privé (chroot).
 */
class LogoEntrepriseService
{
    public const ROUTE = 'entreprises.logo';

    /** 2 Mo : un logo net tient dans bien moins. */
    public const OCTETS_MAX = 2 * 1024 * 1024;

    /** Plus grand côté conservé : 800 px restent nets dans une boîte de 50 mm à l'impression. */
    public const COTE = 800;

    /** Boîte du logo dans les PDF, en millimètres (largeur, hauteur) : proportions gardées dedans. */
    public const BOITE_PDF_MM = [50.0, 20.0];

    public function __construct(private TraitementImage $traitement = new TraitementImage) {}

    /**
     * Contrôle, ré-encode et pose le logo, en remplaçant l'éventuel précédent.
     *
     * @throws ImageRefusee le contenu n'est pas acceptable
     * @throws ImageNonStockee le serveur n'a pas pu écrire le fichier
     */
    public function enregistrer(Tenant $entreprise, string $octets): void
    {
        if (strlen($octets) > self::OCTETS_MAX) {
            throw new ImageRefusee(__('Le logo dépasse 2 Mo.'));
        }

        [$image, $type] = $this->traitement->ouvrir($octets, self::COTE);

        [$contenu, $extension] = $type === IMAGETYPE_JPEG
            ? [$this->traitement->encoderJpeg($image, 90), 'jpg']
            : [$this->traitement->encoderPng($image), 'png'];

        $chemin = 'tenants/'.$entreprise->id.'/logo-'.Str::uuid().'.'.$extension;
        $disque = Storage::disk('local');

        // Le disque `local` ne lève pas : un dossier non inscriptible rend
        // false. Ignoré, les réglages pointeraient vers un fichier absent.
        if (! $disque->put($chemin, $contenu)) {
            throw new ImageNonStockee("Écriture impossible de {$chemin} sur le disque local.");
        }

        $ancien = null;

        try {
            Tenant::modifierReglages($entreprise->id, function (array $reglages) use ($chemin, &$ancien) {
                $ancien = $reglages['logo'] ?? null;
                $reglages['logo'] = $chemin;

                return $reglages;
            });
        } catch (\Throwable $e) {
            // Les réglages n'ont rien retenu : le nouveau fichier serait orphelin.
            $disque->delete($chemin);

            throw $e;
        }

        $entreprise->refresh();

        if (is_string($ancien) && $ancien !== $chemin) {
            $this->effacer($entreprise->id, $ancien);
        }
    }

    /** Retire le logo (fichier compris). Sans logo, ne fait rien. */
    public function retirer(Tenant $entreprise): void
    {
        $ancien = null;

        Tenant::modifierReglages($entreprise->id, function (array $reglages) use (&$ancien) {
            $ancien = $reglages['logo'] ?? null;
            unset($reglages['logo']);

            return $reglages;
        });

        $entreprise->refresh();

        if (is_string($ancien)) {
            $this->effacer($entreprise->id, $ancien);
        }
    }

    /**
     * Le lien signé RELATIF du logo pour l'écran, ou null sans logo.
     *
     * L'entreprise est dans le CHEMIN signé : changer l'identifiant casse la
     * signature. `v` change avec le fichier : un logo remplacé a une autre
     * adresse, le cache du navigateur ne ressert pas l'ancien.
     */
    public static function lien(Tenant $entreprise): ?string
    {
        $chemin = self::chemin($entreprise);

        if ($chemin === null) {
            return null;
        }

        return URL::temporarySignedRoute(self::ROUTE, LectureSignee::echeance(), [
            'entreprise' => $entreprise->id,
            'v' => substr(sha1($chemin), 0, 12),
        ], absolute: false);
    }

    /**
     * Le logo prêt pour un PDF : data URI et dimensions en millimètres tenant
     * dans BOITE_PDF_MM, proportions gardées. Null sans logo — ou si le
     * fichier manque : le document s'imprime alors comme avant, sans trou.
     *
     * Toujours l'entreprise du DOCUMENT, jamais celle de l'utilisateur
     * connecté : c'est la vue qui la passe.
     *
     * @return array{src: string, largeur: float, hauteur: float}|null
     */
    public static function pourPdf(?Tenant $entreprise): ?array
    {
        $chemin = $entreprise === null ? null : self::chemin($entreprise);
        $contenu = $chemin === null ? null : Storage::disk('local')->get($chemin);
        $infos = $contenu === null ? false : @getimagesizefromstring($contenu);

        if ($infos === false || $infos[0] < 1 || $infos[1] < 1) {
            return null;
        }

        [$boiteL, $boiteH] = self::BOITE_PDF_MM;
        $echelle = min($boiteL / $infos[0], $boiteH / $infos[1]);

        return [
            'src' => 'data:'.self::typeMime($chemin).';base64,'.base64_encode($contenu),
            'largeur' => round($infos[0] * $echelle, 2),
            'hauteur' => round($infos[1] * $echelle, 2),
        ];
    }

    /**
     * Le chemin du logo, s'il a EXACTEMENT la forme que ce service écrit et
     * qu'il est rangé sous CETTE entreprise ; null sinon.
     */
    public static function chemin(Tenant $entreprise): ?string
    {
        $chemin = ($entreprise->settings ?? [])['logo'] ?? null;

        return is_string($chemin) && self::appartient($entreprise->id, $chemin) ? $chemin : null;
    }

    public static function typeMime(string $chemin): string
    {
        return str_ends_with($chemin, '.jpg') ? 'image/jpeg' : 'image/png';
    }

    /* ------------------------------------------------------------------ */

    private static function appartient(int $entreprise, string $chemin): bool
    {
        return preg_match('#^tenants/'.$entreprise.'/logo-[0-9a-f-]{36}\.(png|jpg)$#', $chemin) === 1;
    }

    private function effacer(int $entreprise, string $chemin): void
    {
        if (self::appartient($entreprise, $chemin)) {
            Storage::disk('local')->delete($chemin);
        }
    }
}
