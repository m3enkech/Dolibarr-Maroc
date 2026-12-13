<?php

namespace App\Modules\Compta\Rapports;

/**
 * Les états calculent en CENTIMES entiers (aucune dérive d'addition de
 * flottants sur des milliers de lignes) et rendent des chaînes « 1234.56 ».
 */
final class Montant
{
    /** Valeur SQL (chaîne décimale, float ou null) → centimes. */
    public static function centimes(mixed $valeur): int
    {
        return (int) round(((float) ($valeur ?? 0)) * 100);
    }

    public static function texte(int $centimes): string
    {
        $signe = $centimes < 0 ? '-' : '';
        $absolu = abs($centimes);

        return $signe.intdiv($absolu, 100).'.'.str_pad((string) ($absolu % 100), 2, '0', STR_PAD_LEFT);
    }

    /** Variation en % par rapport à la référence (null si la référence est nulle). */
    public static function evolution(int $courant, ?int $reference): ?float
    {
        if ($reference === null || $reference === 0) {
            return null;
        }

        return round(($courant - $reference) / abs($reference) * 100, 1);
    }

    /**
     * Triplet montant / référence / écart prêt pour le JSON.
     *
     * @return array{montant: string, reference: ?string, ecart: ?string, ecart_pct: ?float}
     */
    public static function comparaison(int $courant, ?int $reference): array
    {
        return [
            'montant' => self::texte($courant),
            'reference' => $reference === null ? null : self::texte($reference),
            'ecart' => $reference === null ? null : self::texte($courant - $reference),
            'ecart_pct' => self::evolution($courant, $reference),
        ];
    }
}
