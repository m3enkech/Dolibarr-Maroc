<?php

namespace App\Modules\Compta\Services;

use App\Modules\Compta\PlanComptableMarocain;
use App\Modules\Compta\Rapports\LignesComptables;
use App\Modules\Compta\Rapports\Montant;
use App\Modules\Compta\Rapports\Periode;
use Illuminate\Database\Query\Builder;

/**
 * Balance générale sur une période : solde d'ouverture à la date de début,
 * mouvements de la période, solde de clôture — par compte, sous-totaux par
 * classe, totaux généraux.
 *
 * Le solde d'ouverture est le cumul de tout ce qui précède `du`, à-nouveaux
 * de clôture écartés (ils recopient l'historique) : sur une balance qui
 * démarre au 01/01 d'un exercice dont le précédent est clos, il vaut
 * exactement les à-nouveaux. Une seule requête, sommes conditionnelles.
 */
class BalanceService
{
    public function __construct(
        private ComptaService $compta,
        private LignesComptables $lignes,
    ) {}

    /**
     * @param  array{classe?: ?int, compte?: ?string}  $filtres
     * @return array<string, mixed>
     */
    public function balance(Periode $periode, array $filtres = []): array
    {
        $this->compta->initialiserPlanComptable();

        $comptes = $this->soldesParCompte($periode, $filtres);

        $lignes = [];
        $parClasse = [];
        $totaux = array_fill_keys(['ouverture_debit', 'ouverture_credit', 'mouvements_debit', 'mouvements_credit', 'cloture_debit', 'cloture_credit'], 0);

        foreach ($comptes as $c) {
            $cloture = $c['ouverture'] + $c['debit'] - $c['credit'];
            $valeurs = [
                'ouverture_debit' => max($c['ouverture'], 0),
                'ouverture_credit' => max(-$c['ouverture'], 0),
                'mouvements_debit' => $c['debit'],
                'mouvements_credit' => $c['credit'],
                'cloture_debit' => max($cloture, 0),
                'cloture_credit' => max(-$cloture, 0),
            ];
            $lignes[] = [
                'compte_id' => $c['compte_id'],
                'code' => $c['code'],
                'label' => $c['label'],
                'classe' => $c['classe'],
                ...array_map(fn (int $v) => Montant::texte($v), $valeurs),
            ];
            $parClasse[$c['classe']] ??= array_fill_keys(array_keys($totaux), 0);
            foreach ($valeurs as $cle => $v) {
                $parClasse[$c['classe']][$cle] += $v;
                $totaux[$cle] += $v;
            }
        }

        ksort($parClasse);
        $filtre = ($filtres['classe'] ?? null) !== null || ($filtres['compte'] ?? '') !== '';

        return [
            'periode' => $periode->toArray(),
            'filtres' => ['classe' => $filtres['classe'] ?? null, 'compte' => $filtres['compte'] ?? null],
            'data' => $lignes,
            'classes' => array_map(fn (int $classe, array $t) => [
                'classe' => $classe,
                'libelle' => PlanComptableMarocain::CLASSES[$classe] ?? 'Classe '.$classe,
                ...array_map(fn (int $v) => Montant::texte($v), $t),
            ], array_keys($parClasse), $parClasse),
            'totaux' => array_map(fn (int $v) => Montant::texte($v), $totaux),
            // Équilibre débit = crédit, colonne par colonne. Sans objet sur une
            // balance filtrée (une classe seule n'a aucune raison d'être équilibrée).
            'equilibre' => $filtre ? null : [
                'ouverture' => $totaux['ouverture_debit'] === $totaux['ouverture_credit'],
                'mouvements' => $totaux['mouvements_debit'] === $totaux['mouvements_credit'],
                'cloture' => $totaux['cloture_debit'] === $totaux['cloture_credit'],
            ],
        ];
    }

    /**
     * Ouverture (débit − crédit avant `du`), débits et crédits de la période,
     * par compte. Les comptes sans ouverture ni mouvement sont absents.
     *
     * Filtres : `classe` (1 à 9), `compte` (préfixe de code), `tiers_id`,
     * `compte_de` / `compte_a` (plage de codes, bornes incluses, préfixes).
     *
     * @return list<array{compte_id: int, code: string, label: string, classe: int, ouverture: int, debit: int, credit: int}>
     */
    public function soldesParCompte(Periode $periode, array $filtres = []): array
    {
        $du = $periode->debut();
        $requete = $this->lignes->requete()
            ->where('e.date_ecriture', '<', $periode->finExclue())
            ->groupBy('el.compte_id', 'c.code', 'c.label', 'c.classe')
            ->selectRaw(
                'el.compte_id, c.code, c.label, c.classe, '
                .'SUM(CASE WHEN e.date_ecriture < ? THEN el.debit - el.credit ELSE 0 END) as ouverture, '
                .'SUM(CASE WHEN e.date_ecriture >= ? THEN el.debit ELSE 0 END) as mvt_debit, '
                .'SUM(CASE WHEN e.date_ecriture >= ? THEN el.credit ELSE 0 END) as mvt_credit',
                [$du, $du, $du],
            )
            ->orderBy('c.code');

        self::filtrer($requete, $filtres);

        $comptes = [];
        foreach ($requete->get() as $r) {
            $ligne = [
                'compte_id' => (int) $r->compte_id,
                'code' => (string) $r->code,
                'label' => (string) $r->label,
                'classe' => (int) $r->classe,
                'ouverture' => Montant::centimes($r->ouverture),
                'debit' => Montant::centimes($r->mvt_debit),
                'credit' => Montant::centimes($r->mvt_credit),
            ];
            if ($ligne['ouverture'] === 0 && $ligne['debit'] === 0 && $ligne['credit'] === 0) {
                continue;
            }
            $comptes[] = $ligne;
        }

        // Tri PHP par code en CHAÎNE : PostgreSQL et SQLite n'ont pas la même
        // collation, et « 28355 » doit suivre « 2835 » partout.
        usort($comptes, fn ($a, $b) => strcmp($a['code'], $b['code']));

        return $comptes;
    }

    /** Filtres communs à la balance et au grand livre. */
    public static function filtrer(Builder $requete, array $filtres): void
    {
        if (($filtres['classe'] ?? null) !== null) {
            $requete->where('c.classe', (int) $filtres['classe']);
        }
        if (($filtres['compte'] ?? '') !== '') {
            $requete->where('c.code', 'like', $filtres['compte'].'%');
        }
        if (($filtres['compte_de'] ?? '') !== '') {
            $requete->where('c.code', '>=', $filtres['compte_de']);
        }
        if (($filtres['compte_a'] ?? '') !== '') {
            // Borne haute inclusive et préfixe : « 4411 » couvre 44110, 44115…
            // SUBSTR plutôt qu'un caractère sentinelle : la collation de
            // PostgreSQL peut ignorer la ponctuation, pas celle des chiffres.
            $requete->whereRaw('SUBSTR(c.code, 1, '.strlen((string) $filtres['compte_a']).') <= ?', [$filtres['compte_a']]);
        }
        if (($filtres['tiers_id'] ?? null) !== null) {
            $requete->where('el.tiers_id', (int) $filtres['tiers_id']);
        }
    }
}
