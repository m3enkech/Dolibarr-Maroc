<?php

namespace App\Modules\Catalogue\Services;

use App\Modules\Achats\Models\DocumentAchat;
use App\Modules\Achats\Models\DocumentAchatLigne;
use App\Modules\Catalogue\Models\KitComposant;
use App\Modules\Catalogue\Models\Produit;

/**
 * Le coût d'achat d'un article, et la marge qu'on en déduit.
 *
 * COÛT MOYEN PONDÉRÉ, LU DANS LES ACHATS. Pour chaque article, dans cet ordre :
 *
 *  1. les FACTURES fournisseur émises (hors brouillon) : Σ montant HT des
 *     lignes ÷ Σ quantités. Le montant HT est net de la remise de ligne : c'est
 *     ce qu'on a réellement payé ;
 *  2. à défaut de facture, les RÉCEPTIONS validées, au prix de leur commande ;
 *  3. à défaut d'achat, le prix d'achat SAISI sur la fiche (`buy_price`) ;
 *  4. sinon : aucun coût — la marge est « non calculable », jamais zéro.
 *
 * Factures OU réceptions, jamais les deux pour un même article : une
 * réception puis sa facture décrivent la même marchandise, les additionner
 * compterait chaque unité deux fois.
 *
 * Un KIT coûte la somme de ses composants (quantité × coût) quand chacun a un
 * coût ; sinon son propre prix saisi ; sinon rien.
 *
 * Quatre requêtes au plus, quel que soit le nombre d'articles. Les lignes
 * d'achat n'ont pas d'entreprise : elles sont lues À TRAVERS leur pièce
 * (`whereHas`), qui porte le filtre d'entreprise — jamais par jointure à la
 * main.
 */
class CoutAchatService
{
    public const ORIGINE_FACTURES = 'factures';

    public const ORIGINE_RECEPTIONS = 'receptions';

    public const ORIGINE_SAISI = 'saisi';

    public const ORIGINE_COMPOSANTS = 'composants';

    /** Une facture fournisseur émise : validée, ou payée. */
    private const STATUTS_FACTURE = [DocumentAchat::STATUT_VALIDE, DocumentAchat::STATUT_PAYE];

    /**
     * @param  array<int, int>  $produitIds
     * @return array<int, array{cout: ?float, origine: ?string}> indexé par produit, chaque id demandé présent
     */
    public function couts(array $produitIds): array
    {
        $produitIds = array_values(array_unique(array_filter(array_map('intval', $produitIds))));

        if ($produitIds === []) {
            return [];
        }

        $produits = Produit::withTrashed()->whereIn('id', $produitIds)->get(['id', 'type', 'buy_price'])->keyBy('id');

        // Les composants des kits, et leurs propres coûts, dans le même passage.
        $kits = $produits->filter(fn (Produit $p) => $p->type === Produit::TYPE_KIT)->keys()->all();
        $composants = $kits === [] ? collect() : KitComposant::query()
            ->whereIn('kit_id', $kits)
            ->get(['kit_id', 'composant_id', 'quantite'])
            ->groupBy('kit_id');

        $tous = array_values(array_unique([...$produitIds, ...$composants->collapse()->pluck('composant_id')->map(fn ($id) => (int) $id)->all()]));
        $manquants = array_diff($tous, $produits->keys()->all());
        if ($manquants !== []) {
            $produits = $produits->union(
                Produit::withTrashed()->whereIn('id', $manquants)->get(['id', 'type', 'buy_price'])->keyBy('id'),
            );
        }

        $factures = $this->moyennes($tous, DocumentAchat::TYPE_FACTURE);
        $receptions = $this->moyennes(array_diff($tous, array_keys($factures)), DocumentAchat::TYPE_RECEPTION);

        $simple = function (int $id) use ($factures, $receptions, $produits): array {
            if (isset($factures[$id])) {
                return ['cout' => $factures[$id], 'origine' => self::ORIGINE_FACTURES];
            }
            if (isset($receptions[$id])) {
                return ['cout' => $receptions[$id], 'origine' => self::ORIGINE_RECEPTIONS];
            }
            $saisi = $produits[$id]->buy_price ?? null;

            return $saisi !== null && (float) $saisi > 0
                ? ['cout' => round((float) $saisi, 4), 'origine' => self::ORIGINE_SAISI]
                : ['cout' => null, 'origine' => null];
        };

        $resultat = [];
        foreach ($produitIds as $id) {
            $resultat[$id] = $simple($id);

            if (($produits[$id]->type ?? null) !== Produit::TYPE_KIT || ! $composants->has($id)) {
                continue;
            }

            // Un kit n'est presque jamais acheté tel quel : ses composants le sont.
            $total = 0.0;
            $complet = true;
            foreach ($composants[$id] as $c) {
                $cout = $simple((int) $c->composant_id)['cout'];
                if ($cout === null) {
                    $complet = false;
                    break;
                }
                $total += $cout * (float) $c->quantite;
            }

            if ($complet) {
                $resultat[$id] = ['cout' => round($total, 4), 'origine' => self::ORIGINE_COMPOSANTS];
            }
        }

        return $resultat;
    }

    /**
     * Marge d'un ensemble de lignes (d'une pièce, d'un client, d'un article) :
     * HT − coût × quantité.
     *
     * Une ligne sans coût connu (texte libre, article jamais acheté ni chiffré)
     * n'est pas comptée à zéro : elle rend la marge de l'ensemble « non
     * calculable » (`marge` et `taux` à null). La marge des seules lignes
     * chiffrées reste donnée à part (`marge_partielle`, `ht_couvert`), avec le
     * nombre de lignes qui manquent : l'écran peut dire « marge sur 80 % du
     * chiffre d'affaires » sans prétendre au tout.
     *
     * @param  iterable<array{produit_id: ?int, quantite: float|string, montant_ht: float|string}>  $lignes  quantités et montants SIGNÉS (un avoir est négatif)
     * @param  array<int, array{cout: ?float, origine: ?string}>  $couts
     * @return array{ht: string, cout: ?string, marge: ?string, taux: ?float, calculable: bool, ht_couvert: string, cout_couvert: string, marge_partielle: string, taux_partiel: ?float, couverture_pct: ?float, lignes_sans_cout: int}
     */
    public static function marge(iterable $lignes, array $couts): array
    {
        $ht = 0;
        $htCouvert = 0;
        $coutCouvert = 0;
        $sansCout = 0;

        foreach ($lignes as $l) {
            $montant = (int) round((float) $l['montant_ht'] * 100);
            $ht += $montant;
            $cout = $l['produit_id'] !== null ? ($couts[(int) $l['produit_id']]['cout'] ?? null) : null;

            if ($cout === null) {
                // Une ligne à zéro (texte, gratuité) ne manque à aucun calcul.
                if ($montant !== 0) {
                    $sansCout++;
                }

                continue;
            }

            $htCouvert += $montant;
            $coutCouvert += (int) round($cout * (float) $l['quantite'] * 100);
        }

        $calculable = $sansCout === 0;
        $marge = $ht - $coutCouvert;

        return [
            'ht' => self::montant($ht),
            'cout' => $calculable ? self::montant($coutCouvert) : null,
            'marge' => $calculable ? self::montant($marge) : null,
            'taux' => $calculable && $ht !== 0 ? round($marge / $ht * 100, 1) : null,
            'calculable' => $calculable,
            'ht_couvert' => self::montant($htCouvert),
            'cout_couvert' => self::montant($coutCouvert),
            'marge_partielle' => self::montant($htCouvert - $coutCouvert),
            // Taux de la marge partielle sur le HT chiffré, et part du HT
            // chiffrée : une ligne de transport de 50 MAD sur deux millions
            // ne doit pas réduire l'écran à « non calculable » sans chiffre.
            'taux_partiel' => $htCouvert !== 0 ? round(($htCouvert - $coutCouvert) / $htCouvert * 100, 1) : null,
            'couverture_pct' => $ht !== 0 ? round($htCouvert / $ht * 100, 1) : null,
            'lignes_sans_cout' => $sansCout,
        ];
    }

    /**
     * Coût moyen pondéré par article sur un type de pièce d'achat.
     *
     * @param  array<int, int>  $ids
     * @return array<int, float>
     */
    private function moyennes(array $ids, string $type): array
    {
        if ($ids === []) {
            return [];
        }

        return DocumentAchatLigne::query()
            ->whereIn('produit_id', $ids)
            ->where('quantite', '>', 0)
            ->whereHas('document', fn ($q) => $type === DocumentAchat::TYPE_FACTURE
                ? $q->where('type', $type)->whereIn('statut', self::STATUTS_FACTURE)
                : $q->where('type', $type)->where('statut', '!=', DocumentAchat::STATUT_BROUILLON))
            ->toBase()
            ->selectRaw('produit_id, SUM(montant_ht) AS ht, SUM(quantite) AS quantite')
            ->groupBy('produit_id')
            ->get()
            ->filter(fn ($r) => (float) $r->quantite > 0)
            ->mapWithKeys(fn ($r) => [(int) $r->produit_id => round((float) $r->ht / (float) $r->quantite, 4)])
            ->all();
    }

    private static function montant(int $centimes): string
    {
        return number_format($centimes / 100 + 0.0, 2, '.', '');
    }
}
