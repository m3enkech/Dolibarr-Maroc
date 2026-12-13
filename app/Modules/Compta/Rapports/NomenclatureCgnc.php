<?php

namespace App\Modules\Compta\Rapports;

/**
 * Nomenclature des états de synthèse CGNC (modèle normal, ramené aux masses
 * et rubriques qu'une PME mouvemente). Les comptes sont rangés par préfixe ;
 * un compte hors nomenclature n'est jamais perdu : il tombe dans une rubrique
 * « Autres comptes » de sa masse, pour que le résultat du CPC reste la somme
 * exacte des classes 6 et 7, et que le bilan reste équilibré.
 */
final class NomenclatureCgnc
{
    /**
     * CPC : masse → préfixe à deux chiffres, sens et rubriques (préfixe à trois
     * chiffres). Ordre d'affichage = ordre du tableau.
     */
    public const CPC = [
        'produits_exploitation' => [
            'numero' => 'I', 'libelle' => 'Produits d\'exploitation', 'prefixe' => '71', 'sens' => 'produit',
            'rubriques' => [
                '711' => 'Ventes de marchandises (en l\'état)',
                '712' => 'Ventes de biens et services produits',
                '713' => 'Variation de stocks de produits',
                '714' => 'Immobilisations produites par l\'entreprise pour elle-même',
                '716' => 'Subventions d\'exploitation',
                '718' => 'Autres produits d\'exploitation',
                '719' => 'Reprises d\'exploitation ; transferts de charges',
            ],
        ],
        'charges_exploitation' => [
            'numero' => 'II', 'libelle' => 'Charges d\'exploitation', 'prefixe' => '61', 'sens' => 'charge',
            'rubriques' => [
                '611' => 'Achats revendus de marchandises',
                '612' => 'Achats consommés de matières et fournitures',
                '613' => 'Autres charges externes (613)',
                '614' => 'Autres charges externes (614)',
                '616' => 'Impôts et taxes',
                '617' => 'Charges de personnel',
                '618' => 'Autres charges d\'exploitation',
                '619' => 'Dotations d\'exploitation',
            ],
        ],
        'produits_financiers' => [
            'numero' => 'IV', 'libelle' => 'Produits financiers', 'prefixe' => '73', 'sens' => 'produit',
            'rubriques' => [
                '732' => 'Produits des titres de participation et autres titres immobilisés',
                '733' => 'Gains de change',
                '738' => 'Intérêts et autres produits financiers',
                '739' => 'Reprises financières ; transferts de charges',
            ],
        ],
        'charges_financieres' => [
            'numero' => 'V', 'libelle' => 'Charges financières', 'prefixe' => '63', 'sens' => 'charge',
            'rubriques' => [
                '631' => 'Charges d\'intérêts',
                '633' => 'Pertes de change',
                '638' => 'Autres charges financières',
                '639' => 'Dotations financières',
            ],
        ],
        'produits_non_courants' => [
            'numero' => 'VIII', 'libelle' => 'Produits non courants', 'prefixe' => '75', 'sens' => 'produit',
            'rubriques' => [
                '751' => 'Produits des cessions d\'immobilisations',
                '756' => 'Subventions d\'équilibre',
                '757' => 'Reprises sur subventions d\'investissement',
                '758' => 'Autres produits non courants',
                '759' => 'Reprises non courantes ; transferts de charges',
            ],
        ],
        'charges_non_courantes' => [
            'numero' => 'IX', 'libelle' => 'Charges non courantes', 'prefixe' => '65', 'sens' => 'charge',
            'rubriques' => [
                '651' => 'Valeurs nettes d\'amortissements des immobilisations cédées',
                '656' => 'Subventions accordées',
                '658' => 'Autres charges non courantes',
                '659' => 'Dotations non courantes aux amortissements et aux provisions',
            ],
        ],
        'impots_resultat' => [
            'numero' => 'XII', 'libelle' => 'Impôts sur les résultats', 'prefixe' => '67', 'sens' => 'charge',
            'rubriques' => [
                '670' => 'Impôts sur les résultats',
            ],
        ],
    ];

    /**
     * Soldes intermédiaires du CPC, chacun après la masse qui le clôt :
     * clé → [libellé, masse après laquelle il s'affiche, composantes signées].
     */
    public const RESULTATS = [
        'resultat_exploitation' => ['III', 'Résultat d\'exploitation (I − II)', 'charges_exploitation',
            ['produits_exploitation' => 1, 'charges_exploitation' => -1]],
        'resultat_financier' => ['VI', 'Résultat financier (IV − V)', 'charges_financieres',
            ['produits_financiers' => 1, 'charges_financieres' => -1]],
        'resultat_courant' => ['VII', 'Résultat courant (III + VI)', 'resultat_financier',
            ['resultat_exploitation' => 1, 'resultat_financier' => 1]],
        'resultat_non_courant' => ['X', 'Résultat non courant (VIII − IX)', 'charges_non_courantes',
            ['produits_non_courants' => 1, 'charges_non_courantes' => -1]],
        'resultat_avant_impot' => ['XI', 'Résultat avant impôts (VII + X)', 'resultat_non_courant',
            ['resultat_courant' => 1, 'resultat_non_courant' => 1]],
        'resultat_net' => ['XIII', 'Résultat net (XI − XII)', 'impots_resultat',
            ['resultat_avant_impot' => 1, 'impots_resultat' => -1]],
    ];

    /** Masse du CPC d'un compte de classe 6 ou 7. */
    public static function masseCpc(string $code, int $classe): string
    {
        foreach (self::CPC as $cle => $masse) {
            if (str_starts_with($code, $masse['prefixe'])) {
                return $cle;
            }
        }

        return $classe === 7 ? 'produits_exploitation' : 'charges_exploitation';
    }

    /** @return array{0: string, 1: string} clé et libellé de la rubrique du CPC */
    public static function rubriqueCpc(string $masse, string $code): array
    {
        $rubriques = self::CPC[$masse]['rubriques'];
        if ($masse === 'impots_resultat') {
            return ['670', $rubriques['670']];
        }
        $prefixe = substr($code, 0, 3);
        if (isset($rubriques[$prefixe])) {
            return [$prefixe, $rubriques[$prefixe]];
        }

        return ['autres_'.substr($code, 0, 2), 'Autres comptes '.substr($code, 0, 2).'xx (hors nomenclature)'];
    }

    /** BILAN : masses de l'actif puis du passif, et leurs rubriques. */
    public const ACTIF = [
        'actif_immobilise' => ['libelle' => 'Actif immobilisé', 'rubriques' => [
            '21' => 'Immobilisations en non-valeurs',
            '22' => 'Immobilisations incorporelles',
            '23' => 'Immobilisations corporelles',
            '24' => 'Immobilisations financières',
            '27' => 'Écarts de conversion – actif',
        ]],
        'actif_circulant' => ['libelle' => 'Actif circulant (hors trésorerie)', 'rubriques' => [
            '31' => 'Stocks',
            '34' => 'Créances de l\'actif circulant',
            '35' => 'Titres et valeurs de placement',
            '37' => 'Écarts de conversion – actif (éléments circulants)',
        ]],
        'tresorerie_actif' => ['libelle' => 'Trésorerie – actif', 'rubriques' => [
            '511' => 'Chèques et valeurs à encaisser',
            '514' => 'Banques, TGR et CCP',
            '516' => 'Caisses, régies d\'avances et accréditifs',
        ]],
    ];

    public const PASSIF = [
        'financement_permanent' => ['libelle' => 'Financement permanent', 'rubriques' => [
            '11' => 'Capitaux propres (capital, réserves, report à nouveau)',
            '119' => 'Résultats des exercices clôturés en instance d\'affectation (119)',
            'resultats_anterieurs' => 'Résultats des exercices antérieurs non clôturés',
            'resultat_exercice' => 'Résultat net de l\'exercice',
            '13' => 'Capitaux propres assimilés',
            '14' => 'Dettes de financement',
            '15' => 'Provisions durables pour risques et charges',
            '17' => 'Écarts de conversion – passif',
        ]],
        'passif_circulant' => ['libelle' => 'Passif circulant (hors trésorerie)', 'rubriques' => [
            '44' => 'Dettes du passif circulant',
            '45' => 'Autres provisions pour risques et charges',
            '47' => 'Écarts de conversion – passif (éléments circulants)',
        ]],
        'tresorerie_passif' => ['libelle' => 'Trésorerie – passif', 'rubriques' => [
            '552' => 'Crédits d\'escompte',
            '553' => 'Crédits de trésorerie',
            '554' => 'Banques (soldes créditeurs)',
            '516' => 'Caisses (soldes créditeurs)',
        ]],
        'hors_nomenclature' => ['libelle' => 'Comptes hors nomenclature du bilan', 'rubriques' => []],
    ];

    /**
     * Place d'un compte de bilan (classes 1 à 5, et au-delà « hors
     * nomenclature »). Les amortissements (28) et provisions (29, 39) suivent
     * leur rubrique d'origine et se lisent en DÉDUCTION : l'actif est net.
     * La classe 5 suit le SENS DU SOLDE : débiteur à l'actif, créditeur au passif.
     *
     * @return array{cote: 'actif'|'passif', masse: string, rubrique: string, libelle: string, nature: 'brut'|'amortissement'}
     */
    public static function placeBilan(string $code, int $classe, int $soldeDebiteur): array
    {
        $deux = substr($code, 0, 2);
        $trois = substr($code, 0, 3);

        if ($classe === 2) {
            $amort = in_array($deux, ['28', '29'], true);
            $rubrique = $amort ? '2'.substr($code, 2, 1) : $deux;
            $rubrique = $rubrique === '25' ? '24' : $rubrique;
            $rubrique = isset(self::ACTIF['actif_immobilise']['rubriques'][$rubrique]) ? $rubrique : 'autres_2';

            return self::place('actif', 'actif_immobilise', $rubrique, $amort ? 'amortissement' : 'brut');
        }

        if ($classe === 3) {
            $prov = $deux === '39';
            $rubrique = $prov ? '3'.substr($code, 2, 1) : $deux;
            $rubrique = isset(self::ACTIF['actif_circulant']['rubriques'][$rubrique]) ? $rubrique : 'autres_3';

            return self::place('actif', 'actif_circulant', $rubrique, $prov ? 'amortissement' : 'brut');
        }

        if ($classe === 5) {
            if ($soldeDebiteur >= 0) {
                $rubrique = $deux === '51' && $trois !== '514' && $trois !== '516' ? '511' : $trois;
                $rubrique = isset(self::ACTIF['tresorerie_actif']['rubriques'][$rubrique]) ? $rubrique : 'autres_5';

                return self::place('actif', 'tresorerie_actif', $rubrique, 'brut');
            }
            $rubrique = match (true) {
                $trois === '514' || $trois === '554' => '554',
                in_array($trois, ['551', '552'], true) => '552',
                default => isset(self::PASSIF['tresorerie_passif']['rubriques'][$trois]) ? $trois : 'autres_5',
            };

            return self::place('passif', 'tresorerie_passif', $rubrique, 'brut');
        }

        if ($classe === 1) {
            $rubrique = str_starts_with($code, '119') ? '119' : $deux;
            $rubrique = isset(self::PASSIF['financement_permanent']['rubriques'][$rubrique]) ? $rubrique : 'autres_1';

            return self::place('passif', 'financement_permanent', $rubrique, 'brut');
        }

        if ($classe === 4) {
            $rubrique = isset(self::PASSIF['passif_circulant']['rubriques'][$deux]) ? $deux : 'autres_4';

            return self::place('passif', 'passif_circulant', $rubrique, 'brut');
        }

        return self::place('passif', 'hors_nomenclature', 'classe_'.$classe, 'brut');
    }

    /** Libellé d'une rubrique de bilan, y compris les rubriques de repli. */
    public static function libelleRubriqueBilan(string $masse, string $rubrique): string
    {
        $rubriques = (self::ACTIF[$masse] ?? self::PASSIF[$masse])['rubriques'];

        return $rubriques[$rubrique] ?? match (true) {
            str_starts_with($rubrique, 'autres_') => 'Autres comptes de classe '.substr($rubrique, 7),
            str_starts_with($rubrique, 'classe_') => 'Comptes de classe '.substr($rubrique, 7),
            default => $rubrique,
        };
    }

    /** @return array{cote: 'actif'|'passif', masse: string, rubrique: string, libelle: string, nature: 'brut'|'amortissement'} */
    private static function place(string $cote, string $masse, string $rubrique, string $nature): array
    {
        return [
            'cote' => $cote,
            'masse' => $masse,
            'rubrique' => $rubrique,
            'libelle' => self::libelleRubriqueBilan($masse, $rubrique),
            'nature' => $nature,
        ];
    }

    /** Libellés des journaux. */
    public const JOURNAUX = [
        'VT' => 'Ventes',
        'AC' => 'Achats',
        'BQ' => 'Trésorerie (banques et caisses)',
        'CA' => 'Caisse',
        'OD' => 'Opérations diverses',
        'AN' => 'À-nouveaux',
    ];
}
