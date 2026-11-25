<?php

namespace App\Modules\Tresorerie\Services;

use App\Core\Sequences\SequenceService;
use App\Modules\Compta\Models\BankStatementLine;
use App\Modules\Compta\Models\Compte;
use App\Modules\Compta\Models\Ecriture;
use App\Modules\Compta\Models\EcritureLigne;
use App\Modules\Compta\Models\Exercice;
use App\Modules\Compta\Services\ComptaService;
use App\Modules\Tresorerie\CategoriesOperations;
use App\Modules\Tresorerie\Models\CompteTresorerie;
use App\Modules\Tresorerie\Models\OperationTresorerie;
use App\Modules\Ventes\Models\Paiement;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Socle des opérations de trésorerie : la pièce et son écriture créées
 * ensemble, l'annulation par contre-passation, la liste et la présentation.
 * Les services de chaque nature (OperationsDiversesService, VirementsService,
 * RemisesChequesService, OuvertureTresorerieService) ne font que construire
 * leurs lignes et leurs contrôles, puis appellent `enregistrer()`.
 *
 * Aucune logique ici ne dépend d'une requête HTTP : le paiement d'une
 * échéance de charge récurrente (ChargesRecurrentesService) passe par les
 * mêmes méthodes.
 *
 * LES DEUX ÉCRITURES D'UNE OPÉRATION portent `operation_tresorerie_id` :
 * l'origine (`ecriture_id`) et, si elle est annulée, sa contre-passation
 * (`ecriture_annulation_id`). Jamais de suppression : une écriture validée
 * reste au grand livre, l'annulation en passe une seconde, inverse.
 */
class OperationsTresorerieService
{
    private const EPSILON = 0.005;

    /** Plus grand montant qu'accepte une ligne d'écriture (decimal 12,2). */
    public const MONTANT_MAX = 9_999_999_999.99;

    /** Relations lues par presenter(), chargées d'un coup par la liste. */
    public const RELATIONS = [
        'compteTresorerie:id,libelle,type,compte_id',
        'compteTresorerieDestination:id,libelle,type,compte_id',
        'compteContrepartie:id,code,label,classe',
        'tiers:id,code,name',
        'ecriture:id,numero,journal,date_ecriture',
        'ecritureAnnulation:id,numero,journal,date_ecriture',
        'auteur:id,name',
        'annulePar:id,name',
        'remise:id,code',
        'chargeRecurrente:id,libelle,type',
    ];

    public function __construct(
        private ComptaService $compta,
        private SequenceService $sequences,
        private ComptesTresorerieService $comptes,
        private SoldesTresorerieService $soldes,
    ) {}

    /**
     * Crée la pièce, numérotée dans la série de son type et de son année, et
     * son écriture, liées dans les deux sens — tout ou rien.
     *
     * `$liens` : colonnes hors `fillable` posées par un service, à
     * l'insertion même — le lien à l'échéance d'une charge récurrente
     * (`charge_recurrente_id`, `periode`, `echeance_valide`), dont l'index
     * unique doit refuser le doublon AVANT toute écriture.
     *
     * @param  array<string, mixed>  $attributs  colonnes de la pièce (date_operation comprise)
     * @param  list<array<string, mixed>>  $lignes  format de ComptaService::ecrire
     * @param  array<string, mixed>  $liens
     */
    public function enregistrer(
        string $type,
        array $attributs,
        string $journal,
        string $libelleEcriture,
        array $lignes,
        ?int $auteurId = null,
        array $liens = [],
    ): OperationTresorerie {
        $date = (string) $attributs['date_operation'];
        $this->exigerExerciceOuvert($date, 'date');

        return DB::transaction(function () use ($type, $attributs, $journal, $libelleEcriture, $lignes, $auteurId, $date, $liens) {
            $operation = new OperationTresorerie([
                ...$attributs,
                'type' => $type,
                // La série suit l'année de la PIÈCE, comme les journaux.
                'code' => $this->sequences->next(OperationTresorerie::PREFIXES[$type], (int) substr($date, 0, 4)),
                'user_id' => $auteurId,
            ]);
            $operation->forceFill([...$liens, 'statut' => OperationTresorerie::STATUT_VALIDE])->save();

            // ComptaService garde la partie double, le verrou des exercices
            // clôturés et la numérotation : la trésorerie n'écrit que par lui.
            $ecriture = $this->compta->ecrire($journal, $date, mb_substr($libelleEcriture, 0, 255), $lignes, $operation->code);
            $ecriture->forceFill(['operation_tresorerie_id' => $operation->id])->save();
            $operation->forceFill(['ecriture_id' => $ecriture->id])->save();

            return $operation;
        });
    }

    /**
     * Annule une opération par CONTRE-PASSATION : une seconde écriture, au
     * même journal, aux mêmes comptes, débit et crédit inversés, datée du
     * jour choisi (aujourd'hui par défaut, jamais avant l'opération).
     * L'écriture d'origine reste.
     *
     * Refusé (raisonNonAnnulable) quand l'écriture d'origine est POINTÉE sur
     * un relevé (la banque l'a passée : l'annuler ici creuserait un écart que
     * rien ne justifie), LETTRÉE, ou dans un exercice CLÔTURÉ ; et quand la
     * date de la contre-passation est elle-même dans un exercice clôturé ou
     * avant l'opération.
     *
     * Un solde d'ouverture se contre-passe à SA date : il est faux depuis
     * l'origine, il ne « cesse » pas un jour donné.
     *
     * @param  array{date?: string|null, motif?: string|null}  $data
     */
    public function annuler(OperationTresorerie $operation, array $data = [], ?int $auteurId = null): OperationTresorerie
    {
        return DB::transaction(function () use ($operation, $data, $auteurId) {
            // Relue sous verrou : deux annulations simultanées ne passent pas
            // deux contre-passations.
            $operation = OperationTresorerie::whereKey($operation->id)->lockForUpdate()->firstOrFail();

            if (($raison = $this->raisonNonAnnulable($operation)) !== null) {
                $this->refuser('operation', $raison);
            }

            $origine = $operation->ecriture()->with('lignes.compte')->firstOrFail();
            $dateOrigine = $operation->date_operation->format('Y-m-d');
            // Sans date : aujourd'hui — ou le jour même d'une opération datée
            // plus tard (une dépense saisie d'avance), qu'on ne contre-passe
            // pas avant qu'elle ait eu lieu.
            $date = match (true) {
                $operation->type === OperationTresorerie::TYPE_OUVERTURE => $dateOrigine,
                isset($data['date']) && $data['date'] !== '' => $this->date($data['date'], 'date'),
                default => max(now()->toDateString(), $dateOrigine),
            };

            if ($date < $dateOrigine) {
                $this->refuser('date', sprintf(
                    'L\'annulation se date au plus tôt du jour de l\'opération (%s).',
                    Carbon::parse($dateOrigine)->format('d/m/Y'),
                ));
            }

            // Ni dans le futur : l'opération passerait « annulée » dès
            // aujourd'hui (listes, rapprochement, chèques rendus remettables)
            // alors que le grand livre la porterait encore jusqu'à cette date.
            // Le plus tard admis est la date par défaut.
            $auPlusTard = max(now()->toDateString(), $dateOrigine);

            if ($date > $auPlusTard) {
                $this->refuser('date', sprintf(
                    'L\'annulation se date au plus tard du %s : une contre-passation ne s\'anticipe pas.',
                    Carbon::parse($auPlusTard)->format('d/m/Y'),
                ));
            }

            $this->exigerExerciceOuvert($date, 'date');

            $lignes = $origine->lignes->map(fn (EcritureLigne $l) => [
                'compte' => $l->compte,
                'debit' => (float) $l->credit,
                'credit' => (float) $l->debit,
                'tiers_id' => $l->tiers_id,
                'libelle' => $l->libelle !== null ? mb_substr('Annulation — '.$l->libelle, 0, 255) : null,
            ])->all();

            $contre = $this->compta->ecrire(
                $origine->journal,
                $date,
                mb_substr("Annulation {$operation->code} — {$origine->libelle}", 0, 255),
                $lignes,
                $operation->code,
            );
            $contre->forceFill(['operation_tresorerie_id' => $operation->id])->save();

            // Les chèques d'une remise annulée — règlements clients comme
            // recettes reçues par chèque — attendent de nouveau en 5111 : ils
            // redeviennent remettables.
            if ($operation->type === OperationTresorerie::TYPE_REMISE) {
                $operation->cheques()->update(['remise_id' => null]);
                $operation->recettesRemises()->update(['remise_id' => null]);
            }

            $operation->forceFill([
                'statut' => OperationTresorerie::STATUT_ANNULEE,
                // L'échéance de charge récurrente qu'elle payait redevient due :
                // l'index unique ne compte que les paiements valides.
                'echeance_valide' => null,
                'ecriture_annulation_id' => $contre->id,
                'date_annulation' => $date,
                'motif_annulation' => isset($data['motif']) && $data['motif'] !== '' ? mb_substr((string) $data['motif'], 0, 255) : null,
                'annule_par_id' => $auteurId,
            ])->save();

            return $operation;
        });
    }

    /** Pourquoi cette opération ne s'annule pas (encore), ou null si elle le peut. */
    public function raisonNonAnnulable(OperationTresorerie $operation): ?string
    {
        return $this->raisonsNonAnnulables(new EloquentCollection([$operation]))[$operation->id];
    }

    /**
     * La même règle pour toute une page de la liste (`annulable` de chaque
     * ligne, pour que l'écran ne propose « Annuler » que si c'est possible) :
     * quatre requêtes quel que soit le nombre d'opérations — l'exercice
     * clôturé, les lignes de leurs écritures, celles pointées sur un relevé
     * et leur relevé. Une seule règle, que la liste, le détail et
     * l'annulation lisent tous.
     *
     * @return array<int, ?string> raison indexée par id d'opération
     */
    public function raisonsNonAnnulables(EloquentCollection $operations): array
    {
        if ($operations->isEmpty()) {
            return [];
        }

        $operations->loadMissing(['ecriture:id,numero,journal,date_ecriture', 'remise:id,code']);
        $derniereCloture = Exercice::max('annee');

        // Les écritures d'origine sont celles des opérations de l'entreprise
        // (modèle scopé) : leurs lignes n'ont pas de tenant_id, mais un
        // identifiant d'écriture ne désigne que celle-ci.
        $origines = $operations->pluck('ecriture_id')->filter()->unique()->values();
        $lignes = $origines->isEmpty() ? collect() : EcritureLigne::whereIn('ecriture_id', $origines)->get(['id', 'ecriture_id', 'lettrage']);
        $pointees = $lignes->isEmpty() ? collect() : BankStatementLine::whereIn('ecriture_ligne_id', $lignes->pluck('id'))
            ->with('statement:id,libelle')
            ->orderBy('id')
            ->get(['id', 'bank_statement_id', 'ecriture_ligne_id']);
        $ecritureDeLaLigne = $lignes->pluck('ecriture_id', 'id');
        $pointeeParEcriture = [];

        foreach ($pointees as $pointee) {
            $pointeeParEcriture[(int) $ecritureDeLaLigne[$pointee->ecriture_ligne_id]] ??= $pointee;
        }

        $lettreeParEcriture = $lignes->whereNotNull('lettrage')->sortBy('id')->unique('ecriture_id')->keyBy('ecriture_id');

        return $operations->mapWithKeys(fn (OperationTresorerie $operation) => [
            $operation->id => $this->raison($operation, $derniereCloture, $pointeeParEcriture, $lettreeParEcriture),
        ])->all();
    }

    /**
     * @param  array<int, BankStatementLine>  $pointeeParEcriture
     * @param  Collection<int, EcritureLigne>  $lettreeParEcriture
     */
    private function raison(OperationTresorerie $operation, mixed $derniereCloture, array $pointeeParEcriture, Collection $lettreeParEcriture): ?string
    {
        if ($operation->estAnnulee()) {
            return 'Cette opération est déjà annulée.';
        }

        // Un chèque reçu déjà sorti de 5111 : l'annuler rendrait 5111
        // créditeur de ce que la banque a bel et bien encaissé.
        if ($operation->remise_id !== null) {
            $bordereau = $operation->remise?->code ?? 'un bordereau';

            return "Ce chèque a été remis en banque par {$bordereau} : annulez d'abord ce bordereau de remise.";
        }

        if ($operation->remis_hors_bordereau_at !== null) {
            return 'Ce chèque a été constaté remis en banque par une écriture manuelle : corrigez-le par une écriture d\'opérations diverses.';
        }

        $origine = $operation->ecriture;

        if ($origine === null) {
            return 'L\'écriture de cette opération est introuvable : corrigez-la par une écriture d\'opérations diverses.';
        }

        $annee = (int) $origine->date_ecriture->format('Y');

        if ($derniereCloture !== null && $annee <= (int) $derniereCloture) {
            return "L'opération appartient à l'exercice {$annee}, clôturé : elle ne s'annule plus. "
                .'Corrigez-la par une écriture d\'opérations diverses dans l\'exercice ouvert.';
        }

        if (($pointee = $pointeeParEcriture[$origine->id] ?? null) !== null) {
            return "Son écriture {$origine->numero} est pointée sur le relevé « {$pointee->statement?->libelle} » : "
                .'dépointez-la d\'abord dans le rapprochement bancaire.';
        }

        if (($lettrage = $lettreeParEcriture->get($origine->id)) !== null) {
            return "Une ligne de son écriture {$origine->numero} est lettrée ({$lettrage->lettrage}) : délettrez-la d'abord.";
        }

        return null;
    }

    /**
     * Liste paginée, la plus récente d'abord.
     *
     * @param  array{compte_tresorerie_id?: int|null, charge_recurrente_id?: int|null, type?: string|list<string>|null, statut?: string|null, du?: string|null, au?: string|null, q?: string|null}  $filtres
     */
    public function liste(array $filtres, int $page = 1, int $parPage = 30): LengthAwarePaginator
    {
        return $this->filtrees($filtres)
            ->with(self::RELATIONS)
            ->orderByDesc('date_operation')
            ->orderByDesc('id')
            ->paginate($parPage, ['*'], 'page', $page);
    }

    /**
     * Sommes du filtre par type, opérations ANNULÉES exclues (leur effet est
     * nul) : ce qui est sorti en dépenses, entré en recettes, viré, remis.
     *
     * @return array<string, string>
     */
    public function totaux(array $filtres): array
    {
        $sommes = $this->filtrees($filtres)
            ->where('statut', OperationTresorerie::STATUT_VALIDE)
            ->toBase()
            ->selectRaw('type, SUM(montant) as total')
            ->groupBy('type')
            ->pluck('total', 'type');

        return collect(OperationTresorerie::TYPES)
            ->mapWithKeys(fn (string $type) => [$type => SoldesTresorerieService::montant((float) ($sommes[$type] ?? 0))])
            ->all();
    }

    /**
     * Catégories rapides et le compte qu'elles visent DANS LE PLAN de
     * l'entreprise (id, code, libellé), pour que l'écran pré-remplisse la
     * contrepartie sans deviner l'id.
     *
     * @return list<array<string, mixed>>
     */
    public function categories(?string $type = null): array
    {
        $this->compta->initialiserPlanComptable();
        $categories = CategoriesOperations::liste($type);
        $comptes = Compte::whereIn('code', array_column($categories, 'compte_code'))->get(['id', 'code', 'label'])->keyBy('code');

        return array_map(function (array $c) use ($comptes) {
            $compte = $comptes->get($c['compte_code']);
            unset($c['compte_code']);

            return $c + ['compte' => $compte === null ? null : ['id' => $compte->id, 'code' => $compte->code, 'label' => $compte->label]];
        }, $categories);
    }

    private function filtrees(array $filtres): Builder
    {
        $types = $filtres['type'] ?? null;
        $types = is_string($types) ? [$types] : $types;
        $compte = $filtres['compte_tresorerie_id'] ?? null;
        $recherche = trim((string) ($filtres['q'] ?? ''));

        return OperationTresorerie::query()
            // Un virement concerne ses DEUX comptes : il est dans la liste de
            // la source comme dans celle de la destination.
            ->when($compte, fn ($q) => $q->where(fn ($c) => $c
                ->where('compte_tresorerie_id', $compte)
                ->orWhere('compte_tresorerie_destination_id', $compte)))
            ->when($types, fn ($q) => $q->whereIn('type', $types))
            // Les paiements d'une charge récurrente (son historique).
            ->when($filtres['charge_recurrente_id'] ?? null, fn ($q, $charge) => $q->where('charge_recurrente_id', $charge))
            ->when($filtres['statut'] ?? null, fn ($q, $statut) => $q->where('statut', $statut))
            ->when($filtres['du'] ?? null, fn ($q, $du) => $q->whereDate('date_operation', '>=', $du))
            ->when($filtres['au'] ?? null, fn ($q, $au) => $q->whereDate('date_operation', '<=', $au))
            ->when($recherche !== '', fn ($q) => $q->where(fn ($r) => $r
                ->whereLike('code', "%{$recherche}%")
                ->orWhereLike('libelle', "%{$recherche}%")
                ->orWhereLike('reference', "%{$recherche}%")));
    }

    /**
     * Une page de la liste : chaque pièce et `annulable`, calculé pour toute
     * la page d'un coup (raisonsNonAnnulables), sans requête par ligne.
     *
     * @return list<array<string, mixed>>
     */
    public function presenterListe(EloquentCollection $operations): array
    {
        $raisons = $this->raisonsNonAnnulables($operations);

        return $operations
            ->map(fn (OperationTresorerie $op) => $this->presenter($op) + ['annulable' => ($raisons[$op->id] ?? null) === null])
            ->values()
            ->all();
    }

    /**
     * La pièce telle que l'API la rend. Le détail ajoute les écritures, les
     * chèques d'une remise et ce qui empêcherait de l'annuler.
     *
     * @return array<string, mixed>
     */
    public function presenter(OperationTresorerie $op, bool $detail = false): array
    {
        $op->loadMissing(self::RELATIONS);

        $tresorerie = fn (?CompteTresorerie $t) => $t === null ? null : ['id' => $t->id, 'libelle' => $t->libelle, 'type' => $t->type];
        $ecriture = fn (?Ecriture $e) => $e === null ? null : [
            'id' => $e->id,
            'numero' => $e->numero,
            'journal' => $e->journal,
            'date' => $e->date_ecriture?->format('Y-m-d'),
        ];
        $montant = fn ($v) => $v === null ? null : SoldesTresorerieService::montant((float) $v);

        $donnees = [
            'id' => $op->id,
            'code' => $op->code,
            'type' => $op->type,
            'statut' => $op->statut,
            'date' => $op->date_operation->format('Y-m-d'),
            'libelle' => $op->libelle,
            'reference' => $op->reference,
            'mode' => $op->mode,
            'categorie' => $op->categorie,
            'montant' => $montant($op->montant),
            'taux_tva' => $op->taux_tva === null ? null : (float) $op->taux_tva,
            'montant_ht' => $montant($op->montant_ht),
            'montant_tva' => $montant($op->montant_tva),
            'compte_tresorerie' => $tresorerie($op->compteTresorerie),
            'compte_tresorerie_destination' => $tresorerie($op->compteTresorerieDestination),
            'nature_virement' => $op->type === OperationTresorerie::TYPE_VIREMENT
                ? VirementsService::nature($op->compteTresorerie?->type, $op->compteTresorerieDestination?->type)
                : null,
            'compte_contrepartie' => $op->compteContrepartie === null ? null : [
                'id' => $op->compteContrepartie->id,
                'code' => $op->compteContrepartie->code,
                'label' => $op->compteContrepartie->label,
                'classe' => $op->compteContrepartie->classe,
            ],
            'tiers' => $op->tiers === null ? null : ['id' => $op->tiers->id, 'code' => $op->tiers->code, 'name' => $op->tiers->name],
            'sens' => $op->sens,
            // Ce que le bordereau a porté, annulé ou non (voir `paiement_ids`
            // et `recette_ids`).
            'nombre_cheques' => $op->type === OperationTresorerie::TYPE_REMISE
                ? count($op->paiement_ids ?? []) + count($op->recette_ids ?? [])
                : null,
            'montant_hors_pieces' => $montant($op->montant_hors_pieces),
            // Recette reçue par chèque (sans compte : elle attend en 5111) :
            // le bordereau qui l'a remise en banque, ou sa sortie de 5111
            // constatée hors bordereau.
            'remise' => $op->remise === null ? null : ['id' => $op->remise->id, 'code' => $op->remise->code],
            'remis_hors_bordereau' => $op->remis_hors_bordereau_at !== null,
            // Dépense ou recette qui a payé l'échéance d'une charge récurrente
            // (gardé après annulation : l'échéance est alors de nouveau due).
            'charge_recurrente' => $op->chargeRecurrente === null ? null : [
                'id' => $op->chargeRecurrente->id,
                'libelle' => $op->chargeRecurrente->libelle,
                'type' => $op->chargeRecurrente->type,
            ],
            'periode' => $op->periode,
            'ecriture' => $ecriture($op->ecriture),
            'annulation' => $op->estAnnulee() ? [
                'date' => $op->date_annulation?->format('Y-m-d'),
                'motif' => $op->motif_annulation,
                'ecriture' => $ecriture($op->ecritureAnnulation),
                'par' => $op->annulePar === null ? null : ['id' => $op->annulePar->id, 'name' => $op->annulePar->name],
            ] : null,
            'cree_par' => $op->auteur === null ? null : ['id' => $op->auteur->id, 'name' => $op->auteur->name],
            'created_at' => $op->created_at?->toIso8601String(),
        ];

        if (! $detail) {
            return $donnees;
        }

        $raison = $this->raisonNonAnnulable($op);

        return $donnees + [
            'annulable' => $raison === null,
            'raison_non_annulable' => $raison,
            'ecritures' => array_values(array_filter([
                $this->ecritureDetaillee($op->ecriture_id, 'origine'),
                $this->ecritureDetaillee($op->ecriture_annulation_id, 'annulation'),
            ])),
            // Les chèques du bordereau tel qu'il a été saisi — encore listés
            // une fois annulé, chacun avec le bordereau qui le porte
            // aujourd'hui (`remise_id`). Scopé : un id ne sort pas de
            // l'entreprise.
            'cheques' => $op->type === OperationTresorerie::TYPE_REMISE ? $this->chequesDuBordereau($op) : [],
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Outils communs aux services de chaque nature */
    /* ------------------------------------------------------------------ */

    /**
     * La trésorerie désignée, de l'entreprise courante et active. Scopée :
     * l'id d'une autre entreprise est « inexistant », sans rien en dire.
     */
    public function tresorerie(mixed $id, string $champ): CompteTresorerie
    {
        $compte = filter_var($id, FILTER_VALIDATE_INT) !== false
            ? CompteTresorerie::whereKey((int) $id)->with('compte:id,code,label,classe')->first()
            : null;

        if ($compte === null) {
            $this->refuser($champ, 'Ce compte de trésorerie n\'existe pas.');
        }

        if (! $compte->actif) {
            $this->refuser($champ, "Le compte « {$compte->libelle} » est désactivé.");
        }

        return $compte;
    }

    /** La banque ou la caisse par défaut (mapping), créée au besoin. */
    public function tresorerieParDefaut(string $type): CompteTresorerie
    {
        $this->comptes->assurerComptesPrincipaux();
        $compteId = $this->comptes->defauts()[$type];

        return CompteTresorerie::where('compte_id', $compteId)->with('compte:id,code,label,classe')->firstOrFail();
    }

    /**
     * Même règle que ComptaService::creerEcriture, mais sur le champ de la
     * saisie et AVANT d'avoir numéroté quoi que ce soit.
     */
    public function exigerExerciceOuvert(string $date, string $champ): void
    {
        $derniereCloture = Exercice::max('annee');

        if ($derniereCloture !== null && (int) substr($date, 0, 4) <= (int) $derniereCloture) {
            $this->refuser($champ, sprintf(
                'L\'exercice %s est clôturé : aucune écriture ne peut y être ajoutée (datez au plus tôt du 01/01/%d).',
                substr($date, 0, 4),
                (int) $derniereCloture + 1,
            ));
        }
    }

    /** Montant saisi, arrondi au centime, strictement positif et dans les bornes d'une ligne d'écriture. */
    public function montant(mixed $valeur, string $champ, bool $zeroAdmis = false): float
    {
        if (! is_numeric($valeur)) {
            $this->refuser($champ, 'Le montant doit être un nombre.');
        }

        $montant = round((float) $valeur, 2);

        if ($montant < 0 || (! $zeroAdmis && $montant < self::EPSILON)) {
            $this->refuser($champ, 'Le montant doit être supérieur à zéro.');
        }

        if ($montant > self::MONTANT_MAX) {
            $this->refuser($champ, 'Ce montant dépasse ce qu\'une écriture peut porter.');
        }

        return $montant;
    }

    /** Date saisie au format AAAA-MM-JJ, valide au calendrier. */
    public function date(mixed $valeur, string $champ): string
    {
        $date = is_string($valeur) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $valeur) : false;

        if ($date === false || $date->format('Y-m-d') !== $valeur) {
            $this->refuser($champ, 'La date doit être au format AAAA-MM-JJ.');
        }

        return $valeur;
    }

    public function refuser(string $champ, string $message): never
    {
        throw ValidationException::withMessages([$champ => $message]);
    }

    /**
     * Les chèques d'un bordereau tel qu'il a été saisi : règlements clients
     * puis recettes reçues par chèque, chacun avec le bordereau qui le porte
     * aujourd'hui. Scopés : un id ne sort pas de l'entreprise.
     *
     * @return list<array<string, mixed>>
     */
    private function chequesDuBordereau(OperationTresorerie $op): array
    {
        $reglements = ($op->paiement_ids ?? []) === [] ? [] : Paiement::whereKey($op->paiement_ids)
            ->with(RemisesChequesService::pieces())
            ->orderBy('date_paiement')->orderBy('id')->get()
            ->map(fn (Paiement $p) => RemisesChequesService::presenterCheque($p))
            ->all();

        $recettes = ($op->recette_ids ?? []) === [] ? [] : OperationTresorerie::whereKey($op->recette_ids)
            ->with('tiers:id,code,name')
            ->orderBy('date_operation')->orderBy('id')->get()
            ->map(fn (OperationTresorerie $r) => RemisesChequesService::presenterRecette($r))
            ->all();

        return [...$reglements, ...$recettes];
    }

    /**
     * Verrou de ligne qui sérialise des saisies concurrentes d'une même
     * entreprise. Sur PostgreSQL, FOR NO KEY UPDATE et non FOR UPDATE : une
     * clé étrangère pose un FOR KEY SHARE sur la ligne qu'elle vise (chaque
     * écriture sur 5111, chaque règlement vers une caisse), que FOR UPDATE
     * bloquerait — et une saisie qui tient déjà la numérotation du journal BQ
     * en attendant ce verrou finirait en interblocage.
     */
    public function verrouiller(Builder $requete): ?Model
    {
        return DB::connection()->getDriverName() === 'pgsql'
            ? $requete->lock('for no key update')->first()
            : $requete->lockForUpdate()->first();
    }

    /**
     * Une caisse n'est jamais créditrice (CGNC) : une sortie d'espèces ne
     * prend pas plus que ce qu'elle porte à sa date ET ensuite (une sortie
     * antidatée ne creuse pas un trou sous une sortie déjà passée). À appeler
     * dans la transaction de la saisie : la fiche est verrouillée, deux
     * sorties simultanées ne prennent pas deux fois les mêmes billets.
     */
    public function exigerCaisseCouverte(CompteTresorerie $caisse, string $date, float $montant, string $champ): void
    {
        if ($caisse->type !== CompteTresorerie::TYPE_CAISSE) {
            return;
        }

        $this->verrouiller(CompteTresorerie::whereKey($caisse->id));
        $disponible = $this->soldes->soldeMinimalDepuis((int) $caisse->compte_id, $date);

        if ($montant > $disponible + self::EPSILON) {
            $this->refuser($champ, sprintf(
                'La caisse « %s » ne porte que %s à partir du %s : une caisse ne peut pas être créditrice. '
                .'Saisissez d\'abord son solde d\'ouverture, ou un retrait d\'espèces de la banque.',
                $caisse->libelle,
                SoldesTresorerieService::lisible(max(0.0, $disponible)),
                Carbon::parse($date)->format('d/m/Y'),
            ));
        }
    }

    /** @return array<string, mixed>|null */
    private function ecritureDetaillee(?int $id, string $role): ?array
    {
        if ($id === null) {
            return null;
        }

        $ecriture = Ecriture::with(['lignes' => fn ($q) => $q->orderBy('id'), 'lignes.compte:id,code,label', 'lignes.tiers:id,name'])->find($id);

        if ($ecriture === null) {
            return null;
        }

        return [
            'role' => $role,
            'id' => $ecriture->id,
            'numero' => $ecriture->numero,
            'journal' => $ecriture->journal,
            'date' => $ecriture->date_ecriture->format('Y-m-d'),
            'libelle' => $ecriture->libelle,
            'lignes' => $ecriture->lignes->map(fn (EcritureLigne $l) => [
                'id' => $l->id,
                'compte' => ['id' => $l->compte?->id, 'code' => $l->compte?->code, 'label' => $l->compte?->label],
                'libelle' => $l->libelle,
                'tiers' => $l->tiers === null ? null : ['id' => $l->tiers->id, 'name' => $l->tiers->name],
                'debit' => SoldesTresorerieService::montant((float) $l->debit),
                'credit' => SoldesTresorerieService::montant((float) $l->credit),
            ])->values()->all(),
        ];
    }
}
