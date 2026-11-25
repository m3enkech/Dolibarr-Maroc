<?php

namespace App\Modules\Tresorerie\Services;

use App\Modules\Compta\Models\BankStatement;
use App\Modules\Compta\Models\ComptaMapping;
use App\Modules\Compta\Models\Compte;
use App\Modules\Tresorerie\Models\CompteTresorerie;
use Illuminate\Support\Carbon;

/**
 * Position de trésorerie à une date : le solde de chaque banque et caisse,
 * ce qui reste à rapprocher, et les totaux.
 *
 * Tout le reste de la classe 5 est rendu À CÔTÉ (`hors_comptes`), jamais
 * mêlé aux totaux : 5111 « Chèques à encaisser » (chèques reçus pas encore
 * remis, et chèques émis sans banque choisie avant le 24/11/2026, décomposés)
 * et tout compte de trésorerie du plan qui n'a pas de fiche.
 * `total_classe_5` permet alors de retrouver le net de trésorerie du bilan.
 */
class PositionTresorerieService
{
    private const EPSILON = 0.005;

    public function __construct(
        private ComptesTresorerieService $comptes,
        private SoldesTresorerieService $soldes,
    ) {}

    /** @return array<string, mixed> */
    public function position(string $au): array
    {
        $tresoreries = $this->comptes->liste();
        $defauts = $this->comptes->defauts();

        // Un seul passage pour toute la classe 5 : les trésoreries et ce qui
        // est hors fiche. Le compte d'une trésorerie est normalement en
        // classe 5, mais un mapping peut avoir été posé ailleurs.
        $classe5 = Compte::where('classe', 5)->get(['id', 'code', 'label'])->keyBy('id');
        $idsTresorerie = $tresoreries->pluck('compte_id')->map(fn ($id) => (int) $id)->all();
        $ids = array_values(array_unique([...$classe5->keys()->all(), ...$idsTresorerie]));

        $soldes = $this->soldes->soldes($ids, $au);
        $lignes = $this->lignesDePosition($tresoreries->all(), $au, $soldes, $defauts);

        $totaux = ['banque' => 0.0, 'caisse' => 0.0];
        $decouverts = 0;
        $montantDecouverts = 0.0;

        foreach ($lignes as $ligne) {
            $totaux[$ligne['type']] += (float) $ligne['solde'];

            if ($ligne['decouvert']) {
                $decouverts++;
                $montantDecouverts += (float) $ligne['solde'];
            }
        }

        $chequesId = (int) ComptaMapping::where('cle', 'cheques')->value('compte_id');
        $horsComptes = [];

        foreach ($classe5 as $id => $compte) {
            if (in_array($id, $idsTresorerie, true)) {
                continue;
            }

            $estTransit = $id === $chequesId;

            // Le compte de transit des chèques est toujours montré, même à
            // zéro : « aucun chèque en attente » est une information.
            if (! $estTransit && abs($soldes[$id]) < self::EPSILON) {
                continue;
            }

            $ligne = [
                'compte' => ['id' => $compte->id, 'code' => $compte->code, 'label' => $compte->label],
                'nature' => $estTransit ? 'cheques_a_encaisser' : 'autre',
                'solde' => SoldesTresorerieService::montant($soldes[$id]),
            ];

            // Le transit porte aussi les chèques ÉMIS sans banque choisie : son
            // solde net n'est pas « des chèques reçus ». Décomposé, chacun
            // sous son vrai nom (voir SoldesTresorerieService::transitCheques).
            if ($estTransit) {
                $transit = $this->soldes->transitCheques($id, $au);
                $ligne['cheques'] = [
                    'recus' => SoldesTresorerieService::montant($transit['recus']),
                    'emis' => SoldesTresorerieService::montant($transit['emis']),
                ];
            }

            $horsComptes[] = $ligne;
        }

        $totalClasse5 = array_sum(array_intersect_key($soldes, $classe5->all()));

        return [
            'au' => $au,
            'comptes' => $lignes,
            'totaux' => [
                'banques' => SoldesTresorerieService::montant($totaux['banque']),
                'caisses' => SoldesTresorerieService::montant($totaux['caisse']),
                'general' => SoldesTresorerieService::montant($totaux['banque'] + $totaux['caisse']),
                'decouverts' => $decouverts,
                'montant_decouverts' => SoldesTresorerieService::montant($montantDecouverts),
            ],
            'hors_comptes' => $horsComptes,
            'total_classe_5' => SoldesTresorerieService::montant($totalClasse5),
        ];
    }

    /** Position d'un seul compte (en-tête de sa page de détail). */
    public function pourCompte(CompteTresorerie $tresorerie, string $au): array
    {
        $tresorerie->loadMissing('compte:id,code,label,classe');
        $soldes = $this->soldes->soldes([(int) $tresorerie->compte_id], $au);

        return $this->lignesDePosition([$tresorerie], $au, $soldes, $this->comptes->defauts(), tous: true)[0];
    }

    /**
     * Une ligne par trésorerie active — et par trésorerie DÉSACTIVÉE dont le
     * solde n'est pas nul : la taire fausserait les totaux, l'argent n'ayant
     * pas disparu avec la fiche.
     *
     * @param  list<CompteTresorerie>  $tresoreries
     * @param  array<int, float>  $soldes
     * @return list<array<string, mixed>>
     */
    private function lignesDePosition(array $tresoreries, string $au, array $soldes, array $defauts, bool $tous = false): array
    {
        $retenues = array_values(array_filter(
            $tresoreries,
            fn (CompteTresorerie $t) => $tous || $t->actif || abs($soldes[(int) $t->compte_id] ?? 0.0) >= self::EPSILON,
        ));

        $ids = array_map(fn (CompteTresorerie $t) => (int) $t->compte_id, $retenues);
        $ilYA30Jours = Carbon::parse($au)->subDays(30)->toDateString();
        $soldes30 = $this->soldes->soldes($ids, $ilYA30Jours);
        $nonPointees = $this->soldes->lignesNonPointees($ids, $au);
        $releves = $this->derniersReleves($ids);

        return array_map(function (CompteTresorerie $t) use ($soldes, $soldes30, $nonPointees, $releves, $defauts) {
            $compteId = (int) $t->compte_id;
            $solde = $soldes[$compteId] ?? 0.0;
            $negatif = $solde <= -self::EPSILON;

            return [
                'id' => $t->id,
                'type' => $t->type,
                'libelle' => $t->libelle,
                'etablissement' => $t->etablissement,
                'actif' => $t->actif,
                'est_defaut' => $defauts[$t->type] === $compteId,
                'compte' => ['id' => $compteId, 'code' => $t->compte?->code, 'label' => $t->compte?->label],
                'solde' => SoldesTresorerieService::montant($solde),
                // Solde créditeur : découvert pour une banque ; pour une caisse,
                // c'est une anomalie de saisie (on ne sort pas plus d'espèces
                // qu'on n'en a).
                'decouvert' => $negatif,
                'alerte' => $negatif ? ($t->estBanque() ? 'decouvert' : 'caisse_negative') : null,
                'solde_il_y_a_30_jours' => SoldesTresorerieService::montant($soldes30[$compteId] ?? 0.0),
                'variation_30_jours' => SoldesTresorerieService::montant($solde - ($soldes30[$compteId] ?? 0.0)),
                'lignes_non_pointees' => $nonPointees[$compteId] ?? 0,
                'dernier_releve' => $releves[$compteId] ?? null,
            ];
        }, $retenues);
    }

    /**
     * Dernier relevé importé de chaque compte (par date de fin, puis le plus
     * récent importé). Tri fait en PHP : PostgreSQL range les dates nulles en
     * tête d'un tri décroissant, SQLite en queue.
     *
     * @param  list<int>  $compteIds
     * @return array<int, array<string, mixed>>
     */
    private function derniersReleves(array $compteIds): array
    {
        if ($compteIds === []) {
            return [];
        }

        return BankStatement::whereIn('compte_id', $compteIds)
            ->withCount([
                'lignes',
                'lignes as lignes_rapprochees_count' => fn ($q) => $q->whereNotNull('ecriture_ligne_id'),
            ])
            ->get()
            ->sortByDesc(fn (BankStatement $r) => sprintf('%s-%010d', $r->date_fin?->toDateString() ?? '0000-00-00', $r->id))
            ->unique('compte_id')
            ->mapWithKeys(fn (BankStatement $r) => [(int) $r->compte_id => [
                'id' => $r->id,
                'libelle' => $r->libelle,
                'date' => $r->date_fin?->toDateString(),
                'solde' => SoldesTresorerieService::montant((float) $r->solde_final),
                'lignes' => (int) $r->lignes_count,
                'lignes_rapprochees' => (int) $r->lignes_rapprochees_count,
                'complet' => (int) $r->lignes_count === (int) $r->lignes_rapprochees_count,
            ]])
            ->all();
    }
}
