<?php

namespace App\Modules\Catalogue\Services;

use App\Modules\Catalogue\Models\Produit;
use GdImage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * L'image d'un produit : contrôle, ré-encodage, stockage privé, liens signés.
 *
 * CINQ PARTIS PRIS.
 *
 * 1. LE CONTENU FAIT FOI, PAS L'EXTENSION. Un « photo.jpg » qui est en réalité
 *    un SVG ou une page HTML est refusé : on lit la signature des octets
 *    (getimagesizefromstring), et seuls JPEG, PNG et WebP passent. Le SVG est
 *    exclu par principe — c'est du XML qui peut porter du script.
 *
 * 2. RIEN DE CE QUI EST REÇU N'EST CONSERVÉ TEL QUEL. L'image est décodée puis
 *    RÉ-ENCODÉE par GD : les métadonnées EXIF (position GPS du téléphone qui a
 *    pris la photo, numéro de série de l'appareil) disparaissent, et avec
 *    elles tout contenu glissé derrière les pixels (un fichier « polyglotte »
 *    image + archive, par exemple). L'orientation EXIF est appliquée AVANT,
 *    sans quoi la photo d'un téléphone tenu droit sortirait couchée.
 *
 * 3. LE STOCKAGE EST PRIVÉ. Disque `local` (storage/app/private), jamais
 *    public/ : une URL devinée ne mène à rien. Le chemin range chaque fichier
 *    sous l'identifiant de l'entreprise et le nomme d'un UUID — aucun nom
 *    fourni par l'utilisateur n'entre dans un chemin.
 *
 * 4. UNE <img> NE PEUT PAS ENVOYER LE JETON BEARER. La lecture passe donc par
 *    un LIEN SIGNÉ RELATIF et temporaire (même motif que le PDF partagé sur
 *    WhatsApp) qui encode le produit ET l'entreprise : la route vérifie que
 *    l'un appartient bien à l'autre. L'échéance est arrondie à une fenêtre de
 *    six heures pour que l'adresse reste stable — sinon chaque rechargement de
 *    liste fabriquerait de nouvelles URL et le cache du navigateur ne
 *    servirait jamais.
 *
 * 5. UN FICHIER REMPLACÉ EST SUPPRIMÉ, mais APRÈS l'écriture en base : si
 *    l'enregistrement échoue, l'ancienne image reste affichable. Le chemin à
 *    effacer est relu SOUS VERROU dans la transaction, pas pris sur le modèle
 *    en mémoire : deux poses qui se croisent (deux onglets, un envoi pendant
 *    la reprise Zoho) ne laissent pas de fichier que plus rien ne référence.
 *
 * `image_source` dit d'où vient l'image : null pour une image posée à la main,
 * l'identifiant du document Zoho sinon. Sans image, il peut garder une MARQUE
 * pour la reprise Zoho : MARQUE_RETIREE (l'utilisateur a retiré l'image — un
 * réimport ne doit pas la faire revenir) ou MARQUE_REFUS (Books rend pour ce
 * document une image refusée — inutile de la retélécharger à chaque passage).
 */
class ImageProduitService
{
    public const ROUTE = 'produits.image';

    public const TAILLES = ['mini', 'grande'];

    /** 5 Mo : une photo de téléphone tient dedans, une vidéo renommée non. */
    public const OCTETS_MAX = 5 * 1024 * 1024;

    /** Plus grand côté conservé, et celui de la miniature. */
    private const COTE_GRANDE = 1600;

    private const COTE_MINI = 320;

    /** Voir image_source : une image retirée dans Dolibarr (suivie du document Zoho éventuel). */
    public const MARQUE_RETIREE = 'retiree:';

    /** Voir image_source : le document Zoho dont l'image a été refusée. */
    public const MARQUE_REFUS = 'refus:';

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

    /** Fenêtre d'arrondi de l'échéance des liens, en secondes. */
    private const FENETRE_LIEN = 6 * 3600;

    /**
     * Contrôle, ré-encode et pose l'image du produit, en remplaçant l'éventuelle
     * précédente.
     *
     * @param  string|null  $source  l'identifiant du document d'origine (Zoho), null pour un dépôt à la main
     *
     * @throws ImageRefusee le contenu n'est pas acceptable
     * @throws ImageNonStockee le serveur n'a pas pu écrire les fichiers
     */
    public function enregistrer(Produit $produit, string $octets, ?string $source = null): void
    {
        [$grande, $mini, $extension] = $this->preparer($octets);

        $chemin = 'produits/'.$produit->tenant_id.'/'.Str::uuid().'.'.$extension;
        $disque = Storage::disk('local');

        try {
            // Le disque `local` ne lève pas (throw => false) : un dossier non
            // inscriptible rend simplement false. Ignoré, la base pointerait
            // vers un fichier absent, l'API annoncerait un succès, et la
            // reprise Zoho tiendrait l'image pour « déjà à jour » à jamais.
            if (! $disque->put($chemin, $grande) || ! $disque->put(self::cheminMini($chemin), $mini)) {
                throw new ImageNonStockee("Écriture impossible de {$chemin} sur le disque local.");
            }

            $ancien = DB::transaction(function () use ($produit, $chemin, $source) {
                $ancien = $this->cheminEnBase($produit);

                $produit->forceFill([
                    'image_chemin' => $chemin,
                    'image_source' => $source,
                    'image_maj_at' => now(),
                ])->save();

                return $ancien;
            });
        } catch (\Throwable $e) {
            // La base n'a rien retenu : ce qui a pu être écrit serait orphelin.
            $this->effacerFichiers($chemin);

            throw $e;
        }

        if ($ancien !== null && $ancien !== $chemin) {
            $this->effacerFichiers($ancien);
        }
    }

    /**
     * Retire l'image (fichiers compris). Sans image, ne fait rien.
     *
     * @param  bool  $memoriser  garder la trace du retrait pour la reprise Zoho
     *                           (vrai pour un geste de l'utilisateur ; faux quand
     *                           c'est Books lui-même qui n'a plus d'image)
     */
    public function retirer(Produit $produit, bool $memoriser = true): void
    {
        $ancien = DB::transaction(function () use ($produit, $memoriser) {
            $ancien = $this->cheminEnBase($produit);

            if ($ancien === null) {
                return null;
            }

            // Un retrait VOLONTAIRE est un choix, que le prochain import Zoho
            // ne doit pas annuler en reposant l'image sans prévenir. Le
            // document d'origine est gardé derrière la marque : si Books
            // change d'image, la nouvelle sera reprise.
            $produit->forceFill([
                'image_chemin' => null,
                'image_source' => $memoriser ? self::MARQUE_RETIREE.self::documentDe($produit->image_source) : null,
                'image_maj_at' => null,
            ])->save();

            return $ancien;
        });

        if ($ancien !== null) {
            $this->effacerFichiers($ancien);
        }
    }

    /**
     * Retient que Books rend, pour ce document, une image refusée : le
     * prochain import ne la retéléchargera pas tant que le document ne change
     * pas. L'image actuelle du produit, s'il en a une, n'est pas touchée.
     */
    public function memoriserRefus(Produit $produit, string $document): void
    {
        $produit->forceFill(['image_source' => self::MARQUE_REFUS.$document])->save();
    }

    /**
     * Le chemin ACTUELLEMENT en base, relu sous verrou de ligne (PostgreSQL ;
     * SQLite sérialise de toute façon les écritures). Sans le scope
     * d'entreprise : le produit est déjà résolu et autorisé par l'appelant,
     * et la reprise Zoho tourne en ligne de commande.
     */
    private function cheminEnBase(Produit $produit): ?string
    {
        return Produit::withoutGlobalScopes()
            ->whereKey($produit->getKey())
            ->lockForUpdate()
            ->value('image_chemin');
    }

    /**
     * Les deux liens signés de l'image, ou null sans image.
     *
     * @return array{image_url: ?string, image_mini_url: ?string}
     */
    public static function liens(Produit $produit): array
    {
        if ($produit->image_chemin === null) {
            return ['image_url' => null, 'image_mini_url' => null];
        }

        // Au moins une fenêtre entière de validité devant soi : un lien obtenu
        // à 5 h 59 ne doit pas mourir à 6 h.
        $expire = Carbon::createFromTimestamp(
            (intdiv(time(), self::FENETRE_LIEN) + 2) * self::FENETRE_LIEN,
        );

        $lien = fn (string $taille) => URL::temporarySignedRoute(self::ROUTE, $expire, [
            'produit' => $produit->id,
            'taille' => $taille,
            // L'entreprise est SIGNÉE avec le produit : la route refuse un
            // produit qui ne lui appartient pas.
            'e' => $produit->tenant_id,
            // Version : une image remplacée change d'adresse.
            'v' => $produit->image_maj_at?->getTimestamp() ?? 0,
        ], absolute: false);

        return ['image_url' => $lien('grande'), 'image_mini_url' => $lien('mini')];
    }

    /** Le fichier de la taille demandée. */
    public static function cheminPour(string $chemin, string $taille): string
    {
        return $taille === 'mini' ? self::cheminMini($chemin) : $chemin;
    }

    public static function typeMime(string $chemin): string
    {
        return str_ends_with($chemin, '.webp') ? 'image/webp' : 'image/jpeg';
    }

    /* ------------------------------------------------------------------ */

    /**
     * @return array{0: string, 1: string, 2: string} grande, miniature, extension
     *
     * @throws ImageRefusee
     */
    private function preparer(string $octets): array
    {
        if ($octets === '') {
            throw new ImageRefusee(__('Le fichier est vide.'));
        }

        if (strlen($octets) > self::OCTETS_MAX) {
            throw new ImageRefusee(__("L'image dépasse 5 Mo."));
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
        $grande = $this->reduire($image, self::COTE_GRANDE);
        unset($image);

        if ($infos[2] === IMAGETYPE_JPEG) {
            $grande = $this->redresser($grande, $this->orientationExif($octets));
        }
        $mini = $this->reduire($grande, self::COTE_MINI);

        $webp = (imagetypes() & IMG_WEBP) !== 0;

        return [
            $this->encoder($grande, $webp),
            $this->encoder($mini, $webp),
            $webp ? 'webp' : 'jpg',
        ];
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

    /** Le document Zoho derrière une éventuelle marque de refus (chaîne vide sans source). */
    private static function documentDe(?string $source): string
    {
        $source ??= '';

        return str_starts_with($source, self::MARQUE_REFUS) ? substr($source, strlen(self::MARQUE_REFUS)) : $source;
    }

    /** Ramène le plus grand côté à $cote (sans jamais agrandir), sur une image NEUVE. */
    private function reduire(GdImage $source, int $cote): GdImage
    {
        $l = imagesx($source);
        $h = imagesy($source);
        $ratio = min(1, $cote / max($l, $h));
        $nl = max(1, (int) round($l * $ratio));
        $nh = max(1, (int) round($h * $ratio));

        $cible = imagecreatetruecolor($nl, $nh);
        // La transparence d'un PNG survit au WebP ; elle est aplatie sur du
        // blanc pour le JPEG (voir encoder()).
        imagealphablending($cible, false);
        imagesavealpha($cible, true);
        imagefill($cible, 0, 0, imagecolorallocatealpha($cible, 255, 255, 255, 127));
        imagecopyresampled($cible, $source, 0, 0, 0, 0, $nl, $nh, $l, $h);

        return $cible;
    }

    private function encoder(GdImage $image, bool $webp): string
    {
        ob_start();

        if ($webp) {
            imagewebp($image, null, 82);
        } else {
            // Le JPEG n'a pas de transparence : sans fond blanc, les zones
            // transparentes d'un PNG sortiraient noires.
            $fond = imagecreatetruecolor(imagesx($image), imagesy($image));
            imagefill($fond, 0, 0, imagecolorallocate($fond, 255, 255, 255));
            imagealphablending($fond, true);
            imagecopy($fond, $image, 0, 0, 0, 0, imagesx($image), imagesy($image));
            imagejpeg($fond, null, 85);
        }

        return (string) ob_get_clean();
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

    private static function cheminMini(string $chemin): string
    {
        return preg_replace('/\.(webp|jpg)$/', '-mini.$1', $chemin) ?? $chemin;
    }

    private function effacerFichiers(string $chemin): void
    {
        Storage::disk('local')->delete([$chemin, self::cheminMini($chemin)]);
    }
}
