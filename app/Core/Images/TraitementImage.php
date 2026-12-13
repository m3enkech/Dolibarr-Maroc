<?php

namespace App\Core\Images;

use GdImage;

/**
 * Ce que toute image REÇUE traverse avant d'être gardée : contrôle du contenu
 * réel, garde de mémoire, décodage, réduction, redressement EXIF, ré-encodage.
 *
 * Partagé par l'image des produits (ImageProduitService) et le logo des
 * entreprises (LogoEntrepriseService) : chacun décide de son poids maximal, de
 * sa taille cible et de son format de sortie ; les règles de sûreté, elles,
 * sont les mêmes et vivent ici une seule fois.
 *
 * 1. LE CONTENU FAIT FOI, PAS L'EXTENSION. La signature des octets
 *    (getimagesizefromstring) décide : JPEG, PNG et WebP seulement. Le SVG est
 *    exclu par principe — c'est du XML qui peut porter du script.
 *
 * 2. RIEN DE CE QUI EST REÇU N'EST CONSERVÉ TEL QUEL. GD décode puis ré-encode :
 *    métadonnées EXIF (position GPS, numéro de série de l'appareil) et contenu
 *    glissé derrière les pixels (fichier « polyglotte ») disparaissent.
 *    L'orientation EXIF est appliquée AVANT, sans quoi la photo d'un téléphone
 *    tenu droit sortirait couchée.
 *
 * 3. LA MÉMOIRE EST JUGÉE AVANT LE DÉCODAGE (voir verifierMemoire()).
 */
final class TraitementImage
{
    /**
     * Plafond absolu : une « bombe » de 20 000 × 20 000 pixels tient en
     * quelques kilo-octets compressés. 30 mégapixels couvrent les appareils
     * photo courants. Ce plafond NE SUFFIT PAS à protéger la mémoire : voir
     * verifierMemoire(), qui juge selon le format et la mémoire restante.
     */
    private const PIXELS_MAX = 30_000_000;

    /**
     * Mémoire consommée par pixel pendant le DÉCODAGE, mesurée sur GD : environ
     * 4 octets pour un JPEG ou un WebP (l'image en vraies couleurs seule), plus
     * de 7 pour un PNG (libgd garde en plus tout le tampon décompressé). Arrondi
     * au-dessus : mieux vaut refuser un PNG limite qu'une erreur fatale.
     */
    private const OCTETS_PAR_PIXEL_PNG = 8;

    private const OCTETS_PAR_PIXEL_AUTRES = 5;

    /** Réduction, miniature, encodage : petits devant le décodage, mais pas nuls. */
    private const MARGE_MEMOIRE = 24 * 1024 * 1024;

    private const TYPES_ACCEPTES = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP];

    /**
     * Contrôle, décode, ramène le plus grand côté à $cote (sans agrandir) et
     * redresse selon l'EXIF. Le poids du fichier est jugé par l'APPELANT, qui
     * a son propre plafond et son propre message.
     *
     * @return array{0: GdImage, 1: int} l'image neuve et le type d'origine (IMAGETYPE_*)
     *
     * @throws ImageRefusee
     */
    public function ouvrir(string $octets, int $cote): array
    {
        if ($octets === '') {
            throw new ImageRefusee(__('Le fichier est vide.'));
        }

        $infos = @getimagesizefromstring($octets);

        if ($infos === false || ! in_array($infos[2], self::TYPES_ACCEPTES, true)) {
            throw new ImageRefusee(__('Seules les images JPEG, PNG ou WebP sont acceptées.'));
        }

        if ($infos[0] < 1 || $infos[1] < 1 || $infos[0] * $infos[1] > self::PIXELS_MAX) {
            throw new ImageRefusee(__("Les dimensions de l'image sont trop grandes."));
        }

        $this->verifierMemoire($infos[0] * $infos[1], $infos[2]);

        $image = @imagecreatefromstring($octets);

        if (! $image instanceof GdImage) {
            throw new ImageRefusee(__("L'image est illisible ou endommagée."));
        }

        // Réduite AVANT d'être redressée : tourner l'original de 30 mégapixels
        // en doublerait l'empreinte mémoire ; tourner 1 600 pixels ne coûte rien.
        $reduite = $this->reduire($image, $cote);
        unset($image);

        if ($infos[2] === IMAGETYPE_JPEG) {
            $reduite = $this->redresser($reduite, $this->orientationExif($octets));
        }

        return [$reduite, $infos[2]];
    }

    /**
     * Ramène le plus grand côté à $cote (sans jamais agrandir), sur une image
     * NEUVE dont la transparence est conservée.
     */
    public function reduire(GdImage $source, int $cote): GdImage
    {
        $l = imagesx($source);
        $h = imagesy($source);
        $ratio = min(1, $cote / max($l, $h));
        $nl = max(1, (int) round($l * $ratio));
        $nh = max(1, (int) round($h * $ratio));

        $cible = imagecreatetruecolor($nl, $nh);
        // Fond TRANSPARENT : la transparence d'un PNG survit au PNG et au
        // WebP ; elle n'est aplatie sur du blanc que pour le JPEG (voir
        // encoderJpeg()).
        imagealphablending($cible, false);
        imagesavealpha($cible, true);
        imagefill($cible, 0, 0, imagecolorallocatealpha($cible, 255, 255, 255, 127));
        imagecopyresampled($cible, $source, 0, 0, 0, 0, $nl, $nh, $l, $h);

        return $cible;
    }

    /** JPEG aplati sur du blanc : sans ce fond, les zones transparentes sortiraient noires. */
    public function encoderJpeg(GdImage $image, int $qualite = 85): string
    {
        $fond = imagecreatetruecolor(imagesx($image), imagesy($image));
        imagefill($fond, 0, 0, imagecolorallocate($fond, 255, 255, 255));
        imagealphablending($fond, true);
        imagecopy($fond, $image, 0, 0, 0, 0, imagesx($image), imagesy($image));

        return $this->capturer(fn () => imagejpeg($fond, null, $qualite));
    }

    public function encoderWebp(GdImage $image, int $qualite = 82): string
    {
        return $this->capturer(fn () => imagewebp($image, null, $qualite));
    }

    /** PNG sans perte, canal alpha compris. */
    public function encoderPng(GdImage $image): string
    {
        imagesavealpha($image, true);

        return $this->capturer(fn () => imagepng($image, null, 9));
    }

    /* ------------------------------------------------------------------ */

    private function capturer(callable $encoder): string
    {
        ob_start();
        $encoder();

        return (string) ob_get_clean();
    }

    /**
     * Refuse AVANT le décodage une image que la mémoire restante ne permet pas
     * de décoder.
     *
     * Le dépassement de memory_limit est une erreur FATALE : aucun catch ne la
     * rattrape. Sans ce contrôle, un PNG uni de 30 mégapixels — 130 Ko
     * seulement — rendrait un 500 au lieu d'un refus, et tuerait toute la
     * reprise Zoho au milieu du catalogue. Jugé sur la mémoire RESTANTE, pas
     * sur une constante : la même image passe en ligne de commande et peut être
     * refusée dans une requête déjà chargée.
     *
     * @throws ImageRefusee
     */
    private function verifierMemoire(int $pixels, int $type): void
    {
        $limite = ini_parse_quantity((string) ini_get('memory_limit'));

        if ($limite <= 0) {
            return; // -1 : pas de limite.
        }

        $parPixel = $type === IMAGETYPE_PNG ? self::OCTETS_PAR_PIXEL_PNG : self::OCTETS_PAR_PIXEL_AUTRES;

        if (memory_get_usage() + $pixels * $parPixel + self::MARGE_MEMOIRE > $limite) {
            throw new ImageRefusee(__("Les dimensions de l'image sont trop grandes."));
        }
    }

    /** Applique l'orientation EXIF (1 à 8) aux pixels, puisque l'EXIF va disparaître. */
    private function redresser(GdImage $image, int $orientation): GdImage
    {
        $tourner = fn (GdImage $i, int $angle) => imagerotate($i, $angle, 0) ?: $i;

        switch ($orientation) {
            case 2:
                imageflip($image, IMG_FLIP_HORIZONTAL);
                break;
            case 3:
                $image = $tourner($image, 180);
                break;
            case 4:
                imageflip($image, IMG_FLIP_VERTICAL);
                break;
            case 5:
                imageflip($image, IMG_FLIP_VERTICAL);
                $image = $tourner($image, -90);
                break;
            case 6:
                $image = $tourner($image, -90);
                break;
            case 7:
                imageflip($image, IMG_FLIP_HORIZONTAL);
                $image = $tourner($image, -90);
                break;
            case 8:
                $image = $tourner($image, 90);
                break;
        }

        return $image;
    }

    /**
     * L'orientation inscrite dans l'EXIF d'un JPEG, 1 (« droite ») à défaut.
     *
     * Lue à la main : l'extension exif n'est pas dans l'image Docker, et on
     * n'a besoin que d'une étiquette (0x0112) de l'IFD0. Toute anomalie
     * — segment tronqué, ordre d'octets inconnu — rend 1 : au pire la photo
     * reste couchée, jamais d'erreur.
     */
    private function orientationExif(string $o): int
    {
        $longueur = strlen($o);
        $pos = 2;

        while ($pos + 4 <= $longueur && $o[$pos] === "\xFF") {
            $marqueur = ord($o[$pos + 1]);

            // Début des données d'image : plus aucun segment de métadonnées.
            if ($marqueur === 0xDA || $marqueur === 0xD9) {
                return 1;
            }

            $taille = (ord($o[$pos + 2]) << 8) | ord($o[$pos + 3]);

            if ($marqueur === 0xE1 && substr($o, $pos + 4, 6) === "Exif\0\0") {
                return $this->orientationTiff($o, $pos + 10, min($longueur, $pos + 2 + $taille));
            }

            $pos += 2 + $taille;
        }

        return 1;
    }

    private function orientationTiff(string $o, int $tiff, int $fin): int
    {
        $ordre = substr($o, $tiff, 2);

        if ($ordre !== 'II' && $ordre !== 'MM') {
            return 1;
        }

        $petit = $ordre === 'II';
        $lire = function (int $a, int $n) use ($o, $fin, $petit): ?int {
            if ($a < 0 || $a + $n > $fin) {
                return null;
            }

            $v = unpack($n === 2 ? ($petit ? 'v' : 'n') : ($petit ? 'V' : 'N'), substr($o, $a, $n));

            return $v === false ? null : $v[1];
        };

        $decalage = $lire($tiff + 4, 4);
        $ifd = $decalage === null ? null : $tiff + $decalage;
        $nombre = $ifd === null ? null : $lire($ifd, 2);

        for ($i = 0; $i < ($nombre ?? 0); $i++) {
            $entree = $ifd + 2 + $i * 12;

            if ($lire($entree, 2) === 0x0112) {
                $valeur = $lire($entree + 8, 2);

                return $valeur !== null && $valeur >= 1 && $valeur <= 8 ? $valeur : 1;
            }
        }

        return 1;
    }
}
