<?php

namespace App\Modules\Catalogue\Services;

use App\Core\Images\ImageNonStockee;
use App\Core\Images\ImageRefusee;
use App\Core\Images\LectureSignee;
use App\Core\Images\TraitementImage;
use App\Modules\Catalogue\Models\Produit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * L'image d'un produit : contrôle, ré-encodage, stockage privé, liens signés.
 *
 * CINQ PARTIS PRIS.
 *
 * 1. LE CONTENU FAIT FOI, PAS L'EXTENSION, et 2. RIEN DE CE QUI EST REÇU N'EST
 *    CONSERVÉ TEL QUEL : contrôle des octets réels (JPEG, PNG, WebP ; jamais
 *    de SVG), garde de mémoire, ré-encodage par GD qui efface l'EXIF après en
 *    avoir appliqué l'orientation. Ces règles valent pour toute image reçue
 *    et vivent dans App\Core\Images\TraitementImage (le logo des
 *    entreprises les suit aussi).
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

    public function __construct(private TraitementImage $traitement = new TraitementImage) {}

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

        // Échéance arrondie (adresse stable, cache utile) : voir LectureSignee.
        $expire = LectureSignee::echeance();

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
        if (strlen($octets) > self::OCTETS_MAX) {
            throw new ImageRefusee(__("L'image dépasse 5 Mo."));
        }

        // Contrôle du contenu, garde de mémoire, réduction et redressement :
        // les règles communes à toute image reçue (voir TraitementImage).
        [$grande] = $this->traitement->ouvrir($octets, self::COTE_GRANDE);
        $mini = $this->traitement->reduire($grande, self::COTE_MINI);

        $webp = (imagetypes() & IMG_WEBP) !== 0;
        $encoder = fn ($image) => $webp ? $this->traitement->encoderWebp($image) : $this->traitement->encoderJpeg($image);

        return [$encoder($grande), $encoder($mini), $webp ? 'webp' : 'jpg'];
    }

    /** Le document Zoho derrière une éventuelle marque de refus (chaîne vide sans source). */
    private static function documentDe(?string $source): string
    {
        $source ??= '';

        return str_starts_with($source, self::MARQUE_REFUS) ? substr($source, strlen(self::MARQUE_REFUS)) : $source;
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
