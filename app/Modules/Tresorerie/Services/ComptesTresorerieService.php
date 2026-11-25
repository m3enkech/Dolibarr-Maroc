<?php

namespace App\Modules\Tresorerie\Services;

use App\Modules\Achats\Models\PaiementFournisseur;
use App\Modules\Compta\Models\BankStatement;
use App\Modules\Compta\Models\ComptaMapping;
use App\Modules\Compta\Models\Compte;
use App\Modules\Compta\Models\Immobilisation;
use App\Modules\Compta\Services\ComptaService;
use App\Modules\Effets\Models\Effet;
use App\Modules\Tresorerie\Models\ChargeRecurrente;
use App\Modules\Tresorerie\Models\CompteTresorerie;
use App\Modules\Tresorerie\Models\OperationTresorerie;
use App\Modules\Ventes\Models\Paiement;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Gestion des comptes de trésorerie : comptes principaux, création avec
 * sous-compte comptable, modification, compte par défaut, suppression.
 *
 * Le compte par défaut d'un type EST le mapping banque/caisse de la compta :
 * c'est lui que lisent déjà toutes les écritures de règlement sans compte
 * choisi (ComptaService, EffetService, la caisse, la facturation des
 * abonnements). Désigner une autre banque par défaut, c'est donc déplacer ce
 * mapping — une seule source de vérité, qui ne peut pas diverger.
 */
class ComptesTresorerieService
{
    /**
     * Racines CGNC des sous-comptes générés : 5141 « Banques » et 5161
     * « Caisses », comptes à 4 chiffres du plan. Un sous-compte leur ajoute
     * deux chiffres (514101, 514102… ; 516101…), comme le font les plans
     * marocains détaillés : le préfixe dit la nature du compte, la balance le
     * range sous son poste et le bilan dans la trésorerie (classe 5). Deux
     * chiffres = 99 banques ou caisses, plus qu'une PME n'en ouvrira.
     */
    public const RACINES = [
        CompteTresorerie::TYPE_BANQUE => '5141',
        CompteTresorerie::TYPE_CAISSE => '5161',
    ];

    private const LIBELLES_PRINCIPAUX = [
        CompteTresorerie::TYPE_BANQUE => 'Banque principale',
        CompteTresorerie::TYPE_CAISSE => 'Caisse principale',
    ];

    private const PLURIELS = [
        CompteTresorerie::TYPE_BANQUE => 'banques',
        CompteTresorerie::TYPE_CAISSE => 'caisses',
    ];

    public function __construct(
        private ComptaService $compta,
        private SoldesTresorerieService $soldes,
    ) {}

    /**
     * Rattache une trésorerie à chaque compte par défaut (mappings banque et
     * caisse : 5141 et 5161, ou ce que l'entreprise a choisi), et à 5141/5161
     * s'ils portent des écritures sans être rattachés — un mapping changé
     * avant ce module laisserait sinon leur historique hors de la position.
     *
     * Rien n'est réécrit : la trésorerie DÉSIGNE le compte qui porte déjà
     * l'historique (reprise Zoho comprise), elle ne le déplace pas.
     *
     * Paresseux et idempotent, donc appelé par des lectures : deux requêtes
     * parallèles peuvent tenter la même création. createOrFirst s'appuie sur
     * unique(tenant_id, compte_id) et relit la ligne gagnante au lieu de
     * répondre 500 — l'incident des comptes 3497/4497 créés pendant un GET.
     */
    public function assurerComptesPrincipaux(): void
    {
        $rattaches = CompteTresorerie::pluck('type', 'compte_id')->all();
        $aCreer = [];

        foreach ($this->defauts() as $type => $compteId) {
            if ($compteId !== null && ! isset($rattaches[$compteId])) {
                $aCreer[$compteId] ??= $type;
            }
        }

        $standards = Compte::whereIn('code', self::RACINES)->pluck('id', 'code');
        foreach (self::RACINES as $type => $code) {
            $compteId = $standards->get($code);

            if ($compteId !== null && ! isset($rattaches[$compteId]) && ! isset($aCreer[$compteId]) && $this->compteMouvemente($compteId)) {
                $aCreer[$compteId] = $type;
            }
        }

        foreach ($aCreer as $compteId => $type) {
            // Le premier compte d'un type est « la » banque ou caisse
            // principale ; un compte rattaché après coup garde son libellé.
            $libelle = in_array($type, $rattaches, true)
                ? Compte::whereKey($compteId)->value('label')
                : self::LIBELLES_PRINCIPAUX[$type];

            CompteTresorerie::createOrFirst(['compte_id' => $compteId], [
                'type' => $type,
                'libelle' => mb_substr((string) $libelle, 0, 100),
                'compte_genere' => false,
                'actif' => true,
                'ordre' => 0,
            ]);

            $rattaches[$compteId] = $type;
        }
    }

    /** @return array{banque: ?int, caisse: ?int} compte comptable par défaut de chaque type */
    public function defauts(): array
    {
        $this->compta->initialiserPlanComptable();

        $mappings = ComptaMapping::whereIn('cle', CompteTresorerie::TYPES)->pluck('compte_id', 'cle');

        return [
            CompteTresorerie::TYPE_BANQUE => $mappings->has('banque') ? (int) $mappings['banque'] : null,
            CompteTresorerie::TYPE_CAISSE => $mappings->has('caisse') ? (int) $mappings['caisse'] : null,
        ];
    }

    /** Toutes les trésoreries, banques puis caisses, dans l'ordre choisi. */
    public function liste(bool $actifsSeulement = false): Collection
    {
        $this->assurerComptesPrincipaux();

        return CompteTresorerie::with('compte:id,code,label,classe')
            ->when($actifsSeulement, fn ($q) => $q->where('actif', true))
            ->orderBy('type') // « banque » < « caisse »
            ->orderBy('ordre')
            ->orderBy('libelle')
            ->orderBy('id')
            ->get();
    }

    /**
     * Comptes comptables qui portent au moins une écriture ou un relevé : leur
     * trésorerie ne se supprime pas.
     *
     * @param  list<int>  $compteIds
     * @return array<int, true>
     */
    public function comptesMouvementes(array $compteIds): array
    {
        if ($compteIds === []) {
            return [];
        }

        // Filtre d'entreprise explicite (jointure sur ecritures) : voir SoldesTresorerieService::lignes.
        $avecEcritures = $this->soldes->lignes()
            ->whereIn('el.compte_id', $compteIds)
            ->distinct()
            ->pluck('el.compte_id');

        $avecReleves = BankStatement::whereIn('compte_id', $compteIds)->distinct()->pluck('compte_id');

        return $avecEcritures->merge($avecReleves)->mapWithKeys(fn ($id) => [(int) $id => true])->all();
    }

    /** @param  array<string, mixed>  $data  champs validés par StoreCompteTresorerieRequest */
    public function creer(array $data): CompteTresorerie
    {
        $this->assurerComptesPrincipaux();

        return DB::transaction(function () use ($data) {
            $type = $data['type'];
            $existant = isset($data['compte_id']);
            $compte = $existant
                ? $this->compteExistant((int) $data['compte_id'])
                : $this->genererSousCompte($type, $data['libelle']);

            $tresorerie = CompteTresorerie::create([
                'type' => $type,
                'libelle' => $data['libelle'],
                'etablissement' => $data['etablissement'] ?? null,
                'rib' => $data['rib'] ?? null,
                'swift' => $data['swift'] ?? null,
                'compte_id' => $compte->id,
                'compte_genere' => ! $existant,
                'actif' => true,
                'ordre' => $data['ordre'] ?? (int) CompteTresorerie::where('type', $type)->max('ordre') + 1,
            ]);

            if (! empty($data['est_defaut'])) {
                $this->designerParDefaut($tresorerie);
            }

            return $tresorerie->load('compte:id,code,label,classe');
        });
    }

    /** @param  array<string, mixed>  $data  champs validés par UpdateCompteTresorerieRequest */
    public function modifier(CompteTresorerie $tresorerie, array $data): CompteTresorerie
    {
        $veutDefaut = array_key_exists('est_defaut', $data) ? (bool) $data['est_defaut'] : null;
        $pluriel = self::PLURIELS[$tresorerie->type];
        $this->defauts(); // le mapping du type existe avant d'être verrouillé

        return DB::transaction(function () use ($tresorerie, $data, $veutDefaut, $pluriel) {
            // Contrôles et écriture sous le même verrou : lus avant, ils
            // laissaient « désigner B par défaut » et « désactiver B », envoyés
            // ensemble, aboutir tous deux — un défaut désactivé.
            [$tresorerie, $estDefaut] = $this->verrouiller($tresorerie);
            $actif = array_key_exists('actif', $data) ? (bool) $data['actif'] : $tresorerie->actif;

            // Il faut TOUJOURS un compte par défaut par type : c'est lui qui reçoit
            // les règlements sans compte choisi. On en change en désignant
            // l'autre, jamais en retirant celui-ci.
            if ($veutDefaut === false && $estDefaut) {
                $this->refuser('est_defaut', "C'est le compte par défaut des {$pluriel} : désignez-en un autre, il en faut toujours un.");
            }

            if ($veutDefaut === true && ! $actif) {
                $this->refuser('est_defaut', 'Un compte désactivé ne peut pas être le compte par défaut.');
            }

            if (! $actif && $tresorerie->actif) {
                if ($estDefaut) {
                    $this->refuser('actif', "C'est le compte par défaut des {$pluriel} : désignez-en un autre avant de le désactiver.");
                }

                $this->exigerUnAutreActif($tresorerie, 'actif');
            }

            $tresorerie->fill(array_intersect_key($data, array_flip(['libelle', 'etablissement', 'rib', 'swift', 'ordre', 'actif'])));
            $tresorerie->save();

            // Le sous-compte généré pour cette trésorerie suit son nom ; un
            // compte du plan rattaché (5141, 5161…) n'est jamais renommé.
            if ($tresorerie->compte_genere && $tresorerie->wasChanged('libelle')) {
                Compte::whereKey($tresorerie->compte_id)->update(['label' => $tresorerie->libelle]);
            }

            if ($veutDefaut === true && ! $estDefaut) {
                $this->designerParDefaut($tresorerie);
            }

            return $tresorerie->refresh()->load('compte:id,code,label,classe');
        });
    }

    /**
     * Suppression : seulement une trésorerie qui n'a jamais servi. Celle qui a
     * des mouvements se désactive — son historique doit rester lisible.
     */
    public function supprimer(CompteTresorerie $tresorerie): void
    {
        $pluriel = self::PLURIELS[$tresorerie->type];
        $this->defauts();

        DB::transaction(function () use ($tresorerie, $pluriel) {
            // Sous le verrou du type, comme modifier() : une désignation par
            // défaut envoyée en même temps ne peut pas viser une fiche supprimée.
            [$tresorerie, $estDefaut] = $this->verrouiller($tresorerie);

            if ($estDefaut) {
                $this->refuser('compte', "C'est le compte par défaut des {$pluriel} : désignez-en un autre avant de le supprimer.");
            }

            if ($this->aDesMouvements($tresorerie)) {
                $this->refuser('compte', 'Ce compte a des mouvements : désactivez-le plutôt.');
            }

            // Désigné sur une charge récurrente, sans mouvement encore : la clé
            // étrangère refuserait la suppression (une erreur 500). Le dire, et
            // laisser l'utilisateur choisir le compte qui le remplace — le
            // ramener d'office au « défaut du mode » changerait la banque de
            // ses prochains loyers sans qu'il le sache.
            $charge = ChargeRecurrente::where('compte_tresorerie_id', $tresorerie->id)->orderBy('libelle')->first(['id', 'libelle']);

            if ($charge !== null) {
                $this->refuser('compte', "Ce compte est celui de la charge récurrente « {$charge->libelle} » : désignez-lui un autre compte, ou désactivez celui-ci plutôt.");
            }

            if ($tresorerie->actif) {
                $this->exigerUnAutreActif($tresorerie, 'compte');
            }

            $compte = Compte::find($tresorerie->compte_id);
            $tresorerie->delete();

            // Le sous-compte créé pour elle part avec elle, s'il n'a servi à
            // rien d'autre : sinon il resterait au plan, vide, et bloquerait
            // son code. Un compte du plan rattaché (compte_genere = false) reste.
            if ($tresorerie->compte_genere && $compte !== null && $this->compteLibre($compte)) {
                $compte->delete();
            }
        });
    }

    /* ------------------------------------------------------------------ */

    /**
     * Verrou de toute décision sur le défaut ou l'état actif d'un type, pris
     * dans la transaction de l'écriture : la ligne de mapping du type d'abord
     * (le même ordre partout, ComptesController::updateMapping compris : pas
     * d'interblocage), puis la fiche, RELUE. Toutes ces décisions passant par
     * le même mapping, elles s'exécutent l'une après l'autre pour un type.
     * Sans effet sous SQLite, qui sérialise déjà les écritures.
     *
     * @return array{0: CompteTresorerie, 1: bool} la fiche relue, et si elle est le défaut
     */
    private function verrouiller(CompteTresorerie $tresorerie): array
    {
        $defaut = ComptaMapping::where('cle', $tresorerie->type)->lockForUpdate()->value('compte_id');
        $fiche = CompteTresorerie::whereKey($tresorerie->id)->lockForUpdate()->firstOrFail();

        return [$fiche, $defaut !== null && (int) $defaut === (int) $fiche->compte_id];
    }

    /** À appeler sous verrouiller() (ou sur une fiche qui vient d'être créée). */
    private function designerParDefaut(CompteTresorerie $tresorerie): void
    {
        if (! $tresorerie->actif) {
            $this->refuser('est_defaut', 'Un compte désactivé ne peut pas être le compte par défaut.');
        }

        ComptaMapping::updateOrCreate(['cle' => $tresorerie->type], ['compte_id' => $tresorerie->compte_id]);
    }

    private function exigerUnAutreActif(CompteTresorerie $tresorerie, string $champ): void
    {
        $autre = CompteTresorerie::where('type', $tresorerie->type)
            ->where('actif', true)
            ->whereKeyNot($tresorerie->id)
            ->exists();

        if (! $autre) {
            $this->refuser($champ, $tresorerie->estBanque()
                ? "C'est la dernière banque active : il en faut au moins une."
                : "C'est la dernière caisse active : il en faut au moins une.");
        }
    }

    /**
     * Compte du plan choisi à la création, au lieu d'un sous-compte généré :
     * typiquement un compte bancaire ouvert à la main (OD, reprise de balance)
     * et déjà mouvementé, que l'on veut voir dans la position.
     */
    private function compteExistant(int $compteId): Compte
    {
        // Scopé : le compte d'une autre entreprise est « inexistant ».
        $compte = Compte::whereKey($compteId)->first();

        if ($compte === null) {
            $this->refuser('compte_id', 'Ce compte comptable n\'existe pas.');
        }

        if ($compte->classe !== 5) {
            $this->refuser('compte_id', "Le compte {$compte->code} n'est pas un compte de trésorerie (classe 5).");
        }

        if (! $compte->is_active) {
            $this->refuser('compte_id', "Le compte {$compte->code} est désactivé.");
        }

        if (CompteTresorerie::where('compte_id', $compte->id)->exists()) {
            $this->refuser('compte_id', "Le compte {$compte->code} porte déjà une banque ou une caisse.");
        }

        if ((int) ComptaMapping::where('cle', 'cheques')->value('compte_id') === $compte->id) {
            $this->refuser('compte_id', "Le compte {$compte->code} reçoit les chèques à encaisser : c'est un compte de transit, ni une banque ni une caisse.");
        }

        return $compte;
    }

    /**
     * Sous-compte du type, au premier code libre de sa racine. Deux créations
     * simultanées peuvent calculer le même code : l'index unique
     * (tenant_id, code) en refuse une, qui recalcule — dans un point de
     * sauvegarde, pour que PostgreSQL ne condamne pas toute la transaction.
     */
    private function genererSousCompte(string $type, string $libelle): Compte
    {
        $racine = self::RACINES[$type];

        for ($essai = 1; ; $essai++) {
            $code = $this->prochainCode($racine);

            try {
                return DB::transaction(fn () => Compte::create([
                    'code' => $code,
                    'label' => $libelle,
                    'classe' => 5,
                    'is_system' => false,
                ]));
            } catch (UniqueConstraintViolationException $e) {
                if ($essai >= 3) {
                    throw $e;
                }
            }
        }
    }

    private function prochainCode(string $racine): string
    {
        // Préfixe de compte CGNC, uniquement des chiffres : la casse n'y a pas
        // de sens, whereLike garde seulement la même écriture partout.
        $existants = Compte::whereLike('code', $racine.'%')->pluck('code')->all();

        for ($n = 1; $n <= 99; $n++) {
            $candidat = $racine.str_pad((string) $n, 2, '0', STR_PAD_LEFT);

            if ($this->codeLibre($candidat, $racine, $existants)) {
                return $candidat;
            }
        }

        $this->refuser('type', "Les 99 sous-comptes de {$racine} sont pris : créez le compte au plan comptable, puis rattachez-le.");
    }

    /**
     * Libre = ni pris, ni parent d'un compte existant (514101 quand 5141011
     * existe), ni enfant d'un sous-compte saisi à la main (514101 quand 51410
     * existe) : un état qui totalise par préfixe compterait alors l'un dans
     * l'autre.
     *
     * @param  list<string>  $existants
     */
    private function codeLibre(string $candidat, string $racine, array $existants): bool
    {
        foreach ($existants as $code) {
            if (str_starts_with($code, $candidat)) {
                return false;
            }

            if (strlen($code) > strlen($racine) && str_starts_with($candidat, $code)) {
                return false;
            }
        }

        return true;
    }

    private function aDesMouvements(CompteTresorerie $tresorerie): bool
    {
        return $this->compteMouvemente($tresorerie->compte_id)
            || BankStatement::where('compte_id', $tresorerie->compte_id)->exists()
            || Paiement::where('compte_tresorerie_id', $tresorerie->id)->exists()
            || PaiementFournisseur::where('compte_tresorerie_id', $tresorerie->id)->exists()
            || Effet::where('compte_tresorerie_id', $tresorerie->id)->exists()
            // Une opération (même annulée) garde sa trésorerie : la clé
            // étrangère refuserait la suppression, autant le dire.
            || OperationTresorerie::where(fn ($q) => $q
                ->where('compte_tresorerie_id', $tresorerie->id)
                ->orWhere('compte_tresorerie_destination_id', $tresorerie->id))->exists();
    }

    private function compteLibre(Compte $compte): bool
    {
        return ! $compte->is_system
            && ! $this->compteMouvemente($compte->id)
            && ! BankStatement::where('compte_id', $compte->id)->exists()
            && ! ComptaMapping::where('compte_id', $compte->id)->exists()
            && ! Immobilisation::where(fn ($q) => $q
                ->where('compte_immo_id', $compte->id)
                ->orWhere('compte_amort_id', $compte->id))->exists();
    }

    private function compteMouvemente(int $compteId): bool
    {
        return $this->soldes->lignes()->where('el.compte_id', $compteId)->exists();
    }

    private function refuser(string $champ, string $message): never
    {
        throw ValidationException::withMessages([$champ => $message]);
    }
}
