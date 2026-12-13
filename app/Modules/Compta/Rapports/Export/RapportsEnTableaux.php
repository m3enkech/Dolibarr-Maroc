<?php

namespace App\Modules\Compta\Rapports\Export;

use App\Modules\Compta\Rapports\NomenclatureCgnc;

/**
 * Met à plat la réponse JSON de chaque état en Tableau exportable. Partir du
 * JSON (et non refaire les calculs) garantit que l'export dit exactement ce
 * que l'écran affiche.
 */
final class RapportsEnTableaux
{
    private static function sousTitre(array $etat): string
    {
        $texte = $etat['periode']['libelle'].' (du '.self::date($etat['periode']['du']).' au '.self::date($etat['periode']['au']).')';
        if (! empty($etat['reference'])) {
            $texte .= ' — comparé à : '.$etat['reference']['libelle'];
        }

        return $texte;
    }

    private static function date(string $iso): string
    {
        return implode('/', array_reverse(explode('-', $iso)));
    }

    private static function fichier(string $nom, array $etat): string
    {
        return $nom.'-'.$etat['periode']['du'].'-'.$etat['periode']['au'];
    }

    /** Colonnes de comparaison si une référence est demandée. */
    private static function colonnesComparaison(array $etat, string $libelle = 'Montant'): array
    {
        $colonnes = [[$libelle, 'montant']];
        if (! empty($etat['reference'])) {
            $colonnes[] = ['Référence', 'montant'];
            $colonnes[] = ['Écart', 'montant'];
            $colonnes[] = ['Écart %', 'pourcent'];
        }

        return $colonnes;
    }

    private static function valeursComparaison(array $etat, array $v): array
    {
        $cellules = [$v['montant']];
        if (! empty($etat['reference'])) {
            $cellules[] = $v['reference'];
            $cellules[] = $v['ecart'];
            $cellules[] = $v['ecart_pct'];
        }

        return $cellules;
    }

    public static function cpc(array $cpc): Tableau
    {
        $lignes = [];
        foreach ($cpc['etat'] as $entree) {
            if ($entree['type'] === 'resultat') {
                $lignes[] = Tableau::ligne([$entree['numero'].'. '.$entree['libelle'], ...self::valeursComparaison($cpc, $entree)], 'total');

                continue;
            }
            $lignes[] = Tableau::ligne([$entree['numero'].'. '.$entree['libelle'], ...self::valeursComparaison($cpc, $entree)], 'masse');
            foreach ($entree['rubriques'] as $rubrique) {
                $lignes[] = Tableau::ligne([$rubrique['libelle'], ...self::valeursComparaison($cpc, $rubrique)], 'rubrique');
                foreach ($rubrique['comptes'] as $compte) {
                    $lignes[] = Tableau::ligne([trim(($compte['code'] ?? '').' '.$compte['label']), ...self::valeursComparaison($cpc, $compte)], 'compte');
                }
            }
        }

        return new Tableau(
            'Compte de produits et charges',
            self::sousTitre($cpc),
            [Tableau::section(null, [['Poste', 'texte'], ...self::colonnesComparaison($cpc)], $lignes)],
            self::fichier('cpc', $cpc),
            ['Mouvements des classes 6 et 7 de la période, hors à-nouveaux et hors écriture de détermination du résultat.'],
        );
    }

    public static function bilan(array $bilan): Tableau
    {
        $avecRef = ! empty($bilan['reference']);
        $sections = [];

        foreach (['actif' => 'Actif', 'passif' => 'Passif'] as $cote => $titre) {
            $colonnes = $cote === 'actif'
                ? [['Poste', 'texte'], ['Brut', 'montant'], ['Amort. et provisions', 'montant'], ['Net', 'montant']]
                : [['Poste', 'texte'], ['Montant', 'montant']];
            if ($avecRef) {
                $colonnes[] = ['Au '.self::date($bilan['reference_au']), 'montant'];
                $colonnes[] = ['Écart', 'montant'];
            }
            $valeurs = function (array $v, ?string $brut = null, ?string $amort = null) use ($cote, $avecRef) {
                $cellules = $cote === 'actif' ? [$brut, $amort, $v['montant']] : [$v['montant']];
                if ($avecRef) {
                    $cellules[] = $v['reference'];
                    $cellules[] = $v['ecart'];
                }

                return $cellules;
            };

            $lignes = [];
            foreach ($bilan[$cote] as $masse) {
                $lignes[] = Tableau::ligne([$masse['libelle'], ...$valeurs($masse)], 'masse');
                foreach ($masse['rubriques'] as $rubrique) {
                    $lignes[] = Tableau::ligne([$rubrique['libelle'], ...$valeurs($rubrique, $rubrique['brut'] ?? $rubrique['montant'], $rubrique['amortissements'] ?? null)], 'rubrique');
                    foreach ($rubrique['comptes'] as $compte) {
                        $amortissement = $compte['nature'] === 'amortissement';
                        $lignes[] = Tableau::ligne([
                            trim(($compte['code'] ?? '').' '.$compte['label']),
                            ...$valeurs(
                                $compte,
                                $amortissement ? null : $compte['montant'],
                                $amortissement ? number_format(-(float) $compte['montant'], 2, '.', '') : null,
                            ),
                        ], 'compte');
                    }
                }
            }
            $lignes[] = Tableau::ligne(['Total '.mb_strtolower($titre), ...$valeurs($bilan['totaux'][$cote])], 'total');
            $sections[] = Tableau::section($titre, $colonnes, $lignes);
        }

        $notes = [
            'Bilan au '.self::date($bilan['au']).' : '.($bilan['equilibre'] ? 'équilibré.' : 'DÉSÉQUILIBRÉ, écart '.$bilan['ecart'].'.'),
            'Le résultat net de l\'exercice est celui du CPC du 01/01 au '.self::date($bilan['au']).'.',
            ...$bilan['avertissements'],
        ];

        return new Tableau('Bilan', 'Au '.self::date($bilan['au']).($avecRef ? ' — comparé au '.self::date($bilan['reference_au']) : ''), $sections, 'bilan-'.$bilan['au'], $notes);
    }

    public static function balance(array $balance): Tableau
    {
        $colonnes = [['Compte', 'texte'], ['Libellé', 'texte'],
            ['Ouverture débit', 'montant'], ['Ouverture crédit', 'montant'],
            ['Mouvements débit', 'montant'], ['Mouvements crédit', 'montant'],
            ['Clôture débit', 'montant'], ['Clôture crédit', 'montant']];
        $cles = ['ouverture_debit', 'ouverture_credit', 'mouvements_debit', 'mouvements_credit', 'cloture_debit', 'cloture_credit'];

        $classes = [];
        foreach ($balance['classes'] as $classe) {
            $classes[$classe['classe']] = $classe;
        }

        $lignes = [];
        $classeCourante = null;
        foreach ($balance['data'] as $compte) {
            if ($classeCourante !== null && $compte['classe'] !== $classeCourante) {
                $c = $classes[$classeCourante];
                $lignes[] = Tableau::ligne(['Classe '.$classeCourante, $c['libelle'], ...array_map(fn ($k) => $c[$k], $cles)], 'masse');
            }
            $classeCourante = $compte['classe'];
            $lignes[] = Tableau::ligne([$compte['code'], $compte['label'], ...array_map(fn ($k) => $compte[$k], $cles)]);
        }
        if ($classeCourante !== null) {
            $c = $classes[$classeCourante];
            $lignes[] = Tableau::ligne(['Classe '.$classeCourante, $c['libelle'], ...array_map(fn ($k) => $c[$k], $cles)], 'masse');
        }
        $lignes[] = Tableau::ligne(['Total', '', ...array_map(fn ($k) => $balance['totaux'][$k], $cles)], 'total');

        return new Tableau('Balance générale', self::sousTitre($balance), [Tableau::section(null, $colonnes, $lignes)], self::fichier('balance', $balance), [], true);
    }

    public static function grandLivre(array $gl): Tableau
    {
        $parCompte = [];
        foreach ($gl['data'] as $ligne) {
            $parCompte[$ligne['compte_id']][] = $ligne;
        }

        $colonnes = [['Date', 'texte'], ['Journal', 'texte'], ['Pièce', 'texte'], ['Libellé', 'texte'], ['Tiers', 'texte'],
            ['Débit', 'montant'], ['Crédit', 'montant'], ['Solde', 'montant'], ['Lettrage', 'texte']];

        $sections = [];
        foreach ($gl['comptes'] as $compte) {
            $lignes = [Tableau::ligne(['', '', '', 'Solde au '.self::date($gl['periode']['du']), '', null, null, $compte['solde_ouverture'], ''], 'rubrique')];
            foreach ($parCompte[$compte['compte_id']] ?? [] as $l) {
                $lignes[] = Tableau::ligne([self::date($l['date']), $l['journal'], $l['piece'], $l['libelle'], $l['tiers']['nom'] ?? '', $l['debit'], $l['credit'], $l['solde'], $l['lettrage'] ?? '']);
            }
            $lignes[] = Tableau::ligne(['', '', '', 'Total et solde au '.self::date($gl['periode']['au']), '', $compte['total_debit'], $compte['total_credit'], $compte['solde_cloture'], ''], 'total');
            $sections[] = Tableau::section($compte['code'].' — '.$compte['label'], $colonnes, $lignes);
        }

        return new Tableau('Grand livre', self::sousTitre($gl), $sections, self::fichier('grand-livre', $gl), [], true);
    }

    public static function journaux(array $journaux): Tableau
    {
        $parJournal = [];
        foreach ($journaux['data'] as $ecriture) {
            $parJournal[$ecriture['journal']][] = $ecriture;
        }

        $colonnes = [['Date', 'texte'], ['Pièce', 'texte'], ['Compte', 'texte'], ['Libellé', 'texte'], ['Débit', 'montant'], ['Crédit', 'montant']];
        $sections = [];
        foreach ($journaux['journaux'] as $journal) {
            if (! isset($parJournal[$journal['code']])) {
                continue;
            }
            $lignes = [];
            foreach ($parJournal[$journal['code']] as $e) {
                $lignes[] = Tableau::ligne([self::date($e['date']), $e['numero'], '', $e['libelle'].($e['reference'] ? ' ('.$e['reference'].')' : ''), null, null], 'rubrique');
                foreach ($e['lignes'] as $l) {
                    $lignes[] = Tableau::ligne(['', '', trim(($l['compte']['code'] ?? '').' '.($l['compte']['label'] ?? '')), $l['libelle'] ?? ($l['tiers']['nom'] ?? ''), $l['debit'], $l['credit']], 'compte');
                }
            }
            $lignes[] = Tableau::ligne(['', '', '', 'Total du journal ('.$journal['nb_ecritures'].' écritures)', $journal['total_debit'], $journal['total_credit']], 'total');
            $sections[] = Tableau::section($journal['code'].' — '.$journal['libelle'], $colonnes, $lignes);
        }

        $titre = $journaux['journal'] ? 'Journal '.(NomenclatureCgnc::JOURNAUX[$journaux['journal']] ?? $journaux['journal']) : 'Journaux';

        return new Tableau($titre, self::sousTitre($journaux), $sections, self::fichier('journaux', $journaux), [], true);
    }

    public static function flux(array $flux): Tableau
    {
        $colonnes = [['Poste', 'texte']];
        foreach ($flux['mois'] as $m) {
            $colonnes[] = [$m['libelle'], 'montant'];
        }
        $colonnes[] = ['Total', 'montant'];

        $rangee = fn (string $libelle, callable $valeur, $total, ?string $style = null) => Tableau::ligne(
            [$libelle, ...array_map($valeur, $flux['mois']), $total],
            $style,
        );

        $lignes = [
            $rangee('Solde de début', fn ($m) => $m['solde_debut'], $flux['totaux']['solde_debut'], 'rubrique'),
        ];
        foreach (['encaissements' => 'Encaissements', 'decaissements' => 'Décaissements'] as $sens => $titre) {
            $lignes[] = $rangee($titre, fn ($m) => $m['total_'.$sens], $flux['totaux']['total_'.$sens], 'masse');
            foreach ($flux['categories'] as $categorie) {
                if (! isset($flux['totaux'][$sens][$categorie['cle']])) {
                    continue;
                }
                $lignes[] = $rangee($categorie['libelle'], fn ($m) => $m[$sens][$categorie['cle']] ?? null, $flux['totaux'][$sens][$categorie['cle']], 'compte');
            }
        }
        $lignes[] = $rangee('Flux net', fn ($m) => $m['flux_net'], $flux['totaux']['flux_net'], 'rubrique');
        $lignes[] = $rangee('Solde de fin', fn ($m) => $m['solde_fin'], $flux['totaux']['solde_fin'], 'total');
        $lignes[] = $rangee('Virements internes (neutres, pour information)', fn ($m) => $m['virements_internes'], $flux['totaux']['virements_internes'], 'compte');

        $sections = [Tableau::section(null, $colonnes, $lignes)];

        if ($flux['detail_charges'] !== []) {
            $detail = [];
            foreach ($flux['detail_charges'] as $charge) {
                $detail[] = Tableau::ligne([
                    $charge['code'].' '.$charge['label'],
                    ...array_map(fn ($m) => $charge['mois'][$m['mois']] ?? null, $flux['mois']),
                    $charge['total'],
                ], 'compte');
            }
            $sections[] = Tableau::section('Détail des charges payées (classe 6)', $colonnes, $detail);
        }

        $comptes = implode(', ', array_map(fn ($c) => trim(($c['compte']['code'] ?? '').' '.$c['libelle']), $flux['comptes']));

        return new Tableau(
            'Flux de trésorerie réels',
            self::sousTitre($flux),
            $sections,
            self::fichier('flux-tresorerie', $flux),
            [
                'Comptes de trésorerie : '.$comptes.'.',
                'Solde de fin recoupé avec la position de trésorerie : '.($flux['controle']['coherent'] ? 'concordant.' : 'ÉCART (position '.$flux['controle']['solde_fin_position'].').'),
            ],
            true,
        );
    }

    public static function ventes(array $analyse): Tableau
    {
        $avecRef = ! empty($analyse['reference']);
        $t = $analyse['totaux'];

        $synthese = [
            Tableau::ligne(['Chiffre d\'affaires HT (factures − avoirs)', $t['ca_ht'], $t['reference_ca_ht'], $t['evolution_pct']], 'total'),
            Tableau::ligne(['Factures HT ('.$t['nb_factures'].')', $t['factures_ht'], null, null]),
            Tableau::ligne(['Avoirs HT ('.$t['nb_avoirs'].')', $t['avoirs_ht'], null, null]),
            Tableau::ligne(['Coût d\'achat des ventes couvertes', $t['cout'], null, null]),
            Tableau::ligne(['Marge brute ('.self::statut($t['marge_statut']).')', $t['marge'], $t['reference_marge'], null]),
            Tableau::ligne(['Taux de marge', null, null, $t['taux_marge']]),
        ];

        $colonnesMarge = [['CA HT', 'montant'], ['Marge', 'montant'], ['Taux', 'pourcent']];
        if ($avecRef) {
            $colonnesMarge[] = ['CA référence', 'montant'];
            $colonnesMarge[] = ['Évolution', 'pourcent'];
        }
        $marge = function (array $l) use ($avecRef) {
            $cellules = [$l['ca_ht'], $l['marge'], $l['taux_marge']];
            if ($avecRef) {
                $cellules[] = $l['reference_ca_ht'];
                $cellules[] = $l['evolution_pct'];
            }

            return $cellules;
        };

        $mois = array_map(fn ($m) => Tableau::ligne([$m['libelle'], $m['ca_ht'], $m['marge'], $m['taux_marge'], $m['reference_ca_ht'], $m['evolution_pct']]), $analyse['par_mois']);

        $clients = array_map(fn ($c) => Tableau::ligne([$c['nom'], $c['ca_ht'], $c['part_pct'], $c['nb_factures'], $c['reference_ca_ht'], $c['evolution_pct']]), $analyse['par_client']['top']);
        $reste = $analyse['par_client']['reste'];
        if ($reste['nb_clients'] > 0) {
            $clients[] = Tableau::ligne(['Autres clients ('.$reste['nb_clients'].')', $reste['ca_ht'], $reste['part_pct'], null, null, null], 'rubrique');
        }

        $articles = array_map(fn ($p) => Tableau::ligne([trim(($p['code'] ?? '').' '.$p['nom']), $p['quantite'], ...$marge($p)]), $analyse['par_produit']['top']);
        $resteA = $analyse['par_produit']['reste'];
        if ($resteA['nb_articles'] > 0) {
            $articles[] = Tableau::ligne(['Autres articles ('.$resteA['nb_articles'].')', $resteA['quantite'], ...$marge($resteA)], 'rubrique');
        }

        $categories = array_map(fn ($c) => Tableau::ligne([$c['nom'], $c['quantite'], ...$marge($c)]), $analyse['par_categorie']);

        return new Tableau('Analyse des ventes', self::sousTitre($analyse), [
            Tableau::section('Synthèse', [['Indicateur', 'texte'], ['Période', 'montant'], ['Référence', 'montant'], ['Évolution / taux', 'pourcent']], $synthese),
            Tableau::section('Par mois (comparé au même mois de l\'année précédente)', [['Mois', 'texte'], ['CA HT', 'montant'], ['Marge', 'montant'], ['Taux', 'pourcent'], ['CA N-1', 'montant'], ['Évolution', 'pourcent']], $mois),
            Tableau::section('Par client', [['Client', 'texte'], ['CA HT', 'montant'], ['Part', 'pourcent'], ['Factures', 'nombre'], ['CA référence', 'montant'], ['Évolution', 'pourcent']], $clients),
            Tableau::section('Par article', [['Article', 'texte'], ['Quantité', 'nombre'], ...$colonnesMarge], $articles),
            Tableau::section('Par catégorie', [['Catégorie', 'texte'], ['Quantité', 'nombre'], ...$colonnesMarge], $categories),
        ], self::fichier('analyse-ventes', $analyse), [$analyse['methode_marge']], true);
    }

    private static function statut(string $statut): string
    {
        return match ($statut) {
            'complete' => 'complète',
            'partielle' => 'partielle',
            default => 'marge non calculable',
        };
    }
}
