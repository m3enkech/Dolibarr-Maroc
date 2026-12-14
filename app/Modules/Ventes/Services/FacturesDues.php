<?php

namespace App\Modules\Ventes\Services;

use App\Modules\Effets\Models\Effet;
use App\Modules\Ventes\Models\DocumentVente;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Les factures client RÉELLEMENT dues, avec leur reste à payer — la lecture
 * commune des fiches 360 (tiers, tableau de bord) pour « en retard » et « à
 * encaisser ».
 *
 * Le statut `valide` ne suffit pas à dire qu'une facture est due :
 *  - un EFFET actif (LCN, chèque en portefeuille) la couvre : EffetService la
 *    lettre sans créer de paiement, et RelanceService l'exclut déjà ;
 *  - un AVOIR émis à partir d'elle (`source_document_id`) en éteint tout ou
 *    partie, sans changer son statut. Seul le crédit encore ouvert compte :
 *    la part de l'avoir déjà remboursée au client (paiement sur l'avoir) ne
 *    réduit plus rien.
 *
 * Reste = TTC − règlements − (avoirs émis − remboursements de ces avoirs),
 * jamais négatif ; une facture dont le reste est nul n'est pas due.
 *
 * UNE requête, quel que soit le nombre de factures : les paiements et les
 * avoirs sont des sous-requêtes corrélées. Les avoirs sont lus sur la même
 * table sous un alias : la corrélation porte AUSSI sur l'entreprise de la
 * facture, déjà filtrée par son modèle.
 */
class FacturesDues
{
    /** En deçà, un reste n'en est plus un (centimes d'arrondi). */
    public const EPSILON = 0.009;

    /**
     * @param  callable(Builder): mixed  $filtre  conditions propres à l'appelant (tiers, échéance…)
     * @param  array<int, array{0: string, 1: string}>  $tri  colonnes et sens, appliqués en SQL
     * @return Collection<int, object{id: int, code: ?string, tiers_id: int, date_document: ?string, date_echeance: ?string, total_ttc: float, reste: float}>
     */
    public function lignes(callable $filtre, array $tri = [['date_echeance', 'asc'], ['id', 'asc']]): Collection
    {
        $statutsAvoir = [DocumentVente::STATUT_VALIDE, DocumentVente::STATUT_PAYE];

        $avoirs = DB::table('documents_vente as av')
            ->selectRaw('COALESCE(SUM(av.total_ttc), 0)')
            ->whereColumn('av.source_document_id', 'documents_vente.id')
            ->whereColumn('av.tenant_id', 'documents_vente.tenant_id')
            ->where('av.type', DocumentVente::TYPE_AVOIR)
            ->whereIn('av.statut', $statutsAvoir)
            ->whereNull('av.deleted_at');

        $rembourses = DB::table('paiements as pa')
            ->join('documents_vente as av', 'av.id', '=', 'pa.document_vente_id')
            ->selectRaw('COALESCE(SUM(pa.montant), 0)')
            ->whereColumn('av.source_document_id', 'documents_vente.id')
            ->whereColumn('av.tenant_id', 'documents_vente.tenant_id')
            ->whereColumn('pa.tenant_id', 'documents_vente.tenant_id')
            ->where('av.type', DocumentVente::TYPE_AVOIR)
            ->whereIn('av.statut', $statutsAvoir)
            ->whereNull('av.deleted_at');

        $requete = DocumentVente::query()
            ->where('type', DocumentVente::TYPE_FACTURE)
            ->where('statut', DocumentVente::STATUT_VALIDE)
            ->whereNotIn('id', Effet::query()->select('document_vente_id')
                ->where('type', Effet::TYPE_RECEVOIR)
                ->whereIn('statut', Effet::STATUTS_ACTIFS)
                ->whereNotNull('document_vente_id'))
            ->tap($filtre)
            ->select(['documents_vente.id', 'documents_vente.code', 'documents_vente.tiers_id', 'documents_vente.date_document', 'documents_vente.date_echeance', 'documents_vente.total_ttc'])
            ->withSum('paiements', 'montant')
            ->selectSub($avoirs, 'avoirs_ttc')
            ->selectSub($rembourses, 'avoirs_rembourses');

        foreach ($tri as [$colonne, $sens]) {
            $requete->orderBy($colonne, $sens);
        }

        return $requete->toBase()->get()
            ->map(function ($f) {
                $credit = max(0.0, (float) $f->avoirs_ttc - (float) $f->avoirs_rembourses);
                $reste = round(max(0.0, (float) $f->total_ttc - (float) $f->paiements_sum_montant - $credit), 2);

                return (object) [
                    'id' => (int) $f->id,
                    'code' => $f->code,
                    'tiers_id' => (int) $f->tiers_id,
                    'date_document' => $f->date_document !== null ? substr((string) $f->date_document, 0, 10) : null,
                    'date_echeance' => $f->date_echeance !== null ? substr((string) $f->date_echeance, 0, 10) : null,
                    'total_ttc' => (float) $f->total_ttc,
                    'reste' => $reste,
                ];
            })
            ->filter(fn ($f) => $f->reste > self::EPSILON)
            ->values();
    }
}
