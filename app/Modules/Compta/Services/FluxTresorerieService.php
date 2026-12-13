<?php

namespace App\Modules\Compta\Services;

use App\Modules\Compta\Models\Ecriture;
use App\Modules\Compta\Rapports\LignesComptables;
use App\Modules\Compta\Rapports\Montant;
use App\Modules\Compta\Rapports\Periode;
use App\Modules\Tresorerie\Services\ComptesTresorerieService;
use App\Modules\Tresorerie\Services\SoldesTresorerieService;
use Illuminate\Database\Query\Builder;

/**
 * Flux de trésorerie RÉELS, mois par mois, lus au grand livre.
 *
 * Périmètre : les comptes des fiches de trésorerie (banques et caisses, sous-
 * comptes compris) — exactement ceux dont la position de trésorerie fait le
 * total. Le solde de début et de fin de chaque mois est donc celui de la
 * position à la même date (contrôle rendu dans la réponse).
 *
 * Ventilation : une écriture qui touche la trésorerie est équilibrée, donc la
 * variation de trésorerie qu'elle porte est EXACTEMENT la somme (crédit −
 * débit) de ses autres lignes. Chaque contrepartie est classée d'après son
 * compte (client, fournisseur, charge, TVA, salaires, financement…) : aucun
 * prorata, aucun reste. Un virement entre deux trésoreries n'a pas de
 * contrepartie hors trésorerie : il est neutre, compté à part.
 */
class FluxTresorerieService
{
    public const CATEGORIES = [
        'clients' => 'Clients',
        'cheques_effets' => 'Chèques et effets remis à l\'encaissement',
        'produits' => 'Autres produits (classe 7)',
        'fournisseurs' => 'Fournisseurs',
        'charges' => 'Charges (classe 6)',
        'salaires' => 'Salaires et charges sociales',
        'tva' => 'TVA',
        'impots' => 'Impôts et taxes (hors TVA)',
        'financement' => 'Financement (capital, emprunts, associés)',
        'investissements' => 'Investissements (immobilisations)',
        'a_nouveaux' => 'Reprise de soldes (à-nouveaux)',
        'autres' => 'Autres mouvements',
    ];

    public function __construct(
        private ComptaService $compta,
        private LignesComptables $lignes,
        private ComptesTresorerieService $comptesTresorerie,
        private SoldesTresorerieService $soldes,
    ) {}

    /** @return array<string, mixed> */
    public function flux(Periode $periode): array
    {
        $this->compta->initialiserPlanComptable();

        $tresoreries = $this->comptesTresorerie->liste();
        $ids = $tresoreries->pluck('compte_id')->map(fn ($id) => (int) $id)->unique()->values()->all();

        $mois = $periode->mois();
        $vide = fn () => ['encaissements' => [], 'decaissements' => [], 'virements_internes' => 0, 'charges' => []];
        $parMois = array_fill_keys($mois, null);
        foreach ($mois as $m) {
            $parMois[$m] = $vide();
        }
        $libellesCharges = [];

        if ($ids !== []) {
            $lignes = $this->lignesDesEcrituresDeTresorerie($periode, $ids);

            // Regroupe par écriture : contreparties et mouvements de trésorerie.
            $ecritures = [];
            foreach ($lignes as $l) {
                $id = (int) $l->ecriture_id;
                $ecritures[$id] ??= [
                    'mois' => substr(LignesComptables::jour($l->date_ecriture), 0, 7),
                    'journal' => (string) $l->journal,
                    'tresorerie_debit' => 0,
                    'tresorerie_credit' => 0,
                    'contreparties' => [],
                ];
                $debit = Montant::centimes($l->total_debit);
                $credit = Montant::centimes($l->total_credit);
                if (in_array((int) $l->compte_id, $ids, true)) {
                    $ecritures[$id]['tresorerie_debit'] += $debit;
                    $ecritures[$id]['tresorerie_credit'] += $credit;
                } else {
                    $ecritures[$id]['contreparties'][] = ['code' => (string) $l->code, 'label' => (string) $l->label, 'montant' => $credit - $debit];
                }
            }

            foreach ($ecritures as $e) {
                $m = $e['mois'];
                if (! isset($parMois[$m])) {
                    continue;
                }
                foreach ($e['contreparties'] as $cp) {
                    if ($cp['montant'] === 0) {
                        continue;
                    }
                    $categorie = $e['journal'] === Ecriture::JOURNAL_A_NOUVEAUX ? 'a_nouveaux' : self::categorie($cp['code']);
                    $sens = $cp['montant'] > 0 ? 'encaissements' : 'decaissements';
                    $parMois[$m][$sens][$categorie] = ($parMois[$m][$sens][$categorie] ?? 0) + abs($cp['montant']);
                    if ($categorie === 'charges') {
                        // Détail par compte de charge, net (une ristourne réduit la charge).
                        $parMois[$m]['charges'][$cp['code']] = ($parMois[$m]['charges'][$cp['code']] ?? 0) - $cp['montant'];
                        $libellesCharges[$cp['code']] = $cp['label'];
                    }
                }
                // Ce qui entre ET sort de la trésorerie dans la même écriture :
                // virement interne, neutre (les frais éventuels sont, eux,
                // une contrepartie et sont déjà comptés).
                $parMois[$m]['virements_internes'] += min($e['tresorerie_debit'], $e['tresorerie_credit']);
            }
        }

        // Soldes : position de trésorerie à la veille du premier mois, puis
        // chaînés ; la fin de période est recoupée avec la position du jour.
        $veille = $periode->du->subDay()->format('Y-m-d');
        $soldeDebut = $ids === [] ? 0 : Montant::centimes(array_sum($this->soldes->soldes($ids, $veille)));
        $soldeFinPosition = $ids === [] ? 0 : Montant::centimes(array_sum($this->soldes->soldes($ids, $periode->fin())));

        $sortieMois = [];
        $solde = $soldeDebut;
        $totaux = ['encaissements' => [], 'decaissements' => [], 'virements_internes' => 0];
        $chargesTotal = [];
        foreach ($parMois as $m => $donnees) {
            $enc = array_sum($donnees['encaissements']);
            $dec = array_sum($donnees['decaissements']);
            $debut = $solde;
            $solde += $enc - $dec;
            $sortieMois[] = [
                'mois' => $m,
                'libelle' => Periode::nomDuMois($m),
                'solde_debut' => Montant::texte($debut),
                'encaissements' => $this->parCategorie($donnees['encaissements']),
                'decaissements' => $this->parCategorie($donnees['decaissements']),
                'total_encaissements' => Montant::texte($enc),
                'total_decaissements' => Montant::texte($dec),
                'flux_net' => Montant::texte($enc - $dec),
                'virements_internes' => Montant::texte($donnees['virements_internes']),
                'solde_fin' => Montant::texte($solde),
            ];
            foreach (['encaissements', 'decaissements'] as $sens) {
                foreach ($donnees[$sens] as $cat => $v) {
                    $totaux[$sens][$cat] = ($totaux[$sens][$cat] ?? 0) + $v;
                }
            }
            $totaux['virements_internes'] += $donnees['virements_internes'];
            foreach ($donnees['charges'] as $code => $v) {
                $chargesTotal[$code]['total'] = ($chargesTotal[$code]['total'] ?? 0) + $v;
                $chargesTotal[$code]['mois'][$m] = $v;
            }
        }
        ksort($chargesTotal, SORT_STRING);

        $enc = array_sum($totaux['encaissements']);
        $dec = array_sum($totaux['decaissements']);

        return [
            'periode' => $periode->toArray(),
            'comptes' => $tresoreries->map(fn ($t) => [
                'id' => $t->id,
                'type' => $t->type,
                'libelle' => $t->libelle,
                'compte' => ['id' => (int) $t->compte_id, 'code' => $t->compte?->code, 'label' => $t->compte?->label],
            ])->values()->all(),
            'categories' => array_map(fn (string $cle, string $libelle) => ['cle' => $cle, 'libelle' => $libelle], array_keys(self::CATEGORIES), self::CATEGORIES),
            'mois' => $sortieMois,
            'totaux' => [
                'solde_debut' => Montant::texte($soldeDebut),
                'encaissements' => $this->parCategorie($totaux['encaissements']),
                'decaissements' => $this->parCategorie($totaux['decaissements']),
                'total_encaissements' => Montant::texte($enc),
                'total_decaissements' => Montant::texte($dec),
                'flux_net' => Montant::texte($enc - $dec),
                'virements_internes' => Montant::texte($totaux['virements_internes']),
                'solde_fin' => Montant::texte($solde),
            ],
            'detail_charges' => array_map(fn (string $code, array $d) => [
                'code' => $code,
                'label' => $libellesCharges[$code] ?? '',
                'total' => Montant::texte($d['total']),
                'mois' => array_map(fn (int $v) => Montant::texte($v), $d['mois']),
            ], array_keys($chargesTotal), $chargesTotal),
            'controle' => [
                'solde_fin_position' => Montant::texte($soldeFinPosition),
                'coherent' => $soldeFinPosition === $solde,
            ],
        ];
    }

    /**
     * Lignes (agrégées par écriture et compte) des écritures de la période qui
     * touchent au moins une trésorerie. À-nouveaux de clôture écartés : ce
     * sont des reports, pas des flux.
     */
    private function lignesDesEcrituresDeTresorerie(Periode $periode, array $ids): iterable
    {
        $du = $periode->debut();
        $fin = $periode->finExclue();
        $entreprise = $this->lignes->entreprise();

        return $this->lignes->requete()
            ->where('e.date_ecriture', '>=', $du)
            ->where('e.date_ecriture', '<', $fin)
            ->whereIn('el.ecriture_id', fn (Builder $q) => $q
                ->from('ecriture_lignes as tl')
                ->join('ecritures as te', 'te.id', '=', 'tl.ecriture_id')
                ->where('te.tenant_id', $entreprise)
                ->whereIn('tl.compte_id', $ids)
                ->where('te.date_ecriture', '>=', $du)
                ->where('te.date_ecriture', '<', $fin)
                ->select('tl.ecriture_id'))
            ->groupBy('el.ecriture_id', 'e.date_ecriture', 'e.journal', 'el.compte_id', 'c.code', 'c.label')
            ->selectRaw('el.ecriture_id, e.date_ecriture, e.journal, el.compte_id, c.code, c.label, SUM(el.debit) as total_debit, SUM(el.credit) as total_credit')
            ->get();
    }

    /** Catégorie de flux d'une contrepartie, d'après son compte (CGNC). */
    public static function categorie(string $code): string
    {
        $commence = fn (string ...$prefixes) => array_filter($prefixes, fn ($p) => str_starts_with($code, $p)) !== [];

        return match (true) {
            $commence('342', '4421') => 'clients',
            $commence('441', '3411') => 'fournisseurs',
            $commence('617', '443', '444', '44525', '3431') => 'salaires',
            $commence('3455', '3456', '4455', '4456') => 'tva',
            $commence('445', '3453', '616') => 'impots',
            $commence('6') => 'charges',
            $commence('7') => 'produits',
            $commence('1', '446') => 'financement',
            // 4481 seul : 4488 « Autres créanciers divers » n'est pas un investissement.
            $commence('2', '4481') => 'investissements',
            $commence('5') => 'cheques_effets',
            default => 'autres',
        };
    }

    /** @param array<string, int> $montants */
    private function parCategorie(array $montants): array
    {
        $sortie = [];
        foreach (array_keys(self::CATEGORIES) as $cle) {
            if (($montants[$cle] ?? 0) !== 0) {
                $sortie[$cle] = Montant::texte($montants[$cle]);
            }
        }

        return $sortie;
    }
}
