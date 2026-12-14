<?php

namespace App\Modules\Tiers\Services;

use App\Core\Activite\EntreeJournal;
use App\Core\Activite\JournalActivite;
use App\Models\User;
use App\Modules\Achats\Models\DocumentAchat;
use App\Modules\Achats\Models\DocumentAchatLigne;
use App\Modules\Achats\Models\PaiementFournisseur;
use App\Modules\Catalogue\Models\CategorieTarifaire;
use App\Modules\Catalogue\Models\Produit;
use App\Modules\Catalogue\Services\CoutAchatService;
use App\Modules\Catalogue\Services\ImageProduitService;
use App\Modules\Communications\Models\Communication;
use App\Modules\Crm\Models\Activite;
use App\Modules\Crm\Models\Opportunite;
use App\Modules\Relances\Models\Relance;
use App\Modules\Tiers\Models\Commentaire;
use App\Modules\Tiers\Models\Tiers;
use App\Modules\Ventes\Models\DocumentVente;
use App\Modules\Ventes\Models\DocumentVenteLigne;
use App\Modules\Ventes\Models\Paiement;
use App\Modules\Ventes\Services\FacturesDues;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * La fiche CLIENT / FOURNISSEUR « 360 » en un appel : en-tête, indicateurs,
 * série de 12 mois, pièces ouvertes, articles, CRM et activité récente.
 *
 * MÊME CONTRAT QUE LA VUE D'ENSEMBLE ET LE TABLEAU DE BORD. La route n'a
 * qu'une garde (`tiers`) ; chaque bloc d'un autre domaine n'est calculé — et
 * rendu — que si l'utilisateur y a droit, et `capacites` le dit. Un bloc
 * interdit est OMIS, jamais mis à zéro. Ce que le client DOIT (solde,
 * plafond) se lit avec les tiers, comme sur la liste et à la caisse ; ce qu'il
 * RAPPORTE (chiffre d'affaires, marge, pièces) relève des ventes ; ce qu'on
 * lui ACHÈTE, des achats.
 *
 * MÊMES DÉFINITIONS QU'AILLEURS, pour que deux écrans ne disent pas deux
 * chiffres : CA = factures − avoirs émis, HT, au mois de la pièce, sur les
 * douze mois de VueEnsembleService::bornes('12m') ; « en retard » = facture
 * due (`valide`) dont l'échéance est passée, moins ses acomptes ; solde = le
 * solde signé du grand livre (EncoursService). Marge = HT − coût moyen
 * pondéré × quantité (CoutAchatService), « non calculable » si une ligne n'a
 * pas de coût.
 *
 * Aucune requête par ligne : chaque bloc est une ou deux requêtes agrégées,
 * une trentaine au total pour un utilisateur qui voit tout.
 */
class Vue360TiersService
{
    private const STATUTS_EMIS = [DocumentVente::STATUT_VALIDE, DocumentVente::STATUT_PAYE];

    /** Une facture fournisseur émise (une commande peut aussi être reçue). */
    private const STATUTS_ACHAT_EMIS = [DocumentAchat::STATUT_VALIDE, DocumentAchat::STATUT_RECUE_PARTIELLE, DocumentAchat::STATUT_RECUE, DocumentAchat::STATUT_PAYE];

    /**
     * Écart en deçà duquel un reliquat n'en est plus un, ÉCRIT dans la requête :
     * lié en paramètre, PDO l'envoie en texte, et SQLite compare alors un
     * nombre (sans affinité) à du texte — toujours plus petit. Aucun reliquat
     * ne serait jamais trouvé.
     */
    private const EPSILON_SQL = '0.0009';

    /** Lignes par liste de pièces ouvertes, articles et activité. */
    private const LIMITE_LISTE = 10;

    private const LIMITE_ACTIVITE = 20;

    public function __construct(
        private readonly EncoursService $encours,
        private readonly CoutAchatService $couts,
        private readonly FacturesDues $facturesDues,
    ) {}

    /** @return array<string, mixed> */
    public function pour(Tiers $tiers, User $user, ?CarbonImmutable $maintenant = null): array
    {
        $maintenant ??= CarbonImmutable::now();

        $capacites = [
            'ventes' => $user->hasPermission('ventes'),
            'achats' => $user->hasPermission('achats'),
            'crm' => $user->hasPermission('crm'),
            'relances' => $user->hasPermission('relances'),
        ];

        $solde = $this->encours->soldesSignes([$tiers->id])[$tiers->id] ?? null;
        $estClient = $tiers->is_client || $tiers->is_prospect || $solde !== null
            || DocumentVente::query()->where('tiers_id', $tiers->id)->exists();
        $estFournisseur = $tiers->is_supplier
            || ($capacites['achats'] && DocumentAchat::query()->where('tiers_id', $tiers->id)->exists());

        $data = [
            'tiers' => $this->entete($tiers, $capacites['ventes']),
            'roles' => ['client' => $estClient, 'fournisseur' => $estFournisseur],
        ];

        if ($estClient) {
            $data['compte'] = $this->compte($tiers, $solde);
        }

        if ($estClient && $capacites['ventes']) {
            $data['client'] = $this->client($tiers, $maintenant, $capacites['achats']);
        }

        if ($estFournisseur && $capacites['achats']) {
            $data['fournisseur'] = $this->fournisseur($tiers, $maintenant);
        }

        if ($capacites['crm']) {
            $data['crm'] = ['opportunites' => $this->opportunites($tiers)];
        }

        $data['activite_recente'] = $this->activite($tiers, $capacites, $estFournisseur);

        return ['data' => $data, 'capacites' => $capacites];
    }

    /* ------------------------------------------------------------------ */
    /* En-tête et compte */
    /* ------------------------------------------------------------------ */

    /** @return array<string, mixed> */
    private function entete(Tiers $tiers, bool $peutVentes): array
    {
        $categorie = $tiers->categorie_tarifaire_id !== null
            ? CategorieTarifaire::query()->find($tiers->categorie_tarifaire_id, ['id', 'name'])
            : null;

        $mots = preg_split('/\s+/u', trim((string) $tiers->name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $initiales = mb_strtoupper(implode('', array_map(fn ($m) => mb_substr($m, 0, 1), array_slice($mots, 0, 2))));

        return [
            'id' => $tiers->id,
            'code' => $tiers->code,
            'name' => $tiers->name,
            'forme' => $tiers->forme,
            'initiales' => $initiales,
            'is_client' => (bool) $tiers->is_client,
            'is_supplier' => (bool) $tiers->is_supplier,
            'is_prospect' => (bool) $tiers->is_prospect,
            'is_active' => (bool) $tiers->is_active,
            'categorie_tarifaire' => $categorie === null ? null : ['id' => $categorie->id, 'name' => $categorie->name],
            'ice' => $tiers->ice,
            'city' => $tiers->city,
            'address' => $tiers->address,
            'phone' => $tiers->phone,
            'email' => $tiers->email,
            'website' => $tiers->website,
            'contact_name' => $tiers->contact_name,
            'delai_paiement_jours' => $tiers->delai_paiement_jours !== null ? (int) $tiers->delai_paiement_jours : null,
            // « Client depuis » : la fiche existe depuis `cree_le` ; la
            // première pièce émise est une autre date, lue seulement par qui
            // voit les ventes. Le prospect converti garde sa date de passage.
            'cree_le' => $tiers->created_at?->toDateString(),
            'converti_le' => $tiers->converti_at !== null ? CarbonImmutable::parse($tiers->converti_at)->toDateString() : null,
            'premiere_piece' => $peutVentes ? $this->jour(DocumentVente::query()
                ->where('tiers_id', $tiers->id)
                ->whereIn('statut', [...self::STATUTS_EMIS, DocumentVente::STATUT_ACCEPTE, DocumentVente::STATUT_REFUSE])
                ->min('date_document')) : null,
        ];
    }

    /**
     * Ce que le client doit, et ce qu'il peut encore prendre à crédit : la
     * même lecture que VueEnsembleService (garde `tiers`).
     *
     * @return array<string, mixed>
     */
    private function compte(Tiers $tiers, ?float $solde): array
    {
        $controle = $this->encours->verifier($tiers, 0, max(0.0, $solde ?? 0.0));

        return [
            'solde_du' => $this->montant(max(0.0, $solde ?? 0.0)),
            'credit_client' => $this->montant(max(0.0, -($solde ?? 0.0))),
            'plafond' => $controle['plafond'] !== null ? $this->montant($controle['plafond']) : null,
            'disponible' => $controle['disponible'] !== null ? $this->montant($controle['disponible']) : null,
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Côté client (droit ventes) */
    /* ------------------------------------------------------------------ */

    /** @return array<string, mixed> */
    private function client(Tiers $tiers, CarbonImmutable $maintenant, bool $voitCouts): array
    {
        [$du, $au] = VueEnsembleService::bornes('12m', $maintenant);
        [$auCompare, $duPrec, $auPrec] = $this->comparaison($du, $maintenant);

        // Factures et avoirs émis, par jour, sur 24 mois : la série et les
        // deux totaux de comparaison dans le même balayage.
        $jours = DocumentVente::query()
            ->where('tiers_id', $tiers->id)
            ->whereIn('type', [DocumentVente::TYPE_FACTURE, DocumentVente::TYPE_AVOIR])
            ->whereIn('statut', self::STATUTS_EMIS)
            ->whereBetween('date_document', [$duPrec->toDateString(), $au->toDateString()])
            ->toBase()
            ->selectRaw('type, date_document, SUM(total_ht) AS total')
            ->groupBy('type', 'date_document')
            ->get();

        $serie = $this->moisVides($du, $au, ['ca_ht' => 0, 'encaisse' => 0]);
        $courant = 0;
        $precedent = 0;
        foreach ($jours as $j) {
            $c = (int) round((float) $j->total * 100) * ($j->type === DocumentVente::TYPE_AVOIR ? -1 : 1);
            $jour = substr((string) $j->date_document, 0, 10);
            $mois = substr($jour, 0, 7);
            if (isset($serie[$mois])) {
                $serie[$mois]['ca_ht'] += $c;
            }
            [$courant, $precedent] = $this->ventiler($jour, $c, $courant, $precedent, $du, $auCompare, $duPrec, $auPrec);
        }

        // Encaissé : règlements des factures du client, au mois du règlement.
        $encaisse = Paiement::query()
            ->whereHas('document', fn ($q) => $q->where('tiers_id', $tiers->id)->where('type', DocumentVente::TYPE_FACTURE))
            ->whereBetween('date_paiement', [$du->toDateString(), $au->toDateString()])
            ->toBase()
            ->selectRaw('date_paiement, SUM(montant) AS total')
            ->groupBy('date_paiement')
            ->get();
        foreach ($encaisse as $e) {
            $mois = substr((string) $e->date_paiement, 0, 7);
            if (isset($serie[$mois])) {
                $serie[$mois]['encaisse'] += (int) round((float) $e->total * 100);
            }
        }

        $lignes = $this->lignesVendues($tiers, $du, $au);
        $couts = $this->couts->couts($lignes->pluck('produit_id')->filter()->unique()->all());
        $marge = CoutAchatService::marge($lignes->map(fn ($l) => [
            'produit_id' => $l->produit_id !== null ? (int) $l->produit_id : null,
            'quantite' => (float) $l->quantite * $this->signe($l->type),
            'montant_ht' => (float) $l->montant_ht * $this->signe($l->type),
        ]), $couts);

        $retard = $this->factures($tiers, true, $maintenant);
        $aEncaisser = $this->factures($tiers, false, $maintenant);

        return [
            'indicateurs' => [
                'ca_12m' => [
                    'ht' => $this->montant($courant / 100),
                    'precedent_ht' => $this->montant($precedent / 100),
                    'evolution_pct' => $precedent !== 0 ? round(($courant - $precedent) / abs($precedent) * 100, 1) : null,
                    'du' => $du->toDateString(),
                    'au' => $auCompare->toDateString(),
                ],
                // Coût et marge découlent des pièces d'achat : droit achats.
                ...($voitCouts ? ['marge_12m' => $marge] : []),
                'en_retard' => [
                    'montant' => $retard['reste'],
                    'nb_factures' => $retard['count'],
                    'plus_ancienne_jours' => $retard['plus_ancienne'] !== null
                        ? (int) CarbonImmutable::parse($retard['plus_ancienne'])->diffInDays($maintenant->startOfDay())
                        : null,
                ],
                'delai_paiement' => $this->delaiPaiement($tiers, $maintenant) + [
                    'conditions_jours' => $tiers->delai_paiement_jours !== null ? (int) $tiers->delai_paiement_jours : null,
                ],
                'derniere_commande' => $this->derniereCommande($tiers),
                'pieces_annee' => DocumentVente::query()
                    ->where('tiers_id', $tiers->id)
                    ->where('statut', '!=', DocumentVente::STATUT_BROUILLON)
                    ->whereBetween('date_document', [$maintenant->startOfYear()->toDateString(), $maintenant->endOfYear()->toDateString()])
                    ->count(),
            ],
            'serie_12m' => array_values(array_map(fn ($m) => [
                'mois' => $m['mois'],
                'ca_ht' => $this->montant($m['ca_ht'] / 100),
                'encaisse' => $this->montant($m['encaisse'] / 100),
            ], $serie)),
            'pieces_ouvertes' => [
                'factures_en_retard' => $retard,
                'factures_a_encaisser' => $aEncaisser,
                'commandes_a_livrer' => $this->commandesALivrer($tiers),
                'devis_envoyes' => $this->devisEnvoyes($tiers),
            ],
            'top_articles' => $this->topArticles($lignes, $couts, $voitCouts),
        ];
    }

    /**
     * Lignes de factures et d'avoirs émis sur la période, agrégées par article
     * et par type. La jointure ne sert qu'à LIRE le type et la date de la
     * pièce : le filtre d'entreprise passe par `whereHas`, sur le modèle.
     */
    private function lignesVendues(Tiers $tiers, CarbonImmutable $du, CarbonImmutable $au): Collection
    {
        return DocumentVenteLigne::query()
            ->join('documents_vente as dv', 'dv.id', '=', 'document_vente_lignes.document_vente_id')
            ->whereHas('document', fn ($q) => $q
                ->where('tiers_id', $tiers->id)
                ->whereIn('type', [DocumentVente::TYPE_FACTURE, DocumentVente::TYPE_AVOIR])
                ->whereIn('statut', self::STATUTS_EMIS)
                ->whereBetween('date_document', [$du->toDateString(), $au->toDateString()]))
            ->toBase()
            ->selectRaw('document_vente_lignes.produit_id, dv.type, SUM(document_vente_lignes.quantite) AS quantite, SUM(document_vente_lignes.montant_ht) AS montant_ht, MAX(dv.date_document) AS dernier')
            ->groupBy('document_vente_lignes.produit_id', 'dv.type')
            ->get();
    }

    /** @return list<array<string, mixed>> */
    private function topArticles(Collection $lignes, array $couts, bool $voitCouts): array
    {
        $parProduit = [];
        foreach ($lignes as $l) {
            if ($l->produit_id === null) {
                continue;
            }
            $id = (int) $l->produit_id;
            $s = $this->signe($l->type);
            $parProduit[$id] ??= ['quantite' => 0.0, 'ht' => 0, 'dernier' => null];
            $parProduit[$id]['quantite'] += (float) $l->quantite * $s;
            $parProduit[$id]['ht'] += (int) round((float) $l->montant_ht * 100) * $s;
            if ($l->type === DocumentVente::TYPE_FACTURE) {
                $parProduit[$id]['dernier'] = max($parProduit[$id]['dernier'] ?? '', substr((string) $l->dernier, 0, 10));
            }
        }

        uasort($parProduit, fn ($a, $b) => $b['ht'] <=> $a['ht']);
        $parProduit = array_slice($parProduit, 0, self::LIMITE_LISTE, true);

        return $this->avecProduits($parProduit, fn (array $a, int $id) => [
            'quantite' => number_format($a['quantite'], 3, '.', ''),
            'ca_ht' => $this->montant($a['ht'] / 100),
            'dernier_achat' => $a['dernier'] ?: null,
            ...($voitCouts ? ['cout_unitaire' => isset($couts[$id]['cout']) ? number_format($couts[$id]['cout'], 2, '.', '') : null] : []),
        ]);
    }

    /**
     * Factures dues : échues (`retard`) ou pas encore. « Due » au sens de
     * FacturesDues : ni couverte par un effet actif, ni éteinte par un avoir,
     * reste = TTC − acomptes − crédit d'avoir — la définition des relances,
     * pour que « en retard » ne dépasse jamais ce que le client doit vraiment.
     * Une requête, quel que soit le nombre de factures.
     *
     * @return array{count: int, montant_ttc: string, reste: string, plus_ancienne: ?string, liste: list<array<string, mixed>>}
     */
    private function factures(Tiers $tiers, bool $echues, CarbonImmutable $maintenant): array
    {
        $aujourdhui = $maintenant->toDateString();
        $dues = $this->facturesDues->lignes(
            fn ($q) => $q
                ->where('tiers_id', $tiers->id)
                ->when($echues, fn ($w) => $w->whereNotNull('date_echeance')->whereDate('date_echeance', '<', $aujourdhui))
                ->when(! $echues, fn ($w) => $w->where(fn ($x) => $x->whereNull('date_echeance')->orWhereDate('date_echeance', '>=', $aujourdhui))),
            $echues ? [['date_echeance', 'asc'], ['id', 'asc']] : [['date_document', 'asc'], ['id', 'asc']],
        );

        return [
            'count' => $dues->count(),
            'montant_ttc' => $this->montant($dues->sum('total_ttc')),
            'reste' => $this->montant($dues->sum('reste')),
            'plus_ancienne' => $echues ? $dues->pluck('date_echeance')->filter()->min() : null,
            'liste' => $dues->take(self::LIMITE_LISTE)->map(fn ($f) => [
                'id' => $f->id,
                'code' => $f->code,
                'date_document' => $f->date_document,
                'date_echeance' => $f->date_echeance,
                'total_ttc' => number_format($f->total_ttc, 2, '.', ''),
                'reste' => $this->montant($f->reste),
                'jours_retard' => $echues && $f->date_echeance !== null
                    ? (int) CarbonImmutable::parse($f->date_echeance)->diffInDays($maintenant->startOfDay())
                    : null,
            ])->values()->all(),
        ];
    }

    /**
     * Commandes confirmées dont il reste à livrer. Une commande facturée
     * DIRECTEMENT (sans bon de livraison) garde un reliquat en base
     * (`quantite_livree` n'est tenu que par les BL) : elle est exclue, sinon
     * elle resterait « à livrer » pour toujours.
     *
     * @return array{count: int, reliquat_ht: string, liste: list<array<string, mixed>>}
     */
    private function commandesALivrer(Tiers $tiers): array
    {
        $base = DocumentVente::query()
            ->where('tiers_id', $tiers->id)
            ->where('type', DocumentVente::TYPE_COMMANDE)
            ->whereIn('statut', [DocumentVente::STATUT_VALIDE, DocumentVente::STATUT_ACCEPTE])
            ->whereHas('lignes', fn ($q) => $q->whereRaw('quantite - quantite_livree > '.self::EPSILON_SQL))
            ->whereNotIn('id', DocumentVente::query()
                ->select('source_document_id')
                ->where('type', DocumentVente::TYPE_FACTURE)
                ->where('statut', '!=', DocumentVente::STATUT_BROUILLON)
                ->whereNotNull('source_document_id'));

        // Le reliquat HT d'une commande, en sous-requête corrélée : la ligne
        // n'a pas d'entreprise, sa commande (déjà filtrée) en a une.
        $reliquat = fn () => DocumentVenteLigne::query()
            ->selectRaw('COALESCE(SUM((quantite - quantite_livree) * prix_unitaire * (100 - remise_percent) / 100), 0)')
            ->whereColumn('document_vente_id', 'documents_vente.id')
            ->whereRaw('quantite - quantite_livree > '.self::EPSILON_SQL);

        $toutes = (clone $base)->select('documents_vente.id')->addSelect(['reliquat_ht' => $reliquat()])->toBase()->get();

        $liste = (clone $base)
            ->select(['id', 'code', 'statut', 'date_document', 'total_ttc'])
            ->addSelect(['reliquat_ht' => $reliquat()])
            ->orderBy('date_document')
            ->orderBy('id')
            ->limit(self::LIMITE_LISTE)
            ->get();

        return [
            'count' => $toutes->count(),
            'reliquat_ht' => $this->montant($toutes->sum(fn ($c) => (float) $c->reliquat_ht)),
            'liste' => $liste->map(fn (DocumentVente $c) => [
                'id' => $c->id,
                'code' => $c->code,
                'statut' => $c->statut,
                'date_document' => $c->date_document?->format('Y-m-d'),
                'total_ttc' => $c->total_ttc,
                'reliquat_ht' => $this->montant($c->reliquat_ht),
            ])->values()->all(),
        ];
    }

    /** Devis validés, ni acceptés ni refusés : envoyés et en attente de réponse. */
    private function devisEnvoyes(Tiers $tiers): array
    {
        $base = DocumentVente::query()
            ->where('tiers_id', $tiers->id)
            ->where('type', DocumentVente::TYPE_DEVIS)
            ->where('statut', DocumentVente::STATUT_VALIDE);

        $agg = (clone $base)->selectRaw('COUNT(*) AS nb, COALESCE(SUM(total_ttc), 0) AS ttc')->toBase()->first();

        return [
            'count' => (int) $agg->nb,
            'montant_ttc' => $this->montant($agg->ttc),
            'liste' => $base->orderByDesc('date_document')->orderByDesc('id')->limit(self::LIMITE_LISTE)
                ->get(['id', 'code', 'statut', 'date_document', 'date_echeance', 'total_ttc'])
                ->map(fn (DocumentVente $d) => [
                    'id' => $d->id,
                    'code' => $d->code,
                    'date_document' => $d->date_document?->format('Y-m-d'),
                    // Pour un devis, l'échéance est la fin de sa validité.
                    'validite' => $d->date_echeance?->format('Y-m-d'),
                    'total_ttc' => $d->total_ttc,
                ])->values()->all(),
        ];
    }

    /**
     * Délai de paiement RÉEL : pour chaque facture soldée datée des douze
     * derniers mois, les jours entre la facture et son DERNIER règlement ;
     * la moyenne simple. Rien si aucune facture soldée : « non calculable ».
     *
     * @return array{moyen_jours: ?int, nb_factures: int}
     */
    private function delaiPaiement(Tiers $tiers, CarbonImmutable $maintenant): array
    {
        $soldes = Paiement::query()
            ->join('documents_vente as dv', 'dv.id', '=', 'paiements.document_vente_id')
            ->whereHas('document', fn ($q) => $q
                ->where('tiers_id', $tiers->id)
                ->where('type', DocumentVente::TYPE_FACTURE)
                ->where('statut', DocumentVente::STATUT_PAYE)
                ->where('date_document', '>=', $maintenant->subYear()->toDateString()))
            ->toBase()
            ->selectRaw('paiements.document_vente_id, MIN(dv.date_document) AS facture, MAX(paiements.date_paiement) AS solde')
            ->groupBy('paiements.document_vente_id')
            ->get();

        if ($soldes->isEmpty()) {
            return ['moyen_jours' => null, 'nb_factures' => 0];
        }

        $jours = $soldes->map(fn ($s) => max(0, (int) CarbonImmutable::parse(substr((string) $s->facture, 0, 10))
            ->diffInDays(CarbonImmutable::parse(substr((string) $s->solde, 0, 10)), false)));

        return ['moyen_jours' => (int) round($jours->avg()), 'nb_factures' => $soldes->count()];
    }

    /** @return array<string, mixed>|null */
    private function derniereCommande(Tiers $tiers): ?array
    {
        $c = DocumentVente::query()
            ->where('tiers_id', $tiers->id)
            ->where('type', DocumentVente::TYPE_COMMANDE)
            ->where('statut', '!=', DocumentVente::STATUT_BROUILLON)
            ->orderByDesc('date_document')
            ->orderByDesc('id')
            ->first(['id', 'code', 'date_document', 'total_ttc']);

        return $c === null ? null : [
            'id' => $c->id,
            'code' => $c->code,
            'date_document' => $c->date_document?->format('Y-m-d'),
            'total_ttc' => $c->total_ttc,
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Côté fournisseur (droit achats) */
    /* ------------------------------------------------------------------ */

    /** @return array<string, mixed> */
    private function fournisseur(Tiers $tiers, CarbonImmutable $maintenant): array
    {
        [$du, $au] = VueEnsembleService::bornes('12m', $maintenant);
        [$auCompare, $duPrec, $auPrec] = $this->comparaison($du, $maintenant);

        $jours = DocumentAchat::query()
            ->where('tiers_id', $tiers->id)
            ->where('type', DocumentAchat::TYPE_FACTURE)
            ->whereIn('statut', self::STATUTS_ACHAT_EMIS)
            ->whereBetween('date_document', [$duPrec->toDateString(), $au->toDateString()])
            ->toBase()
            ->selectRaw('date_document, SUM(total_ht) AS total')
            ->groupBy('date_document')
            ->get();

        $serie = $this->moisVides($du, $au, ['achats_ht' => 0, 'paye' => 0]);
        $courant = 0;
        $precedent = 0;
        foreach ($jours as $j) {
            $c = (int) round((float) $j->total * 100);
            $jour = substr((string) $j->date_document, 0, 10);
            $mois = substr($jour, 0, 7);
            if (isset($serie[$mois])) {
                $serie[$mois]['achats_ht'] += $c;
            }
            [$courant, $precedent] = $this->ventiler($jour, $c, $courant, $precedent, $du, $auCompare, $duPrec, $auPrec);
        }

        $payes = PaiementFournisseur::query()
            ->whereHas('document', fn ($q) => $q->where('tiers_id', $tiers->id))
            ->whereBetween('date_paiement', [$du->toDateString(), $au->toDateString()])
            ->toBase()
            ->selectRaw('date_paiement, SUM(montant) AS total')
            ->groupBy('date_paiement')
            ->get();
        foreach ($payes as $p) {
            $mois = substr((string) $p->date_paiement, 0, 7);
            if (isset($serie[$mois])) {
                $serie[$mois]['paye'] += (int) round((float) $p->total * 100);
            }
        }

        // Dû au fournisseur : factures émises non soldées, moins leurs acomptes.
        $dues = fn ($q) => $q->where('tiers_id', $tiers->id)
            ->where('type', DocumentAchat::TYPE_FACTURE)
            ->whereIn('statut', [DocumentAchat::STATUT_VALIDE, DocumentAchat::STATUT_RECUE_PARTIELLE, DocumentAchat::STATUT_RECUE]);
        $aggDues = DocumentAchat::query()->tap($dues)->selectRaw('COUNT(*) AS nb, COALESCE(SUM(total_ttc), 0) AS ttc')->toBase()->first();
        $acomptes = (float) PaiementFournisseur::query()->whereHas('document', $dues)->sum('montant');

        $listeDues = DocumentAchat::query()->tap($dues)->withSum('paiements', 'montant')
            ->orderBy('date_echeance')->orderBy('id')->limit(self::LIMITE_LISTE)
            ->get(['id', 'code', 'ref_fournisseur', 'date_document', 'date_echeance', 'total_ttc']);

        $commandes = DocumentAchat::query()
            ->where('tiers_id', $tiers->id)
            ->where('type', DocumentAchat::TYPE_COMMANDE)
            ->whereIn('statut', [DocumentAchat::STATUT_VALIDE, DocumentAchat::STATUT_RECUE_PARTIELLE])
            ->addSelect(['reste_ht' => DocumentAchatLigne::query()
                ->selectRaw('COALESCE(SUM((quantite - quantite_recue) * prix_unitaire * (100 - remise_percent) / 100), 0)')
                ->whereColumn('document_achat_id', 'documents_achat.id'),
            ])
            ->orderBy('date_document')->orderBy('id')
            ->get(['id', 'code', 'statut', 'date_document', 'total_ttc']);

        $lignes = DocumentAchatLigne::query()
            ->join('documents_achat as da', 'da.id', '=', 'document_achat_lignes.document_achat_id')
            ->whereNotNull('document_achat_lignes.produit_id')
            ->whereHas('document', fn ($q) => $q
                ->where('tiers_id', $tiers->id)
                ->where('type', DocumentAchat::TYPE_FACTURE)
                ->whereIn('statut', self::STATUTS_ACHAT_EMIS)
                ->whereBetween('date_document', [$du->toDateString(), $au->toDateString()]))
            ->toBase()
            ->selectRaw('document_achat_lignes.produit_id, SUM(document_achat_lignes.quantite) AS quantite, SUM(document_achat_lignes.montant_ht) AS montant_ht, MAX(da.date_document) AS dernier')
            ->groupBy('document_achat_lignes.produit_id')
            ->orderByDesc('montant_ht')
            ->limit(self::LIMITE_LISTE)
            ->get();

        $top = [];
        foreach ($lignes as $l) {
            $top[(int) $l->produit_id] = $l;
        }

        return [
            'indicateurs' => [
                'du_fournisseur' => $this->montant(max(0.0, (float) $aggDues->ttc - $acomptes)),
                'factures_a_payer' => (int) $aggDues->nb,
                'achats_12m' => [
                    'ht' => $this->montant($courant / 100),
                    'precedent_ht' => $this->montant($precedent / 100),
                    'evolution_pct' => $precedent !== 0 ? round(($courant - $precedent) / abs($precedent) * 100, 1) : null,
                    'du' => $du->toDateString(),
                    'au' => $auCompare->toDateString(),
                ],
            ],
            'serie_12m' => array_values(array_map(fn ($m) => [
                'mois' => $m['mois'],
                'achats_ht' => $this->montant($m['achats_ht'] / 100),
                'paye' => $this->montant($m['paye'] / 100),
            ], $serie)),
            'pieces_ouvertes' => [
                'factures_a_payer' => $listeDues->map(fn (DocumentAchat $f) => [
                    'id' => $f->id,
                    'code' => $f->code,
                    'ref_fournisseur' => $f->ref_fournisseur,
                    'date_document' => $f->date_document?->format('Y-m-d'),
                    'date_echeance' => $f->date_echeance?->format('Y-m-d'),
                    'total_ttc' => $f->total_ttc,
                    'reste' => $this->montant(max(0.0, (float) $f->total_ttc - (float) $f->paiements_sum_montant)),
                ])->values()->all(),
                'commandes_a_recevoir' => [
                    'count' => $commandes->count(),
                    'reste_ht' => $this->montant($commandes->sum(fn ($c) => (float) $c->reste_ht)),
                    'liste' => $commandes->take(self::LIMITE_LISTE)->map(fn (DocumentAchat $c) => [
                        'id' => $c->id,
                        'code' => $c->code,
                        'statut' => $c->statut,
                        'date_document' => $c->date_document?->format('Y-m-d'),
                        'total_ttc' => $c->total_ttc,
                        'reste_ht' => $this->montant($c->reste_ht),
                    ])->values()->all(),
                ],
            ],
            'top_articles' => $this->avecProduits($top, fn ($l) => [
                'quantite' => number_format((float) $l->quantite, 3, '.', ''),
                'montant_ht' => $this->montant($l->montant_ht),
                'prix_moyen' => (float) $l->quantite > 0 ? number_format((float) $l->montant_ht / (float) $l->quantite, 2, '.', '') : null,
                'dernier_achat' => $this->jour($l->dernier),
            ]),
        ];
    }

    /* ------------------------------------------------------------------ */
    /* CRM et activité */
    /* ------------------------------------------------------------------ */

    /** @return list<array<string, mixed>> */
    private function opportunites(Tiers $tiers): array
    {
        return Opportunite::query()
            ->where('tiers_id', $tiers->id)
            ->where('statut', Opportunite::STATUT_OUVERTE)
            ->orderBy('date_cloture_prevue')
            ->orderBy('id')
            ->limit(self::LIMITE_LISTE)
            ->get(['id', 'code', 'titre', 'montant_estime', 'probabilite', 'etape', 'date_cloture_prevue'])
            ->map(fn (Opportunite $o) => [
                'id' => $o->id,
                'code' => $o->code,
                'titre' => $o->titre,
                'montant_estime' => $o->montant_estime,
                'probabilite' => $o->probabilite,
                'etape' => $o->etape,
                'date_cloture_prevue' => $o->date_cloture_prevue?->format('Y-m-d'),
            ])->values()->all();
    }

    /**
     * La chronologie récente du tiers, toutes sources fusionnées et triées :
     * règlements, envois WhatsApp, relances, notes, activités CRM, pièces
     * créées / validées et les étapes du journal (acceptée, convertie,
     * livrée, payée…). Chaque source n'entre que sous son droit.
     *
     * @return list<array<string, mixed>>
     */
    private function activite(Tiers $tiers, array $capacites, bool $estFournisseur): array
    {
        $n = self::LIMITE_ACTIVITE;
        $evts = [];
        $piece = fn ($d) => $d === null ? null : ['famille' => $d instanceof DocumentAchat ? 'achat' : 'vente', 'id' => $d->id, 'type' => $d->type, 'code' => $d->code];

        // Les notes de l'équipe se lisent avec les tiers (CommentairesController).
        foreach (Commentaire::query()->where('tiers_id', $tiers->id)->latest('id')->limit($n)->get(['id', 'user_id', 'auteur_nom', 'contenu', 'created_at']) as $c) {
            $evts[] = $this->evt('note', $c->created_at, $c->user_id, $c->auteur_nom, null, ['commentaire_id' => $c->id, 'extrait' => mb_strimwidth((string) $c->contenu, 0, 140, '…')]);
        }

        if ($capacites['ventes']) {
            $docs = DocumentVente::query()->where('tiers_id', $tiers->id);

            foreach ((clone $docs)->latest('created_at')->latest('id')->limit($n)->get(['id', 'type', 'code', 'created_at']) as $d) {
                $evts[] = $this->evt('piece_creee', $d->created_at, null, null, $piece($d), []);
            }
            foreach ((clone $docs)->whereNotNull('validated_at')->latest('validated_at')->latest('id')->limit($n)->get(['id', 'type', 'code', 'validated_at', 'total_ttc']) as $d) {
                $evts[] = $this->evt('piece_validee', $d->validated_at, null, null, $piece($d), ['total_ttc' => $d->total_ttc]);
            }

            $paiements = Paiement::query()
                ->whereHas('document', fn ($q) => $q->where('tiers_id', $tiers->id))
                ->with('document:id,type,code')
                ->latest('id')->limit($n)
                ->get(['id', 'document_vente_id', 'montant', 'mode', 'date_paiement', 'created_at']);
            foreach ($paiements as $p) {
                // Un paiement sur un AVOIR est un remboursement au client :
                // l'argent sort, il ne rentre pas.
                $type = $p->document?->type === DocumentVente::TYPE_AVOIR ? 'remboursement' : 'reglement';
                $evts[] = $this->evt($type, $p->created_at, null, null, $piece($p->document), [
                    'montant' => number_format((float) $p->montant, 2, '.', ''), 'mode' => $p->mode, 'date_paiement' => $this->jour($p->date_paiement),
                ]);
            }

            $envois = Communication::query()->where('tiers_id', $tiers->id)
                ->with('document:id,type,code')
                ->latest('id')->limit($n)
                ->get(['id', 'type', 'document_vente_id', 'relance_id', 'user_id', 'auteur_nom', 'niveau', 'created_at']);
            foreach ($envois as $c) {
                // Une relance envoyée par WhatsApp est UN geste : la relance
                // le dit (canal whatsapp), l'envoi n'est pas répété — sauf à
                // qui ne voit pas les relances.
                if ($c->relance_id !== null && $capacites['relances']) {
                    continue;
                }
                $evts[] = $this->evt('envoi_whatsapp', $c->created_at, $c->user_id, $c->auteur_nom, $piece($c->document), ['type' => $c->type, 'niveau' => $c->niveau]);
            }

            // Les étapes du journal que les colonnes de la pièce ne disent pas.
            $journal = EntreeJournal::query()
                ->where('document_type', EntreeJournal::VENTE)
                ->whereIn('document_id', DocumentVente::query()->select('id')->where('tiers_id', $tiers->id))
                ->whereIn('action', [JournalActivite::ACCEPTE, JournalActivite::REFUSE, JournalActivite::CONVERTI, JournalActivite::LIVRE, JournalActivite::PAYE])
                ->latest('id')->limit($n)
                ->get();
            $codes = DocumentVente::query()->whereIn('id', $journal->pluck('document_id')->unique())->get(['id', 'type', 'code'])->keyBy('id');
            foreach ($journal as $e) {
                $evts[] = $this->evt('etape_'.$e->action, $e->created_at, $e->user_id, $e->auteur_nom, $piece($codes[$e->document_id] ?? null), $e->detail ?? []);
            }
        }

        if ($capacites['relances']) {
            $relances = Relance::query()
                ->whereHas('document', fn ($q) => $q->where('tiers_id', $tiers->id))
                ->with('document:id,type,code')
                ->latest('id')->limit($n)
                ->get(['id', 'document_vente_id', 'user_id', 'niveau', 'canal', 'created_at']);
            foreach ($relances as $r) {
                $evts[] = $this->evt('relance', $r->created_at, $r->user_id, null, $piece($r->document), ['niveau' => (int) $r->niveau, 'canal' => $r->canal]);
            }
        }

        if ($capacites['crm']) {
            foreach (Activite::query()->where('tiers_id', $tiers->id)->latest('id')->limit($n)->get(['id', 'type', 'sujet', 'user_id', 'fait', 'fait_at', 'created_at']) as $a) {
                $evts[] = $this->evt('crm_'.$a->type, $a->fait_at ?? $a->created_at, $a->user_id, null, null, ['activite_id' => $a->id, 'sujet' => $a->sujet, 'fait' => (bool) $a->fait]);
            }
        }

        if ($capacites['achats'] && $estFournisseur) {
            $achats = DocumentAchat::query()->where('tiers_id', $tiers->id);
            foreach ((clone $achats)->latest('created_at')->latest('id')->limit($n)->get(['id', 'type', 'code', 'created_at']) as $d) {
                $evts[] = $this->evt('piece_creee', $d->created_at, null, null, $piece($d), []);
            }
            foreach ((clone $achats)->whereNotNull('validated_at')->latest('validated_at')->latest('id')->limit($n)->get(['id', 'type', 'code', 'validated_at', 'total_ttc']) as $d) {
                $evts[] = $this->evt('piece_validee', $d->validated_at, null, null, $piece($d), ['total_ttc' => $d->total_ttc]);
            }
            $paiements = PaiementFournisseur::query()
                ->whereHas('document', fn ($q) => $q->where('tiers_id', $tiers->id))
                ->with('document:id,type,code')
                ->latest('id')->limit($n)
                ->get(['id', 'document_achat_id', 'montant', 'mode', 'date_paiement', 'created_at']);
            foreach ($paiements as $p) {
                $evts[] = $this->evt('reglement_fournisseur', $p->created_at, null, null, $piece($p->document), [
                    'montant' => number_format((float) $p->montant, 2, '.', ''), 'mode' => $p->mode, 'date_paiement' => $this->jour($p->date_paiement),
                ]);
            }
        }

        // Transformer un devis en commande, c'est la création de la commande :
        // « Transformation » n'est pas répété quand la pièce créée est déjà là.
        $creees = [];
        foreach ($evts as $e) {
            if ($e['type'] === 'piece_creee' && $e['piece'] !== null) {
                $creees[$e['piece']['famille'].':'.$e['piece']['id']] = true;
            }
        }
        $evts = array_values(array_filter($evts, fn ($e) => $e['type'] !== 'etape_'.JournalActivite::CONVERTI
            || ! isset(((array) $e['detail'])['vers']['id'], $creees['vente:'.((array) $e['detail'])['vers']['id']])));

        usort($evts, fn ($a, $b) => ($b['date'] ?? '') <=> ($a['date'] ?? ''));
        $evts = array_slice($evts, 0, $n);

        // Les noms des membres en une requête, bornée à l'entreprise du tiers.
        $ids = array_values(array_unique(array_filter(array_column($evts, 'user_id'))));
        $noms = $ids === [] ? collect() : User::query()->where('tenant_id', $tiers->tenant_id)->whereIn('id', $ids)->pluck('name', 'id');

        return array_map(function (array $e) use ($noms) {
            $nom = $e['user_id'] !== null ? ($noms[$e['user_id']] ?? $e['auteur_nom']) : $e['auteur_nom'];
            $e['utilisateur'] = $nom === null && $e['user_id'] === null ? null : ['id' => $e['user_id'], 'name' => $nom];
            unset($e['user_id'], $e['auteur_nom']);

            return $e;
        }, $evts);
    }

    /** @return array<string, mixed> */
    private function evt(string $type, mixed $date, ?int $userId, ?string $nom, ?array $piece, array $detail): array
    {
        return [
            'type' => $type,
            'date' => $date !== null ? CarbonImmutable::parse($date)->toIso8601String() : null,
            'piece' => $piece,
            'detail' => $detail === [] ? (object) [] : $detail,
            'user_id' => $userId,
            'auteur_nom' => $nom,
        ];
    }

    /* ------------------------------------------------------------------ */

    /**
     * Les fiches articles d'une liste agrégée, en UNE requête.
     *
     * @param  array<int, mixed>  $parProduit  indexé par produit
     * @return list<array<string, mixed>>
     */
    private function avecProduits(array $parProduit, callable $champs): array
    {
        if ($parProduit === []) {
            return [];
        }

        $produits = Produit::withTrashed()->whereIn('id', array_keys($parProduit))
            ->get(['id', 'tenant_id', 'code', 'name', 'unit', 'image_chemin', 'image_maj_at'])
            ->keyBy('id');

        $sortie = [];
        foreach ($parProduit as $id => $valeur) {
            $p = $produits[$id] ?? null;
            $sortie[] = [
                'produit_id' => $id,
                'code' => $p?->code,
                'name' => $p?->name,
                'unit' => $p?->unit,
                'image_mini_url' => $p !== null ? ImageProduitService::liens($p)['image_mini_url'] : null,
            ] + $champs($valeur, $id);
        }

        return $sortie;
    }

    /**
     * Les bornes de COMPARAISON d'un cumul de douze mois : la période en cours
     * s'arrête aujourd'hui, et N-1 couvre la même durée un an plus tôt — jamais
     * onze mois et demi face à douze pleins.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: CarbonImmutable} [fin courante, début N-1, fin N-1]
     */
    private function comparaison(CarbonImmutable $du, CarbonImmutable $maintenant): array
    {
        $au = $maintenant->startOfDay();

        return [$au, $du->subYearNoOverflow(), $au->subYearNoOverflow()];
    }

    /** @return array{0: int, 1: int} */
    private function ventiler(string $jour, int $centimes, int $courant, int $precedent, CarbonImmutable $du, CarbonImmutable $au, CarbonImmutable $duPrec, CarbonImmutable $auPrec): array
    {
        if ($jour >= $du->toDateString() && $jour <= $au->toDateString()) {
            $courant += $centimes;
        } elseif ($jour >= $duPrec->toDateString() && $jour <= $auPrec->toDateString()) {
            $precedent += $centimes;
        }

        return [$courant, $precedent];
    }

    /** @return array<string, array<string, mixed>> */
    private function moisVides(CarbonImmutable $du, CarbonImmutable $au, array $valeurs): array
    {
        $serie = [];
        for ($m = $du; $m->lessThanOrEqualTo($au); $m = $m->addMonthNoOverflow()) {
            $serie[$m->format('Y-m')] = ['mois' => $m->format('Y-m')] + $valeurs;
        }

        return $serie;
    }

    private function signe(string $type): int
    {
        return $type === DocumentVente::TYPE_AVOIR ? -1 : 1;
    }

    private function jour(mixed $date): ?string
    {
        return $date === null || $date === '' ? null : substr((string) $date, 0, 10);
    }

    private function montant(float|int|string|null $valeur): string
    {
        return number_format(round((float) $valeur, 2) + 0.0, 2, '.', '');
    }
}
