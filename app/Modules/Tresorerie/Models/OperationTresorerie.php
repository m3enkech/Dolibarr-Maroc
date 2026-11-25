<?php

namespace App\Modules\Tresorerie\Models;

use App\Core\Tenancy\BelongsToTenant;
use App\Models\User;
use App\Modules\Compta\Models\Compte;
use App\Modules\Compta\Models\Ecriture;
use App\Modules\Tiers\Models\Tiers;
use App\Modules\Ventes\Models\Paiement;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Pièce d'une opération de trésorerie hors facture : dépense, recette,
 * virement, remise de chèques, solde d'ouverture. Le montant qui fait foi est
 * au grand livre (`ecriture_id`) ; l'annulation est une contre-passation
 * (`ecriture_annulation_id`), jamais une suppression.
 *
 * `statut`, `ecriture_*`, `annule_par_id`, `remise_id`, `remis_hors_bordereau_at`
 * et le lien à une charge récurrente (`charge_recurrente_id`, `periode`,
 * `echeance_valide`) hors `fillable` : seuls les services de la trésorerie
 * les posent (forceFill, update ciblé), jamais une saisie.
 */
#[Fillable([
    'code', 'type', 'date_operation',
    'compte_tresorerie_id', 'compte_tresorerie_destination_id', 'compte_contrepartie_id', 'tiers_id',
    'categorie', 'mode', 'libelle', 'reference',
    'montant', 'taux_tva', 'montant_ht', 'montant_tva', 'montant_hors_pieces', 'paiement_ids', 'recette_ids', 'sens',
    'user_id',
])]
class OperationTresorerie extends Model
{
    use BelongsToTenant;

    public const TYPE_DEPENSE = 'depense';

    public const TYPE_RECETTE = 'recette';

    public const TYPE_VIREMENT = 'virement';

    public const TYPE_REMISE = 'remise';

    public const TYPE_OUVERTURE = 'ouverture';

    public const TYPES = [self::TYPE_DEPENSE, self::TYPE_RECETTE, self::TYPE_VIREMENT, self::TYPE_REMISE, self::TYPE_OUVERTURE];

    public const STATUT_VALIDE = 'valide';

    public const STATUT_ANNULEE = 'annulee';

    /** Préfixe de numérotation (SequenceService) par type. */
    public const PREFIXES = [
        self::TYPE_DEPENSE => 'DEP',
        self::TYPE_RECETTE => 'REC',
        self::TYPE_VIREMENT => 'VIR',
        self::TYPE_REMISE => 'REM',
        self::TYPE_OUVERTURE => 'OUV',
    ];

    /** Ouverture : le compte est débiteur (de l'argent dessus) ou créditeur (découvert). */
    public const SENS_DEBITEUR = 'debiteur';

    public const SENS_CREDITEUR = 'crediteur';

    protected $table = 'operations_tresorerie';

    protected function casts(): array
    {
        return [
            'date_operation' => 'date:Y-m-d',
            'date_annulation' => 'date:Y-m-d',
            'montant' => 'decimal:2',
            'taux_tva' => 'decimal:2',
            'montant_ht' => 'decimal:2',
            'montant_tva' => 'decimal:2',
            'montant_hors_pieces' => 'decimal:2',
            'paiement_ids' => 'array',
            'recette_ids' => 'array',
            'remis_hors_bordereau_at' => 'datetime',
        ];
    }

    public function compteTresorerie(): BelongsTo
    {
        return $this->belongsTo(CompteTresorerie::class);
    }

    public function compteTresorerieDestination(): BelongsTo
    {
        return $this->belongsTo(CompteTresorerie::class, 'compte_tresorerie_destination_id');
    }

    public function compteContrepartie(): BelongsTo
    {
        return $this->belongsTo(Compte::class, 'compte_contrepartie_id');
    }

    public function tiers(): BelongsTo
    {
        return $this->belongsTo(Tiers::class)->withTrashed();
    }

    public function ecriture(): BelongsTo
    {
        return $this->belongsTo(Ecriture::class);
    }

    public function ecritureAnnulation(): BelongsTo
    {
        return $this->belongsTo(Ecriture::class, 'ecriture_annulation_id');
    }

    public function auteur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function annulePar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'annule_par_id');
    }

    /**
     * Remise : les chèques clients qu'elle porte EN CE MOMENT en banque — vide
     * une fois annulée. Ce qu'elle contenait à la saisie : `paiement_ids`.
     */
    public function cheques(): HasMany
    {
        return $this->hasMany(Paiement::class, 'remise_id');
    }

    /**
     * Remise : les recettes reçues par chèque qu'elle porte en ce moment
     * (vide une fois annulée ; à la saisie : `recette_ids`).
     */
    public function recettesRemises(): HasMany
    {
        return $this->hasMany(self::class, 'remise_id');
    }

    /**
     * Dépense ou recette qui a payé une échéance d'une charge récurrente
     * (`periode`). Annulée, elle garde le lien — l'échéance redevient due
     * parce que `echeance_valide` est remis à NULL, pas parce que le lien
     * disparaît.
     */
    public function chargeRecurrente(): BelongsTo
    {
        return $this->belongsTo(ChargeRecurrente::class);
    }

    /** Recette reçue par chèque : le bordereau qui l'a remise en banque. */
    public function remise(): BelongsTo
    {
        return $this->belongsTo(self::class, 'remise_id');
    }

    /**
     * Recette reçue par CHÈQUE : sans banque, elle attend en 5111 « Chèques à
     * encaisser » jusqu'à son bordereau de remise, comme le chèque d'un client.
     */
    public function estChequeEnTransit(): bool
    {
        return $this->type === self::TYPE_RECETTE && $this->mode === 'cheque' && $this->compte_tresorerie_id === null;
    }

    public function estAnnulee(): bool
    {
        return $this->statut === self::STATUT_ANNULEE;
    }

    /**
     * Écritures d'opérations ANNULÉES (l'origine et sa contre-passation) de
     * l'entreprise courante, en sous-requête : ensemble elles s'annulent, et
     * aucune banque ne les portera sur un relevé. Le rapprochement et le
     * compte des lignes à pointer les écartent ; le grand livre, les soldes et
     * les mouvements les gardent — elles y racontent ce qui s'est passé.
     */
    public static function ecrituresNeutralisees(): Builder
    {
        return Ecriture::query()
            ->select('id')
            ->whereIn('operation_tresorerie_id', static::query()->select('id')->where('statut', self::STATUT_ANNULEE));
    }

    /**
     * Écritures qui POSENT un solde au lieu de le mouvementer, de l'entreprise
     * courante, en sous-requête : le solde d'ouverture de trésorerie en
     * vigueur (son écriture d'origine) et les à-nouveaux d'une reprise de
     * balance (journal AN ; ceux d'une clôture sont déjà écartés partout).
     * Aucune ligne de relevé ne leur répond — un relevé porte des mouvements,
     * son solde de départ est un en-tête : elles comptent dans le solde, mais
     * ne sont jamais « à pointer ».
     */
    public static function ecrituresDeSoldeInitial(): Builder
    {
        return Ecriture::query()
            ->select('id')
            ->where(fn ($q) => $q
                ->where('journal', Ecriture::JOURNAL_A_NOUVEAUX)
                ->orWhereIn('id', static::query()->select('ecriture_id')
                    ->where('type', self::TYPE_OUVERTURE)
                    ->where('statut', self::STATUT_VALIDE)
                    ->whereNotNull('ecriture_id')));
    }
}
