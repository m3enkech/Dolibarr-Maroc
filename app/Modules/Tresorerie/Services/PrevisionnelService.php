<?php

namespace App\Modules\Tresorerie\Services;

use App\Core\Tenancy\TenantScope;
use App\Modules\Achats\Models\DocumentAchat;
use App\Modules\Achats\Models\PaiementFournisseur;
use App\Modules\Compta\Models\ComptaMapping;
use App\Modules\Compta\Models\Ecriture;
use App\Modules\Effets\Models\Effet;
use App\Modules\Tiers\Models\Tiers;
use App\Modules\Tresorerie\EcheancierCharges;
use App\Modules\Tresorerie\Models\ChargeRecurrente;
use App\Modules\Tresorerie\Models\OperationTresorerie;
use App\Modules\Ventes\Models\DocumentVente;
use App\Modules\Ventes\Models\Paiement;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Prévisionnel de trésorerie sur 13 semaines (du lundi au dimanche, la
 * semaine 1 contient aujourd'hui), plus une colonne « au-delà » pour
 * information.
 *
 * LE DÉPART : la trésorerie disponible du jour, banques et caisses — le
 * total général de la position (lot 1), transit des chèques (5111) à part.
 *
 * LES ENCAISSEMENTS PRÉVUS :
 *   - clients : le RESTE de chaque facture client validée, jamais son TTC —
 *     TTC moins ses règlements (DocumentVente::resteAPayer, ici en une
 *     requête), moins la part passée sur un EFFET actif (voir plus bas),
 *     moins les AVOIRS à valoir du client (voir plus bas) ; à sa date
 *     d'échéance, sinon à sa date + le délai de paiement du tiers, sinon à
 *     sa date. Plus le SOLDE D'OUVERTURE d'un client repris sans facture
 *     (fiche du tiers), pour ce qu'il en reste dû : échu depuis sa date ;
 *   - effets : les effets à recevoir en portefeuille, à leur échéance ;
 *   - cheques : les chèques REÇUS qui attendent en 5111 leur remise, en
 *     semaine 1 (ils sont dans la main : il n'y a qu'à les déposer) — un
 *     chèque POST-DATÉ, à sa date ;
 *   - recurrentes : les échéances des recettes récurrentes (ni payées, ni
 *     ignorées, ni suspendues) ;
 *   - comptabilise : les écritures DÉJÀ passées sur une banque ou une caisse
 *     mais datées après aujourd'hui (une dépense saisie d'avance, une
 *     échéance de charge payée à une date future) — sans elles, l'argent
 *     d'une échéance payée d'avance ne sortirait nulle part.
 * LES DÉCAISSEMENTS PRÉVUS, de même : fournisseurs (factures d'achat
 * validées, même règle de reste et de date ; solde d'ouverture d'un
 * fournisseur repris sans facture, échu), effets à payer en portefeuille,
 * chèques ÉMIS encore en 5111 (avant le 24/11/2026, semaine 1 : ils peuvent
 * être débités à tout moment), charges récurrentes, TVA estimée
 * (EstimationTvaService), comptabilise.
 *
 * AUCUN DOUBLE COMPTE :
 *   - une facture tirée en EFFET ne reçoit aucun règlement (EffetService
 *     transfère la créance sur 3425/4415 et lettre la facture), son reste à
 *     payer reste donc entier : la part couverte par un effet actif
 *     (portefeuille, encaissé, payé) en est déduite — l'argent est compté
 *     une fois, par l'effet en portefeuille, puis par la banque une fois
 *     l'effet encaissé. Un effet IMPAYÉ rend la créance à la facture : elle
 *     compte de nouveau. C'est la règle des relances et des messages
 *     (PreparationMessage) ;
 *   - un chèque reçu en règlement d'une facture en réduit le reste ; il est
 *     compté une fois, dans « cheques » — et, remis par un bordereau daté
 *     d'avance, une fois aussi : par l'écriture de la remise, à sa date
 *     (voir cheques()) ;
 *   - un AVOIR client ne réduit pas le reste de sa facture (aucun lien de
 *     règlement entre eux) : ce qui reste à valoir de chaque avoir validé
 *     s'impute d'abord sur la facture dont il est issu, puis sur les autres
 *     factures ouvertes du client — celles À ÉCHOIR d'abord, de la plus
 *     proche échéance à la plus lointaine, les échues ensuite : imputé sur
 *     une créance en retard (exclue du solde par défaut), l'avoir que le
 *     client déduira de son prochain règlement ne réduirait plus rien de ce
 *     qu'on attend. L'excédent — le client est créditeur — n'est pas projeté
 *     (on ne sait pas s'il sera remboursé ou déduit d'une vente future) :
 *     il est montré dans `informations` ;
 *   - un solde d'ouverture n'est compté que pour ce que ses factures
 *     n'expliquent pas (soldesOuverture()) ;
 *   - une facture fournisseur et la charge récurrente qui la représente
 *     (un loyer FACTURÉ, enregistré aussi comme charge) ne se distinguent
 *     pas automatiquement : les deux seraient projetées. À l'utilisateur de
 *     ne suivre ce loyer que d'une manière, ou d'ignorer l'échéance quand la
 *     facture arrive.
 *
 * PRUDENCE : les créances en RETARD (factures clients, effets à recevoir et
 * recettes récurrentes dont l'échéance est passée) sont montrées à part
 * (`en_retard`) et EXCLUES du solde projeté par défaut — un retard de
 * paiement ne dit pas quand l'argent viendra ; `retards_clients=inclure` les
 * met en semaine 1. Les dettes en retard (fournisseurs, effets à payer,
 * charges récurrentes, TVA) tombent TOUJOURS en semaine 1.
 *
 * LE DÉTAIL d'une case (detail()) recalcule les mêmes lignes et les filtre :
 * il retombe par construction sur le total de la case.
 *
 * Performance : une requête agrégée par source, aucune par pièce ni par
 * semaine — le nombre de requêtes ne dépend pas du volume (testé).
 */
class PrevisionnelService
{
    public const SEMAINES = 13;

    public const RUBRIQUES = [
        'encaissements' => ['clients', 'effets', 'cheques', 'recurrentes', 'comptabilise'],
        'decaissements' => ['fournisseurs', 'effets', 'cheques', 'charges', 'tva', 'comptabilise'],
    ];

    /** Rubriques dont un retard est une CRÉANCE : exclue du solde par défaut. */
    private const CREANCES = ['clients', 'effets', 'recurrentes'];

    private const CLE_ALERTE = 'tresorerie.previsionnel.alerte.';

    /** La génération des données de l'entreprise : changée à chaque invalidation. */
    private const CLE_GENERATION = 'tresorerie.previsionnel.generation.';

    private const EN_RETARD = 'en_retard';

    private const AU_DELA = 'au_dela';

    public function __construct(
        private ComptesTresorerieService $comptes,
        private SoldesTresorerieService $soldes,
        private RemisesChequesService $remises,
        private ChargesRecurrentesService $charges,
        private EstimationTvaService $tva,
        private ParametresTresorerieService $parametres,
    ) {}

    /**
     * Les 13 semaines, du lundi au dimanche, la première contenant le jour.
     *
     * @return list<array{numero: int, debut: string, fin: string}>
     */
    public static function semaines(string $aujourdhui): array
    {
        $lundi = Carbon::parse($aujourdhui)->startOfWeek(Carbon::MONDAY);
        $semaines = [];

        for ($i = 0; $i < self::SEMAINES; $i++) {
            $debut = $lundi->copy()->addWeeks($i);
            $semaines[] = ['numero' => $i + 1, 'debut' => $debut->toDateString(), 'fin' => $debut->copy()->addDays(6)->toDateString()];
        }

        return $semaines;
    }

    /** @return array<string, mixed> */
    public function previsionnel(bool $inclureRetardsClients = false): array
    {
        $calcul = $this->calculer($inclureRetardsClients);
        $semaines = $calcul['semaines'];
        $cases = $this->cases($calcul['lignes'], $semaines, $inclureRetardsClients);
        $solde = $calcul['depart']['centimes'];
        $seuil = (int) round($calcul['parametres']['seuil_alerte'] * 100);
        $alerte = null;
        $sortie = [];

        foreach ($semaines as $i => $semaine) {
            $encaissements = $this->rubriques('encaissements', $cases[$i] ?? []);
            $decaissements = $this->rubriques('decaissements', $cases[$i] ?? []);
            $debut = $solde;
            $solde += $encaissements['total'] - $decaissements['total'];

            if ($alerte === null && $solde < $seuil) {
                $alerte = $semaine + ['solde_fin' => $solde, 'seuil' => $seuil];
            }

            $sortie[] = $semaine + [
                'solde_debut' => self::montant($debut),
                'encaissements' => array_map(self::montant(...), $encaissements),
                'decaissements' => array_map(self::montant(...), $decaissements),
                'solde_fin' => self::montant($solde),
            ];
        }

        $auDela = $cases[self::AU_DELA] ?? [];

        return [
            'aujourdhui' => $calcul['aujourdhui'],
            'parametres' => ParametresTresorerieService::presenter($calcul['parametres']) + [
                'retards_clients' => $inclureRetardsClients ? 'inclure' : 'exclure',
            ],
            'depart' => [
                'date' => $calcul['aujourdhui'],
                'banques' => self::montant($calcul['depart']['banques']),
                'caisses' => self::montant($calcul['depart']['caisses']),
                'solde' => self::montant($calcul['depart']['centimes']),
            ],
            'semaines' => $sortie,
            'au_dela' => [
                'debut' => Carbon::parse(end($semaines)['fin'])->addDay()->toDateString(),
                // Pour information, hors solde : les pièces échues plus tard.
                // Charges récurrentes et TVA n'y sont pas projetées (sans fin).
                'encaissements' => array_map(self::montant(...), $this->rubriques('encaissements', $auDela)),
                'decaissements' => array_map(self::montant(...), $this->rubriques('decaissements', $auDela)),
            ],
            'en_retard' => $this->retards($calcul['lignes'], $inclureRetardsClients),
            'alerte' => $alerte === null ? null : [
                'semaine' => $alerte['numero'],
                'debut' => $alerte['debut'],
                'fin' => $alerte['fin'],
                'solde_fin' => self::montant($alerte['solde_fin']),
                'seuil' => self::montant($alerte['seuil']),
            ],
            'tva' => $calcul['tva'],
            'informations' => $calcul['informations'],
        ];
    }

    /**
     * Les lignes d'une case : `semaine` = le lundi d'une des 13 semaines,
     * « en_retard » (tout ce qui est échu, inclus ou non) ou « au_dela » ;
     * `rubrique` = « encaissements.clients », « decaissements.tva »…
     *
     * @return array<string, mixed>
     */
    public function detail(string $semaine, string $rubrique, bool $inclureRetardsClients = false): array
    {
        [$sens, $nom] = array_pad(explode('.', $rubrique, 2), 2, null);

        if (! isset(self::RUBRIQUES[$sens]) || ! in_array($nom, self::RUBRIQUES[$sens], true)) {
            throw ValidationException::withMessages(['rubrique' => 'Rubrique inconnue : '.implode(', ', $this->toutesLesRubriques()).'.']);
        }

        $calcul = $this->calculer($inclureRetardsClients);
        $index = match (true) {
            $semaine === self::EN_RETARD, $semaine === self::AU_DELA => $semaine,
            default => array_search($semaine, array_column($calcul['semaines'], 'debut'), true),
        };

        if ($index === false) {
            throw ValidationException::withMessages(['semaine' => 'Indiquez le lundi d\'une des 13 semaines du prévisionnel, « en_retard » ou « au_dela ».']);
        }

        $lignes = array_values(array_filter($calcul['lignes'], fn (array $l) => $l['sens'] === $sens && $l['rubrique'] === $nom
            && ($index === self::EN_RETARD ? $l['en_retard'] : $this->place($l, $calcul['semaines'], $inclureRetardsClients) === $index)));
        usort($lignes, fn (array $a, array $b) => [$a['echeance'] ?? '', $a['ligne']['code'] ?? ''] <=> [$b['echeance'] ?? '', $b['ligne']['code'] ?? '']);

        return [
            'semaine' => is_int($index) ? $calcul['semaines'][$index] : $index,
            'rubrique' => $rubrique,
            'total' => self::montant(array_sum(array_column($lignes, 'centimes'))),
            'lignes' => array_map(fn (array $l) => $l['ligne'] + [
                'echeance_origine' => $l['echeance'],
                'date_prevue' => $this->datePrevue($l, $calcul['aujourdhui']),
                'en_retard' => $l['en_retard'],
                'montant' => self::montant($l['centimes']),
            ], $lignes),
        ];
    }

    /**
     * L'alerte de découvert pour le tableau de bord, gardée 10 minutes par
     * entreprise : le prévisionnel lit une dizaine de sources, on ne le
     * refait pas à chaque affichage. Une écriture, une charge, une échéance
     * ignorée ou un paramètre changés l'effacent (TresorerieServiceProvider)
     * ; le reste (une date d'échéance modifiée…) attend l'expiration.
     *
     * L'alerte est rangée avec la GÉNÉRATION lue avant son calcul, et ne
     * resert que si la génération n'a pas changé depuis. Effacer la clé ne
     * suffisait pas : un calcul commencé avant une écriture (une quarantaine
     * de requêtes, chacune son propre instantané) se terminait après
     * l'effacement et rangeait pour dix minutes l'état d'avant — un
     * découvert créé par ce paiement restait absent du tableau de bord.
     *
     * @return array{semaine: int, debut: string, solde: string, seuil: string}|null
     */
    public function alerteDuTableauDeBord(): ?array
    {
        $entreprise = TenantScope::currentTenantId();
        $aujourdhui = now()->toDateString();
        // Lue AVANT le calcul : une écriture validée pendant qu'il tourne la
        // change, et ce qu'il range sous l'ancienne n'est plus jamais relu.
        $generation = Cache::get(self::CLE_GENERATION.$entreprise);
        $garde = Cache::get(self::CLE_ALERTE.$entreprise);

        // Un autre jour, ce sont d'autres semaines.
        if (is_array($garde) && ($garde['jour'] ?? null) === $aujourdhui && ($garde['generation'] ?? null) === $generation) {
            return $garde['alerte'];
        }

        $alerte = $this->previsionnel()['alerte'];
        $alerte = $alerte === null ? null : [
            'semaine' => $alerte['semaine'],
            'debut' => $alerte['debut'],
            'solde' => $alerte['solde_fin'],
            'seuil' => $alerte['seuil'],
        ];
        Cache::put(self::CLE_ALERTE.$entreprise, ['jour' => $aujourdhui, 'generation' => $generation, 'alerte' => $alerte], now()->addMinutes(10));

        return $alerte;
    }

    /**
     * Périme l'alerte gardée en changeant la génération, APRÈS la validation
     * de la transaction en cours : changée avant, un tableau de bord affiché
     * entre-temps la recalculerait sur l'état d'avant sous la nouvelle
     * génération. Une valeur au hasard plutôt qu'un compteur : il suffit
     * qu'elle diffère de celle qu'un calcul en cours a lue, et le magasin
     * `database` n'incrémente pas une clé absente.
     */
    public static function oublierAlerte(?int $entreprise): void
    {
        if ($entreprise === null) {
            return;
        }

        DB::afterCommit(fn () => Cache::forever(self::CLE_GENERATION.$entreprise, Str::random(20)));
    }

    /* ------------------------------------------------------------------ */
    /* Les lignes : une par pièce, échéance ou écriture prévue */
    /* ------------------------------------------------------------------ */

    /** @return array<string, mixed> */
    private function calculer(bool $inclureRetardsClients): array
    {
        $aujourdhui = now()->toDateString();
        $semaines = self::semaines($aujourdhui);
        $finHorizon = end($semaines)['fin'];
        $parametres = $this->parametres->lire();
        $tresoreries = $this->comptes->liste();
        $ids = $tresoreries->pluck('compte_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $soldes = $this->soldes->soldes($ids, $aujourdhui);
        $depart = ['banques' => 0, 'caisses' => 0];

        foreach ($tresoreries->unique('compte_id') as $t) {
            $depart[$t->estBanque() ? 'banques' : 'caisses'] += (int) round(($soldes[(int) $t->compte_id] ?? 0.0) * 100);
        }

        // Les comptes mappés, en une requête : transit des chèques (5111) et
        // collectifs des soldes d'ouverture.
        $mappings = ComptaMapping::whereIn('cle', ['cheques', 'clients', 'fournisseurs'])->pluck('compte_id', 'cle')->map(fn ($id) => (int) $id)->all();
        [$clients, $avoirs] = $this->facturesClients($aujourdhui);
        $fournisseurs = $this->facturesFournisseurs($aujourdhui);
        $tva = $parametres['tva_previsionnel']
            ? $this->tva->estimer($aujourdhui, $finHorizon, $parametres['tva_periodicite'])
            : null;

        $lignes = [
            ...$clients,
            ...$fournisseurs,
            ...$this->soldesOuverture([...$clients, ...$fournisseurs], $mappings, $aujourdhui),
            ...$this->effets($aujourdhui),
            ...$this->cheques($aujourdhui, $mappings['cheques'] ?? null),
            ...$this->echeancesRecurrentes($aujourdhui, $finHorizon),
            ...$this->lignesTva($tva, $aujourdhui),
            ...$this->ecrituresFutures($ids, $aujourdhui),
        ];

        return [
            'aujourdhui' => $aujourdhui,
            'semaines' => $semaines,
            'parametres' => $parametres,
            'depart' => $depart + ['centimes' => $depart['banques'] + $depart['caisses']],
            'lignes' => $lignes,
            'tva' => $this->presenterTva($tva, $parametres),
            'informations' => [
                'avoirs_non_imputes' => ['montant' => self::montant($avoirs['centimes']), 'nombre' => $avoirs['nombre']],
                'retards_charges_depuis' => Carbon::parse($aujourdhui)->subMonthsNoOverflow(ChargesRecurrentesService::MOIS_DE_RETARD)->toDateString(),
            ],
        ];
    }

    /**
     * Factures clients ouvertes, reste après règlements, effets et avoirs.
     *
     * @return array{0: list<array<string, mixed>>, 1: array{centimes: int, nombre: int}}
     */
    private function facturesClients(string $aujourdhui): array
    {
        $factures = DocumentVente::query()
            ->where('type', DocumentVente::TYPE_FACTURE)
            ->where('statut', DocumentVente::STATUT_VALIDE)
            ->select(['id', 'code', 'tiers_id', 'date_document', 'date_echeance', 'total_ttc'])
            ->selectSub(Paiement::query()->selectRaw('COALESCE(SUM(montant), 0)')->whereColumn('paiements.document_vente_id', 'documents_vente.id'), 'regle')
            ->selectSub($this->sommeEffets(Effet::TYPE_RECEVOIR, 'document_vente_id', 'documents_vente'), 'sous_effets')
            ->with(['tiers' => fn ($q) => $q->withTrashed()->select('id', 'code', 'name', 'delai_paiement_jours')])
            ->get();

        $avoirs = DocumentVente::query()
            ->where('type', DocumentVente::TYPE_AVOIR)
            ->where('statut', DocumentVente::STATUT_VALIDE)
            ->select(['id', 'code', 'tiers_id', 'source_document_id', 'date_document', 'total_ttc'])
            ->selectSub(Paiement::query()->selectRaw('COALESCE(SUM(montant), 0)')->whereColumn('paiements.document_vente_id', 'documents_vente.id'), 'regle')
            ->orderBy('date_document')
            ->orderBy('id')
            ->get();

        $pieces = [];

        foreach ($factures as $f) {
            $ttc = self::centimes($f->total_ttc);
            $regle = self::centimes($f->regle);
            $effets = self::centimes($f->sous_effets);
            $reste = $ttc - $regle - $effets;

            if ($reste > 0) {
                $pieces[$f->id] = ['facture' => $f, 'ttc' => $ttc, 'regle' => $regle, 'effets' => $effets, 'reste' => $reste, 'avoirs' => 0, 'echeance' => $this->echeance($f)];
            }
        }

        // Les avoirs à valoir s'imputent sur la facture d'origine, puis sur
        // les autres factures du client : à échoir d'abord, par échéance, les
        // échues ensuite (voir la classe).
        $parClient = collect($pieces)
            ->sortBy(fn (array $p) => [$p['echeance'] < $aujourdhui ? 1 : 0, $p['echeance'], $p['facture']->id])
            ->groupBy(fn (array $p) => (int) $p['facture']->tiers_id);
        $nonImputes = ['centimes' => 0, 'nombre' => 0];

        foreach ($avoirs as $avoir) {
            $dispo = self::centimes($avoir->total_ttc) - self::centimes($avoir->regle);

            if ($dispo <= 0) {
                continue;
            }

            $cibles = $parClient->get((int) $avoir->tiers_id, collect())->pluck('facture.id')->all();

            if (isset($pieces[$avoir->source_document_id]) && (int) $pieces[$avoir->source_document_id]['facture']->tiers_id === (int) $avoir->tiers_id) {
                $cibles = [$avoir->source_document_id, ...array_diff($cibles, [$avoir->source_document_id])];
            }

            foreach ($cibles as $id) {
                $pris = min($dispo, $pieces[$id]['reste']);
                $pieces[$id]['reste'] -= $pris;
                $pieces[$id]['avoirs'] += $pris;
                $dispo -= $pris;

                if ($dispo === 0) {
                    break;
                }
            }

            if ($dispo > 0) {
                $nonImputes['centimes'] += $dispo;
                $nonImputes['nombre']++;
            }
        }

        $lignes = [];

        foreach ($pieces as $p) {
            if ($p['reste'] <= 0) {
                continue;
            }

            $f = $p['facture'];
            $lignes[] = $this->ligne('encaissements', 'clients', $p['echeance'], $p['reste'], $aujourdhui, [
                'type' => 'facture_vente',
                'id' => $f->id,
                'code' => $f->code,
                'libelle' => "Facture {$f->code}",
                'tiers' => self::tiers($f->tiers),
                'calcul' => [
                    'total_ttc' => self::montant($p['ttc']),
                    'regle' => self::montant($p['regle']),
                    'effets' => self::montant($p['effets']),
                    'avoirs_imputes' => self::montant($p['avoirs']),
                ],
                'lien' => ['type' => 'vente', 'id' => $f->id],
            ]);
        }

        return [$lignes, $nonImputes];
    }

    /** @return list<array<string, mixed>> */
    private function facturesFournisseurs(string $aujourdhui): array
    {
        $factures = DocumentAchat::query()
            ->where('type', DocumentAchat::TYPE_FACTURE)
            ->where('statut', DocumentAchat::STATUT_VALIDE)
            ->select(['id', 'code', 'ref_fournisseur', 'tiers_id', 'date_document', 'date_echeance', 'total_ttc'])
            ->selectSub(PaiementFournisseur::query()->selectRaw('COALESCE(SUM(montant), 0)')->whereColumn('paiements_fournisseur.document_achat_id', 'documents_achat.id'), 'regle')
            ->selectSub($this->sommeEffets(Effet::TYPE_PAYER, 'document_achat_id', 'documents_achat'), 'sous_effets')
            ->with(['tiers' => fn ($q) => $q->withTrashed()->select('id', 'code', 'name', 'delai_paiement_jours')])
            ->get();

        $lignes = [];

        foreach ($factures as $f) {
            $ttc = self::centimes($f->total_ttc);
            $regle = self::centimes($f->regle);
            $effets = self::centimes($f->sous_effets);
            $reste = $ttc - $regle - $effets;

            if ($reste <= 0) {
                continue;
            }

            $lignes[] = $this->ligne('decaissements', 'fournisseurs', $this->echeance($f), $reste, $aujourdhui, [
                'type' => 'facture_achat',
                'id' => $f->id,
                'code' => $f->code,
                'libelle' => 'Facture fournisseur '.$f->code.($f->ref_fournisseur ? " / {$f->ref_fournisseur}" : ''),
                'tiers' => self::tiers($f->tiers),
                'calcul' => [
                    'total_ttc' => self::montant($ttc),
                    'regle' => self::montant($regle),
                    'effets' => self::montant($effets),
                    'avoirs_imputes' => self::montant(0),
                ],
                'lien' => ['type' => 'achat', 'id' => $f->id],
            ]);
        }

        return $lignes;
    }

    /**
     * Soldes d'ouverture des tiers (SoldeOuvertureService, saisis depuis la
     * fiche « façon Zoho ») : une dette fournisseur ou une créance client
     * reprise SANS PIÈCE — aucune facture ne la porte, les deux sources
     * ci-dessus ne la voient pas, et 50 000 dus à un fournisseur manquaient
     * au prévisionnel comme à l'alerte.
     *
     * Ce qui en reste dû se lit au grand livre, comme l'encours
     * (EncoursService) : le solde non lettré du tiers sur son collectif, hors
     * à-nouveaux, MOINS ce que ses factures ouvertes projettent déjà,
     * BORNÉ par le montant d'ouverture — un règlement passé par une OD le
     * réduit, une facture ouverte ne le gonfle pas. Seuls se projettent la
     * créance d'un client (au débit) et la dette envers un fournisseur (au
     * crédit) ; l'inverse — avance versée, client créditeur — sera déduit
     * d'une pièce future, comme l'excédent d'un avoir.
     *
     * Sans échéance connue, il est ÉCHU depuis sa date : une dette en
     * semaine 1, une créance en retard (exclue du solde par défaut).
     *
     * Deux requêtes, la seconde seulement s'il existe des ouvertures ; toutes
     * deux filtrées par l'entreprise (lignes(), et la jointure des tiers).
     *
     * @param  list<array<string, mixed>>  $projetees  lignes des factures clients et fournisseurs
     * @param  array<string, int>  $collectifs  clé de mapping → compte
     * @return list<array<string, mixed>>
     */
    private function soldesOuverture(array $projetees, array $collectifs, string $aujourdhui): array
    {
        $comptes = array_values(array_intersect_key($collectifs, ['clients' => true, 'fournisseurs' => true]));

        if ($comptes === []) {
            return [];
        }

        $ouvertures = $this->soldes->lignes()
            ->join('tiers as t', fn ($j) => $j->on('t.id', '=', 'el.tiers_id')->on('t.tenant_id', '=', 'e.tenant_id'))
            ->whereNotNull('e.solde_ouverture_tiers_id')
            ->whereColumn('el.tiers_id', 'e.solde_ouverture_tiers_id')
            ->whereIn('el.compte_id', $comptes)
            ->get(['e.id', 'e.numero', 'e.date_ecriture', 'el.tiers_id', 'el.compte_id', 'el.debit', 'el.credit', 't.code as tiers_code', 't.name as tiers_nom']);

        if ($ouvertures->isEmpty()) {
            return [];
        }

        $soldes = [];
        $this->soldes->lignes()
            ->whereIn('el.tiers_id', $ouvertures->pluck('tiers_id')->map(fn ($id) => (int) $id)->unique()->values()->all())
            ->whereIn('el.compte_id', $comptes)
            ->whereNull('el.lettrage')
            ->where('e.journal', '<>', Ecriture::JOURNAL_A_NOUVEAUX)
            ->groupBy('el.tiers_id', 'el.compte_id')
            ->selectRaw('el.tiers_id, el.compte_id, SUM(el.debit) - SUM(el.credit) as solde')
            ->get()
            ->each(function ($l) use (&$soldes) {
                $soldes[(int) $l->tiers_id.'|'.(int) $l->compte_id] = self::centimes($l->solde);
            });

        // Ce que les factures ouvertes de chaque tiers projettent déjà.
        $parFactures = [];

        foreach ($projetees as $l) {
            if ($l['ligne']['tiers'] !== null) {
                $cle = $l['rubrique'].'|'.$l['ligne']['tiers']['id'];
                $parFactures[$cle] = ($parFactures[$cle] ?? 0) + $l['centimes'];
            }
        }

        $lignes = [];

        foreach ($ouvertures as $o) {
            $client = (int) $o->compte_id === ($collectifs['clients'] ?? null);
            $rubrique = $client ? 'clients' : 'fournisseurs';
            $ouverture = self::centimes($client ? $o->debit : $o->credit);
            // Le solde du tiers dans le sens de l'ouverture : ce qu'il doit
            // (client), ce qu'on lui doit (fournisseur).
            $solde = ($client ? 1 : -1) * ($soldes[(int) $o->tiers_id.'|'.(int) $o->compte_id] ?? 0);
            $reste = min($ouverture, $solde - ($parFactures[$rubrique.'|'.(int) $o->tiers_id] ?? 0));

            if ($ouverture <= 0 || $reste <= 0) {
                continue;
            }

            $lignes[] = $this->ligne($client ? 'encaissements' : 'decaissements', $rubrique, substr((string) $o->date_ecriture, 0, 10), $reste, $aujourdhui, [
                'type' => 'solde_ouverture',
                'id' => (int) $o->id,
                'code' => $o->numero,
                'libelle' => "Solde d'ouverture de {$o->tiers_nom}, repris sans facture ("
                    .SoldesTresorerieService::lisible($ouverture / 100).($reste < $ouverture ? ', dont '.SoldesTresorerieService::lisible($reste / 100).' encore dus' : '').')',
                'tiers' => ['id' => (int) $o->tiers_id, 'code' => $o->tiers_code, 'name' => $o->tiers_nom],
                'lien' => ['type' => 'tiers', 'id' => (int) $o->tiers_id],
            ]);
        }

        return $lignes;
    }

    /** @return list<array<string, mixed>> */
    private function effets(string $aujourdhui): array
    {
        $effets = Effet::query()
            ->where('statut', Effet::STATUT_PORTEFEUILLE)
            ->with([
                'tiers' => fn ($q) => $q->withTrashed()->select('id', 'code', 'name'),
                'documentVente' => fn ($q) => $q->withTrashed()->select('id', 'code'),
                'documentAchat' => fn ($q) => $q->withTrashed()->select('id', 'code'),
            ])
            ->get();

        return $effets->map(function (Effet $e) use ($aujourdhui) {
            $recevoir = $e->isRecevoir();
            $facture = $recevoir ? $e->documentVente?->code : $e->documentAchat?->code;

            return $this->ligne($recevoir ? 'encaissements' : 'decaissements', 'effets', $e->date_echeance->format('Y-m-d'), self::centimes($e->montant), $aujourdhui, [
                'type' => $recevoir ? 'effet_a_recevoir' : 'effet_a_payer',
                'id' => $e->id,
                'code' => $e->code,
                'libelle' => ($recevoir ? 'Effet à recevoir ' : 'Effet à payer ').$e->code.($facture ? " (facture {$facture})" : ''),
                'tiers' => self::tiers($e->tiers),
                'lien' => ['type' => 'effet', 'id' => $e->id],
            ]);
        })->all();
    }

    /**
     * Chèques reçus qui attendent leur remise, et chèques émis encore en 5111.
     * Le total reçu est le transit au grand livre (ce que 5111 porte en
     * chèques reçus) ; la liste des chèques en attente le détaille, plus une
     * ligne d'ajustement quand les deux diffèrent (solde historique non
     * rattaché, ou chèques déjà sortis de 5111 hors bordereau).
     *
     * LUS SANS BORNE DE DATE, liste ET transit, pour que chaque chèque
     * compte une fois et une seule :
     *   - un chèque POST-DATÉ (règlement ou recette datés d'après
     *     aujourd'hui, l'usage courant au Maroc) attend lui aussi en 5111 :
     *     il compte à sa date. Lus à aujourd'hui, ni la liste ni le transit
     *     ne le voyaient, et sa facture était déjà « payée » : il ne comptait
     *     nulle part ;
     *   - une REMISE DATÉE D'AVANCE a sorti ses chèques de la liste, et son
     *     crédit 5111 les sort du transit : ils ne comptent que par
     *     l'écriture de la remise sur la banque (« comptabilise »), à sa date.
     *     Lu à aujourd'hui, le transit les gardait : comptés en semaine 1 par
     *     l'ajustement, puis une seconde fois à la remise ;
     *   - de même, le débit d'un chèque ÉMIS constaté d'avance (OD datée
     *     D 5111 / C banque) n'est compté que par l'écriture sur la banque.
     *
     * @return list<array<string, mixed>>
     */
    private function cheques(string $aujourdhui, ?int $transit): array
    {
        $aRemettre = $this->remises->aRemettre();
        $lignes = [];
        $pieces = 0;

        foreach ($aRemettre['data'] as $c) {
            $montant = self::centimes($c['montant']);
            $pieces += $montant;
            // Dans la main : à déposer dès cette semaine ; post-daté : à sa date.
            $lignes[] = $this->ligne('encaissements', 'cheques', $c['date'] > $aujourdhui ? $c['date'] : null, $montant, $aujourdhui, [
                'type' => 'cheque_recu',
                'id' => $c['paiement_id'] ?? $c['recette_id'],
                'code' => $c['reference'],
                'libelle' => 'Chèque '.($c['reference'] ? "n° {$c['reference']}" : 'sans numéro').' reçu le '.Carbon::parse($c['date'])->format('d/m/Y')
                    .($c['piece'] !== null ? " — {$c['piece']['code']}" : ''),
                'tiers' => $c['tiers'],
                'lien' => $c['piece'] === null ? null : ['type' => $c['piece']['type'], 'id' => $c['piece']['id']],
            ]);
        }

        $recus = max(0, self::centimes($aRemettre['totaux']['transit_recus']));

        if ($recus !== $pieces) {
            $lignes[] = $this->ligne('encaissements', 'cheques', null, $recus - $pieces, $aujourdhui, [
                'type' => 'transit_5111',
                'id' => null,
                'code' => null,
                'libelle' => $recus > $pieces
                    ? 'Chèques reçus en 5111 qu\'aucune pièce ne désigne (reprise, écritures manuelles)'
                    : 'Chèques listés que 5111 ne porte plus (remis par une écriture manuelle)',
                'tiers' => null,
                'lien' => null,
            ]);
        }

        $emis = $transit === null ? 0 : max(0, (int) round($this->soldes->transitCheques($transit, '9999-12-31')['emis'] * 100));

        if ($emis > 0) {
            $lignes[] = $this->ligne('decaissements', 'cheques', null, $emis, $aujourdhui, [
                'type' => 'cheques_emis_5111',
                'id' => null,
                'code' => null,
                'libelle' => 'Chèques émis encore en 5111 (avant le 24/11/2026), pas encore débités par la banque',
                'tiers' => null,
                'lien' => null,
            ]);
        }

        return $lignes;
    }

    /**
     * Échéances ni payées ni ignorées des charges et recettes récurrentes,
     * des 12 derniers mois (retards) à la fin de la 13e semaine.
     *
     * @return list<array<string, mixed>>
     */
    private function echeancesRecurrentes(string $aujourdhui, string $finHorizon): array
    {
        $charges = ChargeRecurrente::query()->with(['tiers' => fn ($q) => $q->withTrashed()->select('id', 'code', 'name')])->get();
        $lignes = [];

        foreach ($this->charges->echeancesDe($charges, '0000-01-01', $finHorizon, $aujourdhui) as $e) {
            if (! in_array($e['etat'], ['en_retard', 'a_venir'], true)) {
                continue;
            }

            /** @var ChargeRecurrente $charge */
            $charge = $e['charge'];
            $depense = $charge->type === OperationTresorerie::TYPE_DEPENSE;
            $lignes[] = $this->ligne($depense ? 'decaissements' : 'encaissements', $depense ? 'charges' : 'recurrentes', $e['date'], $e['centimes'], $aujourdhui, [
                'type' => 'echeance_charge',
                'id' => $charge->id,
                'code' => $e['periode'],
                'libelle' => $charge->libelle.' — '.EcheancierCharges::libelle($charge->periodicite, $e['periode']),
                'tiers' => self::tiers($charge->tiers),
                'lien' => ['type' => 'charge', 'id' => $charge->id, 'periode' => $e['periode']],
            ]);
        }

        return $lignes;
    }

    /** @return list<array<string, mixed>> */
    private function lignesTva(?array $tva, string $aujourdhui): array
    {
        if ($tva === null) {
            return [];
        }

        $lignes = [];

        foreach ($tva['periodes'] as $p) {
            if ($p['payee'] || $p['a_payer'] <= 0) {
                continue;
            }

            // En retard (échéance passée, rien de payé depuis la fin de la
            // période) : une dette, en semaine 1.
            $lignes[] = $this->ligne('decaissements', 'tva', $p['echeance'], $p['a_payer'], $aujourdhui, [
                'type' => 'tva',
                'id' => null,
                'code' => $p['periode'],
                'libelle' => 'TVA estimée — '.$this->libellePeriodeTva($p['periode']),
                'tiers' => null,
                'estimation' => true,
                'lien' => null,
            ]);
        }

        return $lignes;
    }

    /**
     * Écritures déjà passées sur les banques et caisses, datées après
     * aujourd'hui : leur net sur l'ensemble des comptes (un virement interne
     * pèse 0), hors opérations annulées (l'origine et sa contre-passation
     * tombent le même jour et s'annulent).
     *
     * @param  list<int>  $compteIds
     * @return list<array<string, mixed>>
     */
    private function ecrituresFutures(array $compteIds, string $aujourdhui): array
    {
        if ($compteIds === []) {
            return [];
        }

        $entreprise = TenantScope::currentTenantId();

        return $this->soldes->lignes()
            ->whereIn('el.compte_id', $compteIds)
            ->whereDate('e.date_ecriture', '>', $aujourdhui)
            ->whereNotExists(fn ($o) => $o->selectRaw('1')
                ->from('operations_tresorerie as o')
                ->whereColumn('o.id', 'e.operation_tresorerie_id')
                ->where('o.tenant_id', $entreprise)
                ->where('o.statut', OperationTresorerie::STATUT_ANNULEE))
            ->groupBy('e.id', 'e.date_ecriture', 'e.numero', 'e.libelle', 'e.operation_tresorerie_id')
            ->havingRaw('SUM(el.debit) - SUM(el.credit) <> 0')
            ->selectRaw('e.id, e.date_ecriture, e.numero, e.libelle, e.operation_tresorerie_id, SUM(el.debit) - SUM(el.credit) as net')
            ->get()
            ->map(function ($e) use ($aujourdhui) {
                $net = (int) round((float) $e->net * 100);

                return $this->ligne($net > 0 ? 'encaissements' : 'decaissements', 'comptabilise', substr((string) $e->date_ecriture, 0, 10), abs($net), $aujourdhui, [
                    'type' => 'ecriture',
                    'id' => (int) $e->id,
                    'code' => $e->numero,
                    'libelle' => $e->libelle,
                    'tiers' => null,
                    'lien' => $e->operation_tresorerie_id !== null
                        ? ['type' => 'operation', 'id' => (int) $e->operation_tresorerie_id]
                        : ['type' => 'ecriture', 'id' => (int) $e->id],
                ]);
            })
            ->all();
    }

    /* ------------------------------------------------------------------ */
    /* Agrégation */
    /* ------------------------------------------------------------------ */

    /**
     * Somme par case (semaine ou au-delà), sens et rubrique.
     *
     * @param  list<array<string, mixed>>  $lignes
     * @return array<int|string, array<string, array<string, int>>>
     */
    private function cases(array $lignes, array $semaines, bool $inclureRetardsClients): array
    {
        $cases = [];

        foreach ($lignes as $l) {
            $place = $this->place($l, $semaines, $inclureRetardsClients);

            if ($place === null) {
                continue;
            }

            $cases[$place][$l['sens']][$l['rubrique']] = ($cases[$place][$l['sens']][$l['rubrique']] ?? 0) + $l['centimes'];
        }

        return $cases;
    }

    /**
     * La case d'une ligne : l'index de sa semaine (0 à 12), « au_dela », ou
     * null pour une créance en retard exclue du solde.
     */
    private function place(array $ligne, array $semaines, bool $inclureRetardsClients): int|string|null
    {
        if ($ligne['en_retard']) {
            $creance = $ligne['sens'] === 'encaissements' && in_array($ligne['rubrique'], self::CREANCES, true);

            return $creance && ! $inclureRetardsClients ? null : 0;
        }

        $date = $ligne['echeance'];

        if ($date === null || $date <= $semaines[0]['fin']) {
            return 0;
        }

        $index = intdiv((int) Carbon::parse($semaines[0]['debut'])->diffInDays(Carbon::parse($date), true), 7);

        return $index < self::SEMAINES ? $index : self::AU_DELA;
    }

    /** @return array<string, int> les rubriques d'un sens et leur total, en centimes */
    private function rubriques(string $sens, array $case): array
    {
        $montants = [];

        foreach (self::RUBRIQUES[$sens] as $rubrique) {
            $montants[$rubrique] = $case[$sens][$rubrique] ?? 0;
        }

        return $montants + ['total' => array_sum($montants)];
    }

    /** @return array<string, mixed> */
    private function retards(array $lignes, bool $inclureRetardsClients): array
    {
        $retards = [];

        foreach (self::RUBRIQUES as $sens => $rubriques) {
            foreach ($rubriques as $rubrique) {
                if ($rubrique === 'cheques' || $rubrique === 'comptabilise') {
                    continue; // jamais en retard : pas d'échéance
                }

                $dans = array_filter($lignes, fn (array $l) => $l['en_retard'] && $l['sens'] === $sens && $l['rubrique'] === $rubrique);
                $retards[$sens][$rubrique] = ['montant' => self::montant(array_sum(array_column($dans, 'centimes'))), 'nombre' => count($dans)];
            }

            $tout = array_filter($lignes, fn (array $l) => $l['en_retard'] && $l['sens'] === $sens);
            $retards[$sens]['total'] = self::montant(array_sum(array_column($tout, 'centimes')));
            // Les créances en retard ne comptent dans le solde que sur demande ;
            // les dettes en retard, toujours (semaine 1).
            $retards[$sens]['inclus'] = $sens === 'decaissements' || $inclureRetardsClients;
        }

        return $retards;
    }

    /* ------------------------------------------------------------------ */

    /**
     * @param  array<string, mixed>  $presentation
     * @return array<string, mixed>
     */
    private function ligne(string $sens, string $rubrique, ?string $echeance, int $centimes, string $aujourdhui, array $presentation): array
    {
        return [
            'sens' => $sens,
            'rubrique' => $rubrique,
            'echeance' => $echeance,
            'centimes' => $centimes,
            'en_retard' => $echeance !== null && $echeance < $aujourdhui,
            'ligne' => ['rubrique' => "{$sens}.{$rubrique}"] + $presentation,
        ];
    }

    /** La date à laquelle l'argent est attendu : son échéance, ou aujourd'hui pour un retard ou une ligne sans échéance. */
    private function datePrevue(array $ligne, string $aujourdhui): string
    {
        return $ligne['echeance'] === null || $ligne['echeance'] < $aujourdhui ? $aujourdhui : $ligne['echeance'];
    }

    /**
     * Échéance d'une facture : la sienne, sinon sa date plus le délai de
     * paiement du tiers, sinon sa date.
     */
    private function echeance(DocumentVente|DocumentAchat $facture): string
    {
        if ($facture->date_echeance !== null) {
            return $facture->date_echeance->format('Y-m-d');
        }

        $delai = $facture->tiers?->delai_paiement_jours;

        return $delai !== null
            ? $facture->date_document->copy()->addDays((int) $delai)->format('Y-m-d')
            : $facture->date_document->format('Y-m-d');
    }

    /** Part d'une facture passée sur des effets actifs, en sous-requête corrélée (scopée). */
    private function sommeEffets(string $type, string $colonne, string $table)
    {
        return Effet::query()
            ->selectRaw('COALESCE(SUM(montant), 0)')
            ->whereColumn("effets.{$colonne}", "{$table}.id")
            ->where('effets.type', $type)
            ->whereIn('effets.statut', Effet::STATUTS_ACTIFS);
    }

    /** @return array<string, mixed> */
    private function presenterTva(?array $tva, array $parametres): array
    {
        $base = [
            'actif' => $parametres['tva_previsionnel'],
            'estimation' => true,
            'periodicite' => $parametres['tva_periodicite'],
            'methode' => EstimationTvaService::METHODE,
        ];

        if ($tva === null) {
            return $base + ['dernier_paiement' => null, 'periodes' => [], 'credit_reporte' => self::montant(0)];
        }

        return $base + [
            'dernier_paiement' => $tva['dernier_paiement'],
            'periodes' => array_map(fn (array $p) => [
                'periode' => $p['periode'],
                'libelle' => $this->libellePeriodeTva($p['periode']),
                'debut' => $p['debut'],
                'fin' => $p['fin'],
                'echeance' => $p['echeance'],
                'close' => $p['close'],
                'collectee' => self::montant($p['collectee']),
                'deductible' => self::montant($p['deductible']),
                'net' => self::montant($p['net']),
                'credit_impute' => self::montant($p['credit_impute']),
                'a_payer' => self::montant($p['a_payer']),
                'payee' => $p['payee'],
                'en_retard' => $p['en_retard'],
            ], $tva['periodes']),
            // Crédit de TVA restant après la dernière période : rien à payer,
            // il s'imputera sur les suivantes.
            'credit_reporte' => self::montant($tva['credit_reporte']),
        ];
    }

    private function libellePeriodeTva(string $periode): string
    {
        return EcheancierCharges::libelle(str_contains($periode, 'T') ? EcheancierCharges::TRIMESTRIELLE : EcheancierCharges::MENSUELLE, $periode);
    }

    /** @return list<string> */
    private function toutesLesRubriques(): array
    {
        $toutes = [];

        foreach (self::RUBRIQUES as $sens => $rubriques) {
            foreach ($rubriques as $r) {
                $toutes[] = "{$sens}.{$r}";
            }
        }

        return $toutes;
    }

    /** @return array{id: int, code: ?string, name: string}|null */
    private static function tiers(?Tiers $tiers): ?array
    {
        return $tiers === null ? null : ['id' => $tiers->id, 'code' => $tiers->code, 'name' => $tiers->name];
    }

    private static function centimes(mixed $valeur): int
    {
        return (int) round((float) $valeur * 100);
    }

    private static function montant(int $centimes): string
    {
        return SoldesTresorerieService::montant($centimes / 100);
    }
}
