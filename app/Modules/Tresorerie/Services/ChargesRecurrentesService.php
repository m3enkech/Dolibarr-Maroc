<?php

namespace App\Modules\Tresorerie\Services;

use App\Modules\Tresorerie\EcheancierCharges;
use App\Modules\Tresorerie\Models\ChargeRecurrente;
use App\Modules\Tresorerie\Models\EcheanceIgnoree;
use App\Modules\Tresorerie\Models\OperationTresorerie;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Charges et recettes récurrentes : leur modèle, leurs échéances, et les deux
 * gestes qu'on pose sur une échéance — la PAYER, la IGNORER.
 *
 * AUCUNE ÉCRITURE SANS GESTE. Les échéances se calculent (EcheancierCharges)
 * ; rien ne se passe au grand livre tant que l'utilisateur n'a pas payé. Le
 * paiement est une dépense (ou une recette) du lot 2 —
 * OperationsDiversesService, avec tous ses contrôles : contrepartie admise,
 * TVA, caisse jamais créditrice, exercice ouvert — liée à la charge et à la
 * période. Montant, date, compte, mode, référence se modifient au paiement
 * (une facture d'électricité varie) ; par défaut, ceux de la charge.
 *
 * L'ÉTAT D'UNE ÉCHÉANCE :
 *   - payee : une opération VALIDE la porte (une opération annulée — contre-
 *     passée — rend l'échéance de nouveau due) ;
 *   - ignoree : une ligne `echeances_ignorees` ;
 *   - en_retard : ni l'un ni l'autre, et sa date est passée ;
 *   - a_venir : le reste.
 *
 * LES RETARDS REMONTENT AU PLUS À 12 MOIS (et jamais avant la date de début) :
 * une charge créée avec une date de début ancienne ne fait pas surgir des
 * années de loyers « impayés » qui l'ont été hors de l'outil. Au-delà, une
 * échéance n'est ni listée ni projetée ; elle reste payable par sa période.
 *
 * UN SEUL PAIEMENT PAR ÉCHÉANCE (double clic, deux onglets) : la ligne de la
 * charge est verrouillée le temps du contrôle et de l'écriture, et l'index
 * unique (charge_recurrente_id, echeance_valide) refuse en base un second
 * paiement valide, sur tous les moteurs (voir la migration).
 */
class ChargesRecurrentesService
{
    public const MOIS_DE_RETARD = 12;

    /** Relations lues par presenter(), chargées d'un coup par la liste. */
    private const RELATIONS = [
        'compteContrepartie:id,code,label,classe',
        'compteTresorerie:id,libelle,type',
        'tiers:id,code,name',
        'auteur:id,name',
    ];

    public function __construct(
        private OperationsDiversesService $diverses,
        private OperationsTresorerieService $operations,
    ) {}

    /** @param  array<string, mixed>  $data */
    public function creer(array $data, ?int $auteurId = null): ChargeRecurrente
    {
        $charge = new ChargeRecurrente([...$this->valider($data), 'user_id' => $auteurId]);
        $charge->forceFill(['statut' => ChargeRecurrente::STATUT_ACTIVE, 'suspensions' => []])->save();

        return $charge;
    }

    /**
     * Modification partielle : les champs absents gardent leur valeur, et le
     * tout est revalidé comme à la création.
     *
     * @param  array<string, mixed>  $data
     */
    public function modifier(ChargeRecurrente $charge, array $data): ChargeRecurrente
    {
        return DB::transaction(function () use ($charge, $data) {
            $charge = $this->verrouiller($charge);
            $attributs = $this->valider($data, $charge);

            // Une autre nature ou une autre périodicité changerait le sens des
            // périodes déjà payées ou ignorées (« 2026-12 » n'est pas un
            // trimestre) : on termine la charge et on en crée une autre.
            $change = $attributs['type'] !== $charge->type || $attributs['periodicite'] !== $charge->periodicite;

            // Même règle que `structure_figee` (presenterAvecResume) : un
            // paiement même ANNULÉ garde sa période, une ignorance aussi.
            if ($change && ($charge->operations()->exists() || $charge->ignorees()->exists())) {
                $this->operations->refuser('periodicite', 'Cette charge a déjà des échéances payées ou ignorées : sa nature et sa périodicité ne changent plus. '
                    .'Terminez-la (date de fin) et créez-en une nouvelle.');
            }

            $charge->fill($attributs)->save();

            return $charge;
        });
    }

    /**
     * Une charge dont une échéance est PAYÉE ne se supprime pas : son
     * historique est au grand livre. On la termine par une date de fin. Les
     * paiements annulés ne la retiennent pas : ils perdent leur lien (leur
     * libellé dit encore la charge et la période).
     */
    public function supprimer(ChargeRecurrente $charge): void
    {
        DB::transaction(function () use ($charge) {
            $charge = $this->verrouiller($charge);
            $paiement = $charge->operations()->where('statut', OperationTresorerie::STATUT_VALIDE)->orderBy('id')->first();

            if ($paiement !== null) {
                $this->operations->refuser('charge', "Cette charge a des échéances payées ({$paiement->code}…) : elle ne se supprime pas. "
                    .'Terminez-la en lui donnant une date de fin.');
            }

            $charge->operations()->update(['charge_recurrente_id' => null, 'echeance_valide' => null]);
            $charge->ignorees()->delete();
            $charge->delete();
        });
    }

    /**
     * Suspend la charge à partir de la date (aujourd'hui par défaut) : plus
     * aucune échéance due à partir de ce jour, jusqu'à la reprise. Les
     * échéances d'avant restent dues.
     */
    public function suspendre(ChargeRecurrente $charge, ?string $date = null): ChargeRecurrente
    {
        $date = $date !== null ? $this->operations->date($date, 'date') : now()->toDateString();

        return DB::transaction(function () use ($charge, $date) {
            $charge = $this->verrouiller($charge);

            if ($charge->estSuspendue()) {
                $this->operations->refuser('charge', 'Cette charge est déjà suspendue.');
            }

            $charge->forceFill([
                'statut' => ChargeRecurrente::STATUT_SUSPENDUE,
                'suspensions' => [...($charge->suspensions ?? []), ['du' => $date, 'au' => null]],
            ])->save();

            return $charge;
        });
    }

    /**
     * Reprend la charge à la date (aujourd'hui par défaut) : les échéances
     * tombées pendant la suspension ne reviennent PAS « en retard », c'est le
     * sens d'une suspension.
     */
    public function reprendre(ChargeRecurrente $charge, ?string $date = null): ChargeRecurrente
    {
        $date = $date !== null ? $this->operations->date($date, 'date') : now()->toDateString();

        return DB::transaction(function () use ($charge, $date) {
            $charge = $this->verrouiller($charge);
            $suspensions = $charge->suspensions ?? [];
            $derniere = array_key_last($suspensions);

            if (! $charge->estSuspendue() || $derniere === null) {
                $this->operations->refuser('charge', 'Cette charge n\'est pas suspendue.');
            }

            if ($date < $suspensions[$derniere]['du']) {
                $this->operations->refuser('date', sprintf(
                    'La charge est suspendue depuis le %s : elle reprend au plus tôt ce jour-là.',
                    Carbon::parse($suspensions[$derniere]['du'])->format('d/m/Y'),
                ));
            }

            $suspensions[$derniere]['au'] = $date;
            $charge->forceFill(['statut' => ChargeRecurrente::STATUT_ACTIVE, 'suspensions' => $suspensions])->save();

            return $charge;
        });
    }

    /**
     * Paie l'échéance : une dépense (ou recette) du lot 2, liée à la charge
     * et à la période.
     *
     * @param  array{montant?: mixed, date?: ?string, compte_tresorerie_id?: mixed, mode?: ?string, taux_tva?: mixed, reference?: ?string, libelle?: ?string}  $data
     */
    public function payer(ChargeRecurrente $charge, string $periode, array $data, ?int $auteurId = null): OperationTresorerie
    {
        try {
            return DB::transaction(function () use ($charge, $periode, $data, $auteurId) {
                // Verrou sur la charge : un second clic attend la fin du
                // premier, puis voit son paiement.
                $charge = $this->verrouiller($charge);
                $this->echeanceDue($charge, $periode);

                if (($ignoree = $this->ignoree($charge, $periode)) !== null) {
                    $this->operations->refuser('periode', 'Cette échéance est ignorée'.($ignoree->motif ? " ({$ignoree->motif})" : '').' : annulez d\'abord l\'ignorance pour la payer.');
                }

                $this->exigerNonPayee($charge, $periode);

                // Mode changé sans compte désigné : le compte de la charge
                // (une banque) ne convient plus forcément (des espèces passent
                // par une caisse) — le compte par défaut du nouveau mode.
                $mode = isset($data['mode']) && $data['mode'] !== '' ? $data['mode'] : $charge->mode;
                $compte = array_key_exists('compte_tresorerie_id', $data)
                    ? $data['compte_tresorerie_id']
                    : ($mode === $charge->mode ? $charge->compte_tresorerie_id : null);
                $libelle = trim((string) ($data['libelle'] ?? ''));

                return $this->diverses->enregistrer([
                    'type' => $charge->type,
                    'date' => $data['date'] ?? now()->toDateString(),
                    'montant' => $data['montant'] ?? $charge->montant,
                    'mode' => $mode,
                    'taux_tva' => array_key_exists('taux_tva', $data) ? $data['taux_tva'] : $charge->taux_tva,
                    'compte_tresorerie_id' => $compte,
                    'compte_contrepartie_id' => $charge->compte_contrepartie_id,
                    'categorie' => $charge->categorie,
                    'tiers_id' => $charge->tiers_id,
                    'libelle' => $libelle !== '' ? $libelle : $charge->libelle.' — '.EcheancierCharges::libelle($charge->periodicite, $periode),
                    'reference' => $data['reference'] ?? null,
                ], $auteurId, [
                    'charge_recurrente_id' => $charge->id,
                    'periode' => $periode,
                    'echeance_valide' => $periode,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            // Le filet de l'index : deux paiements passés en même temps malgré
            // le verrou (SQLite ne connaît pas FOR UPDATE).
            $this->operations->refuser('periode', 'Cette échéance vient d\'être payée par une autre saisie.');
        }
    }

    /** Ignore l'échéance : elle n'est plus due, ni projetée. */
    public function ignorer(ChargeRecurrente $charge, string $periode, ?string $motif, ?int $auteurId = null): EcheanceIgnoree
    {
        try {
            return DB::transaction(function () use ($charge, $periode, $motif, $auteurId) {
                $charge = $this->verrouiller($charge);
                $this->echeanceDue($charge, $periode);
                $this->exigerNonPayee($charge, $periode);

                if ($this->ignoree($charge, $periode) !== null) {
                    $this->operations->refuser('periode', 'Cette échéance est déjà ignorée.');
                }

                $motif = trim((string) $motif);

                return EcheanceIgnoree::create([
                    'charge_recurrente_id' => $charge->id,
                    'periode' => $periode,
                    'motif' => $motif !== '' ? mb_substr($motif, 0, 255) : null,
                    'user_id' => $auteurId,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            $this->operations->refuser('periode', 'Cette échéance est déjà ignorée.');
        }
    }

    /** L'échéance ignorée redevient due. */
    public function annulerIgnorance(ChargeRecurrente $charge, string $periode): void
    {
        $ignoree = $this->ignoree($charge, $periode);

        if ($ignoree === null) {
            $this->operations->refuser('periode', 'Cette échéance n\'est pas ignorée.');
        }

        $ignoree->delete();
    }

    /**
     * Les charges, chacune avec sa prochaine échéance due et ses retards.
     *
     * @param  array{type?: ?string, statut?: ?string, q?: ?string}  $filtres
     * @return list<array<string, mixed>>
     */
    public function liste(array $filtres = []): array
    {
        $recherche = trim((string) ($filtres['q'] ?? ''));
        $charges = ChargeRecurrente::query()
            ->with(self::RELATIONS)
            ->when($filtres['type'] ?? null, fn ($q, $type) => $q->where('type', $type))
            ->when($filtres['statut'] ?? null, fn ($q, $statut) => $q->where('statut', $statut))
            ->when($recherche !== '', fn ($q) => $q->whereLike('libelle', "%{$recherche}%"))
            ->orderBy('libelle')
            ->orderBy('id')
            ->get();

        return $this->presenterAvecResume($charges);
    }

    /** @return array<string, mixed> */
    public function detail(ChargeRecurrente $charge): array
    {
        return $this->presenterAvecResume(new Collection([$charge]))[0];
    }

    /**
     * L'échéancier : en retard (au plus 12 mois en arrière), à venir jusqu'à
     * l'horizon (fin de la 13e semaine du prévisionnel par défaut), payées et
     * ignorées de la même fenêtre.
     *
     * @param  array{charge_recurrente_id?: ?int, type?: ?string, etat?: list<string>|null, du?: ?string, au?: ?string}  $filtres
     * @return array<string, mixed>
     */
    public function echeancier(array $filtres = []): array
    {
        $aujourdhui = now()->toDateString();
        $plusTot = $this->plusTot($aujourdhui);
        $du = max($filtres['du'] ?? $plusTot, $plusTot);
        $au = $filtres['au'] ?? PrevisionnelService::semaines($aujourdhui)[PrevisionnelService::SEMAINES - 1]['fin'];
        $etats = $filtres['etat'] ?? null;

        $charges = ChargeRecurrente::query()
            ->with(self::RELATIONS)
            ->when($filtres['charge_recurrente_id'] ?? null, fn ($q, $id) => $q->whereKey($id))
            ->when($filtres['type'] ?? null, fn ($q, $type) => $q->where('type', $type))
            ->get();

        $lignes = array_values(array_filter(
            $this->echeancesDe($charges, $du, $au, $aujourdhui),
            fn (array $e) => $etats === null || in_array($e['etat'], $etats, true),
        ));
        $totaux = [];

        foreach (['en_retard', 'a_venir', 'payee', 'ignoree'] as $etat) {
            $dansEtat = array_filter($lignes, fn (array $e) => $e['etat'] === $etat);
            $totaux[$etat] = [
                'nombre' => count($dansEtat),
                'montant' => SoldesTresorerieService::montant(array_sum(array_column($dansEtat, 'centimes')) / 100),
            ];
        }

        return [
            'du' => $du,
            'au' => $au,
            'data' => array_map(fn (array $e) => $this->presenterEcheance($e), $lignes),
            'totaux' => $totaux,
        ];
    }

    /**
     * Les échéances des charges dans [du, au], chacune avec son état, en
     * trois requêtes quel que soit le nombre de charges : les paiements
     * valides, les ignorances, leurs auteurs. Les échéances suspendues ne sont
     * gardées que si un paiement ou une ignorance les porte. Montants en
     * centimes (`centimes`) : le prévisionnel les somme.
     *
     * @return list<array<string, mixed>>
     */
    public function echeancesDe(Collection $charges, string $du, string $au, string $aujourdhui, bool $borner = true): array
    {
        if ($charges->isEmpty()) {
            return [];
        }

        $du = $borner ? max($du, $this->plusTot($aujourdhui)) : $du;

        $ids = $charges->modelKeys();
        $payees = OperationTresorerie::query()
            ->whereIn('charge_recurrente_id', $ids)
            ->whereNotNull('echeance_valide')
            ->get(['id', 'code', 'date_operation', 'montant', 'charge_recurrente_id', 'echeance_valide'])
            ->keyBy(fn (OperationTresorerie $o) => $o->charge_recurrente_id.'|'.$o->echeance_valide);
        $ignorees = EcheanceIgnoree::query()
            ->whereIn('charge_recurrente_id', $ids)
            ->with('auteur:id,name')
            ->get()
            ->keyBy(fn (EcheanceIgnoree $i) => $i->charge_recurrente_id.'|'.$i->periode);
        $echeances = [];

        foreach ($charges as $charge) {
            foreach (EcheancierCharges::echeances($charge, $du, $au) as $e) {
                $cle = $charge->id.'|'.$e['periode'];
                $paiement = $payees->get($cle);
                $ignoree = $ignorees->get($cle);

                if ($e['suspendue'] && $paiement === null && $ignoree === null) {
                    continue;
                }

                $echeances[] = [
                    'charge' => $charge,
                    'periode' => $e['periode'],
                    'date' => $e['date'],
                    'centimes' => (int) round((float) $charge->montant * 100),
                    'etat' => match (true) {
                        $paiement !== null => 'payee',
                        $ignoree !== null => 'ignoree',
                        $e['date'] < $aujourdhui => 'en_retard',
                        default => 'a_venir',
                    },
                    'paiement' => $paiement,
                    'ignoree' => $ignoree,
                ];
            }
        }

        usort($echeances, fn (array $a, array $b) => [$a['date'], $a['charge']->libelle, $a['charge']->id] <=> [$b['date'], $b['charge']->libelle, $b['charge']->id]);

        return $echeances;
    }

    /**
     * Une échéance de la charge, présentée avec son état — même ancienne de
     * plus de 12 mois : c'est la réponse au geste posé sur elle.
     *
     * @return array<string, mixed>|null
     */
    public function echeancePresentee(ChargeRecurrente $charge, string $periode): ?array
    {
        $echeance = EcheancierCharges::echeance($charge, $periode);

        if ($echeance === null) {
            return null;
        }

        $charge->loadMissing(self::RELATIONS);
        $lignes = $this->echeancesDe(new Collection([$charge]), $echeance['date'], $echeance['date'], now()->toDateString(), borner: false);

        return $lignes === [] ? null : $this->presenterEcheance($lignes[0]);
    }

    /**
     * Une échéance telle que l'API la rend.
     *
     * @param  array<string, mixed>  $e  ligne de echeancesDe()
     * @return array<string, mixed>
     */
    public function presenterEcheance(array $e): array
    {
        /** @var ChargeRecurrente $charge */
        $charge = $e['charge'];

        return [
            'charge' => [
                'id' => $charge->id,
                'libelle' => $charge->libelle,
                'type' => $charge->type,
                'categorie' => $charge->categorie,
                'mode' => $charge->mode,
                'statut' => $charge->statut,
                'tiers' => $charge->tiers === null ? null : ['id' => $charge->tiers->id, 'code' => $charge->tiers->code, 'name' => $charge->tiers->name],
            ],
            'periode' => $e['periode'],
            'libelle_periode' => EcheancierCharges::libelle($charge->periodicite, $e['periode']),
            'date' => $e['date'],
            'montant_prevu' => SoldesTresorerieService::montant($e['centimes'] / 100),
            'etat' => $e['etat'],
            'operation' => $e['paiement'] === null ? null : [
                'id' => $e['paiement']->id,
                'code' => $e['paiement']->code,
                'date' => $e['paiement']->date_operation->format('Y-m-d'),
                'montant' => SoldesTresorerieService::montant((float) $e['paiement']->montant),
            ],
            'ignoree' => $e['ignoree'] === null ? null : [
                'motif' => $e['ignoree']->motif,
                'par' => $e['ignoree']->auteur === null ? null : ['id' => $e['ignoree']->auteur->id, 'name' => $e['ignoree']->auteur->name],
                'le' => $e['ignoree']->created_at?->toIso8601String(),
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function presenter(ChargeRecurrente $charge): array
    {
        $charge->loadMissing(self::RELATIONS);

        return [
            'id' => $charge->id,
            'type' => $charge->type,
            'libelle' => $charge->libelle,
            'categorie' => $charge->categorie,
            'compte_contrepartie' => $charge->compteContrepartie === null ? null : [
                'id' => $charge->compteContrepartie->id,
                'code' => $charge->compteContrepartie->code,
                'label' => $charge->compteContrepartie->label,
            ],
            'montant' => SoldesTresorerieService::montant((float) $charge->montant),
            'taux_tva' => $charge->taux_tva === null ? null : (float) $charge->taux_tva,
            'compte_tresorerie' => $charge->compteTresorerie === null ? null : [
                'id' => $charge->compteTresorerie->id,
                'libelle' => $charge->compteTresorerie->libelle,
                'type' => $charge->compteTresorerie->type,
            ],
            'mode' => $charge->mode,
            'tiers' => $charge->tiers === null ? null : ['id' => $charge->tiers->id, 'code' => $charge->tiers->code, 'name' => $charge->tiers->name],
            'periodicite' => $charge->periodicite,
            'jour_echeance' => (int) $charge->jour_echeance,
            'date_debut' => $charge->date_debut->format('Y-m-d'),
            'date_fin' => $charge->date_fin?->format('Y-m-d'),
            // Terminée : sa date de fin est passée, elle ne produit plus rien.
            'terminee' => $charge->date_fin !== null && $charge->date_fin->format('Y-m-d') < now()->toDateString(),
            'statut' => $charge->statut,
            'suspensions' => array_values($charge->suspensions ?? []),
            'notes' => $charge->notes,
            'cree_par' => $charge->auteur === null ? null : ['id' => $charge->auteur->id, 'name' => $charge->auteur->name],
            'created_at' => $charge->created_at?->toIso8601String(),
        ];
    }

    /* ------------------------------------------------------------------ */

    /**
     * Chaque charge avec son résumé : prochaine échéance due, retards, nombre
     * de paiements, structure figée — calculés pour toutes ensemble
     * (echeancesDe + deux requêtes groupées), sans requête par charge.
     *
     * `structure_figee` est la règle de modifier(), donnée à l'écran pour
     * qu'il ne propose pas ce que le serveur refuserait : un paiement, même
     * ANNULÉ (il garde sa période), ou une échéance ignorée figent la nature
     * et la périodicité. `nombre_paiements`, lui, ne compte que les paiements
     * valides — une charge sans aucun paiement valide peut donc être figée.
     *
     * @return list<array<string, mixed>>
     */
    private function presenterAvecResume(Collection $charges): array
    {
        if ($charges->isEmpty()) {
            return [];
        }

        $aujourdhui = now()->toDateString();
        // Un an et une semaine : la prochaine échéance d'une charge annuelle.
        $au = Carbon::parse($aujourdhui)->addYear()->addWeek()->toDateString();
        $parCharge = collect($this->echeancesDe($charges, $this->plusTot($aujourdhui), $au, $aujourdhui))->groupBy(fn (array $e) => $e['charge']->id);
        $paiements = OperationTresorerie::query()
            ->whereIn('charge_recurrente_id', $charges->modelKeys())
            ->toBase()
            ->selectRaw('charge_recurrente_id, COUNT(*) as toutes, SUM(CASE WHEN statut = ? THEN 1 ELSE 0 END) as valides', [OperationTresorerie::STATUT_VALIDE])
            ->groupBy('charge_recurrente_id')
            ->get()
            ->keyBy(fn ($l) => (int) $l->charge_recurrente_id);
        $ignorees = EcheanceIgnoree::query()
            ->whereIn('charge_recurrente_id', $charges->modelKeys())
            ->distinct()
            ->pluck('charge_recurrente_id')
            ->map(fn ($id) => (int) $id)
            ->flip();

        return $charges->map(function (ChargeRecurrente $charge) use ($parCharge, $paiements, $ignorees) {
            $echeances = $parCharge->get($charge->id, collect());
            $retards = $echeances->where('etat', 'en_retard');
            $prochaine = $echeances->firstWhere('etat', 'a_venir');
            $operations = $paiements->get($charge->id);
            $nombrePaiements = (int) ($operations->valides ?? 0);

            return $this->presenter($charge) + [
                'prochaine_echeance' => $prochaine === null ? null : $this->presenterEcheance($prochaine),
                'en_retard' => [
                    'nombre' => $retards->count(),
                    'montant' => SoldesTresorerieService::montant($retards->sum('centimes') / 100),
                ],
                'nombre_paiements' => $nombrePaiements,
                'supprimable' => $nombrePaiements === 0,
                'structure_figee' => (int) ($operations->toutes ?? 0) > 0 || $ignorees->has($charge->id),
            ];
        })->values()->all();
    }

    /**
     * Le modèle d'une charge, validé : la forme ici, et les règles d'une
     * dépense ou recette par OperationsDiversesService — les mêmes qu'au
     * paiement, pour qu'une charge acceptée soit toujours payable.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function valider(array $data, ?ChargeRecurrente $existante = null): array
    {
        $valeurs = $existante === null ? [] : [
            'type' => $existante->type,
            'libelle' => $existante->libelle,
            'categorie' => $existante->categorie,
            'compte_contrepartie_id' => $existante->compte_contrepartie_id,
            'montant' => $existante->montant,
            'taux_tva' => $existante->taux_tva,
            'compte_tresorerie_id' => $existante->compte_tresorerie_id,
            'mode' => $existante->mode,
            'tiers_id' => $existante->tiers_id,
            'periodicite' => $existante->periodicite,
            'jour_echeance' => $existante->jour_echeance,
            'date_debut' => $existante->date_debut->format('Y-m-d'),
            'date_fin' => $existante->date_fin?->format('Y-m-d'),
            'notes' => $existante->notes,
        ];
        $valeurs = array_merge($valeurs, array_intersect_key($data, array_flip([
            'type', 'libelle', 'categorie', 'compte_contrepartie_id', 'montant', 'taux_tva', 'compte_tresorerie_id',
            'mode', 'tiers_id', 'periodicite', 'jour_echeance', 'date_debut', 'date_fin', 'notes',
        ])));

        $libelle = trim((string) ($valeurs['libelle'] ?? ''));

        if ($libelle === '') {
            $this->operations->refuser('libelle', 'Donnez un libellé à la charge (« Loyer du dépôt », « Abonnement internet »…).');
        }

        $montant = $this->operations->montant($valeurs['montant'] ?? null, 'montant');
        $periodicite = $valeurs['periodicite'] ?? null;

        if (! is_string($periodicite) || ! in_array($periodicite, EcheancierCharges::PERIODICITES, true)) {
            $this->operations->refuser('periodicite', 'La périodicité doit être : '.implode(', ', EcheancierCharges::PERIODICITES).'.');
        }

        $jour = filter_var($valeurs['jour_echeance'] ?? null, FILTER_VALIDATE_INT);
        $maximum = EcheancierCharges::jourMaximal($periodicite);

        if ($jour === false || $jour < 1 || $jour > $maximum) {
            $this->operations->refuser('jour_echeance', $periodicite === EcheancierCharges::HEBDOMADAIRE
                ? 'Le jour d\'une échéance hebdomadaire va de 1 (lundi) à 7 (dimanche).'
                : 'Le jour d\'échéance va de 1 à 31 (un jour absent du mois est ramené à son dernier jour).');
        }

        $debut = $this->operations->date($valeurs['date_debut'] ?? null, 'date_debut');
        $fin = $valeurs['date_fin'] ?? null;
        $fin = $fin === null || $fin === '' ? null : $this->operations->date($fin, 'date_fin');

        if ($fin !== null && $fin < $debut) {
            $this->operations->refuser('date_fin', 'La date de fin ne peut pas précéder la date de début.');
        }

        // Catégorie, contrepartie, mode, compte, TVA, tiers : les règles d'une
        // dépense ou recette, à l'identique (compte et tiers de l'entreprise,
        // contrepartie admise, TVA possible, recette par chèque sans compte).
        $regles = $this->diverses->verifierParametres($valeurs);
        $notes = trim((string) ($valeurs['notes'] ?? ''));
        $compteTresorerie = $valeurs['compte_tresorerie_id'] ?? null;

        return [
            'type' => $regles['type'],
            'libelle' => mb_substr($libelle, 0, 255),
            'categorie' => $regles['categorie']['cle'] ?? null,
            // Ce que l'utilisateur a désigné, pas ce que la catégorie résout :
            // une catégorie seule suit le plan de l'entreprise au paiement.
            'compte_contrepartie_id' => isset($valeurs['compte_contrepartie_id']) && $valeurs['compte_contrepartie_id'] !== '' ? $regles['contrepartie']->id : null,
            'montant' => $montant,
            'taux_tva' => $regles['taux'],
            // Sans compte désigné : celui par défaut du mode, résolu au paiement.
            'compte_tresorerie_id' => $compteTresorerie !== null && $compteTresorerie !== '' ? $regles['tresorerie']?->id : null,
            'mode' => $regles['mode'],
            'tiers_id' => $regles['tiers']?->id,
            'periodicite' => $periodicite,
            'jour_echeance' => $jour,
            'date_debut' => $debut,
            'date_fin' => $fin,
            'notes' => $notes !== '' ? mb_substr($notes, 0, 2000) : null,
        ];
    }

    /** L'échéance de cette période, due (ni hors calendrier, ni suspendue). */
    private function echeanceDue(ChargeRecurrente $charge, string $periode): array
    {
        $echeance = EcheancierCharges::echeance($charge, $periode);

        if ($echeance === null) {
            $this->operations->refuser('periode', "« {$periode} » n'est pas une échéance de cette charge (périodicité {$charge->periodicite}, du "
                .$charge->date_debut->format('d/m/Y').($charge->date_fin !== null ? ' au '.$charge->date_fin->format('d/m/Y') : '').').');
        }

        if ($echeance['suspendue']) {
            $this->operations->refuser('periode', 'Cette échéance tombe pendant une suspension de la charge : elle n\'est pas due.');
        }

        return $echeance;
    }

    private function exigerNonPayee(ChargeRecurrente $charge, string $periode): void
    {
        $paiement = OperationTresorerie::query()
            ->where('charge_recurrente_id', $charge->id)
            ->where('echeance_valide', $periode)
            ->first(['id', 'code', 'date_operation']);

        if ($paiement !== null) {
            $this->operations->refuser('periode', "Cette échéance est déjà payée : {$paiement->code} du {$paiement->date_operation->format('d/m/Y')}. "
                .'Annulez ce paiement pour la payer de nouveau.');
        }
    }

    private function ignoree(ChargeRecurrente $charge, string $periode): ?EcheanceIgnoree
    {
        return EcheanceIgnoree::where('charge_recurrente_id', $charge->id)->where('periode', $periode)->first();
    }

    /** La charge relue sous verrou (scopée : celle d'une autre entreprise n'existe pas). */
    private function verrouiller(ChargeRecurrente $charge): ChargeRecurrente
    {
        $verrouillee = $this->operations->verrouiller(ChargeRecurrente::whereKey($charge->id));

        if (! $verrouillee instanceof ChargeRecurrente) {
            $this->operations->refuser('charge', 'Cette charge n\'existe plus.');
        }

        return $verrouillee;
    }

    /** Le plus ancien retard pris en compte : 12 mois avant aujourd'hui. */
    private function plusTot(string $aujourdhui): string
    {
        return Carbon::parse($aujourdhui)->subMonthsNoOverflow(self::MOIS_DE_RETARD)->toDateString();
    }
}
