<?php

namespace App\Modules\Ventes\Services;

use App\Core\Format\MontantEnLettres;
use App\Modules\Ventes\Models\DocumentVente;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as PdfDocument;
use Illuminate\Support\Collection;

/**
 * Rendu PDF d'un document de vente.
 *
 * Extrait du contrôleur de l'ERP parce que le portail sert LE MÊME document au
 * client final : deux rendus séparés finiraient par diverger, et une facture
 * qui ne dit pas la même chose au vendeur et à l'acheteur ne vaut plus rien.
 */
class DocumentPdfService
{
    public function rendre(DocumentVente $document): PdfDocument
    {
        return Pdf::loadView('pdf.document-vente', $this->donneesVue($document));
    }

    /**
     * Le MÊME modèle, rendu en HTML pour la page d'impression du navigateur.
     * `web` n'ajoute que des règles d'écran et d'impression que DomPDF ne voit
     * jamais : la feuille imprimée depuis le navigateur dit exactement ce que
     * dit le PDF.
     */
    public function html(DocumentVente $document): string
    {
        return view('pdf.document-vente', $this->donneesVue($document) + ['web' => true])->render();
    }

    /**
     * Ce que reçoit la vue `pdf.document-vente` — public pour que les tests
     * lisent le HTML exact que DomPDF met en page (le PDF compressé ne se lit pas).
     *
     * @return array{document: DocumentVente, tvaBreakdown: Collection, montantEnLettres: string}
     */
    public function donneesVue(DocumentVente $document): array
    {
        // `lignes.produit` pour la référence de l'article, `source.source.source`
        // pour les pièces liées (devis → commande → BL → facture → avoir).
        $document->load(['lignes.produit', 'lignes.conditionnement', 'tiers', 'tenant', 'paiements', 'entrepot', 'source.source.source']);

        return [
            'document' => $document,
            'tvaBreakdown' => $this->ventilationTva($document),
            // Article 145 du CGI : la facture porte le montant en toutes
            // lettres, et c'est cette mention qui fait foi en cas de litige sur
            // un chiffre mal imprimé.
            'montantEnLettres' => MontantEnLettres::pour($document->total_ttc),
        ];
    }

    /**
     * Ventilation de la TVA par taux (exigence des factures marocaines), taux
     * décroissants. Publique : la fiche de la pièce (FicheVenteService) montre
     * la MÊME ventilation que le PDF.
     *
     * @return Collection<int, array{rate: float, ht: float, tva: float}>
     */
    public function ventilationTva(DocumentVente $document): Collection
    {
        return $document->lignes
            ->groupBy(fn ($ligne) => (string) $ligne->tva_rate)
            ->map(fn ($lignes, $rate) => [
                'rate' => (float) $rate,
                'ht' => $lignes->sum(fn ($l) => (float) $l->montant_ht),
                'tva' => $lignes->sum(fn ($l) => (float) $l->montant_tva),
            ])
            ->sortByDesc('rate')
            ->values();
    }
}
