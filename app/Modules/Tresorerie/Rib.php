<?php

namespace App\Modules\Tresorerie;

/**
 * RIB marocain : 24 chiffres = banque (3) + localité (3) + compte (16) + clé (2).
 *
 * La clé suit la règle modulo 97 de Bank Al-Maghrib : clé = 97 − (22 premiers
 * chiffres × 100) mod 97, soit un RIB complet divisible par 97. Concordante
 * avec l'exemple marocain du registre IBAN de SWIFT (MA64 0115 1900 0001 2050
 * 0053 4921 : le RIB 011519000001205000534921 est bien divisible par 97). Une
 * clé « 00 » n'existe pas : le reste nul donne 97.
 *
 * Le calcul se fait par tranches de chiffres : un nombre de 24 chiffres
 * dépasse l'entier PHP, et bcmath n'est pas garanti sur le serveur.
 */
final class Rib
{
    /** Retire espaces (y compris insécables), tirets et points de la saisie. */
    public static function normaliser(?string $saisie): ?string
    {
        if ($saisie === null) {
            return null;
        }

        $rib = preg_replace('/[\s\x{00A0}\x{202F}.\-]+/u', '', $saisie) ?? '';

        return $rib === '' ? null : $rib;
    }

    public static function formatValide(string $rib): bool
    {
        return preg_match('/^\d{24}$/', $rib) === 1;
    }

    public static function cleValide(string $rib): bool
    {
        if (! self::formatValide($rib)) {
            return false;
        }

        return (int) substr($rib, 22, 2) === self::cle(substr($rib, 0, 22));
    }

    /** Clé attendue pour les 22 premiers chiffres. */
    public static function cle(string $vingtDeuxChiffres): int
    {
        return 97 - self::modulo97($vingtDeuxChiffres.'00');
    }

    /** « 011 519 0000012050005349 21 » : la lecture par blocs de la banque. */
    public static function formater(?string $rib): ?string
    {
        if ($rib === null || ! self::formatValide($rib)) {
            return $rib;
        }

        return implode(' ', [substr($rib, 0, 3), substr($rib, 3, 3), substr($rib, 6, 16), substr($rib, 22, 2)]);
    }

    /**
     * « 011 519 ••••5349 21 » : la banque, la localité et la fin du compte — de
     * quoi reconnaître le compte sans en livrer le numéro. Masqué ICI, côté
     * serveur : masqué à l'écran seulement, le RIB complet se lirait dans la
     * réponse réseau.
     */
    public static function masquer(?string $rib): ?string
    {
        if ($rib === null || ! self::formatValide($rib)) {
            return $rib === null ? null : '••••';
        }

        return substr($rib, 0, 3).' '.substr($rib, 3, 3).' ••••'.substr($rib, 18, 4).' '.substr($rib, 22, 2);
    }

    private static function modulo97(string $chiffres): int
    {
        $reste = 0;

        foreach (str_split($chiffres, 7) as $tranche) {
            $reste = (int) (($reste.$tranche) % 97);
        }

        return $reste;
    }
}
