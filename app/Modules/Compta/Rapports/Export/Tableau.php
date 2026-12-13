<?php

namespace App\Modules\Compta\Rapports\Export;

/**
 * Un état mis à plat pour l'export : un titre, des sections, chacune avec
 * ses colonnes typées et ses lignes. Le même objet donne le PDF, le CSV et
 * le classeur Excel — les trois disent donc les mêmes chiffres.
 *
 * Types de colonne : texte | montant (chaîne « 1234.56 » ou null) |
 * nombre | pourcent. Style de ligne : null | compte | rubrique | masse | total.
 */
final class Tableau
{
    /**
     * @param  list<array{titre: ?string, colonnes: list<array{libelle: string, type: string}>, lignes: list<array{cellules: list<mixed>, style: ?string}>}>  $sections
     * @param  list<string>  $notes
     */
    public function __construct(
        public readonly string $titre,
        public readonly string $sousTitre,
        public readonly array $sections,
        public readonly string $fichier,
        public readonly array $notes = [],
        public readonly bool $paysage = false,
    ) {}

    /**
     * @param  list<array{0: string, 1: string}>  $colonnes  [libellé, type]
     * @param  list<array{cellules: list<mixed>, style: ?string}>  $lignes
     */
    public static function section(?string $titre, array $colonnes, array $lignes): array
    {
        return [
            'titre' => $titre,
            'colonnes' => array_map(fn (array $c) => ['libelle' => $c[0], 'type' => $c[1]], $colonnes),
            'lignes' => $lignes,
        ];
    }

    /** @param list<mixed> $cellules */
    public static function ligne(array $cellules, ?string $style = null): array
    {
        return ['cellules' => $cellules, 'style' => $style];
    }
}
