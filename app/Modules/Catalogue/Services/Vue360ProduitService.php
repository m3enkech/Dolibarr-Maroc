<?php

namespace App\Modules\Catalogue\Services;

use App\Models\User;
use App\Modules\Achats\Models\DocumentAchat;
use App\Modules\Achats\Models\DocumentAchatLigne;
use App\Modules\Catalogue\Models\KitComposant;
use App\Modules\Catalogue\Models\Produit;
use App\Modules\Catalogue\Models\ProduitTarif;
use App\Modules\Stock\Models\Entrepot;
use App\Modules\Stock\Models\MouvementStock;
use App\Modules\Stock\Models\Stock;
use App\Modules\Stock\Services\ReapproService;
use App\Modules\Tiers\Models\Tiers;
use App\Modules\Tiers\Services\VueEnsembleService;
use App\Modules\Ventes\Models\DocumentVente;
use App\Modules\Ventes\Models\DocumentVenteLigne;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * La fiche PRODUIT « 360 », en lecture : indicateurs, stock par dépôt,
 * série de 12 mois, mouvements, prix et tarifs, réappro conseillé, meilleurs
 * clients et fournisseurs.
 *
 * Une garde (`catalogue`, celle du module) ; les blocs stock, ventes et
 * achats ne sont calculés que sous leur droit, et `capacites` le dit — même
 * contrat que le tableau de bord. Tout ce qui découle des pièces d'ACHAT —
 * prix saisi, coût moyen pondéré, valeur du stock, marge, fournisseur et
 * dernier prix du réappro — exige le droit achats, où qu'il figure.
 *
 * DÉFINITIONS.
 *  - Stock PHYSIQUE : la table `stocks`. Un kit n'a pas de stock à lui : il
 *    vaut ce que ses composants permettent d'assembler, dépôt par dépôt.
 *  - RÉSERVÉ : le reliquat des commandes clients confirmées (validées ou
 *    acceptées), au dépôt de la commande — à défaut, le dépôt par défaut,
 *    celui d'où la vente sortira. Une commande facturée directement, sans
 *    bon de livraison, est exclue : son reliquat n'est qu'un artefact (voir
 *    FluxService::commandesAvecReliquat). Il n'existe pas d'autre réservation
 *    dans l'application.
 *  - DISPONIBLE = physique − réservé.
 *  - Ventes : factures − avoirs émis, HT, au jour de la pièce.
 *  - Couverture et « sous le seuil » : sur le PHYSIQUE, exactement la
 *    couverture restante du réappro (ReapproService) et le motif du tableau de
 *    bord. Rien si l'article ne se vend pas : « non calculable », pas l'infini.
 *  - Réappro : ReapproService, à l'identique de l'écran de suivi.
 */
class Vue360ProduitService
{
    private const STATUTS_EMIS = [DocumentVente::STATUT_VALIDE, DocumentVente::STATUT_PAYE];

    private const STATUTS_ACHAT_EMIS = [DocumentAchat::STATUT_VALIDE, DocumentAchat::STATUT_RECUE_PARTIELLE, DocumentAchat::STATUT_RECUE, DocumentAchat::STATUT_PAYE];

    /**
     * Écart en deçà duquel un reliquat n'en est plus un, ÉCRIT dans la requête :
     * lié en paramètre, PDO l'envoie en texte, et SQLite compare alors un
     * nombre (sans affinité) à du texte — toujours plus petit. Aucun reliquat
     * ne serait jamais trouvé.
     */
    private const EPSILON_SQL = '0.0009';

    public function __construct(
        private readonly CoutAchatService $couts,
        private readonly ReapproService $reappro,
    ) {}

    /** @return array{data: array<string, mixed>, capacites: array<string, bool>} */
    public function pour(Produit $produit, User $user, ?CarbonImmutable $maintenant = null): array
    {
        $maintenant ??= CarbonImmutable::now();
        $capacites = [
            'stock' => $user->hasPermission('stock'),
            'ventes' => $user->hasPermission('ventes'),
            'achats' => $user->hasPermission('achats'),
        ];
        // Les COÛTS D'ACHAT (coût moyen, prix saisi, valeur du stock, marge,
        // fournisseur et dernier prix du réappro) découlent des pièces
        // d'achat : ils se lisent avec le droit achats, partout dans la
        // réponse — jamais masqués dans un bloc et rendus dans un autre.
        $voitCouts = $capacites['achats'];

        $produit->loadMissing(['categorieProduit:id,name', 'composants.composant:id,code,name,unit']);
        $cout = $this->couts->couts([$produit->id])[$produit->id] ?? ['cout' => null, 'origine' => null];
        $suivi = $produit->type !== Produit::TYPE_SERVICE;

        $data = [
            'produit' => $this->entete($produit),
            'prix' => $this->prix($produit, $cout, $voitCouts),
        ];
        $indicateurs = [];

        if ($capacites['stock'] && $suivi) {
            $depots = $this->stockParDepot($produit);
            $physique = array_sum(array_map(fn ($d) => $d['_physique'], $depots['depots']));
            $reserve = array_sum(array_map(fn ($d) => $d['_reserve'], $depots['depots']));
            $enCommande = array_sum(array_map(fn ($d) => $d['_en_commande'], $depots['depots'])) + $depots['en_commande_sans_depot'];
            $disponible = $physique - $reserve;

            $produit->setAttribute('stock_quantite', $physique);
            $produit->setAttribute('en_commande', $enCommande);
            $reappro = $this->reappro->pour(collect([$produit]))[$produit->id];

            $indicateurs['stock'] = [
                'physique' => $this->q($physique),
                'reserve' => $this->q($reserve),
                'disponible' => $this->q($disponible),
                'en_commande' => $this->q($enCommande),
            ];
            if ($voitCouts) {
                $indicateurs['valeur_stock'] = [
                    'montant' => $cout['cout'] !== null ? $this->montant(max(0.0, $physique) * $cout['cout']) : null,
                    'cout_unitaire' => $cout['cout'] !== null ? number_format($cout['cout'], 2, '.', '') : null,
                    'origine' => $cout['origine'],
                ];
            }
            // Couverture et seuil sur le PHYSIQUE, comme le réappro conseillé
            // plus bas et le stock à surveiller du tableau de bord : trois
            // écrans, un seul verdict. La consommation est celle des ventes
            // passées, qui servent déjà les commandes : retrancher en plus le
            // réservé compterait deux fois la même demande.
            $indicateurs['couverture'] = [
                'jours' => $reappro['couverture_restante'] !== null ? (int) floor($reappro['couverture_restante']) : null,
                'conso_jour' => number_format($reappro['conso_jour'], 3, '.', ''),
                'seuil' => $produit->stock_min !== null ? $this->q((float) $produit->stock_min) : null,
                'sous_seuil' => $produit->stock_min !== null && $physique <= (float) $produit->stock_min,
                'origine' => $reappro['origine'],
            ];

            $data['stock_par_depot'] = [
                'depots' => array_map(fn ($d) => array_diff_key($d, array_flip(['_physique', '_reserve', '_en_commande'])), $depots['depots']),
                'en_commande_sans_depot' => $this->q($depots['en_commande_sans_depot']),
            ];
            $data['mouvements'] = $this->mouvements($produit);
            $data['reappro'] = [
                'suggestion' => $reappro['suggestion'] !== null ? $this->q($reappro['suggestion']) : null,
                'origine' => $reappro['origine'],
                'conso_jour' => number_format($reappro['conso_jour'], 3, '.', ''),
                'couverture_restante' => $reappro['couverture_restante'],
                'jours_rupture' => $reappro['jours_rupture'],
            ] + ($voitCouts ? [
                'fournisseur_id' => $reappro['fournisseur_id'],
                'fournisseur_nom' => $reappro['fournisseur_nom'],
                'dernier_prix_achat' => $reappro['dernier_prix_achat'] !== null ? number_format($reappro['dernier_prix_achat'], 2, '.', '') : null,
            ] : []) + [
                'hypotheses' => [
                    'fenetre_jours' => ReapproService::FENETRE_JOURS,
                    'couverture_jours' => ReapproService::COUVERTURE_JOURS,
                    'delai_appro_jours' => ReapproService::DELAI_APPRO_JOURS,
                    'securite_jours' => ReapproService::SECURITE_JOURS,
                ],
            ];
        }

        [$du, $au] = VueEnsembleService::bornes('12m', $maintenant);
        $serie = $this->moisVides($du, $au);

        if ($capacites['ventes']) {
            $ventes = $this->ventesParJour($produit, $du, $au);
            $depuis90 = $maintenant->subDays(90)->toDateString();
            $q90 = 0.0;
            $ht90 = 0;
            $q12 = 0.0;
            $ht12 = 0;

            foreach ($ventes as $v) {
                $s = $v->type === DocumentVente::TYPE_AVOIR ? -1 : 1;
                $jour = substr((string) $v->date_document, 0, 10);
                $ht = (int) round((float) $v->montant_ht * 100) * $s;
                $q = (float) $v->quantite * $s;
                $serie[substr($jour, 0, 7)]['qte_vendue'] = ($serie[substr($jour, 0, 7)]['qte_vendue'] ?? 0.0) + $q;
                $q12 += $q;
                $ht12 += $ht;
                if ($jour >= $depuis90 && $jour <= $maintenant->toDateString()) {
                    $q90 += $q;
                    $ht90 += $ht;
                }
            }

            $indicateurs['ventes_90j'] = ['quantite' => $this->q($q90), 'ca_ht' => $this->montant($ht90 / 100)];
            if ($voitCouts) {
                $indicateurs['marge_12m'] = CoutAchatService::marge(
                    [['produit_id' => $produit->id, 'quantite' => $q12, 'montant_ht' => $ht12 / 100]],
                    [$produit->id => $cout],
                ) + ['du' => $du->toDateString(), 'au' => $au->toDateString()];
            }
            $data['top_clients'] = $this->topClients($produit, $du, $au);
        }

        if ($capacites['achats']) {
            foreach ($this->achatsParJour($produit, $du, $au) as $a) {
                $mois = substr((string) $a->date_document, 0, 7);
                if (isset($serie[$mois])) {
                    $serie[$mois]['qte_achetee'] = ($serie[$mois]['qte_achetee'] ?? 0.0) + (float) $a->quantite;
                }
            }
            $data['fournisseurs'] = $this->fournisseurs($produit);
        }

        $data['indicateurs'] = $indicateurs;
        $data['serie_12m'] = array_values(array_map(fn ($m) => ['mois' => $m['mois']]
            + ($capacites['ventes'] ? ['qte_vendue' => $this->q($m['qte_vendue'] ?? 0.0)] : [])
            + ($capacites['achats'] ? ['qte_achetee' => $this->q($m['qte_achetee'] ?? 0.0)] : []), $serie));

        return ['data' => $data, 'capacites' => $capacites + ['suivi_stock' => $suivi]];
    }

    /** @return array<string, mixed> */
    private function entete(Produit $produit): array
    {
        return [
            'id' => $produit->id,
            'code' => $produit->code,
            'name' => $produit->name,
            'description' => $produit->description,
            'type' => $produit->type,
            'unit' => $produit->unit,
            'barcode' => $produit->barcode,
            'is_active' => (bool) $produit->is_active,
            'categorie' => $produit->categorieProduit === null ? null : ['id' => $produit->categorieProduit->id, 'name' => $produit->categorieProduit->name],
            'stock_min' => $produit->stock_min !== null ? $this->q((float) $produit->stock_min) : null,
            'stock_reappro' => $produit->stock_reappro !== null ? $this->q((float) $produit->stock_reappro) : null,
            ...ImageProduitService::liens($produit),
            'composants' => $produit->isKit() ? $produit->composants->map(fn (KitComposant $c) => [
                'produit_id' => $c->composant_id,
                'code' => $c->composant?->code,
                'name' => $c->composant?->name,
                'unit' => $c->composant?->unit,
                'quantite' => $this->q((float) $c->quantite),
            ])->values()->all() : [],
        ];
    }

    /** @return array<string, mixed> */
    private function prix(Produit $produit, array $cout, bool $voitCouts): array
    {
        $couts = $voitCouts ? [
            'achat_saisi' => $produit->buy_price,
            'cout_moyen_pondere' => $cout['cout'] !== null ? number_format($cout['cout'], 2, '.', '') : null,
            'origine_cout' => $cout['origine'],
        ] : [];

        $tarifs = ProduitTarif::query()
            ->where('produit_id', $produit->id)
            ->with(['categorieTarifaire:id,name', 'tiers:id,name'])
            ->orderBy('categorie_tarifaire_id')->orderBy('tiers_id')->orderBy('quantite_min')
            ->get();

        return [
            'vente_ht' => $produit->sell_price,
            'vente_ttc' => $produit->sell_price_ttc,
            'tva_rate' => $produit->tva_rate,
            ...$couts,
            // Une catégorie tarifaire ou un client ; plusieurs paliers de
            // quantité minimale font les prix dégressifs.
            'tarifs' => $tarifs->map(fn (ProduitTarif $t) => [
                'id' => $t->id,
                'categorie_tarifaire_id' => $t->categorie_tarifaire_id,
                'categorie' => $t->categorieTarifaire?->name,
                'tiers_id' => $t->tiers_id,
                'client' => $t->tiers?->name,
                'quantite_min' => $this->q((float) $t->quantite_min),
                'prix' => number_format((float) $t->prix, 2, '.', ''),
            ])->values()->all(),
        ];
    }

    /**
     * Physique, réservé, disponible et en commande, dépôt par dépôt — quatre
     * requêtes, comme StockController::depots pour l'attendu fournisseur.
     *
     * @return array{depots: list<array<string, mixed>>, en_commande_sans_depot: float}
     */
    private function stockParDepot(Produit $produit): array
    {
        $entrepots = Entrepot::query()->where('is_active', true)->orderByDesc('is_default')->orderBy('name')
            ->get(['id', 'code', 'name', 'is_default']);
        $defaut = $entrepots->firstWhere('is_default', true) ?? $entrepots->first();

        if ($produit->isKit()) {
            $composants = $produit->composants;
            $stocks = Stock::query()->whereIn('produit_id', $composants->pluck('composant_id'))->get(['produit_id', 'entrepot_id', 'quantite']);
            $physique = [];
            foreach ($entrepots as $e) {
                $physique[$e->id] = $composants->isEmpty() ? 0.0 : (float) $composants->map(function (KitComposant $c) use ($stocks, $e) {
                    $q = (float) ($stocks->first(fn ($s) => (int) $s->produit_id === (int) $c->composant_id && (int) $s->entrepot_id === (int) $e->id)?->quantite ?? 0);

                    return (float) $c->quantite > 0 ? floor($q / (float) $c->quantite) : INF;
                })->min();
            }
        } else {
            $physique = Stock::query()->where('produit_id', $produit->id)->pluck('quantite', 'entrepot_id')->map(fn ($q) => (float) $q)->all();
        }

        // Réservé : reliquat des commandes confirmées, au dépôt de la commande.
        $reserve = DocumentVenteLigne::query()
            ->join('documents_vente as dv', 'dv.id', '=', 'document_vente_lignes.document_vente_id')
            ->where('document_vente_lignes.produit_id', $produit->id)
            ->whereRaw('document_vente_lignes.quantite - document_vente_lignes.quantite_livree > '.self::EPSILON_SQL)
            ->whereHas('document', fn ($q) => $q
                ->where('type', DocumentVente::TYPE_COMMANDE)
                ->whereIn('statut', [DocumentVente::STATUT_VALIDE, DocumentVente::STATUT_ACCEPTE])
                ->whereNotIn('id', DocumentVente::query()
                    ->select('source_document_id')
                    ->where('type', DocumentVente::TYPE_FACTURE)
                    ->where('statut', '!=', DocumentVente::STATUT_BROUILLON)
                    ->whereNotNull('source_document_id')))
            ->toBase()
            ->selectRaw('dv.entrepot_id, SUM(document_vente_lignes.quantite - document_vente_lignes.quantite_livree) AS reste')
            ->groupBy('dv.entrepot_id')
            ->get();
        $reserveParDepot = [];
        foreach ($reserve as $r) {
            $depot = $r->entrepot_id !== null ? (int) $r->entrepot_id : $defaut?->id;
            if ($depot !== null) {
                $reserveParDepot[$depot] = ($reserveParDepot[$depot] ?? 0.0) + (float) $r->reste;
            }
        }

        // Attendu fournisseur, au dépôt DESTINATAIRE ; sans dépôt, à part.
        $attendu = DocumentAchatLigne::query()
            ->join('documents_achat as da', 'da.id', '=', 'document_achat_lignes.document_achat_id')
            ->where('document_achat_lignes.produit_id', $produit->id)
            ->whereHas('document', fn ($q) => $q
                ->where('type', DocumentAchat::TYPE_COMMANDE)
                ->whereIn('statut', [DocumentAchat::STATUT_VALIDE, DocumentAchat::STATUT_RECUE_PARTIELLE]))
            ->toBase()
            ->selectRaw('da.entrepot_id, SUM(document_achat_lignes.quantite - document_achat_lignes.quantite_recue) AS reste')
            ->groupBy('da.entrepot_id')
            ->get();
        $attenduParDepot = [];
        $sansDepot = 0.0;
        foreach ($attendu as $a) {
            if ($a->entrepot_id === null) {
                $sansDepot += max(0.0, (float) $a->reste);
            } else {
                $attenduParDepot[(int) $a->entrepot_id] = max(0.0, (float) $a->reste);
            }
        }

        return [
            'depots' => $entrepots->map(function (Entrepot $e) use ($physique, $reserveParDepot, $attenduParDepot) {
                $p = $physique[$e->id] ?? 0.0;
                $r = $reserveParDepot[$e->id] ?? 0.0;
                $c = $attenduParDepot[$e->id] ?? 0.0;

                return [
                    'entrepot_id' => $e->id,
                    'code' => $e->code,
                    'name' => $e->name,
                    'is_default' => (bool) $e->is_default,
                    'physique' => $this->q($p),
                    'reserve' => $this->q($r),
                    'disponible' => $this->q($p - $r),
                    'en_commande' => $this->q($c),
                    '_physique' => $p,
                    '_reserve' => $r,
                    '_en_commande' => $c,
                ];
            })->values()->all(),
            'en_commande_sans_depot' => $sansDepot,
        ];
    }

    /** @return list<array<string, mixed>> */
    private function mouvements(Produit $produit): array
    {
        $mouvements = MouvementStock::query()
            ->with('entrepot:id,name')
            ->where('produit_id', $produit->id)
            ->latest('created_at')->latest('id')
            ->limit(15)
            ->get(['id', 'entrepot_id', 'document_vente_id', 'user_id', 'type', 'quantite', 'quantite_apres', 'reference', 'note', 'created_at']);

        $pieces = DocumentVente::query()->whereIn('id', $mouvements->pluck('document_vente_id')->filter()->unique())->get(['id', 'type', 'code'])->keyBy('id');
        $noms = User::query()->where('tenant_id', $produit->tenant_id)->whereIn('id', $mouvements->pluck('user_id')->filter()->unique())->pluck('name', 'id');

        return $mouvements->map(fn (MouvementStock $m) => [
            'id' => $m->id,
            'date' => $m->created_at?->toIso8601String(),
            'type' => $m->type,
            'quantite' => $m->quantite,
            'quantite_apres' => $m->quantite_apres,
            'entrepot' => $m->entrepot === null ? null : ['id' => $m->entrepot->id, 'name' => $m->entrepot->name],
            'piece' => isset($pieces[$m->document_vente_id]) ? ['id' => $m->document_vente_id, 'type' => $pieces[$m->document_vente_id]->type, 'code' => $pieces[$m->document_vente_id]->code] : null,
            'reference' => $m->reference,
            'note' => $m->note,
            'utilisateur' => $m->user_id !== null ? ['id' => $m->user_id, 'name' => $noms[$m->user_id] ?? null] : null,
        ])->values()->all();
    }

    /** Factures et avoirs émis de l'article, agrégés par jour et par type. */
    private function ventesParJour(Produit $produit, CarbonImmutable $du, CarbonImmutable $au): Collection
    {
        return DocumentVenteLigne::query()
            ->join('documents_vente as dv', 'dv.id', '=', 'document_vente_lignes.document_vente_id')
            ->where('document_vente_lignes.produit_id', $produit->id)
            ->whereHas('document', fn ($q) => $q
                ->whereIn('type', [DocumentVente::TYPE_FACTURE, DocumentVente::TYPE_AVOIR])
                ->whereIn('statut', self::STATUTS_EMIS)
                ->whereBetween('date_document', [$du->toDateString(), $au->toDateString()]))
            ->toBase()
            ->selectRaw('dv.type, dv.date_document, SUM(document_vente_lignes.quantite) AS quantite, SUM(document_vente_lignes.montant_ht) AS montant_ht')
            ->groupBy('dv.type', 'dv.date_document')
            ->get();
    }

    /** Factures fournisseur émises de l'article, agrégées par jour. */
    private function achatsParJour(Produit $produit, CarbonImmutable $du, CarbonImmutable $au): Collection
    {
        return DocumentAchatLigne::query()
            ->join('documents_achat as da', 'da.id', '=', 'document_achat_lignes.document_achat_id')
            ->where('document_achat_lignes.produit_id', $produit->id)
            ->whereHas('document', fn ($q) => $q
                ->where('type', DocumentAchat::TYPE_FACTURE)
                ->whereIn('statut', self::STATUTS_ACHAT_EMIS)
                ->whereBetween('date_document', [$du->toDateString(), $au->toDateString()]))
            ->toBase()
            ->selectRaw('da.date_document, SUM(document_achat_lignes.quantite) AS quantite')
            ->groupBy('da.date_document')
            ->get();
    }

    /** @return list<array<string, mixed>> */
    private function topClients(Produit $produit, CarbonImmutable $du, CarbonImmutable $au): array
    {
        $lignes = DocumentVenteLigne::query()
            ->join('documents_vente as dv', 'dv.id', '=', 'document_vente_lignes.document_vente_id')
            ->where('document_vente_lignes.produit_id', $produit->id)
            ->whereHas('document', fn ($q) => $q
                ->whereIn('type', [DocumentVente::TYPE_FACTURE, DocumentVente::TYPE_AVOIR])
                ->whereIn('statut', self::STATUTS_EMIS)
                ->whereBetween('date_document', [$du->toDateString(), $au->toDateString()]))
            ->toBase()
            ->selectRaw('dv.tiers_id, dv.type, SUM(document_vente_lignes.quantite) AS quantite, SUM(document_vente_lignes.montant_ht) AS montant_ht, MAX(dv.date_document) AS dernier')
            ->groupBy('dv.tiers_id', 'dv.type')
            ->get();

        $parTiers = [];
        foreach ($lignes as $l) {
            $s = $l->type === DocumentVente::TYPE_AVOIR ? -1 : 1;
            $id = (int) $l->tiers_id;
            $parTiers[$id] ??= ['q' => 0.0, 'ht' => 0, 'dernier' => ''];
            $parTiers[$id]['q'] += (float) $l->quantite * $s;
            $parTiers[$id]['ht'] += (int) round((float) $l->montant_ht * 100) * $s;
            if ($s === 1) {
                $parTiers[$id]['dernier'] = max($parTiers[$id]['dernier'], substr((string) $l->dernier, 0, 10));
            }
        }
        uasort($parTiers, fn ($a, $b) => $b['ht'] <=> $a['ht']);
        $parTiers = array_slice($parTiers, 0, 5, true);

        $noms = Tiers::withTrashed()->whereIn('id', array_keys($parTiers))->get(['id', 'code', 'name'])->keyBy('id');

        $sortie = [];
        foreach ($parTiers as $id => $a) {
            $sortie[] = [
                'tiers_id' => $id,
                'code' => $noms[$id]->code ?? null,
                'name' => $noms[$id]->name ?? null,
                'quantite' => $this->q($a['q']),
                'ca_ht' => $this->montant($a['ht'] / 100),
                'dernier_achat' => $a['dernier'] ?: null,
            ];
        }

        return $sortie;
    }

    /**
     * Les fournisseurs de l'article, ceux à qui on l'a réellement acheté
     * (factures ou réceptions émises — une commande ni reçue ni facturée
     * n'est qu'une intention, comme pour CoutAchatService et le réappro) :
     *  - quantité facturée et NOMBRE DE FACTURES distinctes, par agrégat SQL
     *    sur toutes les factures, sans plafond ;
     *  - dernier prix (net de remise) et dernière date : la ligne la plus
     *    récente par fournisseur, lue en deux temps (la date maximale, puis
     *    les lignes depuis la plus ancienne de ces dates) plutôt qu'en
     *    balayant tout l'historique.
     * Quatre requêtes, quel que soit le volume.
     *
     * @return list<array<string, mixed>>
     */
    private function fournisseurs(Produit $produit): array
    {
        $achetes = fn ($q) => $q
            ->whereIn('type', [DocumentAchat::TYPE_FACTURE, DocumentAchat::TYPE_RECEPTION])
            ->where('statut', '!=', DocumentAchat::STATUT_BROUILLON);

        $totaux = DocumentAchatLigne::query()
            ->join('documents_achat as da', 'da.id', '=', 'document_achat_lignes.document_achat_id')
            ->where('document_achat_lignes.produit_id', $produit->id)
            ->whereHas('document', $achetes)
            ->toBase()
            ->selectRaw('da.tiers_id, MAX(da.date_document) AS derniere_date,
                SUM(CASE WHEN da.type = ? THEN document_achat_lignes.quantite ELSE 0 END) AS quantite_facturee,
                COUNT(DISTINCT CASE WHEN da.type = ? THEN da.id END) AS nb_factures', [DocumentAchat::TYPE_FACTURE, DocumentAchat::TYPE_FACTURE])
            ->groupBy('da.tiers_id')
            ->get()
            ->keyBy(fn ($t) => (int) $t->tiers_id);

        if ($totaux->isEmpty()) {
            return [];
        }

        // Les lignes depuis le plus ancien des « derniers achats » : pour
        // chaque fournisseur, la plus récente de son dernier jour l'emporte.
        $dernieres = DocumentAchatLigne::query()
            ->join('documents_achat as da', 'da.id', '=', 'document_achat_lignes.document_achat_id')
            ->where('document_achat_lignes.produit_id', $produit->id)
            ->whereHas('document', fn ($q) => $achetes($q)
                ->whereDate('date_document', '>=', $totaux->map(fn ($t) => substr((string) $t->derniere_date, 0, 10))->min()))
            ->toBase()
            ->select(['da.tiers_id', 'da.date_document', 'document_achat_lignes.id', 'document_achat_lignes.prix_unitaire', 'document_achat_lignes.remise_percent'])
            ->orderByDesc('document_achat_lignes.id')
            ->get();

        $prix = [];
        foreach ($dernieres as $l) {
            $id = (int) $l->tiers_id;
            if (! isset($prix[$id]) && substr((string) $l->date_document, 0, 10) === substr((string) $totaux[$id]->derniere_date, 0, 10)) {
                $prix[$id] = number_format(round((float) $l->prix_unitaire * (1 - (float) $l->remise_percent / 100), 2), 2, '.', '');
            }
        }

        $noms = Tiers::withTrashed()->whereIn('id', $totaux->keys())->get(['id', 'code', 'name'])->keyBy('id');

        return $totaux
            ->sortByDesc(fn ($t) => substr((string) $t->derniere_date, 0, 10))
            ->map(fn ($t, $id) => [
                'tiers_id' => $id,
                'code' => $noms[$id]->code ?? null,
                'name' => $noms[$id]->name ?? null,
                'dernier_prix' => $prix[$id] ?? null,
                'derniere_date' => substr((string) $t->derniere_date, 0, 10),
                'quantite_facturee' => $this->q((float) $t->quantite_facturee),
                'nb_factures' => (int) $t->nb_factures,
            ])->values()->all();
    }

    /** @return array<string, array<string, mixed>> */
    private function moisVides(CarbonImmutable $du, CarbonImmutable $au): array
    {
        $serie = [];
        for ($m = $du; $m->lessThanOrEqualTo($au); $m = $m->addMonthNoOverflow()) {
            $serie[$m->format('Y-m')] = ['mois' => $m->format('Y-m')];
        }

        return $serie;
    }

    private function q(float $valeur): string
    {
        return number_format(round($valeur, 3) + 0.0, 3, '.', '');
    }

    private function montant(float|int|string|null $valeur): string
    {
        return number_format(round((float) $valeur, 2) + 0.0, 2, '.', '');
    }
}
