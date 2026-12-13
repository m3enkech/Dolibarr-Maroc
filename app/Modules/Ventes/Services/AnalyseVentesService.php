<?php

namespace App\Modules\Ventes\Services;

use App\Core\Tenancy\TenantScope;
use App\Modules\Compta\Rapports\Montant;
use App\Modules\Compta\Rapports\Periode;
use App\Modules\Ventes\Models\DocumentVente;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Analyse des ventes HT d'une période : factures MOINS avoirs (validés ou
 * payés), par mois, par client, par article et par catégorie, avec la marge
 * brute quand un coût d'achat est connu, et l'évolution sur une période de
 * référence.
 *
 * Tout part des LIGNES (montant HT figé à la saisie) : les ventilations
 * s'additionnent exactement au total, quel que soit l'axe.
 *
 * Marge : coût = quantité × prix d'achat de l'article (dernier prix d'achat
 * connu, mis à jour à chaque facture fournisseur). L'application ne tient
 * pas de coût moyen pondéré : une ligne dont l'article n'a pas de prix
 * d'achat (ligne libre, service, article sans achat) n'entre PAS dans la
 * marge — elle n'est jamais comptée à coût nul. Selon la part couverte, la
 * marge est « complete », « partielle » (calculée sur le CA couvert, qui est
 * rendu) ou « non_calculable » (null).
 *
 * Cloisonnement : DB::table n'applique aucun scope ; chaque requête filtre
 * EXPLICITEMENT `documents_vente.tenant_id`.
 */
class AnalyseVentesService
{
    public const TOP_DEFAUT = 10;

    public const TOP_MAX = 100;

    private const STATUTS = [DocumentVente::STATUT_VALIDE, DocumentVente::STATUT_PAYE];

    /** Avoir : montants et quantités en négatif. */
    private const SIGNE = "(CASE WHEN d.type = 'avoir' THEN -1 ELSE 1 END)";

    public const NOTE_MARGE = 'Marge brute = CA HT − quantité × prix d\'achat de l\'article (dernier prix d\'achat connu). '
        .'Les lignes sans prix d\'achat (lignes libres, services, articles jamais achetés) sont exclues du calcul : '
        .'la marge est alors partielle, ou non calculable si aucune ligne n\'a de coût.';

    /** @return array<string, mixed> */
    public function analyse(Periode $periode, ?Periode $reference, int $top = self::TOP_DEFAUT): array
    {
        $top = max(1, min($top, self::TOP_MAX));

        $produits = $this->parArticle($periode->debut(), $periode->finExclue());
        $produitsRef = $reference ? $this->parArticle($reference->debut(), $reference->finExclue()) : null;
        $clients = $this->parClient($periode->debut(), $periode->finExclue());
        $clientsRef = $reference ? $this->parClient($reference->debut(), $reference->finExclue()) : null;

        $total = $this->somme($produits);
        $totalRef = $produitsRef !== null ? $this->somme($produitsRef) : null;

        return [
            'periode' => $periode->toArray(),
            'reference' => $reference?->toArray(),
            'totaux' => [
                ...$this->indicateurs($total, $totalRef),
                'factures_ht' => Montant::texte(array_sum(array_column($clients, 'factures'))),
                'avoirs_ht' => Montant::texte(array_sum(array_column($clients, 'avoirs'))),
                'nb_factures' => array_sum(array_column($clients, 'nb_factures')),
                'nb_avoirs' => array_sum(array_column($clients, 'nb_avoirs')),
                'nb_clients' => count($clients),
            ],
            'par_mois' => $this->parMois($periode),
            'par_client' => $this->classementClients($clients, $clientsRef, $total['ca'], $top),
            'par_produit' => $this->classementArticles($produits, $produitsRef, $total['ca'], $top),
            'par_categorie' => $this->parCategorie($produits, $produitsRef, $total['ca']),
            'methode_marge' => self::NOTE_MARGE,
        ];
    }

    // ------------------------------------------------------------ requêtes

    private function lignes(string $du, string $finExclue): Builder
    {
        $entreprise = TenantScope::currentTenantId()
            ?? throw new \RuntimeException('Analyse des ventes sans entreprise courante.');

        return DB::table('document_vente_lignes as l')
            ->join('documents_vente as d', 'd.id', '=', 'l.document_vente_id')
            ->where('d.tenant_id', $entreprise)
            ->whereNull('d.deleted_at')
            ->whereIn('d.type', [DocumentVente::TYPE_FACTURE, DocumentVente::TYPE_AVOIR])
            ->whereIn('d.statut', self::STATUTS)
            ->where('d.date_document', '>=', $du)
            ->where('d.date_document', '<', $finExclue);
    }

    /** Colonnes de CA, de CA couvert par un coût et de coût (signées). */
    private static function colonnesMontants(): string
    {
        $s = self::SIGNE;

        return "SUM({$s} * l.montant_ht) as ca, "
            ."SUM(CASE WHEN p.buy_price > 0 THEN {$s} * l.montant_ht ELSE 0 END) as ca_avec_cout, "
            ."SUM(CASE WHEN p.buy_price > 0 THEN {$s} * l.quantite * p.buy_price ELSE 0 END) as cout";
    }

    /** @return list<array<string, mixed>> une rangée par article (null : lignes libres) */
    private function parArticle(string $du, string $finExclue): array
    {
        $s = self::SIGNE;

        return $this->lignes($du, $finExclue)
            ->leftJoin('produits as p', 'p.id', '=', 'l.produit_id')
            ->leftJoin('categories_produit as cat', 'cat.id', '=', 'p.categorie_produit_id')
            ->groupBy('l.produit_id', 'p.code', 'p.name', 'p.categorie_produit_id', 'cat.name')
            ->selectRaw("l.produit_id, p.code, p.name, p.categorie_produit_id, cat.name as categorie, SUM({$s} * l.quantite) as quantite, ".self::colonnesMontants())
            ->get()
            ->map(fn ($r) => [
                'produit_id' => $r->produit_id !== null ? (int) $r->produit_id : null,
                'code' => $r->code,
                'nom' => $r->produit_id !== null ? (string) $r->name : 'Lignes libres (sans article)',
                'categorie_id' => $r->categorie_produit_id !== null ? (int) $r->categorie_produit_id : null,
                'categorie' => $r->categorie,
                'quantite' => round((float) $r->quantite, 3),
                ...self::montants($r),
            ])
            ->all();
    }

    /** @return array<int, array<string, mixed>> par tiers */
    private function parClient(string $du, string $finExclue): array
    {
        $s = self::SIGNE;

        $rangees = $this->lignes($du, $finExclue)
            ->join('tiers as t', 't.id', '=', 'd.tiers_id')
            ->groupBy('d.tiers_id', 't.name')
            ->selectRaw(
                "d.tiers_id, t.name, SUM({$s} * l.montant_ht) as ca, "
                ."SUM(CASE WHEN d.type = 'facture' THEN l.montant_ht ELSE 0 END) as factures, "
                ."SUM(CASE WHEN d.type = 'avoir' THEN l.montant_ht ELSE 0 END) as avoirs, "
                ."COUNT(DISTINCT CASE WHEN d.type = 'facture' THEN d.id END) as nb_factures, "
                ."COUNT(DISTINCT CASE WHEN d.type = 'avoir' THEN d.id END) as nb_avoirs"
            )
            ->get();

        $clients = [];
        foreach ($rangees as $r) {
            $clients[(int) $r->tiers_id] = [
                'tiers_id' => (int) $r->tiers_id,
                'nom' => (string) $r->name,
                'ca' => Montant::centimes($r->ca),
                'factures' => Montant::centimes($r->factures),
                'avoirs' => Montant::centimes($r->avoirs),
                'nb_factures' => (int) $r->nb_factures,
                'nb_avoirs' => (int) $r->nb_avoirs,
            ];
        }

        return $clients;
    }

    /**
     * Série mensuelle : les mois de la période, ou les 12 mois glissants qui
     * finissent avec elle si elle est plus courte ; chaque mois face au même
     * mois de l'année précédente. Une requête, agrégée par jour, regroupée en
     * PHP (les fonctions de date diffèrent entre SQLite et PostgreSQL).
     *
     * @return list<array<string, mixed>>
     */
    private function parMois(Periode $periode): array
    {
        $mois = $periode->mois();
        if (count($mois) < 12) {
            $fin = $periode->au->startOfMonth();
            $mois = [];
            for ($m = $fin->subMonths(11); $m->lessThanOrEqualTo($fin); $m = $m->addMonth()) {
                $mois[] = $m->format('Y-m');
            }
        }
        $debutSerie = CarbonImmutable::createFromFormat('!Y-m', $mois[0]);
        $debut = $debutSerie->subYear()->format('Y-m-d');

        $parJour = $this->lignes($debut, $periode->finExclue())
            ->leftJoin('produits as p', 'p.id', '=', 'l.produit_id')
            ->groupBy('d.date_document')
            ->selectRaw('d.date_document, '.self::colonnesMontants())
            ->get();

        // Le mois en cours se compare au même mois N-1 ARRÊTÉ au même jour
        // (cumul « partiel ») ; les mois à venir n'ont pas d'évolution.
        $aujourdhui = CarbonImmutable::today();
        $moisCourant = $aujourdhui->format('Y-m');
        $moisCourantRef = $aujourdhui->subYearNoOverflow()->format('Y-m');
        $limiteRef = $aujourdhui->subYearNoOverflow()->format('Y-m-d');

        $cumul = [];
        $partiel = [];
        foreach ($parJour as $r) {
            $jour = substr((string) $r->date_document, 0, 10);
            $m = substr($jour, 0, 7);
            $montants = self::montants($r);
            foreach ($montants as $cle => $v) {
                $cumul[$m][$cle] = ($cumul[$m][$cle] ?? 0) + $v;
                if ($m === $moisCourantRef && $jour <= $limiteRef) {
                    $partiel[$cle] = ($partiel[$cle] ?? 0) + $v;
                }
            }
        }

        $vide = ['ca' => 0, 'ca_avec_cout' => 0, 'cout' => 0];

        return array_map(function (string $m) use ($cumul, $partiel, $vide, $moisCourant, $aujourdhui) {
            $precedent = CarbonImmutable::createFromFormat('!Y-m', $m)->subYear()->format('Y-m');
            $courant = $cumul[$m] ?? $vide;
            $enCours = $m === $moisCourant;
            $ref = $enCours ? $partiel + $vide : ($cumul[$precedent] ?? $vide);
            $indicateurs = $this->indicateurs($courant, $ref);
            if ($m > $moisCourant) {
                $indicateurs['evolution_pct'] = null;
            }

            return [
                'mois' => $m,
                'libelle' => Periode::nomDuMois($m),
                ...$indicateurs,
                'mois_reference' => $precedent,
                // en_cours : comparé au même mois N-1 jusqu'au même jour ; a_venir : pas encore commencé.
                'statut_mois' => $enCours ? 'en_cours' : ($m > $moisCourant ? 'a_venir' : 'clos'),
                'reference_jusquau' => $enCours ? $aujourdhui->subYearNoOverflow()->format('Y-m-d') : null,
            ];
        }, $mois);
    }

    // ------------------------------------------------------- mise en forme

    /** @return array{ca: int, ca_avec_cout: int, cout: int} */
    private static function montants(object $r): array
    {
        return [
            'ca' => Montant::centimes($r->ca),
            'ca_avec_cout' => Montant::centimes($r->ca_avec_cout),
            'cout' => Montant::centimes($r->cout),
        ];
    }

    /** @param list<array{ca: int, ca_avec_cout: int, cout: int}> $rangees */
    private function somme(array $rangees): array
    {
        return [
            'ca' => array_sum(array_column($rangees, 'ca')),
            'ca_avec_cout' => array_sum(array_column($rangees, 'ca_avec_cout')),
            'cout' => array_sum(array_column($rangees, 'cout')),
            'quantite' => round(array_sum(array_column($rangees, 'quantite')), 3),
        ];
    }

    /**
     * CA, marge et évolution d'une ligne d'analyse.
     *
     * @param  array{ca: int, ca_avec_cout: int, cout: int}  $courant
     * @param  array{ca: int, ca_avec_cout: int, cout: int}|null  $reference
     */
    private function indicateurs(array $courant, ?array $reference): array
    {
        $statut = self::statutMarge($courant);
        $marge = $statut === 'non_calculable' ? null : $courant['ca_avec_cout'] - $courant['cout'];

        return [
            'ca_ht' => Montant::texte($courant['ca']),
            'cout' => $statut === 'non_calculable' ? null : Montant::texte($courant['cout']),
            'marge' => $marge === null ? null : Montant::texte($marge),
            'taux_marge' => $marge === null || $courant['ca_avec_cout'] === 0 ? null : round($marge / $courant['ca_avec_cout'] * 100, 1),
            'marge_statut' => $statut,
            'ca_couvert_par_cout' => Montant::texte($courant['ca_avec_cout']),
            'reference_ca_ht' => $reference === null ? null : Montant::texte($reference['ca']),
            'reference_marge' => $reference === null || self::statutMarge($reference) === 'non_calculable'
                ? null : Montant::texte($reference['ca_avec_cout'] - $reference['cout']),
            'evolution_pct' => $reference === null ? null : Montant::evolution($courant['ca'], $reference['ca']),
        ];
    }

    private static function statutMarge(array $m): string
    {
        return match (true) {
            $m['ca_avec_cout'] === 0 && $m['cout'] === 0 => 'non_calculable',
            $m['ca_avec_cout'] === $m['ca'] => 'complete',
            default => 'partielle',
        };
    }

    private static function part(int $ca, int $total): ?float
    {
        return $total === 0 ? null : round($ca / $total * 100, 1);
    }

    private function classementClients(array $clients, ?array $clientsRef, int $total, int $top): array
    {
        uasort($clients, fn ($a, $b) => $b['ca'] <=> $a['ca'] ?: strcmp($a['nom'], $b['nom']));
        $tete = array_slice($clients, 0, $top, true);
        $reste = array_slice($clients, $top, null, true);

        $sortie = array_values(array_map(fn (array $c) => [
            'tiers_id' => $c['tiers_id'],
            'nom' => $c['nom'],
            'ca_ht' => Montant::texte($c['ca']),
            'part_pct' => self::part($c['ca'], $total),
            'nb_factures' => $c['nb_factures'],
            'nb_avoirs' => $c['nb_avoirs'],
            'reference_ca_ht' => $clientsRef === null ? null : Montant::texte($clientsRef[$c['tiers_id']]['ca'] ?? 0),
            'evolution_pct' => $clientsRef === null ? null : Montant::evolution($c['ca'], $clientsRef[$c['tiers_id']]['ca'] ?? 0),
        ], $tete));

        $caReste = array_sum(array_column($reste, 'ca'));

        return [
            'top' => $sortie,
            'reste' => [
                'nb_clients' => count($reste),
                'ca_ht' => Montant::texte($caReste),
                'part_pct' => self::part($caReste, $total),
            ],
            'nb_clients' => count($clients),
        ];
    }

    private function classementArticles(array $produits, ?array $produitsRef, int $total, int $top): array
    {
        $refParCle = [];
        foreach ($produitsRef ?? [] as $p) {
            $refParCle[$p['produit_id'] ?? 'libre'] = $p;
        }
        usort($produits, fn ($a, $b) => $b['ca'] <=> $a['ca'] ?: strcmp($a['nom'], $b['nom']));
        $tete = array_slice($produits, 0, $top);
        $reste = array_slice($produits, $top);

        $sortie = array_map(fn (array $p) => [
            'produit_id' => $p['produit_id'],
            'code' => $p['code'],
            'nom' => $p['nom'],
            'categorie' => $p['categorie'],
            'quantite' => $p['quantite'],
            'part_pct' => self::part($p['ca'], $total),
            ...$this->indicateurs($p, $produitsRef === null ? null : ($refParCle[$p['produit_id'] ?? 'libre'] ?? ['ca' => 0, 'ca_avec_cout' => 0, 'cout' => 0])),
        ], $tete);

        $resteSomme = $this->somme($reste);

        return [
            'top' => $sortie,
            'reste' => [
                'nb_articles' => count($reste),
                'quantite' => $resteSomme['quantite'],
                'part_pct' => self::part($resteSomme['ca'], $total),
                ...$this->indicateurs($resteSomme, null),
            ],
            'nb_articles' => count($produits),
        ];
    }

    private function parCategorie(array $produits, ?array $produitsRef, int $total): array
    {
        $grouper = function (array $rangees): array {
            $groupes = [];
            foreach ($rangees as $p) {
                $cle = $p['categorie_id'] ?? 0;
                $groupes[$cle] ??= [
                    'categorie_id' => $p['categorie_id'],
                    'nom' => $p['categorie'] ?? 'Sans catégorie',
                    'rangees' => [],
                ];
                $groupes[$cle]['rangees'][] = $p;
            }

            return $groupes;
        };

        $groupes = $grouper($produits);
        $groupesRef = $produitsRef === null ? null : $grouper($produitsRef);

        $sortie = [];
        foreach ($groupes as $cle => $g) {
            $somme = $this->somme($g['rangees']);
            $sortie[] = [
                'categorie_id' => $g['categorie_id'],
                'nom' => $g['nom'],
                'quantite' => $somme['quantite'],
                'part_pct' => self::part($somme['ca'], $total),
                ...$this->indicateurs($somme, $groupesRef === null ? null : (isset($groupesRef[$cle]) ? $this->somme($groupesRef[$cle]['rangees']) : ['ca' => 0, 'ca_avec_cout' => 0, 'cout' => 0])),
            ];
        }
        usort($sortie, fn ($a, $b) => Montant::centimes($b['ca_ht']) <=> Montant::centimes($a['ca_ht']));

        return $sortie;
    }
}
