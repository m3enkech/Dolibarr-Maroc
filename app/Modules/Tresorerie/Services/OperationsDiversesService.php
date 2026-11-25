<?php

namespace App\Modules\Tresorerie\Services;

use App\Modules\Compta\Models\ComptaMapping;
use App\Modules\Compta\Models\Compte;
use App\Modules\Compta\Models\Ecriture;
use App\Modules\Compta\Services\ComptaService;
use App\Modules\Tiers\Models\Tiers;
use App\Modules\Tresorerie\CategoriesOperations;
use App\Modules\Tresorerie\Models\CompteTresorerie;
use App\Modules\Tresorerie\Models\OperationTresorerie;
use App\Modules\Ventes\Models\Paiement;
use Illuminate\Support\Facades\DB;

/**
 * Dépenses et recettes hors facture : loyer, électricité, frais bancaires,
 * apport d'un associé, intérêts reçus… payés ou reçus directement sur une
 * banque ou une caisse.
 *
 * L'ÉCRITURE (journal BQ, celui de tous les règlements) :
 *   dépense : D contrepartie HT · D TVA récupérable · C banque/caisse TTC
 *   recette : D banque/caisse TTC · C contrepartie HT · C TVA facturée
 *
 * LA TVA, facultative (0, 7, 10, 14 ou 20 %), se calcule ici à partir du TTC,
 * en centimes entiers : HT = arrondi(TTC / (1 + taux)), TVA = TTC − HT. La
 * somme retombe donc toujours exactement sur le TTC payé, au centime.
 *   - dépense en classe 6 (charge) → 34552 « TVA récupérable sur charges »
 *     (le mapping `tva_recuperable`) ;
 *   - dépense en immobilisation incorporelle ou corporelle (22, 23) payée
 *     directement → 34551 « TVA récupérable sur immobilisations », comme
 *     ComptaService::ecrireAchat : le CGI la distingue (déduction et
 *     régularisation sur 5 ans). Pas sur une immobilisation financière (24,
 *     25 : prêt, dépôt, caution, titres) ni en non-valeur (21), hors du
 *     champ de la TVA ;
 *   - recette en classe 7 (produit) → 4455 « TVA facturée » (`tva_facturee`) ;
 *   - toute autre combinaison (apport, emprunt, TVA due, compte courant…)
 *     n'est pas une opération taxable : un taux y est refusé.
 *
 * LA CONTREPARTIE : un compte de l'entreprise, actif, des classes 1, 2, 4, 6
 * ou 7. Jamais :
 *   - le résultat et le report à nouveau (116, 118, 119) : la clôture y verse
 *     le résultat des classes 6 et 7, un mouvement direct ferait diverger le
 *     bilan du CPC ;
 *   - les amortissements et provisions (28, 29) : des écritures d'inventaire,
 *     pas des sorties d'argent ;
 *   - la classe 5 : une banque contre une banque est un VIREMENT
 *     (VirementsService), qui a ses propres contrôles ;
 *   - la classe 3 (stocks, créances) : elle porte le compte clients ;
 *   - un compte de tiers collectif — clients, fournisseurs (mappings) et
 *     tout 441x « Fournisseurs et comptes rattachés » : un règlement qui y
 *     passerait sans facture ni lettrage fausserait l'encours du tiers. Un
 *     fournisseur se règle par sa facture (achats), un effet par l'écran des
 *     effets.
 *
 * LE COMPTE DE TRÉSORERIE : celui désigné, sinon la caisse par défaut pour
 * des espèces et la banque par défaut pour tout le reste (un chèque émis est
 * tiré sur la banque, qui est créditée à l'émission).
 *
 * UNE RECETTE PAR CHÈQUE n'a PAS de compte de trésorerie : comme le chèque
 * d'un client, elle attend en 5111 « Chèques à encaisser » jusqu'à son
 * bordereau de remise (RemisesChequesService), qui choisit la banque. La
 * créditer d'office en banque comptait l'argent avant son encaissement, et
 * le dépôt réel — un bordereau qui mêle chèques clients et chèques hors
 * facture, une seule ligne au relevé — n'aurait jamais pu être rapproché.
 *
 * UNE CAISSE N'EST JAMAIS CRÉDITRICE : une dépense en espèces ne prend pas
 * plus que ce qu'elle porte, à sa date et ensuite
 * (OperationsTresorerieService::exigerCaisseCouverte).
 *
 * Une dépense d'immobilisation payée ici n'alimente pas le registre des
 * immobilisations (ni amortissement) : celui-ci naît des factures
 * fournisseurs. Le comptable la reprend au registre s'il le faut.
 */
class OperationsDiversesService
{
    /** Taux de TVA admis (CGI marocain). */
    public const TAUX_TVA = [0, 7, 10, 14, 20];

    /** Modes de paiement d'une opération : ceux des règlements, plus le prélèvement bancaire. */
    public const MODES = [...Paiement::MODES, 'prelevement'];

    public const CLASSES_CONTREPARTIE = [1, 2, 4, 6, 7];

    private const LIBELLES_TYPES = [
        OperationTresorerie::TYPE_DEPENSE => 'Dépense',
        OperationTresorerie::TYPE_RECETTE => 'Recette',
    ];

    public function __construct(
        private OperationsTresorerieService $operations,
        private ComptaService $compta,
    ) {}

    /** Recette reçue par chèque : elle attend en 5111, sans compte de trésorerie. */
    public static function estChequeRecu(string $type, string $mode): bool
    {
        return $type === OperationTresorerie::TYPE_RECETTE && $mode === 'cheque';
    }

    /**
     * Enregistre une dépense ou une recette : tous les contrôles sont ici, et
     * non dans la requête HTTP, pour que le paiement d'une échéance de charge
     * récurrente (ChargesRecurrentesService::payer) n'ait qu'à appeler cette
     * méthode.
     *
     * @param  array{
     *     type: string, date: string, montant: float|int|string, mode: string,
     *     taux_tva?: float|int|string|null, compte_tresorerie_id?: int|string|null,
     *     compte_contrepartie_id?: int|string|null, categorie?: string|null,
     *     tiers_id?: int|string|null, libelle?: string|null, reference?: string|null,
     * }  $data
     * @param  array<string, mixed>  $liens  colonnes posées à l'insertion
     *                                       (OperationsTresorerieService::enregistrer) :
     *                                       l'échéance de charge récurrente payée
     */
    public function enregistrer(array $data, ?int $auteurId = null, array $liens = []): OperationTresorerie
    {
        $type = $this->type($data['type'] ?? null);
        $date = $this->operations->date($data['date'] ?? null, 'date');
        $montant = $this->operations->montant($data['montant'] ?? null, 'montant');
        [
            'categorie' => $categorie, 'contrepartie' => $contrepartie, 'mode' => $mode,
            'tresorerie' => $tresorerie, 'taux' => $taux, 'tiers' => $tiers,
        ] = $this->verifierParametres($data);

        [$ht, $tva] = self::ventiler($montant, $taux);

        $libelle = trim((string) ($data['libelle'] ?? ''));
        $libelle = $libelle !== '' ? mb_substr($libelle, 0, 255) : ($categorie['label'] ?? $contrepartie->label);
        $reference = trim((string) ($data['reference'] ?? ''));

        $ligneContrepartie = ['compte' => $contrepartie, 'tiers_id' => $tiers?->id, 'libelle' => $libelle];
        $ligneTresorerie = ['compte' => $tresorerie?->compte ?? $this->compta->compteParDefaut('cheques'), 'libelle' => $libelle];
        $lignes = [];

        if ($type === OperationTresorerie::TYPE_DEPENSE) {
            $lignes[] = $ligneContrepartie + ['debit' => $ht, 'credit' => 0];
            if ($tva > 0) {
                $lignes[] = ['compte' => $this->compteTva($type, $contrepartie), 'debit' => $tva, 'credit' => 0, 'libelle' => "TVA {$this->tauxLisible($taux)} — {$libelle}"];
            }
            $lignes[] = $ligneTresorerie + ['debit' => 0, 'credit' => $montant];
        } else {
            $lignes[] = $ligneTresorerie + ['debit' => $montant, 'credit' => 0];
            $lignes[] = $ligneContrepartie + ['debit' => 0, 'credit' => $ht];
            if ($tva > 0) {
                $lignes[] = ['compte' => $this->compteTva($type, $contrepartie), 'debit' => 0, 'credit' => $tva, 'libelle' => "TVA {$this->tauxLisible($taux)} — {$libelle}"];
            }
        }

        $attributs = [
            'date_operation' => $date,
            'compte_tresorerie_id' => $tresorerie?->id,
            'compte_contrepartie_id' => $contrepartie->id,
            'tiers_id' => $tiers?->id,
            'categorie' => $categorie['cle'] ?? null,
            'mode' => $mode,
            'libelle' => $libelle,
            'reference' => $reference !== '' ? mb_substr($reference, 0, 100) : null,
            'montant' => $montant,
            'taux_tva' => $taux,
            'montant_ht' => $ht,
            'montant_tva' => $tva,
        ];
        $libelleEcriture = self::LIBELLES_TYPES[$type].' — '.$libelle.($tiers !== null ? " — {$tiers->name}" : '');
        // Avant le contrôle de la caisse : une date close l'emporte sur un solde.
        $this->operations->exigerExerciceOuvert($date, 'date');

        return DB::transaction(function () use ($type, $date, $montant, $tresorerie, $attributs, $libelleEcriture, $lignes, $auteurId, $liens) {
            // Dans la transaction : la caisse est verrouillée jusqu'à l'écriture.
            if ($type === OperationTresorerie::TYPE_DEPENSE && $tresorerie !== null) {
                $this->operations->exigerCaisseCouverte($tresorerie, $date, $montant, 'montant');
            }

            return $this->operations->enregistrer($type, $attributs, Ecriture::JOURNAL_TRESORERIE, $libelleEcriture, $lignes, $auteurId, $liens);
        });
    }

    /**
     * Les règles d'une dépense ou d'une recette qui ne tiennent ni à sa date
     * ni à son montant : type, catégorie, contrepartie admise, mode, compte de
     * trésorerie, TVA possible, tiers de l'entreprise. Publique pour les
     * charges récurrentes (ChargesRecurrentesService), qui valident leur
     * modèle avec EXACTEMENT ces règles : une charge enregistrée ne doit pas
     * se révéler impayable à sa première échéance.
     *
     * Sans compte de trésorerie désigné, `tresorerie` est celui par défaut
     * du mode (null pour une recette par chèque, qui attend en 5111).
     *
     * @param  array<string, mixed>  $data
     * @return array{type: string, categorie: ?array, contrepartie: Compte, mode: string, tresorerie: ?CompteTresorerie, taux: ?float, tiers: ?Tiers}
     */
    public function verifierParametres(array $data): array
    {
        $type = $this->type($data['type'] ?? null);
        $categorie = $this->categorie($data['categorie'] ?? null, $type);
        $contrepartie = $this->contrepartie($data['compte_contrepartie_id'] ?? null, $categorie);
        $mode = $this->mode($data['mode'] ?? null);
        $tresorerie = self::estChequeRecu($type, $mode)
            ? $this->sansCompteDeTresorerie($data['compte_tresorerie_id'] ?? null)
            : $this->compteDeTresorerie($data['compte_tresorerie_id'] ?? null, $mode);

        return [
            'type' => $type,
            'categorie' => $categorie,
            'contrepartie' => $contrepartie,
            'mode' => $mode,
            'tresorerie' => $tresorerie,
            'taux' => $this->taux($data['taux_tva'] ?? null, $type, $contrepartie),
            'tiers' => $this->tiers($data['tiers_id'] ?? null),
        ];
    }

    /**
     * TTC → [HT, TVA] au centime, en entiers : la TVA est le RESTE, jamais un
     * second arrondi, pour que HT + TVA = TTC exactement.
     *
     * @return array{0: float, 1: float}
     */
    public static function ventiler(float $ttc, ?float $taux): array
    {
        $ttcCentimes = (int) round($ttc * 100);

        if ($taux === null || $taux <= 0) {
            return [(float) ($ttcCentimes / 100), 0.0];
        }

        $htCentimes = (int) round($ttcCentimes * 100 / (100 + $taux));

        return [(float) ($htCentimes / 100), (float) (($ttcCentimes - $htCentimes) / 100)];
    }

    /* ------------------------------------------------------------------ */

    private function type(mixed $type): string
    {
        if (! is_string($type) || ! isset(self::LIBELLES_TYPES[$type])) {
            $this->operations->refuser('type', 'Le type doit être « depense » ou « recette ».');
        }

        return $type;
    }

    /** @return array{cle: string, label: string, type: string, code: string, taux_tva: ?int}|null */
    private function categorie(mixed $cle, string $type): ?array
    {
        if ($cle === null || $cle === '') {
            return null;
        }

        $categorie = is_string($cle) ? CategoriesOperations::get($cle) : null;

        if ($categorie === null) {
            $this->operations->refuser('categorie', 'Cette catégorie n\'existe pas.');
        }

        if ($categorie['type'] !== $type) {
            $this->operations->refuser('categorie', sprintf(
                '« %s » est une catégorie de %s.',
                $categorie['label'],
                $categorie['type'] === OperationTresorerie::TYPE_DEPENSE ? 'dépense' : 'recette',
            ));
        }

        return ['cle' => $cle] + $categorie;
    }

    /**
     * Le compte désigné, sinon celui de la catégorie. Validé par le modèle
     * scopé : le compte d'une autre entreprise est « inexistant ».
     */
    private function contrepartie(mixed $id, ?array $categorie): Compte
    {
        if ($id !== null && $id !== '') {
            $compte = filter_var($id, FILTER_VALIDATE_INT) !== false ? Compte::whereKey((int) $id)->first() : null;

            if ($compte === null) {
                $this->operations->refuser('compte_contrepartie_id', 'Ce compte comptable n\'existe pas.');
            }
        } elseif ($categorie !== null) {
            $compte = $this->compta->compteParCode($categorie['code']);
        } else {
            $this->operations->refuser('compte_contrepartie_id', 'Choisissez une catégorie ou un compte de contrepartie.');
        }

        if (! $compte->is_active) {
            $this->operations->refuser('compte_contrepartie_id', "Le compte {$compte->code} est désactivé.");
        }

        if ($compte->classe === 5) {
            $this->operations->refuser('compte_contrepartie_id', "Le compte {$compte->code} est un compte de trésorerie : passez un virement entre comptes.");
        }

        if (! in_array($compte->classe, self::CLASSES_CONTREPARTIE, true)) {
            $this->operations->refuser('compte_contrepartie_id', "Le compte {$compte->code} (classe {$compte->classe}) ne peut pas être la contrepartie d'une dépense ou d'une recette : seules les classes 1, 2, 4, 6 et 7 le peuvent.");
        }

        if (preg_match('/^11[689]/', $compte->code)) {
            $this->operations->refuser('compte_contrepartie_id', "Le compte {$compte->code} porte le résultat ou le report à nouveau : seule la clôture (ou l'affectation du résultat) y écrit.");
        }

        if (preg_match('/^2[89]/', $compte->code)) {
            $this->operations->refuser('compte_contrepartie_id', "Le compte {$compte->code} est un amortissement ou une provision : une écriture d'inventaire, pas une dépense ni une recette.");
        }

        $collectifs = ComptaMapping::whereIn('cle', ['clients', 'fournisseurs'])->pluck('compte_id')->map(fn ($v) => (int) $v)->all();

        if (in_array($compte->id, $collectifs, true) || str_starts_with($compte->code, '441')) {
            $this->operations->refuser('compte_contrepartie_id', "Le compte {$compte->code} est un compte de tiers (clients, fournisseurs) : réglez la facture elle-même, l'encours du tiers resterait faux.");
        }

        return $compte;
    }

    private function mode(mixed $mode): string
    {
        if (! is_string($mode) || ! in_array($mode, self::MODES, true)) {
            $this->operations->refuser('mode', 'Le mode de paiement doit être : '.implode(', ', self::MODES).'.');
        }

        return $mode;
    }

    /** Recette par chèque : aucun compte de trésorerie, la banque se choisit au bordereau. */
    private function sansCompteDeTresorerie(mixed $id): null
    {
        if ($id !== null && $id !== '') {
            $this->operations->refuser('compte_tresorerie_id', 'Un chèque reçu attend en 5111 « Chèques à encaisser » jusqu\'à sa remise : la banque se choisit sur le bordereau de remise.');
        }

        return null;
    }

    /** Espèces ↔ caisse ; tout autre mode ↔ banque. */
    private function compteDeTresorerie(mixed $id, string $mode): CompteTresorerie
    {
        $type = $mode === 'especes' ? CompteTresorerie::TYPE_CAISSE : CompteTresorerie::TYPE_BANQUE;

        if ($id === null || $id === '') {
            return $this->operations->tresorerieParDefaut($type);
        }

        $tresorerie = $this->operations->tresorerie($id, 'compte_tresorerie_id');

        if ($tresorerie->type !== $type) {
            $this->operations->refuser('compte_tresorerie_id', $type === CompteTresorerie::TYPE_CAISSE
                ? "« {$tresorerie->libelle} » est une banque : des espèces passent par une caisse."
                : "« {$tresorerie->libelle} » est une caisse : seules les espèces y passent.");
        }

        return $tresorerie;
    }

    private function taux(mixed $taux, string $type, Compte $contrepartie): ?float
    {
        if ($taux === null || $taux === '') {
            return null;
        }

        if (! is_numeric($taux) || ! in_array((float) $taux, array_map('floatval', self::TAUX_TVA), true)) {
            $this->operations->refuser('taux_tva', 'Le taux de TVA doit être 0, 7, 10, 14 ou 20 %.');
        }

        $taux = (float) $taux;

        if ($taux > 0 && $this->compteTva($type, $contrepartie) === null) {
            $this->operations->refuser('taux_tva', match (true) {
                $type === OperationTresorerie::TYPE_RECETTE => "Le compte {$contrepartie->code} n'est pas un produit : cette recette ne porte pas de TVA.",
                $contrepartie->classe === 2 => "Le compte {$contrepartie->code} n'est pas une immobilisation incorporelle ou corporelle (22, 23) : la TVA récupérable sur immobilisations ne s'y applique pas.",
                default => "Le compte {$contrepartie->code} n'est ni une charge ni une immobilisation : cette dépense ne porte pas de TVA.",
            });
        }

        return $taux;
    }

    /** Compte de TVA de l'opération, ou null si elle n'est pas taxable. */
    private function compteTva(string $type, Compte $contrepartie): ?Compte
    {
        return match (true) {
            $type === OperationTresorerie::TYPE_DEPENSE && $contrepartie->classe === 6 => $this->compta->compteParDefaut('tva_recuperable'),
            $type === OperationTresorerie::TYPE_DEPENSE && preg_match('/^2[23]/', $contrepartie->code) === 1 => $this->compta->compteParCode('34551'),
            $type === OperationTresorerie::TYPE_RECETTE && $contrepartie->classe === 7 => $this->compta->compteParDefaut('tva_facturee'),
            default => null,
        };
    }

    private function tiers(mixed $id): ?Tiers
    {
        if ($id === null || $id === '') {
            return null;
        }

        // Scopé (et hors corbeille) : le tiers d'une autre entreprise est « inexistant ».
        $tiers = filter_var($id, FILTER_VALIDATE_INT) !== false ? Tiers::whereKey((int) $id)->first() : null;

        if ($tiers === null) {
            $this->operations->refuser('tiers_id', 'Ce tiers n\'existe pas.');
        }

        return $tiers;
    }

    private function tauxLisible(?float $taux): string
    {
        return rtrim(rtrim(number_format((float) $taux, 2, ',', ''), '0'), ',').' %';
    }
}
