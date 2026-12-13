<?php

namespace App\Modules\Ventes\Services;

use App\Core\Format\MontantEnLettres;
use App\Models\User;
use App\Modules\Crm\Models\Opportunite;
use App\Modules\Tiers\Services\EncoursService;
use App\Modules\Ventes\Models\DocumentVente;
use Illuminate\Support\Collection;

/**
 * Ce que la FICHE d'une pièce de vente montre en plus de la pièce elle-même :
 * le client et ce qu'il doit, la chaîne des documents liés, l'opportunité CRM
 * d'origine, la TVA ventilée et le montant en lettres.
 *
 * Tout est lu sous le scope d'entreprise des modèles : une pièce liée d'une
 * autre entreprise (identifiant forgé, donnée corrompue) est introuvable, donc
 * absente — jamais affichée.
 *
 * La ventilation de TVA et le montant en lettres sont ceux du PDF
 * (DocumentPdfService) : l'écran et le document imprimé ne peuvent pas dire
 * deux choses différentes.
 */
class FicheVenteService
{
    /** Profondeur maximale d'une chaîne (devis › commande › BL › facture › avoir, plus une marge). */
    private const PROFONDEUR_MAX = 8;

    public function __construct(
        private EncoursService $encours,
        private DocumentPdfService $pdf,
    ) {}

    /**
     * L'opportunité d'origine est une donnée du module CRM : elle n'est rendue
     * qu'à qui peut lire ce module (un comptable lit les ventes, pas le CRM).
     *
     * @return array<string, mixed>
     */
    public function pour(DocumentVente $document, User $user): array
    {
        $document->loadMissing(['tiers', 'lignes', 'entrepot']);

        return [
            'client' => $this->client($document),
            'entrepot' => $document->entrepot ? ['id' => $document->entrepot->id, 'name' => $document->entrepot->name] : null,
            'opportunite' => $user->hasPermission('crm') ? $this->opportunite($document) : null,
            'chaine' => [
                'amont' => $this->amont($document),
                'aval' => $this->aval($document),
            ],
            'tva' => $this->pdf->ventilationTva($document)->map(fn (array $t) => [
                'taux' => number_format($t['rate'], 2, '.', ''),
                'base' => number_format($t['ht'], 2, '.', ''),
                'tva' => number_format($t['tva'], 2, '.', ''),
            ])->all(),
            ...$this->remises($document),
            'montant_en_lettres' => MontantEnLettres::pour($document->total_ttc),
        ];
    }

    /** @return array<string, mixed>|null */
    private function client(DocumentVente $document): ?array
    {
        $tiers = $document->tiers;
        if ($tiers === null) {
            return null;
        }

        // Solde SIGNÉ au grand livre (voir EncoursService) : négatif quand
        // c'est l'entreprise qui doit au client (avoir non remboursé).
        $solde = $this->encours->soldesSignes([$tiers->id])[$tiers->id] ?? 0.0;

        // Factures dues ET échues — la définition des listes et de l'écran de
        // suivi (VentesController, filtre `echeance=echue`).
        $enRetard = DocumentVente::query()
            ->where('tiers_id', $tiers->id)
            ->where('type', DocumentVente::TYPE_FACTURE)
            ->where('statut', DocumentVente::STATUT_VALIDE)
            ->whereNotNull('date_echeance')
            ->whereDate('date_echeance', '<', now()->toDateString())
            ->withSum('paiements', 'montant')
            ->get(['id', 'total_ttc']);

        return [
            'id' => $tiers->id,
            'code' => $tiers->code,
            'name' => $tiers->name,
            'ice' => $tiers->ice,
            'phone' => $tiers->phone,
            'email' => $tiers->email,
            'address' => $tiers->address,
            'city' => $tiers->city,
            'postal_code' => $tiers->postal_code,
            'contact_name' => $tiers->contact_name,
            'solde' => number_format($solde, 2, '.', ''),
            'factures_en_retard' => $enRetard->count(),
            'montant_en_retard' => number_format(
                $enRetard->sum(fn ($f) => max(0.0, (float) $f->total_ttc - (float) $f->paiements_sum_montant)),
                2, '.', '',
            ),
        ];
    }

    /** @return array<string, mixed>|null */
    private function opportunite(DocumentVente $document): ?array
    {
        if ($document->opportunite_id === null) {
            return null;
        }

        $opportunite = Opportunite::query()->find($document->opportunite_id);

        return $opportunite === null ? null : [
            'id' => $opportunite->id,
            'code' => $opportunite->code,
            'titre' => $opportunite->titre,
        ];
    }

    /**
     * Les pièces d'où vient celle-ci, de la plus ancienne à la plus proche.
     *
     * @return list<array<string, mixed>>
     */
    private function amont(DocumentVente $document): array
    {
        $chaine = [];
        $vus = [$document->id => true];
        $sourceId = $document->source_document_id;

        while ($sourceId !== null && count($chaine) < self::PROFONDEUR_MAX && ! isset($vus[$sourceId])) {
            $source = DocumentVente::query()->find($sourceId);
            if ($source === null) {
                break;
            }
            $vus[$source->id] = true;
            array_unshift($chaine, $this->resume($source));
            $sourceId = $source->source_document_id;
        }

        return $chaine;
    }

    /**
     * Les pièces tirées de celle-ci, et celles tirées d'elles, niveau par
     * niveau (une commande peut avoir plusieurs BL partiels). Une requête par
     * niveau, bornée.
     *
     * @return list<array<string, mixed>>
     */
    private function aval(DocumentVente $document): array
    {
        $resultat = [];
        $vus = [$document->id => true];
        $parents = [$document->id];

        for ($niveau = 1; $parents !== [] && $niveau <= self::PROFONDEUR_MAX; $niveau++) {
            /** @var Collection<int, DocumentVente> $enfants */
            $enfants = DocumentVente::query()
                ->whereIn('source_document_id', $parents)
                ->orderBy('date_document')
                ->orderBy('id')
                ->get();

            $parents = [];
            foreach ($enfants as $enfant) {
                if (isset($vus[$enfant->id])) {
                    continue;
                }
                $vus[$enfant->id] = true;
                $parents[] = $enfant->id;
                $resultat[] = $this->resume($enfant) + ['niveau' => $niveau, 'source_id' => $enfant->source_document_id];
            }
        }

        return $resultat;
    }

    /** @return array<string, mixed> */
    private function resume(DocumentVente $piece): array
    {
        return [
            'id' => $piece->id,
            'type' => $piece->type,
            'code' => $piece->code,
            'statut' => $piece->statut,
            'date_document' => $piece->date_document?->format('Y-m-d'),
            'total_ttc' => $piece->total_ttc,
        ];
    }

    /**
     * Montant brut (avant remises) et remise totale, en HT. La remise d'une
     * ligne est l'écart entre son brut (quantité × prix) et son montant HT :
     * c'est ce que le client ne paie pas, arrondis compris.
     *
     * @return array{brut_ht: string, remise_totale: string}
     */
    private function remises(DocumentVente $document): array
    {
        $brut = $document->lignes->sum(fn ($l) => round((float) $l->quantite * (float) $l->prix_unitaire, 2));
        $net = $document->lignes->sum(fn ($l) => (float) $l->montant_ht);

        return [
            'brut_ht' => number_format($brut, 2, '.', ''),
            'remise_totale' => number_format(max(0.0, $brut - $net), 2, '.', ''),
        ];
    }
}
