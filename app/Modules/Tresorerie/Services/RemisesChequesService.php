<?php

namespace App\Modules\Tresorerie\Services;

use App\Modules\Compta\Models\Compte;
use App\Modules\Compta\Models\Ecriture;
use App\Modules\Compta\Services\ComptaService;
use App\Modules\Tresorerie\Models\CompteTresorerie;
use App\Modules\Tresorerie\Models\OperationTresorerie;
use App\Modules\Ventes\Models\DocumentVente;
use App\Modules\Ventes\Models\Paiement;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Bordereau de remise de chèques : les chèques REÇUS qui attendent en 5111
 * « Chèques à encaisser », portés en banque à une date.
 *   D banque (total du bordereau) / C 5111 (une ligne par chèque)
 * au journal BQ. La banque n'est choisie qu'ici — jamais à la réception du
 * chèque (CompteDeReglement et OperationsDiversesService le refusent).
 *
 * LES CHÈQUES À REMETTRE, de deux origines :
 *   - les règlements de FACTURES clients en mode chèque, sans banque choisie
 *     (`paiements`) ;
 *   - les RECETTES hors facture reçues par chèque (apport d'un associé,
 *     intérêts…), elles aussi en 5111 (`operations_tresorerie`, sans compte
 *     de trésorerie).
 * Ni déjà remis (`remise_id` nul), ni constatés remis hors bordereau
 * (`remis_hors_bordereau_at` nul). Les remboursements d'avoir par chèque
 * sont des chèques ÉMIS : jamais ici.
 *
 * LE SOLDE HISTORIQUE NON RATTACHÉ : 5111 peut porter des chèques reçus
 * qu'aucune pièce ne désigne — balance d'ouverture reprise (AN), OD saisies
 * à la main, reprise d'un autre logiciel. Ce montant vaut : chèques reçus en
 * attente au transit (SoldesTresorerieService::transitCheques) moins les
 * chèques en attente listés. Un bordereau peut en remettre tout ou partie
 * (`montant_hors_pieces`), sur une ligne à part, jamais plus.
 *
 * LES CHÈQUES NON COUVERTS : un chèque remis AVANT ce module par une OD
 * manuelle (D banque / C 5111) reste « en attente » faute de lien, alors que
 * 5111 ne le porte plus. On ne sait pas LEQUEL : la garde du transit ne voit
 * qu'un total, et entre deux chèques de même montant le comptable choisirait
 * au hasard — remettre l'autre gonflerait la banque, et le vrai chèque
 * deviendrait irremettable. Tant que la liste dépasse ce que 5111 porte,
 * AUCUN bordereau ne passe : le comptable constate d'abord, sans écriture,
 * lesquels sont déjà en banque (`marquerRemisHorsBordereau`).
 *
 * LA CONCURRENCE : chaque saisie qui lit le transit pour décider (bordereau,
 * constat) verrouille d'abord la ligne du compte 5111 de l'entreprise. Le
 * verrou des chèques choisis ne suffit pas : la part historique et la garde
 * du transit ne lisent que des SOMMES, et deux bordereaux simultanés
 * auraient remis deux fois le même solde. Sérialisés, le second relit le
 * transit après le premier (READ COMMITTED relit l'état validé à chaque
 * instruction).
 */
class RemisesChequesService
{
    private const EPSILON = 0.005;

    public function __construct(
        private OperationsTresorerieService $operations,
        private SoldesTresorerieService $soldes,
        private ComptaService $compta,
    ) {}

    /**
     * Les chèques à remettre (reçus au plus tard à la date, si elle est
     * donnée) et l'état du transit.
     *
     * @return array<string, mixed>
     */
    public function aRemettre(?string $au = null): array
    {
        $reglements = $this->enAttente($au)->with(self::pieces())->get();
        $recettes = $this->recettesEnAttente($au)->with('tiers:id,code,name')->get();

        $cheques = [
            ...$reglements->map(fn (Paiement $p) => self::presenterCheque($p))->all(),
            ...$recettes->map(fn (OperationTresorerie $r) => self::presenterRecette($r))->all(),
        ];
        // Ordre du bordereau : date de réception, puis saisie.
        usort($cheques, fn (array $a, array $b) => [$a['date'], $a['recette_id'] !== null, $a['paiement_id'] ?? $a['recette_id']]
            <=> [$b['date'], $b['recette_id'] !== null, $b['paiement_id'] ?? $b['recette_id']]);

        $pieces = round((float) $reglements->sum('montant') + (float) $recettes->sum('montant'), 2);
        $recus = $this->recusEnTransit($au);

        return [
            'au' => $au,
            'data' => $cheques,
            'totaux' => [
                'nombre' => count($cheques),
                'cheques' => SoldesTresorerieService::montant($pieces),
                // Chèques reçus encore en 5111, tous confondus.
                'transit_recus' => SoldesTresorerieService::montant($recus),
                // Ce que 5111 porte en plus des chèques listés : remettable
                // en `montant_hors_pieces`.
                'historique_non_rattache' => SoldesTresorerieService::montant(max(0.0, $recus - $pieces)),
                // Chèques listés que 5111 ne couvre plus : remis par une
                // écriture manuelle avant ce module. Non nul, il bloque les
                // bordereaux jusqu'au constat (voir la classe).
                'cheques_non_couverts' => SoldesTresorerieService::montant(max(0.0, $pieces - $recus)),
            ],
        ];
    }

    /**
     * @param  array{
     *     compte_tresorerie_id: int|string, date: string, paiement_ids?: list<int|string>|null,
     *     recette_ids?: list<int|string>|null, montant_hors_pieces?: float|int|string|null,
     *     libelle?: string|null, reference?: string|null,
     * }  $data
     */
    public function remettre(array $data, ?int $auteurId = null): OperationTresorerie
    {
        $date = $this->operations->date($data['date'] ?? null, 'date');
        $banque = $this->operations->tresorerie($data['compte_tresorerie_id'] ?? null, 'compte_tresorerie_id');

        if ($banque->type !== CompteTresorerie::TYPE_BANQUE) {
            $this->operations->refuser('compte_tresorerie_id', "« {$banque->libelle} » est une caisse : des chèques se remettent en banque.");
        }

        $ids = $this->identifiants($data['paiement_ids'] ?? [], 'paiement_ids');
        $recetteIds = $this->identifiants($data['recette_ids'] ?? [], 'recette_ids');
        $historique = $this->operations->montant($data['montant_hors_pieces'] ?? 0, 'montant_hors_pieces', zeroAdmis: true);

        if ($ids === [] && $recetteIds === [] && $historique < self::EPSILON) {
            $this->operations->refuser('paiement_ids', 'Choisissez au moins un chèque à remettre.');
        }

        $this->operations->exigerExerciceOuvert($date, 'date');

        return DB::transaction(function () use ($data, $date, $banque, $ids, $recetteIds, $historique, $auteurId) {
            $transit = $this->verrouillerTransit();
            [$cheques, $recettes] = $this->chequesChoisis($ids, $recetteIds);

            foreach ([...$cheques->all(), ...$recettes->all()] as $cheque) {
                $recu = $cheque instanceof Paiement ? $cheque->date_paiement : $cheque->date_operation;

                if ($recu->format('Y-m-d') > $date) {
                    $this->operations->refuser('date', sprintf(
                        'Le chèque %s a été reçu le %s : la remise ne peut pas le précéder.',
                        $cheque->reference ?: 'de '.SoldesTresorerieService::lisible((float) $cheque->montant),
                        $recu->format('d/m/Y'),
                    ));
                }
            }

            $this->exigerTransitCouvert();

            $pieces = round((float) $cheques->sum('montant') + (float) $recettes->sum('montant'), 2);
            $total = round($pieces + $historique, 2);
            $this->verifierTransit($date, $pieces, $historique);

            $nombre = $cheques->count() + $recettes->count();
            $libelle = trim((string) ($data['libelle'] ?? ''));
            $libelle = $libelle !== '' ? mb_substr($libelle, 0, 255) : mb_substr(
                sprintf('Remise de %s sur %s', $nombre > 0 ? ($nombre > 1 ? "{$nombre} chèques" : '1 chèque') : 'chèques antérieurs', $banque->libelle),
                0,
                255,
            );
            $reference = trim((string) ($data['reference'] ?? ''));

            $lignes = [['compte' => $banque->compte, 'debit' => $total, 'credit' => 0, 'libelle' => $libelle]];

            foreach ($cheques as $cheque) {
                $lignes[] = [
                    'compte' => $transit,
                    'debit' => 0,
                    'credit' => (float) $cheque->montant,
                    'libelle' => mb_substr(sprintf(
                        'Chèque %s — %s — %s',
                        $cheque->reference ?: 'sans n°',
                        $cheque->document?->tiers?->name ?? 'client',
                        $cheque->document?->code ?? '',
                    ), 0, 255),
                ];
            }

            foreach ($recettes as $recette) {
                $lignes[] = [
                    'compte' => $transit,
                    'debit' => 0,
                    'credit' => (float) $recette->montant,
                    'libelle' => mb_substr(sprintf(
                        'Chèque %s — %s — %s',
                        $recette->reference ?: 'sans n°',
                        $recette->tiers?->name ?? $recette->libelle,
                        $recette->code,
                    ), 0, 255),
                ];
            }

            if ($historique >= self::EPSILON) {
                $lignes[] = ['compte' => $transit, 'debit' => 0, 'credit' => $historique, 'libelle' => 'Chèques reçus antérieurs (solde du transit 5111)'];
            }

            $operation = $this->operations->enregistrer(
                OperationTresorerie::TYPE_REMISE,
                [
                    'date_operation' => $date,
                    'compte_tresorerie_id' => $banque->id,
                    'mode' => 'cheque',
                    'libelle' => $libelle,
                    'reference' => $reference !== '' ? mb_substr($reference, 0, 100) : null,
                    'montant' => $total,
                    'montant_hors_pieces' => $historique >= self::EPSILON ? $historique : null,
                    // Dans l'ordre du bordereau (date de réception, puis saisie).
                    'paiement_ids' => $cheques->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
                    'recette_ids' => $recettes->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
                ],
                Ecriture::JOURNAL_TRESORERIE,
                $libelle,
                $lignes,
                $auteurId,
            );

            // Condition répétée dans l'UPDATE : si un autre bordereau a pris
            // l'un de ces chèques entre-temps, le compte n'y est pas et tout
            // est annulé — la transaction emporte l'écriture avec elle.
            $marques = Paiement::whereKey($ids)->whereNull('remise_id')->whereNull('remis_hors_bordereau_at')
                ->update(['remise_id' => $operation->id]);
            $marques += OperationTresorerie::whereKey($recetteIds)->whereNull('remise_id')->whereNull('remis_hors_bordereau_at')
                ->update(['remise_id' => $operation->id]);

            if ($marques !== count($ids) + count($recetteIds)) {
                $this->operations->refuser('paiement_ids', 'Un des chèques vient d\'être remis par un autre bordereau : rechargez la liste.');
            }

            return $operation;
        });
    }

    /**
     * Constate, SANS écriture, que des chèques en attente ont déjà quitté
     * 5111 par une écriture saisie à la main (remise passée en OD avant les
     * bordereaux) : ils sortent de la liste, l'argent est déjà en banque.
     * Borné par ce que 5111 ne couvre plus — on ne constate pas « remis » un
     * chèque que le transit porte encore. Constaté par erreur, son montant
     * redevient du solde historique, remettable en `montant_hors_pieces`.
     *
     * @param  array{paiement_ids?: list<int|string>|null, recette_ids?: list<int|string>|null}  $data
     * @return array{nombre: int, montant: string}
     */
    public function marquerRemisHorsBordereau(array $data): array
    {
        $ids = $this->identifiants($data['paiement_ids'] ?? [], 'paiement_ids');
        $recetteIds = $this->identifiants($data['recette_ids'] ?? [], 'recette_ids');

        if ($ids === [] && $recetteIds === []) {
            $this->operations->refuser('paiement_ids', 'Choisissez au moins un chèque.');
        }

        return DB::transaction(function () use ($ids, $recetteIds) {
            $this->verrouillerTransit();
            [$cheques, $recettes] = $this->chequesChoisis($ids, $recetteIds);

            $montant = round((float) $cheques->sum('montant') + (float) $recettes->sum('montant'), 2);
            $nonCouverts = $this->nonCouverts();

            if ($montant > $nonCouverts + self::EPSILON) {
                $this->operations->refuser('paiement_ids', sprintf(
                    'Ces chèques (%s) dépassent ce que 5111 ne porte plus (%s) : '
                    .'le transit couvre encore une partie d\'entre eux, ils sont donc toujours à remettre.',
                    SoldesTresorerieService::lisible($montant),
                    SoldesTresorerieService::lisible($nonCouverts),
                ));
            }

            $maintenant = now();
            $marques = Paiement::whereKey($ids)->whereNull('remise_id')->whereNull('remis_hors_bordereau_at')
                ->update(['remis_hors_bordereau_at' => $maintenant]);
            $marques += OperationTresorerie::whereKey($recetteIds)->whereNull('remise_id')->whereNull('remis_hors_bordereau_at')
                ->update(['remis_hors_bordereau_at' => $maintenant]);

            if ($marques !== count($ids) + count($recetteIds)) {
                $this->operations->refuser('paiement_ids', 'Un des chèques vient d\'être remis par un bordereau : rechargez la liste.');
            }

            return ['nombre' => $marques, 'montant' => SoldesTresorerieService::montant($montant)];
        });
    }

    /**
     * Facture et client de chaque chèque, à charger avec lui — corbeille
     * comprise : un chèque reçu reste à remettre (et un bordereau reste lisible)
     * quand sa facture ou son client a été supprimé depuis.
     *
     * @return array<string, \Closure>
     */
    public static function pieces(): array
    {
        return [
            'document' => fn ($q) => $q->withTrashed()->select('id', 'code', 'type', 'tiers_id'),
            'document.tiers' => fn ($q) => $q->withTrashed()->select('id', 'code', 'name'),
        ];
    }

    /** @return array<string, mixed> */
    public static function presenterCheque(Paiement $p): array
    {
        $document = $p->document;

        return [
            'paiement_id' => $p->id,
            'recette_id' => null,
            'date' => $p->date_paiement->format('Y-m-d'),
            'montant' => SoldesTresorerieService::montant((float) $p->montant),
            // Le numéro du chèque est saisi en référence du règlement.
            'reference' => $p->reference,
            // Le bordereau qui le porte aujourd'hui : null s'il attend en
            // 5111 (liste à remettre, bordereau annulé et pas encore refait).
            'remise_id' => $p->remise_id === null ? null : (int) $p->remise_id,
            'remis_hors_bordereau' => $p->remis_hors_bordereau_at !== null,
            'tiers' => $document?->tiers === null ? null : [
                'id' => $document->tiers->id,
                'code' => $document->tiers->code,
                'name' => $document->tiers->name,
            ],
            'piece' => $document === null ? null : ['type' => 'vente', 'id' => $document->id, 'code' => $document->code],
        ];
    }

    /** Une recette reçue par chèque, sous la même forme qu'un règlement client. */
    public static function presenterRecette(OperationTresorerie $r): array
    {
        return [
            'paiement_id' => null,
            'recette_id' => $r->id,
            'date' => $r->date_operation->format('Y-m-d'),
            'montant' => SoldesTresorerieService::montant((float) $r->montant),
            'reference' => $r->reference,
            'remise_id' => $r->remise_id === null ? null : (int) $r->remise_id,
            'remis_hors_bordereau' => $r->remis_hors_bordereau_at !== null,
            'tiers' => $r->tiers === null ? null : ['id' => $r->tiers->id, 'code' => $r->tiers->code, 'name' => $r->tiers->name],
            'piece' => ['type' => 'operation', 'id' => $r->id, 'code' => $r->code, 'libelle' => $r->libelle],
        ];
    }

    /* ------------------------------------------------------------------ */

    /** Règlements-chèques de factures clients, en 5111, pas encore remis. */
    private function enAttente(?string $au): Builder
    {
        return Paiement::query()
            ->where('mode', 'cheque')
            ->whereNull('remise_id')
            ->whereNull('remis_hors_bordereau_at')
            ->whereNull('compte_tresorerie_id')
            ->whereHas('document', fn ($q) => $q->withTrashed()->where('type', DocumentVente::TYPE_FACTURE))
            ->when($au, fn ($q) => $q->whereDate('date_paiement', '<=', $au));
    }

    /** Recettes hors facture reçues par chèque, valides, en 5111, pas encore remises. */
    private function recettesEnAttente(?string $au): Builder
    {
        return OperationTresorerie::query()
            ->where('type', OperationTresorerie::TYPE_RECETTE)
            ->where('mode', 'cheque')
            ->whereNull('compte_tresorerie_id')
            ->where('statut', OperationTresorerie::STATUT_VALIDE)
            ->whereNull('remise_id')
            ->whereNull('remis_hors_bordereau_at')
            ->when($au, fn ($q) => $q->whereDate('date_operation', '<=', $au));
    }

    /**
     * Les chèques désignés, verrouillés (deux saisies simultanées ne prennent
     * pas le même) et scopés : le chèque d'une autre entreprise n'est pas « en
     * attente », il est inconnu.
     *
     * @param  list<int>  $ids
     * @param  list<int>  $recetteIds
     * @return array{0: Collection<int, Paiement>, 1: Collection<int, OperationTresorerie>}
     */
    private function chequesChoisis(array $ids, array $recetteIds): array
    {
        $cheques = $this->enAttente(null)->whereKey($ids)->lockForUpdate()->with(self::pieces())
            ->orderBy('date_paiement')->orderBy('id')->get();

        if ($cheques->count() !== count($ids)) {
            $this->operations->refuser('paiement_ids', 'Un des chèques choisis n\'est pas à remettre : déjà remis, émis (remboursement), d\'un autre mode, ou inconnu.');
        }

        $recettes = $this->recettesEnAttente(null)->whereKey($recetteIds)->lockForUpdate()->with('tiers:id,code,name')
            ->orderBy('date_operation')->orderBy('id')->get();

        if ($recettes->count() !== count($recetteIds)) {
            $this->operations->refuser('recette_ids', 'Une des recettes choisies n\'est pas un chèque à remettre : déjà remise, annulée, versée sur un compte, ou inconnue.');
        }

        return [$cheques, $recettes];
    }

    /**
     * Verrouille la ligne du compte 5111 de l'entreprise : tout ce qui décide
     * d'après le transit passe l'un après l'autre (voir la classe). Pris
     * AVANT les chèques, toujours dans cet ordre.
     */
    private function verrouillerTransit(): Compte
    {
        $transit = $this->compta->compteParDefaut('cheques');
        $this->operations->verrouiller(Compte::whereKey($transit->id));

        return $transit;
    }

    /** Chèques reçus encore en 5111 à la date (ou tous, sans date). */
    private function recusEnTransit(?string $au): float
    {
        return $this->soldes->transitCheques($this->compta->compteParDefaut('cheques')->id, $au ?? '9999-12-31')['recus'];
    }

    /** Ce que les chèques en attente réclament au-delà de ce que 5111 porte, à ce jour. */
    private function nonCouverts(): float
    {
        $enAttente = (float) $this->enAttente(null)->sum('montant') + (float) $this->recettesEnAttente(null)->sum('montant');

        return max(0.0, round($enAttente - $this->recusEnTransit(null), 2));
    }

    /** Aucun bordereau tant que des chèques listés ne sont plus en 5111 (voir la classe). */
    private function exigerTransitCouvert(): void
    {
        $nonCouverts = $this->nonCouverts();

        if ($nonCouverts >= self::EPSILON) {
            $this->operations->refuser('paiement_ids', sprintf(
                'Des chèques en attente (%s) ne sont plus en 5111 : ils ont été remis par une écriture manuelle. '
                .'Indiquez d\'abord lesquels (« Déjà remis hors bordereau »), sinon un chèque déjà en banque serait remis une seconde fois.',
                SoldesTresorerieService::lisible($nonCouverts),
            ));
        }
    }

    /**
     * Le bordereau ne vide pas 5111 au-delà de ce qu'il porte en chèques
     * reçus, à la date de la remise ET aujourd'hui (une remise datée d'hier
     * ne doit pas reprendre ce qu'une remise plus récente a déjà sorti). La
     * part historique ne prend que ce qu'aucun chèque en attente ne réclame.
     */
    private function verifierTransit(string $date, float $pieces, float $historique): void
    {
        foreach ([$date, null] as $borne) {
            $recus = $this->recusEnTransit($borne);
            $quand = $borne === null ? 'à ce jour' : 'au '.Carbon::parse($borne)->format('d/m/Y');

            if ($pieces + $historique > $recus + self::EPSILON) {
                $this->operations->refuser('paiement_ids', sprintf(
                    'Ce bordereau (%s) dépasse les chèques reçus encore en 5111 %s (%s).',
                    SoldesTresorerieService::lisible($pieces + $historique),
                    $quand,
                    SoldesTresorerieService::lisible($recus),
                ));
            }

            if ($historique >= self::EPSILON) {
                $enAttente = round((float) $this->enAttente($borne)->sum('montant') + (float) $this->recettesEnAttente($borne)->sum('montant'), 2);
                $libre = max(0.0, round($recus - $enAttente, 2));

                if ($historique > $libre + self::EPSILON) {
                    $this->operations->refuser('montant_hors_pieces', sprintf(
                        'Le solde historique de 5111 non rattaché à un chèque est de %s %s.',
                        SoldesTresorerieService::lisible($libre),
                        $quand,
                    ));
                }
            }
        }
    }

    /** @return list<int> */
    private function identifiants(mixed $ids, string $champ): array
    {
        if ($ids === null) {
            return [];
        }

        if (! is_array($ids)) {
            $this->operations->refuser($champ, 'La liste des chèques est invalide.');
        }

        $propres = [];

        foreach ($ids as $id) {
            if (filter_var($id, FILTER_VALIDATE_INT) === false || (int) $id < 1) {
                $this->operations->refuser($champ, 'La liste des chèques est invalide.');
            }
            $propres[(int) $id] = true;
        }

        return array_keys($propres);
    }
}
