<?php

namespace App\Modules\Ventes\Services;

use App\Core\Activite\JournalActivite;
use App\Modules\Catalogue\Models\KitComposant;
use App\Modules\Catalogue\Models\Produit;
use App\Modules\Catalogue\Services\CoutAchatService;
use App\Modules\Catalogue\Services\ImageProduitService;
use App\Modules\Communications\Models\Communication;
use App\Modules\Stock\Models\Entrepot;
use App\Modules\Stock\Models\Stock;
use App\Modules\Stock\Services\BilanDeSortie;
use App\Modules\Stock\Services\FamilleDocuments;
use App\Modules\Ventes\Models\DocumentVente;
use App\Modules\Ventes\Models\DocumentVenteLigne;
use Illuminate\Support\Carbon;

/**
 * La pièce de vente « 360 » : ce que la fiche (FicheVenteService, `?fiche=1`)
 * ne dit pas encore — le stock disponible ligne à ligne, la rentabilité, le
 * parcours de la pièce et son historique.
 *
 * DISPONIBILITÉ, AU DÉPÔT DE LA PIÈCE (à défaut, le dépôt par défaut). Le
 * stock PHYSIQUE du dépôt est réparti sur les lignes dans leur ordre : deux
 * lignes du même article ne comptent pas deux fois les mêmes unités. Un kit
 * vaut ce que ses composants permettent d'assembler. Une ligne dont la
 * marchandise est déjà sortie (bon de livraison ou facture validés, facture
 * tirée d'un bon de livraison) ne « manque » plus de rien : `deja_sortie`.
 * Une commande ne demande que son reliquat.
 *
 * RENTABILITÉ : coût moyen pondéré des achats (CoutAchatService) ; une ligne
 * sans coût rend la marge « non calculable », sans la mettre à zéro.
 *
 * Sept à douze requêtes, quel que soit le nombre de lignes.
 */
class Vue360VenteService
{
    public const DISPONIBLE = 'disponible';

    public const MANQUE = 'manque';

    public const NON_SUIVI = 'non_suivi';

    public const DEJA_SORTIE = 'deja_sortie';

    /** Ligne entièrement livrée (commande), ou pièce sans effet sur le stock (avoir, devis refusé). */
    public const SANS_BESOIN = 'sans_besoin';

    /** Les étapes affichées, selon le type de la pièce. */
    private const PARCOURS = [
        DocumentVente::TYPE_DEVIS => ['brouillon', 'envoye', 'accepte', 'commande', 'livre', 'facture', 'paye'],
        DocumentVente::TYPE_COMMANDE => ['brouillon', 'valide', 'livre', 'facture', 'paye'],
        DocumentVente::TYPE_BON_LIVRAISON => ['brouillon', 'livre', 'facture', 'paye'],
        DocumentVente::TYPE_FACTURE => ['brouillon', 'valide', 'envoye', 'paye'],
        DocumentVente::TYPE_AVOIR => ['brouillon', 'valide', 'paye'],
    ];

    public function __construct(
        private readonly CoutAchatService $couts,
        private readonly JournalActivite $journal,
        private readonly FicheVenteService $fiche,
        private readonly FamilleDocuments $famille,
    ) {}

    /**
     * @param  bool  $voitCouts  droit achats : sans lui, ni coût, ni marge,
     *                           ni rentabilité — ils découlent des pièces d'achat
     * @return array<string, mixed>
     */
    public function pour(DocumentVente $document, bool $voitCouts = true): array
    {
        $document->loadMissing(['lignes.produit', 'source']);
        $lignes = $document->lignes;

        $couts = $this->couts->couts($lignes->pluck('produit_id')->filter()->all());
        [$entrepot, $disponibilites] = $this->disponibilites($document);

        $historique = $this->journal->historiqueVente($document);

        return [
            'entrepot' => $entrepot === null ? null : ['id' => $entrepot->id, 'code' => $entrepot->code, 'name' => $entrepot->name],
            'lignes' => $lignes->map(function (DocumentVenteLigne $l) use ($couts, $disponibilites, $voitCouts) {
                $produit = $l->produit;
                $cout = $l->produit_id !== null ? ($couts[$l->produit_id] ?? null) : null;
                $coutLigne = $cout['cout'] ?? null;

                $ligne = [
                    'ligne_id' => $l->id,
                    'produit' => $produit === null ? null : [
                        'id' => $produit->id,
                        'code' => $produit->code,
                        'name' => $produit->name,
                        'type' => $produit->type,
                        'unit' => $produit->unit,
                        'image_mini_url' => ImageProduitService::liens($produit)['image_mini_url'],
                    ],
                    'disponibilite' => $disponibilites[$l->id],
                ];

                return $voitCouts ? $ligne + [
                    'cout_unitaire' => $coutLigne !== null ? number_format($coutLigne, 2, '.', '') : null,
                    'origine_cout' => $cout['origine'] ?? null,
                    'marge' => $coutLigne !== null
                        ? number_format(round((float) $l->montant_ht - $coutLigne * (float) $l->quantite, 2) + 0.0, 2, '.', '')
                        : null,
                ] : $ligne;
            })->values()->all(),
        ] + ($voitCouts ? ['rentabilite' => $this->rentabilite($document, $couts)] : []) + [
            'parcours' => $this->parcours($document, $historique),
            'historique' => $historique,
        ];
    }

    /** @return array<string, mixed> */
    private function rentabilite(DocumentVente $document, array $couts): array
    {
        $marge = CoutAchatService::marge($document->lignes->map(fn (DocumentVenteLigne $l) => [
            'produit_id' => $l->produit_id,
            'quantite' => $l->quantite,
            'montant_ht' => $l->montant_ht,
        ]), $couts);

        // La remise est celle de la fiche : brut (quantité × prix) moins net.
        $brut = $document->lignes->sum(fn ($l) => round((float) $l->quantite * (float) $l->prix_unitaire, 2));
        $net = $document->lignes->sum(fn ($l) => (float) $l->montant_ht);

        return $marge + [
            'brut_ht' => number_format($brut, 2, '.', ''),
            'remise_accordee' => number_format(max(0.0, round($brut - $net, 2)), 2, '.', ''),
        ];
    }

    /**
     * @return array{0: ?Entrepot, 1: array<int, array<string, mixed>>} disponibilité par id de ligne
     */
    private function disponibilites(DocumentVente $document): array
    {
        $entrepot = $document->entrepot_id !== null
            ? Entrepot::query()->find($document->entrepot_id)
            : (Entrepot::query()->where('is_default', true)->first() ?? Entrepot::query()->orderBy('id')->first());

        $lignes = $document->lignes;
        $produits = $lignes->pluck('produit')->filter()->keyBy('id');

        $kits = $produits->filter(fn (Produit $p) => $p->type === Produit::TYPE_KIT)->keys()->all();
        $composants = $kits === [] ? collect() : KitComposant::query()->whereIn('kit_id', $kits)->get(['kit_id', 'composant_id', 'quantite'])->groupBy('kit_id');

        $ids = [...$produits->keys()->all(), ...$composants->collapse()->pluck('composant_id')->all()];
        $stock = $entrepot === null || $ids === [] ? collect() : Stock::query()
            ->where('entrepot_id', $entrepot->id)
            ->whereIn('produit_id', array_unique($ids))
            ->pluck('quantite', 'produit_id')
            ->map(fn ($q) => (float) $q);

        $dejaSortie = $this->stockDejaSorti($document);
        $sansBesoin = $document->type === DocumentVente::TYPE_AVOIR || $document->statut === DocumentVente::STATUT_REFUSE;
        // Pièce en brouillon d'une famille dont une partie est déjà sortie :
        // ce qu'elle fera RÉELLEMENT sortir, par article physique.
        $aSortir = $dejaSortie || $sansBesoin ? null : $this->resteASortir($document);

        // Le stock que les lignes précédentes ont déjà pris, par article
        // PHYSIQUE : un kit prend sur ses composants, si bien qu'un kit et
        // l'un de ses composants sur la même pièce ne comptent pas deux fois
        // les mêmes unités.
        $pris = [];
        $libre = function (int $id) use (&$pris, $stock): float {
            return max(0.0, ($stock[$id] ?? 0.0) - ($pris[$id] ?? 0.0));
        };
        $resultat = [];

        foreach ($lignes as $l) {
            $produit = $l->produit;
            $base = ['entrepot_id' => $entrepot?->id, 'besoin' => null, 'disponible' => null, 'manque' => null];

            if ($produit === null || $produit->type === Produit::TYPE_SERVICE) {
                $resultat[$l->id] = $base + ['statut' => self::NON_SUIVI];

                continue;
            }

            $estKit = $produit->type === Produit::TYPE_KIT;
            $lesComposants = $estKit ? $composants->get($produit->id, collect()) : collect();
            $disponible = $estKit ? $this->assemblables($lesComposants, $libre) : $libre($produit->id);

            if ($dejaSortie || $sansBesoin) {
                $resultat[$l->id] = ['entrepot_id' => $entrepot?->id, 'besoin' => '0.000', 'disponible' => $this->q($disponible), 'manque' => '0.000',
                    'statut' => $dejaSortie ? self::DEJA_SORTIE : self::SANS_BESOIN];

                continue;
            }

            $besoin = $document->type === DocumentVente::TYPE_COMMANDE ? max(0.0, $l->resteALivrer()) : (float) $l->quantite;
            $couvert = false;

            if ($aSortir !== null) {
                // Ce que la famille a déjà fait sortir est consommé ligne à
                // ligne ; un kit vaut le plus grand besoin de ses composants.
                $avant = $besoin;
                if ($estKit) {
                    $besoin = min($besoin, (float) $lesComposants->map(fn ($c) => (float) $c->quantite > 0
                        ? ($aSortir[$c->composant_id] ?? 0.0) / (float) $c->quantite
                        : 0.0)->max());
                    foreach ($lesComposants as $c) {
                        $aSortir[$c->composant_id] = max(0.0, ($aSortir[$c->composant_id] ?? 0.0) - $besoin * (float) $c->quantite);
                    }
                } else {
                    $besoin = min($besoin, $aSortir[$produit->id] ?? 0.0);
                    $aSortir[$produit->id] = max(0.0, ($aSortir[$produit->id] ?? 0.0) - $besoin);
                }
                $couvert = $avant > 0.0009 && $besoin <= 0.0009;
            }

            if ($estKit) {
                foreach ($lesComposants as $c) {
                    $pris[$c->composant_id] = ($pris[$c->composant_id] ?? 0.0) + $besoin * (float) $c->quantite;
                }
            } else {
                $pris[$produit->id] = ($pris[$produit->id] ?? 0.0) + $besoin;
            }
            $manque = max(0.0, $besoin - $disponible);

            $resultat[$l->id] = [
                'entrepot_id' => $entrepot?->id,
                'besoin' => $this->q($besoin),
                'disponible' => $this->q($disponible),
                'manque' => $this->q($manque),
                'statut' => match (true) {
                    $couvert => self::DEJA_SORTIE,
                    $besoin <= 0.0009 => self::SANS_BESOIN,
                    $manque > 0.0009 => self::MANQUE,
                    default => self::DISPONIBLE,
                },
            ];
        }

        return [$entrepot, $resultat];
    }

    /**
     * La marchandise de cette pièce a-t-elle déjà quitté le dépôt ?
     *  - un bon de livraison ou une facture validés l'ont sortie (règle « une
     *    seule sortie » : c'est la première des deux qui sort) ;
     *  - une facture encore en brouillon tirée d'un bon de livraison aussi ;
     *  - une COMMANDE dont une facture émise est issue : la facture a sorti
     *    le stock, et `quantite_livree` (tenu par les seuls BL) garde un
     *    reliquat qui n'est qu'un artefact — la même exclusion que le réservé
     *    et les commandes à livrer.
     */
    private function stockDejaSorti(DocumentVente $document): bool
    {
        $sortante = in_array($document->type, [DocumentVente::TYPE_BON_LIVRAISON, DocumentVente::TYPE_FACTURE], true);

        if ($sortante && ! $document->isBrouillon()) {
            return true;
        }

        if ($document->type === DocumentVente::TYPE_COMMANDE) {
            return DocumentVente::query()
                ->where('source_document_id', $document->id)
                ->where('type', DocumentVente::TYPE_FACTURE)
                ->where('statut', '!=', DocumentVente::STATUT_BROUILLON)
                ->exists();
        }

        return $document->type === DocumentVente::TYPE_FACTURE
            && $document->source?->type === DocumentVente::TYPE_BON_LIVRAISON;
    }

    /**
     * Pour un BL ou une facture en BROUILLON rattachés à une famille : ce que
     * la pièce fera réellement sortir à sa validation, par article physique —
     * le rejeu de BilanDeSortie sur les pièces déjà validées de la famille,
     * puis la pièce elle-même. Une facture tirée d'une commande déjà livrée
     * par BL ne sortira rien : elle ne « manque » de rien. Null quand la
     * pièce n'a pas de famille (rien n'est sorti pour elle).
     *
     * @return array<int, float>|null
     */
    private function resteASortir(DocumentVente $document): ?array
    {
        if (! $document->isBrouillon()
            || ! in_array($document->type, [DocumentVente::TYPE_BON_LIVRAISON, DocumentVente::TYPE_FACTURE], true)
            || $document->source_document_id === null) {
            return null;
        }

        $famille = $this->famille;
        $ids = array_values(array_diff($famille->descendance($famille->racine($document)), [$document->id]));
        $pieces = $famille->piecesDuBilan($ids);
        $produits = $famille->produitsDe([...$pieces->all(), $document]);

        $bilan = new BilanDeSortie;
        foreach ($pieces as $piece) {
            $bilan->appliquer($piece->type, $famille->quantites($famille->elementsDeStock($piece, $produits)));
        }

        return $bilan->appliquer($document->type, $famille->quantites($famille->elementsDeStock($document, $produits)));
    }

    /**
     * Combien de kits les composants encore libres permettent d'assembler.
     *
     * @param  callable(int): float  $libre  stock libre d'un composant
     */
    private function assemblables($composants, callable $libre): float
    {
        if ($composants->isEmpty()) {
            return 0.0;
        }

        return (float) $composants->map(fn ($c) => (float) $c->quantite > 0
            ? floor($libre((int) $c->composant_id) / (float) $c->quantite)
            : INF)->min();
    }

    /**
     * Les étapes de la pièce : `fait`, `partiel` (livraison partielle),
     * `refuse` (devis refusé) ou `a_faire`, avec la date quand la base la
     * connaît. Une étape franchie sans trace propre (un devis accepté sans
     * envoi enregistré) est `fait` sans date — jamais une date inventée.
     *
     * @param  list<array<string, mixed>>  $historique
     * @return list<array{etape: string, etat: string, date: ?string}>
     */
    private function parcours(DocumentVente $document, array $historique): array
    {
        $etapes = self::PARCOURS[$document->type] ?? ['brouillon', 'valide'];
        $aval = collect($this->fiche->aval($document));
        $emis = fn (array $p) => $p['statut'] !== DocumentVente::STATUT_BROUILLON;
        $premier = function (string $action) use ($historique): ?string {
            $dates = array_column(array_filter($historique, fn ($e) => $e['action'] === $action), 'date');

            return $dates === [] ? null : min($dates);
        };

        $envoi = Communication::query()->where('document_vente_id', $document->id)->min('created_at');

        $factures = $aval->where('type', DocumentVente::TYPE_FACTURE)->filter($emis);
        $bls = $aval->where('type', DocumentVente::TYPE_BON_LIVRAISON)->filter($emis);
        $commandes = $aval->where('type', DocumentVente::TYPE_COMMANDE)->filter($emis);
        $date = fn ($p) => $p === null ? null : $p['date_document'];

        $etats = [];
        foreach ($etapes as $etape) {
            $etats[$etape] = match ($etape) {
                'brouillon' => ['fait', $document->created_at?->toIso8601String()],
                'valide' => $document->validated_at !== null ? ['fait', $document->validated_at->toIso8601String()] : ['a_faire', null],
                'envoye' => $envoi !== null ? ['fait', Carbon::parse($envoi)->toIso8601String()] : ['a_faire', null],
                'accepte' => match (true) {
                    $document->statut === DocumentVente::STATUT_REFUSE => ['refuse', $premier(JournalActivite::REFUSE)],
                    $document->statut === DocumentVente::STATUT_ACCEPTE || $aval->filter($emis)->isNotEmpty() => ['fait', $premier(JournalActivite::ACCEPTE)],
                    default => ['a_faire', null],
                },
                'commande' => $commandes->isNotEmpty() ? ['fait', $date($commandes->first())] : ['a_faire', null],
                'livre' => $this->etatLivraison($document, $bls),
                'facture' => $factures->isNotEmpty() ? ['fait', $date($factures->first())] : ['a_faire', null],
                'paye' => $this->etatPaiement($document, $factures, $premier(JournalActivite::PAYE)),
                default => ['a_faire', null],
            };
        }

        // Une étape suivante franchie vaut franchissement des étapes qui la
        // CONDITIONNENT (validée, envoyée, acceptée) — sans date, faute de
        // trace. Les étapes facultatives (commande, livraison) passées par-
        // dessus sont `saute` : un devis facturé directement n'a jamais été
        // commandé.
        $suivantFait = false;
        foreach (array_reverse($etapes) as $etape) {
            if ($etats[$etape][0] !== 'a_faire') {
                $suivantFait = $suivantFait || in_array($etats[$etape][0], ['fait', 'partiel'], true);

                continue;
            }
            if ($suivantFait) {
                $etats[$etape] = [in_array($etape, ['commande', 'livre'], true) ? 'saute' : 'fait', null];
            }
        }

        // Un devis refusé s'arrête là : la suite n'est pas « à faire ».
        if ($document->statut === DocumentVente::STATUT_REFUSE && in_array('accepte', $etapes, true)) {
            $etapes = array_slice($etapes, 0, array_search('accepte', $etapes, true) + 1);
        }

        return array_map(fn (string $e) => ['etape' => $e, 'etat' => $etats[$e][0], 'date' => $etats[$e][1]], $etapes);
    }

    /** @return array{0: string, 1: ?string} */
    private function etatLivraison(DocumentVente $document, $bls): array
    {
        if ($document->type === DocumentVente::TYPE_BON_LIVRAISON) {
            return $document->validated_at !== null ? ['fait', $document->validated_at->toIso8601String()] : ['a_faire', null];
        }

        if ($document->type === DocumentVente::TYPE_COMMANDE && $bls->isNotEmpty()) {
            $etat = $document->etatLivraison();

            return [$etat === 'complete' ? 'fait' : ($etat === 'partielle' ? 'partiel' : 'fait'), $bls->last()['date_document']];
        }

        return $bls->isNotEmpty() ? ['fait', $bls->last()['date_document']] : ['a_faire', null];
    }

    /** @return array{0: string, 1: ?string} */
    private function etatPaiement(DocumentVente $document, $factures, ?string $datePaye): array
    {
        if (in_array($document->type, [DocumentVente::TYPE_FACTURE, DocumentVente::TYPE_AVOIR], true)) {
            return $document->statut === DocumentVente::STATUT_PAYE ? ['fait', $datePaye] : ['a_faire', null];
        }

        if ($factures->isEmpty()) {
            return ['a_faire', null];
        }

        $payees = $factures->where('statut', DocumentVente::STATUT_PAYE);

        return match (true) {
            $payees->count() === $factures->count() => ['fait', null],
            $payees->isNotEmpty() => ['partiel', null],
            default => ['a_faire', null],
        };
    }

    private function q(float $valeur): string
    {
        return number_format(round($valeur, 3) + 0.0, 3, '.', '');
    }
}
