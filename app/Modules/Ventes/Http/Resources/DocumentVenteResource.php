<?php

namespace App\Modules\Ventes\Http\Resources;

use App\Modules\Catalogue\Http\Resources\ProduitResource;
use App\Modules\Ventes\Models\DocumentVente;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DocumentVenteResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'code' => $this->code,
            'reference_client' => $this->reference_client,
            'statut' => $this->statut,
            'tiers_id' => $this->tiers_id,
            'tiers' => $this->whenLoaded('tiers', fn () => [
                'id' => $this->tiers->id,
                'code' => $this->tiers->code,
                'name' => $this->tiers->name,
                'ice' => $this->tiers->ice,
                'city' => $this->tiers->city,
            ]),
            'date_document' => $this->date_document?->format('Y-m-d'),
            'date_echeance' => $this->date_echeance?->format('Y-m-d'),
            'total_ht' => $this->total_ht,
            'total_tva' => $this->total_tva,
            'total_ttc' => $this->total_ttc,
            'notes' => $this->notes,
            'validated_at' => $this->validated_at,
            // État de livraison DÉRIVÉ des lignes : on n'ajoute pas de statut,
            // que d'autres écrans filtrent en dur.
            'livraison' => $this->when(
                $this->type === DocumentVente::TYPE_COMMANDE,
                fn () => $this->etatLivraison(),
            ),
            'lignes' => $this->whenLoaded('lignes', fn () => $this->lignes->map(fn ($ligne) => [
                'id' => $ligne->id,
                'produit_id' => $ligne->produit_id,
                'conditionnement_id' => $ligne->conditionnement_id,
                'quantite_colis' => $ligne->quantite_colis,
                'conditionnement' => $ligne->conditionnement?->nom,
                // Unités par colis : le formulaire en déduit si une quantité
                // retouchée tombe encore sur un nombre entier de colis.
                'conditionnement_quantite_base' => $ligne->conditionnement?->quantite_base,
                'source_ligne_id' => $ligne->source_ligne_id,
                'designation' => $ligne->designation,
                'quantite' => $ligne->quantite,
                'quantite_livree' => $ligne->quantite_livree,
                'reste_a_livrer' => number_format($ligne->resteALivrer(), 3, '.', ''),
                'prix_unitaire' => $ligne->prix_unitaire,
                'remise_percent' => $ligne->remise_percent,
                'tva_rate' => $ligne->tva_rate,
                'montant_ht' => $ligne->montant_ht,
                'montant_tva' => $ligne->montant_tva,
                'montant_ttc' => $ligne->montant_ttc,
                'position' => $ligne->position,
            ] + ProduitResource::pourLigne($ligne))),
            'paiements' => $this->when(
                $this->type === DocumentVente::TYPE_FACTURE && $this->relationLoaded('paiements'),
                fn () => $this->paiements->map(fn ($paiement) => [
                    'id' => $paiement->id,
                    'date_paiement' => $paiement->date_paiement?->format('Y-m-d'),
                    'montant' => $paiement->montant,
                    'mode' => $paiement->mode,
                    'reference' => $paiement->reference,
                    'note' => $paiement->note,
                    // null = compte par défaut du mode au moment du règlement.
                    'compte_tresorerie_id' => $paiement->compte_tresorerie_id,
                    'compte_tresorerie' => $paiement->relationLoaded('compteTresorerie') && $paiement->compteTresorerie
                        ? ['id' => $paiement->compteTresorerie->id, 'libelle' => $paiement->compteTresorerie->libelle, 'type' => $paiement->compteTresorerie->type]
                        : null,
                    // Chèque reçu : le bordereau qui l'a remis en banque, null
                    // tant qu'il attend en 5111 (module Trésorerie).
                    'remise_id' => $paiement->remise_id === null ? null : (int) $paiement->remise_id,
                    // Ou constaté déjà remis par une écriture manuelle (avant
                    // les bordereaux) : il n'est plus « à remettre ».
                    'remis_hors_bordereau' => $paiement->remis_hors_bordereau_at !== null,
                ]),
            ),
            // Facture : ce qui est encaissé. Avoir : ce qui est remboursé —
            // un remboursement peut être partiel (VenteService::ajouterPaiement).
            'montant_paye' => $this->when(
                in_array($this->type, [DocumentVente::TYPE_FACTURE, DocumentVente::TYPE_AVOIR], true) && $this->relationLoaded('paiements'),
                fn () => number_format((float) $this->paiements->sum('montant'), 2, '.', ''),
            ),
            'reste_a_payer' => $this->when(
                in_array($this->type, [DocumentVente::TYPE_FACTURE, DocumentVente::TYPE_AVOIR], true) && $this->relationLoaded('paiements'),
                fn () => number_format((float) $this->total_ttc - (float) $this->paiements->sum('montant'), 2, '.', ''),
            ),
            'source' => $this->whenLoaded('source', fn () => $this->source ? [
                'id' => $this->source->id,
                'type' => $this->source->type,
                'code' => $this->source->code,
            ] : null),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
