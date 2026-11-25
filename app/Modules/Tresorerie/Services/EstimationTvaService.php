<?php

namespace App\Modules\Tresorerie\Services;

use App\Core\Tenancy\TenantScope;
use App\Modules\Compta\Models\ComptaMapping;
use App\Modules\Compta\Models\Compte;
use App\Modules\Compta\Models\Ecriture;
use App\Modules\Compta\Services\ComptaService;
use App\Modules\Tresorerie\Models\OperationTresorerie;
use Illuminate\Support\Carbon;

/**
 * TVA à payer, ESTIMÉE pour le prévisionnel, période par période.
 *
 * L'ÉCHÉANCE : le dernier jour du mois qui suit la période (mois ou
 * trimestre). CGI art. 110 (régimes de la déclaration mensuelle et
 * trimestrielle) et art. 155 (télédéclaration, obligatoire, et télépaiement
 * en même temps) : la déclaration et le paiement se font avant l'expiration
 * du mois suivant — le calendrier de la DGI le dit ainsi pour 2026 : TVA de
 * mars 2026 et du 1er trimestre 2026, à déclarer et payer avant le 1er mai
 * 2026. (Le « avant le 20 » de l'art. 110 ne vaut plus que pour un dépôt
 * papier.)
 *
 * LE MONTANT d'une période : TVA collectée (4455x, crédit − débit) moins TVA
 * déductible (3455x, débit − crédit), lues au grand livre de l'entreprise
 * sur les écritures DATÉES dans la période, hors :
 *   - à-nouveaux (journal AN, de clôture comme de reprise) : un solde
 *     d'ouverture n'est pas l'activité de la période ;
 *   - écritures de RÈGLEMENT de la TVA elle-même : celles qui touchent la TVA
 *     due (4456) ou le crédit de TVA (3456), et celles qui ne portent que des
 *     comptes de TVA et de trésorerie (liquidation 4455 / 3455 / banque payée
 *     directement). Les compter ferait disparaître, dans la période où on la
 *     paie, la TVA qu'on vient de payer.
 * Un montant négatif est un CRÉDIT de TVA : rien à payer, et il s'impute sur
 * les périodes suivantes (CGI art. 103, report du crédit). La chaîne part de
 * la première période regardée à zéro : un crédit plus ancien n'est pas
 * repris (par prudence, la TVA projetée ne peut qu'être surestimée).
 *
 * DÉJÀ PAYÉE : une période est réputée réglée dès qu'un paiement de TVA est
 * daté APRÈS sa fin — une dépense de catégorie « TVA due » (D 4456 / C
 * banque), ou toute écriture qui sort de l'argent d'une banque ou d'une
 * caisse contre un compte de TVA sans autre contrepartie (une OD de
 * règlement saisie à la main) ; jamais celle d'une opération annulée. Le
 * dernier paiement couvre toutes les périodes closes avant lui : on paie
 * d'ordinaire la dernière déclaration, et un retard rattrapé solde le tout.
 *
 * LIMITES, à dire à l'utilisateur (`methode` dans l'API) :
 *   - le grand livre porte la TVA à la date de la FACTURE (régime des
 *     débits). Au régime des encaissements, de droit commun au Maroc (CGI
 *     art. 95), la TVA collectée n'est exigible qu'à l'encaissement, et la
 *     déduction naît du paiement de la facture d'achat (art. 101) :
 *     l'estimation avance alors la TVA des ventes pas encore encaissées et
 *     des achats pas encore payés ;
 *   - la période EN COURS (et les suivantes) ne compte que ce qui est déjà
 *     comptabilisé : les ventes à venir ne sont pas devinées ;
 *   - prorata de déduction, régularisations, retenues à la source : ignorés.
 * Les périodes dont l'échéance est passée depuis plus de 12 mois ne sont pas
 * regardées.
 */
class EstimationTvaService
{
    public const METHODE = 'Estimation : TVA collectée (4455) moins TVA déductible (3455) de chaque période, lues au grand livre à la date des pièces '
        .'(hors écritures de règlement de la TVA), un crédit s\'imputant sur les périodes suivantes. Échéance : dernier jour du mois qui suit la période '
        .'(CGI art. 110 et 155, télédéclaration et télépaiement). Une période est tenue pour réglée dès qu\'un paiement de TVA est daté après sa fin. '
        .'Limites : au régime des encaissements, la TVA réellement due dépend des encaissements et des paiements ; la période en cours ne compte que '
        .'ce qui est déjà comptabilisé.';

    private const MOIS_DE_RETARD = 12;

    public function __construct(
        private SoldesTresorerieService $soldes,
        private ComptaService $compta,
    ) {}

    /**
     * Les périodes dont l'échéance tombe entre 12 mois avant aujourd'hui et
     * la fin de l'horizon, avec ce qu'il reste à payer pour chacune.
     *
     * @return array{periodes: list<array<string, mixed>>, credit_reporte: int, dernier_paiement: ?string}
     */
    public function estimer(string $aujourdhui, string $finHorizon, string $periodicite): array
    {
        $periodes = $this->periodes($aujourdhui, $finHorizon, $periodicite);

        if ($periodes === []) {
            return ['periodes' => [], 'credit_reporte' => 0, 'dernier_paiement' => null];
        }

        $comptes = $this->comptesTva();
        $parJour = $this->tvaParJour($comptes, $periodes[0]['debut'], end($periodes)['fin']);
        $dernierPaiement = $this->dernierPaiement($comptes);
        $credit = 0;

        foreach ($periodes as &$p) {
            $collectee = 0;
            $deductible = 0;

            foreach ($parJour as $jour => [$c, $d]) {
                if ($jour >= $p['debut'] && $jour <= $p['fin']) {
                    $collectee += $c;
                    $deductible += $d;
                }
            }

            $net = $collectee - $deductible;
            $impute = min($credit, max(0, $net));
            $aPayer = max(0, $net - $credit);
            $credit = max(0, $credit - $net);
            $payee = $dernierPaiement !== null && $dernierPaiement > $p['fin'];

            $p += [
                'close' => $p['fin'] < $aujourdhui,
                'collectee' => $collectee,
                'deductible' => $deductible,
                'net' => $net,
                'credit_impute' => $impute,
                'a_payer' => $aPayer,
                'payee' => $payee,
                'en_retard' => ! $payee && $aPayer > 0 && $p['echeance'] < $aujourdhui,
            ];
        }
        unset($p);

        return ['periodes' => $periodes, 'credit_reporte' => $credit, 'dernier_paiement' => $dernierPaiement];
    }

    /**
     * @return list<array{periode: string, debut: string, fin: string, echeance: string}>
     */
    private function periodes(string $aujourdhui, string $finHorizon, string $periodicite): array
    {
        $pas = $periodicite === 'trimestrielle' ? 3 : 1;
        $plusTot = Carbon::parse($aujourdhui)->subMonthsNoOverflow(self::MOIS_DE_RETARD)->toDateString();
        // Deux mois de plus que les retards regardés : l'échéance d'une
        // période tombe au plus deux mois après son début (trimestre).
        $debut = Carbon::parse($aujourdhui)->subMonthsNoOverflow(self::MOIS_DE_RETARD + $pas + 1)->startOfMonth();
        $debut->month(intdiv($debut->month - 1, $pas) * $pas + 1);
        $periodes = [];

        while (true) {
            $fin = $debut->copy()->addMonthsNoOverflow($pas - 1)->endOfMonth();
            $echeance = $fin->copy()->addDay()->endOfMonth()->toDateString();

            if ($echeance > $finHorizon) {
                return $periodes;
            }

            if ($echeance >= $plusTot) {
                $periodes[] = [
                    'periode' => $pas === 3 ? $debut->year.'-T'.intdiv($debut->month + 2, 3) : $debut->format('Y-m'),
                    'debut' => $debut->toDateString(),
                    'fin' => $fin->toDateString(),
                    'echeance' => $echeance,
                ];
            }

            $debut->addMonthsNoOverflow($pas);
        }
    }

    /**
     * Les comptes de TVA de l'entreprise : collectée (4455x et le compte
     * mappé « TVA facturée »), déductible (3455x et « TVA récupérable »),
     * règlement (4456x TVA due, 3456x crédit de TVA).
     *
     * @return array{collectee: list<int>, deductible: list<int>, reglement: list<int>, due: list<int>, tous: list<int>}
     */
    private function comptesTva(): array
    {
        $this->compta->initialiserPlanComptable();
        $mappings = ComptaMapping::whereIn('cle', ['tva_facturee', 'tva_recuperable'])->pluck('compte_id', 'cle');
        $comptes = Compte::query()
            ->where(fn ($q) => $q->whereLike('code', '4455%')->orWhereLike('code', '3455%')->orWhereLike('code', '4456%')->orWhereLike('code', '3456%'))
            ->get(['id', 'code']);
        $prefixe = fn (string $p) => $comptes->filter(fn (Compte $c) => str_starts_with($c->code, $p))->pluck('id')->map(fn ($id) => (int) $id)->all();

        $collectee = array_values(array_unique([...$prefixe('4455'), ...($mappings->has('tva_facturee') ? [(int) $mappings['tva_facturee']] : [])]));
        $deductible = array_values(array_unique([...$prefixe('3455'), ...($mappings->has('tva_recuperable') ? [(int) $mappings['tva_recuperable']] : [])]));
        $due = $prefixe('4456');
        $reglement = [...$due, ...$prefixe('3456')];

        return [
            'collectee' => $collectee,
            'deductible' => $deductible,
            'reglement' => $reglement,
            'due' => $due,
            'tous' => array_values(array_unique([...$collectee, ...$deductible, ...$reglement])),
        ];
    }

    /**
     * Collectée et déductible PAR JOUR, en centimes, sur [du, au] : une seule
     * requête, redistribuée par période en PHP (grouper par mois demanderait
     * strftime sur SQLite et to_char sur PostgreSQL).
     *
     * @return array<string, array{0: int, 1: int}>
     */
    private function tvaParJour(array $comptes, string $du, string $au): array
    {
        $collectee = $comptes['collectee'] ?: [0];
        $deductible = $comptes['deductible'] ?: [0];
        $tous = $comptes['tous'] ?: [0];
        $marques = fn (array $ids) => implode(', ', array_fill(0, count($ids), '?'));
        $entreprise = TenantScope::currentTenantId();
        $parJour = [];

        $this->soldes->lignes()
            ->whereIn('el.compte_id', [...$collectee, ...$deductible])
            ->where('e.journal', '<>', Ecriture::JOURNAL_A_NOUVEAUX)
            ->whereDate('e.date_ecriture', '>=', $du)
            ->whereDate('e.date_ecriture', '<=', $au)
            // Ni TVA due, ni crédit de TVA dans l'écriture…
            ->when($comptes['reglement'] !== [], fn ($q) => $q->whereNotExists(fn ($r) => $r->selectRaw('1')
                ->from('ecriture_lignes as r')
                ->whereColumn('r.ecriture_id', 'el.ecriture_id')
                ->whereIn('r.compte_id', $comptes['reglement'])))
            // … et au moins une ligne qui n'est ni de la TVA ni de la
            // trésorerie : la vente, l'achat, la charge qui porte la taxe.
            ->whereExists(fn ($b) => $b->selectRaw('1')
                ->from('ecriture_lignes as b')
                ->join('comptes as bc', 'bc.id', '=', 'b.compte_id')
                ->whereColumn('b.ecriture_id', 'el.ecriture_id')
                ->where('bc.tenant_id', $entreprise)
                ->where('bc.classe', '<>', 5)
                ->whereNotIn('b.compte_id', $tous))
            ->groupBy('e.date_ecriture')
            ->selectRaw(
                'e.date_ecriture as jour, '
                ."SUM(CASE WHEN el.compte_id IN ({$marques($collectee)}) THEN el.credit - el.debit ELSE 0 END) as collectee, "
                ."SUM(CASE WHEN el.compte_id IN ({$marques($deductible)}) THEN el.debit - el.credit ELSE 0 END) as deductible",
                [...$collectee, ...$deductible],
            )
            ->get()
            ->each(function ($ligne) use (&$parJour) {
                $parJour[substr((string) $ligne->jour, 0, 10)] = [
                    (int) round((float) $ligne->collectee * 100),
                    (int) round((float) $ligne->deductible * 100),
                ];
            });

        return $parJour;
    }

    /**
     * Date du dernier paiement de TVA : une écriture qui DÉBITE la TVA due
     * (4456) ou la TVA collectée et CRÉDITE une banque ou une caisse, sans
     * autre contrepartie, hors opérations annulées.
     */
    private function dernierPaiement(array $comptes): ?string
    {
        $payables = [...$comptes['due'], ...$comptes['collectee']];

        if ($payables === []) {
            return null;
        }

        $entreprise = TenantScope::currentTenantId();

        $date = $this->soldes->lignes()
            ->whereIn('el.compte_id', $payables)
            ->where('el.debit', '>', 0)
            ->where('e.journal', '<>', Ecriture::JOURNAL_A_NOUVEAUX)
            ->whereExists(fn ($t) => $t->selectRaw('1')
                ->from('ecriture_lignes as t')
                ->join('comptes as tc', 'tc.id', '=', 't.compte_id')
                ->whereColumn('t.ecriture_id', 'el.ecriture_id')
                ->where('tc.tenant_id', $entreprise)
                ->where('tc.classe', 5)
                ->where('t.credit', '>', 0))
            ->whereNotExists(fn ($b) => $b->selectRaw('1')
                ->from('ecriture_lignes as b')
                ->join('comptes as bc', 'bc.id', '=', 'b.compte_id')
                ->whereColumn('b.ecriture_id', 'el.ecriture_id')
                ->where('bc.tenant_id', $entreprise)
                ->where('bc.classe', '<>', 5)
                ->whereNotIn('b.compte_id', $comptes['tous'] ?: [0]))
            ->whereNotExists(fn ($o) => $o->selectRaw('1')
                ->from('operations_tresorerie as o')
                ->whereColumn('o.id', 'e.operation_tresorerie_id')
                ->where('o.tenant_id', $entreprise)
                ->where('o.statut', OperationTresorerie::STATUT_ANNULEE))
            ->max('e.date_ecriture');

        return $date === null ? null : substr((string) $date, 0, 10);
    }
}
