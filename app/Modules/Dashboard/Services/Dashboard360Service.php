<?php

namespace App\Modules\Dashboard\Services;

use App\Models\User;
use App\Modules\Achats\Models\DocumentAchat;
use App\Modules\Achats\Models\DocumentAchatLigne;
use App\Modules\Catalogue\Models\Produit;
use App\Modules\Catalogue\Services\CoutAchatService;
use App\Modules\Compta\Services\ComptaService;
use App\Modules\Compta\Services\EtatsFinanciersService;
use App\Modules\Stock\Models\MouvementStock;
use App\Modules\Stock\Models\Stock;
use App\Modules\Stock\Services\ReapproService;
use App\Modules\Tiers\Models\Tiers;
use App\Modules\Tresorerie\Services\ChargesRecurrentesService;
use App\Modules\Tresorerie\Services\PositionTresorerieService;
use App\Modules\Tresorerie\Services\PrevisionnelService;
use App\Modules\Ventes\Models\DocumentVente;
use App\Modules\Ventes\Models\DocumentVenteLigne;
use App\Modules\Ventes\Models\Paiement;
use App\Modules\Ventes\Services\FacturesDues;
use Carbon\CarbonImmutable;

/**
 * Le tableau de bord « 360 » : indicateurs sur une PÉRIODE choisie, ventes et
 * encaissements sur 12 mois face à N-1, trésorerie prévisionnelle, « à faire
 * aujourd'hui », meilleurs clients et stock à surveiller.
 *
 * LE CONTRAT DE DashboardService, À LA LETTRE : aucune garde de domaine sur
 * la route ; chaque bloc n'est calculé — et rendu — que si l'utilisateur lit
 * le domaine dont il relève, et `capacites` le dit. Un caissier (stock en
 * lecture, ni ventes ni compta) ne reçoit que le stock à surveiller : pas un
 * zéro à la place du chiffre d'affaires.
 *
 *  - ventes  : CA, série 12 mois, meilleurs clients, devis qui expirent,
 *              commandes à livrer ; la marge brute en plus avec achats (le
 *              coût découle des pièces d'achat) ;
 *  - compta  : résultat, trésorerie, créances, dettes, prévisionnel,
 *              échéances de charges ;
 *  - relances: factures à relancer ;
 *  - stock   : stock à surveiller.
 *
 * Les services existants font les calculs qu'ils savent faire : résultat
 * (EtatsFinanciersService), position et prévisionnel de trésorerie, balance
 * âgée (ComptaService), échéancier des charges, réappro (ReapproService).
 */
class Dashboard360Service
{
    public const PERIODES = ['mois', 'exercice', '12m'];

    public const PERIODE_DEFAUT = 'mois';

    /** Les deux moitiés de la réponse (voir pour()) ; les deux par défaut. */
    public const BLOCS = ['periode', 'fixes'];

    private const STATUTS_EMIS = [DocumentVente::STATUT_VALIDE, DocumentVente::STATUT_PAYE];

    /**
     * Écart en deçà duquel un reliquat n'en est plus un, ÉCRIT dans la requête :
     * lié en paramètre, PDO l'envoie en texte, et SQLite compare alors un
     * nombre (sans affinité) à du texte — toujours plus petit. Aucun reliquat
     * ne serait jamais trouvé.
     */
    private const EPSILON_SQL = '0.0009';

    private const LIMITE = 5;

    public function __construct(
        private readonly EtatsFinanciersService $etats,
        private readonly ComptaService $compta,
        private readonly PositionTresorerieService $tresorerie,
        private readonly PrevisionnelService $previsionnel,
        private readonly ChargesRecurrentesService $charges,
        private readonly ReapproService $reappro,
        private readonly CoutAchatService $couts,
        private readonly FacturesDues $facturesDues,
    ) {}

    /**
     * @param  list<string>  $blocs  `periode` (ce qui dépend de la période : CA,
     *                               marge, résultat, meilleurs clients) et/ou
     *                               `fixes` (le reste : trésorerie, créances,
     *                               dettes, série 12 mois, prévisionnel, à faire,
     *                               stock). Changer de période ne recalcule que
     *                               le premier ; l'écran garde le second en cache.
     * @return array{data: array<string, mixed>, capacites: array<string, bool>}
     */
    public function pour(User $user, string $periode, ?CarbonImmutable $maintenant = null, array $blocs = self::BLOCS): array
    {
        $maintenant ??= CarbonImmutable::now();
        $capacites = [
            'ventes' => $user->hasPermission('ventes'),
            'compta' => $user->hasPermission('compta'),
            'relances' => $user->hasPermission('relances'),
            'stock' => $user->hasPermission('stock'),
            'achats' => $user->hasPermission('achats'),
        ];
        $avecPeriode = in_array('periode', $blocs, true);
        $avecFixes = in_array('fixes', $blocs, true);

        [$du, $au, $duN1, $auN1] = self::bornes($periode, $maintenant);
        $data = [
            'periode' => [
                'cle' => $periode,
                'du' => $du->toDateString(),
                'au' => $au->toDateString(),
                'n1' => ['du' => $duN1->toDateString(), 'au' => $auN1->toDateString()],
            ],
            'genere_a' => $maintenant->toIso8601String(),
        ];
        $indicateurs = [];
        $aFaire = [];

        if ($avecPeriode) {
            $ca = null;

            if ($capacites['ventes']) {
                $ca = $this->caNet($du, $au);
                $caN1 = $this->caNet($duN1, $auN1);
                $indicateurs['ca_ht'] = ['valeur' => $this->montant($ca), 'n1' => $this->montant($caN1), 'evolution_pct' => $this->evolution($ca, $caN1)];
                // Le coût découle des pièces d'achat : la marge exige AUSSI ce droit.
                if ($capacites['achats']) {
                    $indicateurs['marge_brute'] = $this->margeBrute($du, $au);
                }
                $data['top_clients'] = $this->topClients($du, $au);
            }

            if ($capacites['compta']) {
                $resultat = $this->etats->resultatNet($du->toDateString(), $au->toDateString()) / 100;
                $indicateurs['resultat'] = [
                    'valeur' => $this->montant($resultat),
                    // Résultat ÷ chiffre d'affaires de la même période ; pas de
                    // pourcentage sur un CA nul ou que l'utilisateur ne voit pas.
                    'marge_nette_pct' => $ca !== null && abs($ca) > 0.005 ? round($resultat / $ca * 100, 1) : null,
                ];
            }
        }

        if ($avecFixes) {
            if ($capacites['ventes']) {
                $data['serie_12m'] = $this->serie12Mois($maintenant);
                $aFaire['devis_expirant'] = $this->devisExpirant($maintenant);
                $aFaire['commandes_a_livrer'] = $this->commandesALivrer();
            }

            if ($capacites['compta']) {
                $position = $this->tresorerie->position($maintenant->toDateString())['totaux'];
                $indicateurs['tresorerie'] = [
                    'banques' => $position['banques'],
                    'caisses' => $position['caisses'],
                    'total' => $position['general'],
                ];

                $creances = $this->compta->balanceAgee('clients')['totaux'];
                $dettes = $this->compta->balanceAgee('fournisseurs')['totaux'];
                $indicateurs['creances'] = [
                    'total' => $this->montant($creances['total']),
                    // Dues ET échues, au sens de FacturesDues (ni effet actif,
                    // ni avoir) : la définition des relances.
                    'en_retard' => $this->montant($this->facturesEchues($maintenant, false)['reste']),
                ];
                $indicateurs['dettes'] = [
                    'total' => $this->montant($dettes['total']),
                    // Pas la tranche 0-30 j de la balance âgée : elle classe
                    // chaque ligne NON LETTRÉE à sa propre date, si bien qu'un
                    // règlement récent d'une vieille facture y entre en négatif.
                    // Ici : le reste dû des factures fournisseur de moins de
                    // 30 jours, borné au total du grand livre.
                    'moins_30j' => $this->montant(min($this->dettesRecentes($maintenant), max(0.0, (float) $dettes['total']))),
                ];

                $data['previsionnel'] = $this->previsionnel13Semaines();
                $aFaire['echeances_charges'] = $this->echeancesCharges($maintenant);
            }

            if ($capacites['relances']) {
                $aFaire['factures_a_relancer'] = $this->facturesEchues($maintenant, true);
            }

            if ($capacites['stock']) {
                $data['stock_a_surveiller'] = $this->stockASurveiller();
            }

            $data['a_faire'] = $aFaire;
        }

        $data['indicateurs'] = $indicateurs;

        return ['data' => $data, 'capacites' => $capacites];
    }

    /**
     * Les bornes d'une période et de la même période un an plus tôt.
     *  - mois     : le mois civil en cours, face au même mois de N-1 ;
     *  - exercice : du 1er janvier à la fin du mois en cours (l'exercice est
     *               l'année civile, comme la clôture), face à N-1 ;
     *  - 12m      : les douze mois glissants, mois en cours compris.
     *
     * TOUTES S'ARRÊTENT AUJOURD'HUI, et N-1 au même jour un an plus tôt : un
     * mois commencé n'est jamais comparé à un mois N-1 complet. Le 14/12, « ce
     * mois » va du 01/12 au 14/12, face au 01/12 – 14/12 de N-1 ; sans quoi un
     * CA parfaitement régulier afficherait « ▼ 55 % » à mi-mois.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: CarbonImmutable, 3: CarbonImmutable}
     */
    public static function bornes(string $periode, CarbonImmutable $maintenant): array
    {
        $au = $maintenant->startOfDay();
        $du = match ($periode) {
            'exercice' => $maintenant->startOfYear(),
            '12m' => $maintenant->startOfMonth()->subMonthsNoOverflow(11),
            default => $maintenant->startOfMonth(),
        };

        return [$du, $au, $du->subYearNoOverflow(), $au->subYearNoOverflow()];
    }

    /** CA net HT (factures − avoirs émis) : la définition de DashboardService::caNet. */
    private function caNet(CarbonImmutable $du, CarbonImmutable $au): float
    {
        $lignes = DocumentVente::query()
            ->whereIn('type', [DocumentVente::TYPE_FACTURE, DocumentVente::TYPE_AVOIR])
            ->whereIn('statut', self::STATUTS_EMIS)
            ->whereBetween('date_document', [$du->toDateString(), $au->toDateString()])
            ->toBase()
            ->selectRaw('type, SUM(total_ht) AS total')
            ->groupBy('type')
            ->pluck('total', 'type');

        return round((float) ($lignes[DocumentVente::TYPE_FACTURE] ?? 0) - (float) ($lignes[DocumentVente::TYPE_AVOIR] ?? 0), 2);
    }

    /** @return array<string, mixed> */
    private function margeBrute(CarbonImmutable $du, CarbonImmutable $au): array
    {
        $lignes = DocumentVenteLigne::query()
            ->join('documents_vente as dv', 'dv.id', '=', 'document_vente_lignes.document_vente_id')
            ->whereHas('document', fn ($q) => $q
                ->whereIn('type', [DocumentVente::TYPE_FACTURE, DocumentVente::TYPE_AVOIR])
                ->whereIn('statut', self::STATUTS_EMIS)
                ->whereBetween('date_document', [$du->toDateString(), $au->toDateString()]))
            ->toBase()
            ->selectRaw('document_vente_lignes.produit_id, dv.type, SUM(document_vente_lignes.quantite) AS quantite, SUM(document_vente_lignes.montant_ht) AS montant_ht')
            ->groupBy('document_vente_lignes.produit_id', 'dv.type')
            ->get();

        $couts = $this->couts->couts($lignes->pluck('produit_id')->filter()->unique()->all());

        return CoutAchatService::marge($lignes->map(fn ($l) => [
            'produit_id' => $l->produit_id !== null ? (int) $l->produit_id : null,
            'quantite' => (float) $l->quantite * ($l->type === DocumentVente::TYPE_AVOIR ? -1 : 1),
            'montant_ht' => (float) $l->montant_ht * ($l->type === DocumentVente::TYPE_AVOIR ? -1 : 1),
        ]), $couts);
    }

    /**
     * Ventes (HT, factures − avoirs) et encaissements des 12 derniers mois, et
     * les mêmes mois un an plus tôt. Deux requêtes agrégées par jour sur 24
     * mois, regroupées par mois en PHP (portable SQLite / PostgreSQL).
     *
     * @return list<array{mois: string, ca_ht: string, ca_ht_n1: string, encaisse: string, encaisse_n1: string}>
     */
    private function serie12Mois(CarbonImmutable $maintenant): array
    {
        $du = $maintenant->startOfMonth()->subMonthsNoOverflow(11);
        $au = $maintenant->endOfMonth();
        $duN1 = $du->subYearNoOverflow();

        $mois = [];
        for ($m = $du; $m->lessThanOrEqualTo($au); $m = $m->addMonthNoOverflow()) {
            $mois[$m->format('Y-m')] = ['ca' => 0, 'ca_n1' => 0, 'enc' => 0, 'enc_n1' => 0];
        }
        $place = function (string $date, string $cle, int $centimes) use (&$mois) {
            $m = substr($date, 0, 7);
            if (isset($mois[$m])) {
                $mois[$m][$cle] += $centimes;

                return;
            }
            $plusUnAn = CarbonImmutable::parse($m.'-01')->addYear()->format('Y-m');
            if (isset($mois[$plusUnAn])) {
                $mois[$plusUnAn][$cle.'_n1'] += $centimes;
            }
        };

        $ventes = DocumentVente::query()
            ->whereIn('type', [DocumentVente::TYPE_FACTURE, DocumentVente::TYPE_AVOIR])
            ->whereIn('statut', self::STATUTS_EMIS)
            ->whereBetween('date_document', [$duN1->toDateString(), $au->toDateString()])
            ->toBase()
            ->selectRaw('type, date_document, SUM(total_ht) AS total')
            ->groupBy('type', 'date_document')
            ->get();
        foreach ($ventes as $v) {
            $place((string) $v->date_document, 'ca', (int) round((float) $v->total * 100) * ($v->type === DocumentVente::TYPE_AVOIR ? -1 : 1));
        }

        $encaissements = Paiement::query()
            ->whereHas('document', fn ($q) => $q->where('type', DocumentVente::TYPE_FACTURE))
            ->whereBetween('date_paiement', [$duN1->toDateString(), $au->toDateString()])
            ->toBase()
            ->selectRaw('date_paiement, SUM(montant) AS total')
            ->groupBy('date_paiement')
            ->get();
        foreach ($encaissements as $e) {
            $place((string) $e->date_paiement, 'enc', (int) round((float) $e->total * 100));
        }

        $serie = [];
        foreach ($mois as $m => $v) {
            $serie[] = [
                'mois' => $m,
                'ca_ht' => $this->montant($v['ca'] / 100),
                'ca_ht_n1' => $this->montant($v['ca_n1'] / 100),
                'encaisse' => $this->montant($v['enc'] / 100),
                'encaisse_n1' => $this->montant($v['enc_n1'] / 100),
            ];
        }

        return $serie;
    }

    /** @return list<array<string, mixed>> */
    private function topClients(CarbonImmutable $du, CarbonImmutable $au): array
    {
        $lignes = DocumentVente::query()
            ->whereIn('type', [DocumentVente::TYPE_FACTURE, DocumentVente::TYPE_AVOIR])
            ->whereIn('statut', self::STATUTS_EMIS)
            ->whereBetween('date_document', [$du->toDateString(), $au->toDateString()])
            ->toBase()
            ->selectRaw('tiers_id, type, SUM(total_ht) AS total, COUNT(*) AS nb')
            ->groupBy('tiers_id', 'type')
            ->get();

        $parTiers = [];
        foreach ($lignes as $l) {
            $s = $l->type === DocumentVente::TYPE_AVOIR ? -1 : 1;
            $parTiers[(int) $l->tiers_id] = ($parTiers[(int) $l->tiers_id] ?? 0) + (int) round((float) $l->total * 100) * $s;
        }
        arsort($parTiers);
        $parTiers = array_slice($parTiers, 0, self::LIMITE, true);
        $noms = Tiers::withTrashed()->whereIn('id', array_keys($parTiers))->get(['id', 'code', 'name'])->keyBy('id');
        $total = array_sum($parTiers);

        $sortie = [];
        foreach ($parTiers as $id => $c) {
            $sortie[] = [
                'tiers_id' => $id,
                'code' => $noms[$id]->code ?? null,
                'name' => $noms[$id]->name ?? null,
                'ca_ht' => $this->montant($c / 100),
            ];
        }

        return $sortie;
    }

    /**
     * Factures dues et échues, au sens de FacturesDues : ni couvertes par un
     * effet actif, ni éteintes par un avoir — sans quoi « en retard » pouvait
     * dépasser les créances du grand livre. Pour les RELANCES (`$liste`),
     * l'échéance effective est celle de RelanceService (l'échéance, à défaut
     * la date de la pièce) ; pour les CRÉANCES EN RETARD, celle de l'écran de
     * suivi (échéance renseignée et passée). Une requête, et une pour les noms
     * des clients de la liste : jamais `resteAPayer()` facture par facture.
     *
     * @return array{count: int, reste: string, liste?: list<array<string, mixed>>}
     */
    private function facturesEchues(CarbonImmutable $maintenant, bool $pourRelance): array
    {
        $aujourdhui = $maintenant->toDateString();
        $dues = $this->facturesDues->lignes(fn ($q) => $q
            ->when($pourRelance, fn ($w) => $w->where(fn ($x) => $x
                ->where(fn ($y) => $y->whereNotNull('date_echeance')->whereDate('date_echeance', '<', $aujourdhui))
                ->orWhere(fn ($y) => $y->whereNull('date_echeance')->whereDate('date_document', '<', $aujourdhui))))
            ->when(! $pourRelance, fn ($w) => $w->whereNotNull('date_echeance')->whereDate('date_echeance', '<', $aujourdhui)));

        $sortie = ['count' => $dues->count(), 'reste' => $this->montant($dues->sum('reste'))];

        if ($pourRelance) {
            $premieres = $dues
                ->sortBy(fn ($f) => [$f->date_echeance ?? $f->date_document, $f->id])
                ->take(self::LIMITE)
                ->values();
            $tiers = Tiers::withTrashed()->whereIn('id', $premieres->pluck('tiers_id')->unique())->get(['id', 'code', 'name'])->keyBy('id');

            $sortie['liste'] = $premieres->map(fn ($f) => [
                'id' => $f->id,
                'code' => $f->code,
                'tiers' => isset($tiers[$f->tiers_id]) ? ['id' => $f->tiers_id, 'code' => $tiers[$f->tiers_id]->code, 'name' => $tiers[$f->tiers_id]->name] : null,
                'date_echeance' => $f->date_echeance ?? $f->date_document,
                'jours_retard' => (int) CarbonImmutable::parse($f->date_echeance ?? $f->date_document)->diffInDays($maintenant->startOfDay()),
                'reste' => $this->montant($f->reste),
            ])->all();
        }

        return $sortie;
    }

    /**
     * Ce qui reste dû sur les factures fournisseur émises il y a moins de
     * 30 jours (TTC − règlements, jamais négatif) : la définition de « dû au
     * fournisseur » de la fiche tiers, restreinte aux pièces récentes.
     */
    private function dettesRecentes(CarbonImmutable $maintenant): float
    {
        return round(DocumentAchat::query()
            ->where('type', DocumentAchat::TYPE_FACTURE)
            ->whereIn('statut', [DocumentAchat::STATUT_VALIDE, DocumentAchat::STATUT_RECUE_PARTIELLE, DocumentAchat::STATUT_RECUE])
            ->whereDate('date_document', '>', $maintenant->subDays(30)->toDateString())
            ->select(['id', 'total_ttc'])
            ->withSum('paiements', 'montant')
            ->toBase()
            ->get()
            ->sum(fn ($f) => max(0.0, (float) $f->total_ttc - (float) $f->paiements_sum_montant)), 2);
    }

    /** Devis envoyés (validés) dont la validité prend fin dans les 7 jours. */
    private function devisExpirant(CarbonImmutable $maintenant): array
    {
        $base = DocumentVente::query()
            ->where('type', DocumentVente::TYPE_DEVIS)
            ->where('statut', DocumentVente::STATUT_VALIDE)
            ->whereNotNull('date_echeance')
            ->whereBetween('date_echeance', [$maintenant->toDateString(), $maintenant->addDays(7)->toDateString()]);

        $agg = (clone $base)->selectRaw('COUNT(*) AS nb, COALESCE(SUM(total_ttc), 0) AS ttc')->toBase()->first();

        return [
            'count' => (int) $agg->nb,
            'montant_ttc' => $this->montant($agg->ttc),
            'liste' => $base->with('tiers:id,code,name')->orderBy('date_echeance')->orderBy('id')->limit(self::LIMITE)
                ->get(['id', 'code', 'tiers_id', 'date_echeance', 'total_ttc'])
                ->map(fn (DocumentVente $d) => [
                    'id' => $d->id,
                    'code' => $d->code,
                    'tiers' => $d->tiers === null ? null : ['id' => $d->tiers->id, 'name' => $d->tiers->name],
                    'validite' => $d->date_echeance?->format('Y-m-d'),
                    'total_ttc' => $d->total_ttc,
                ])->values()->all(),
        ];
    }

    /**
     * Commandes confirmées avec un reliquat — hors commandes facturées
     * directement, dont le reliquat n'est qu'un artefact (FluxService).
     */
    private function commandesALivrer(): array
    {
        $base = DocumentVente::query()
            ->where('type', DocumentVente::TYPE_COMMANDE)
            ->whereIn('statut', [DocumentVente::STATUT_VALIDE, DocumentVente::STATUT_ACCEPTE])
            ->whereHas('lignes', fn ($q) => $q->whereRaw('quantite - quantite_livree > '.self::EPSILON_SQL))
            ->whereNotIn('id', DocumentVente::query()
                ->select('source_document_id')
                ->where('type', DocumentVente::TYPE_FACTURE)
                ->where('statut', '!=', DocumentVente::STATUT_BROUILLON)
                ->whereNotNull('source_document_id'));

        return [
            'count' => (clone $base)->count(),
            'liste' => $base->with('tiers:id,code,name')->orderBy('date_document')->orderBy('id')->limit(self::LIMITE)
                ->get(['id', 'code', 'tiers_id', 'date_document', 'total_ttc'])
                ->map(fn (DocumentVente $c) => [
                    'id' => $c->id,
                    'code' => $c->code,
                    'tiers' => $c->tiers === null ? null : ['id' => $c->tiers->id, 'name' => $c->tiers->name],
                    'date_document' => $c->date_document?->format('Y-m-d'),
                    'total_ttc' => $c->total_ttc,
                ])->values()->all(),
        ];
    }

    /** Échéances de charges en retard ou dues dans les 7 jours (échéancier de la trésorerie). */
    private function echeancesCharges(CarbonImmutable $maintenant): array
    {
        $echeancier = $this->charges->echeancier([
            'au' => $maintenant->addDays(7)->toDateString(),
            'etat' => ['en_retard', 'a_venir'],
        ]);

        return [
            'count' => count($echeancier['data']),
            'en_retard' => $echeancier['totaux']['en_retard'],
            'a_venir' => $echeancier['totaux']['a_venir'],
            'liste' => array_slice($echeancier['data'], 0, self::LIMITE),
        ];
    }

    /** Les 13 semaines du prévisionnel, réduites à ce qu'un graphique trace. */
    private function previsionnel13Semaines(): array
    {
        $p = $this->previsionnel->previsionnel();

        return [
            'depart' => $p['depart'],
            'seuil_alerte' => $p['parametres']['seuil_alerte'] ?? null,
            'alerte' => $p['alerte'],
            'semaines' => array_map(fn (array $s) => [
                'numero' => $s['numero'],
                'debut' => $s['debut'],
                'fin' => $s['fin'],
                'encaissements' => $s['encaissements']['total'] ?? null,
                'decaissements' => $s['decaissements']['total'] ?? null,
                'solde_fin' => $s['solde_fin'],
            ], $p['semaines']),
        ];
    }

    /**
     * Les articles suivis (seuil saisi, ou vendus dans la fenêtre du réappro)
     * en rupture, sous leur seuil, ou dont la couverture ne tient pas le délai
     * d'approvisionnement plus la sécurité. La population et le calcul sont
     * ceux de l'écran « À réapprovisionner » (StockController::alertes).
     */
    private function stockASurveiller(): array
    {
        $depuis = now()->subDays(ReapproService::FENETRE_JOURS);

        $produits = Produit::query()
            ->where('type', Produit::TYPE_PRODUCT)
            ->where('is_active', true)
            ->where(fn ($q) => $q
                ->whereNotNull('stock_min')
                ->orWhereExists(fn ($sub) => $sub
                    ->selectRaw('1')
                    ->from('mouvements_stock')
                    // Sous-requête brute : corrélée sur l'entreprise, faute de scope.
                    ->whereColumn('mouvements_stock.tenant_id', 'produits.tenant_id')
                    ->whereColumn('mouvements_stock.produit_id', 'produits.id')
                    ->where('mouvements_stock.type', MouvementStock::TYPE_VENTE)
                    ->where('mouvements_stock.created_at', '>=', $depuis)))
            ->addSelect(['stock_quantite' => Stock::query()
                ->selectRaw('COALESCE(SUM(quantite), 0)')
                ->whereColumn('produit_id', 'produits.id'),
            ])
            ->addSelect(['en_commande' => DocumentAchatLigne::query()
                ->selectRaw('COALESCE(SUM(quantite - quantite_recue), 0)')
                ->whereColumn('produit_id', 'produits.id')
                ->whereHas('document', fn ($q) => $q
                    ->where('type', DocumentAchat::TYPE_COMMANDE)
                    ->whereIn('statut', [DocumentAchat::STATUT_VALIDE, DocumentAchat::STATUT_RECUE_PARTIELLE])),
            ])
            ->orderBy('name')
            ->get();

        $calculs = $this->reappro->pour($produits);
        $limite = ReapproService::DELAI_APPRO_JOURS + ReapproService::SECURITE_JOURS;
        $compte = ['ruptures' => 0, 'sous_seuil' => 0, 'couverture_faible' => 0];
        $liste = [];

        foreach ($produits as $p) {
            $q = (float) $p->stock_quantite;
            $c = $calculs[$p->id];
            $motif = match (true) {
                $q <= 0 => 'rupture',
                $p->stock_min !== null && $q <= (float) $p->stock_min => 'sous_seuil',
                $c['couverture_restante'] !== null && $c['couverture_restante'] < $limite => 'couverture_faible',
                default => null,
            };
            if ($motif === null) {
                continue;
            }
            $compte[$motif === 'rupture' ? 'ruptures' : $motif]++;
            $liste[] = [
                'produit_id' => $p->id,
                'code' => $p->code,
                'name' => $p->name,
                'unit' => $p->unit,
                'motif' => $motif,
                'quantite' => number_format($q, 3, '.', ''),
                'stock_min' => $p->stock_min !== null ? number_format((float) $p->stock_min, 3, '.', '') : null,
                'en_commande' => number_format((float) $p->en_commande, 3, '.', ''),
                'couverture_jours' => $c['couverture_restante'],
                'suggestion' => $c['suggestion'] !== null ? number_format($c['suggestion'], 3, '.', '') : null,
                'origine' => $c['origine'],
            ];
        }

        // Le plus urgent d'abord : ruptures, puis la couverture la plus courte.
        $rang = ['rupture' => 0, 'sous_seuil' => 1, 'couverture_faible' => 2];
        usort($liste, fn ($a, $b) => [$rang[$a['motif']], $a['couverture_jours'] ?? -1, $a['name']] <=> [$rang[$b['motif']], $b['couverture_jours'] ?? -1, $b['name']]);

        return $compte + [
            'seuil_couverture_jours' => $limite,
            'liste' => array_slice($liste, 0, 10),
        ];
    }

    private function evolution(float $valeur, float $precedent): ?float
    {
        return abs($precedent) > 0.005 ? round(($valeur - $precedent) / abs($precedent) * 100, 1) : null;
    }

    private function montant(float|int|string|null $valeur): string
    {
        return number_format(round((float) $valeur, 2) + 0.0, 2, '.', '');
    }
}
