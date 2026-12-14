<?php

namespace App\Modules\Tiers\Http\Controllers;

use App\Core\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Modules\Achats\Models\DocumentAchat;
use App\Modules\Achats\Models\DocumentAchatLigne;
use App\Modules\Catalogue\Models\CategorieTarifaire;
use App\Modules\Catalogue\Models\Produit;
use App\Modules\Catalogue\Services\ImageProduitService;
use App\Modules\Compta\Models\EcritureLigne;
use App\Modules\Compta\Services\SoldeOuvertureService;
use App\Modules\Effets\Models\Effet;
use App\Modules\Tiers\Http\Requests\StoreTiersRequest;
use App\Modules\Tiers\Http\Requests\UpdateTiersRequest;
use App\Modules\Tiers\Http\Resources\TiersResource;
use App\Modules\Tiers\Models\Tiers;
use App\Modules\Tiers\Services\EncoursService;
use App\Modules\Tiers\Services\ExportTiersService;
use App\Modules\Tiers\Services\ReleveService;
use App\Modules\Tiers\Services\TiersService;
use App\Modules\Tiers\Services\Vue360TiersService;
use App\Modules\Tiers\Services\VueEnsembleService;
use App\Modules\Tresorerie\Models\ChargeRecurrente;
use App\Modules\Ventes\Models\DocumentVente;
use App\Modules\Ventes\Models\DocumentVenteLigne;
use App\Modules\Ventes\Models\Paiement;
use App\Modules\Ventes\Services\FacturesDues;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TiersController extends Controller
{
    public function __construct(private TiersService $service) {}

    /**
     * Plafond de `per_page`. La caisse lit l'annuaire client par pages de 500
     * (mises en cache une à une pour le hors-ligne) : c'est le plus gros
     * consommateur légitime. Au-delà, une seule requête pouvait demander les
     * dix mille tiers d'un gros grossiste — et, avec `avec_solde`, l'agrégat
     * du grand livre client pour chacun d'eux.
     */
    private const PAR_PAGE_MAX = 500;

    public function index(Request $request, EncoursService $encours): AnonymousResourceCollection
    {
        $tiers = $this->requeteListe($request)->paginate($this->parPage($request));

        if ($request->boolean('avec_solde')) {
            $this->joindreSoldes($tiers->getCollection(), $encours);
        }

        return TiersResource::collection($tiers);
    }

    /**
     * Les tiers que montre la liste, filtrés et triés comme elle — partagé
     * avec l'export, qui doit sortir EXACTEMENT ce que l'écran énumère.
     *
     * @return Builder<Tiers>
     */
    private function requeteListe(Request $request): Builder
    {
        return Tiers::query()
            ->when($request->string('search')->isNotEmpty(), function ($query) use ($request) {
                // whereLike : `LIKE` est sensible à la casse sur PostgreSQL et
                // insensible sur SQLite — voir ProduitsController pour le détail.
                $search = '%'.$request->string('search').'%';
                $query->where(fn ($q) => $q
                    ->whereLike('name', $search)
                    ->orWhereLike('code', $search)
                    ->orWhereLike('ice', $search));
            })
            // Un prospect reste un client potentiel (is_client=true) : le filtre
            // « client » ne montre que les clients déjà convertis.
            ->when($request->string('type')->toString() === 'client',
                fn ($q) => $q->where('is_client', true)->where('is_prospect', false))
            ->when($request->string('type')->toString() === 'prospect', fn ($q) => $q->where('is_prospect', true))
            ->when($request->string('type')->toString() === 'fournisseur', fn ($q) => $q->where('is_supplier', true))
            // Le CÔTÉ d'une pièce : une vente ne part que vers un tiers qui
            // achète (client, « les deux », prospect — un prospect est un
            // client potentiel, is_client=true) ; un achat ne vient que d'un
            // fournisseur (ou « les deux »). Filtré ICI et non à l'écran : un
            // fournisseur pur proposé sur un devis (« DECATHLON MAROC FR-… »)
            // finissait client d'une facture.
            // Un prospect n'est pas toujours marqué client (une piste du CRM ne
            // l'est pas) : sans lui, impossible de lui faire son premier devis.
            ->when($request->string('pour')->toString() === 'vente', fn ($q) => $q->where(
                fn ($q) => $q->where('is_client', true)->orWhere('is_prospect', true)))
            ->when($request->string('pour')->toString() === 'achat', fn ($q) => $q->where('is_supplier', true))
            ->when($request->string('lead_source')->isNotEmpty(),
                fn ($q) => $q->where('lead_source', $request->string('lead_source')->toString()))
            // `actif` absent ou vide : tous. Un tiers désactivé garde son
            // historique et ses impayés — le cacher par défaut ferait oublier
            // qu'un ancien client doit encore de l'argent.
            ->when($request->filled('actif'), fn ($q) => $q->where('is_active', $request->boolean('actif')))
            // Classement par PERTINENCE, demandé par les sélecteurs : le code
            // ou l'ICE exacts d'abord, puis les noms qui COMMENCENT par le
            // texte, puis ceux qui le contiennent. Sans lui, « aida » rangeait
            // « AIDA SARL » derrière vingt « … Kaida … » alphabétiques. LOWER
            // des deux côtés, calculé par le moteur : la casse et les accents
            // y sont traités pareil pour la colonne et pour le texte.
            ->when(
                $request->string('tri')->toString() === 'pertinence' && $request->string('search')->trim()->isNotEmpty(),
                function ($query) use ($request) {
                    $terme = $request->string('search')->trim()->toString();
                    $query->orderByRaw(
                        'CASE WHEN LOWER(code) = LOWER(?) OR LOWER(ice) = LOWER(?) THEN 0 WHEN LOWER(name) LIKE LOWER(?) THEN 1 ELSE 2 END',
                        [$terme, $terme, $terme.'%'],
                    );
                },
            )
            // Départage des homonymes : l'annuaire client de la caisse se lit
            // page à page, et PostgreSQL ne garantit aucun ordre entre deux noms
            // égaux — un client pouvait tomber entre deux pages, absent hors ligne.
            ->orderBy('name')
            ->orderBy('id');
    }

    /**
     * Actions groupées de la liste : désactiver ou réactiver les tiers cochés.
     *
     * TOUT OU RIEN, DANS UNE TRANSACTION. Un id inconnu de l'entreprise
     * courante — supprimé entre-temps, ou forgé — fait échouer la requête
     * ENTIÈRE (422), rien n'est modifié. L'ignorer aurait affiché « 12 tiers
     * désactivés » quand onze l'étaient, sur une sélection que l'utilisateur
     * croit avoir appliquée telle quelle. Le message est le même pour un id
     * qui n'existe pas et pour celui d'une autre entreprise : la réponse ne
     * dit rien de ce qui existe ailleurs.
     *
     * Un tiers déjà dans l'état demandé n'est pas une erreur : il est compté
     * à part (`inchanges`), l'écran le dit.
     *
     * Le plafond d'ids est celui d'une page de la liste : on agit sur ce
     * qu'on voit, et une requête n'emporte pas tout l'annuaire.
     */
    public function actions(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:'.self::PAR_PAGE_MAX],
            'ids.*' => ['required', 'integer', 'distinct'],
            'action' => ['required', Rule::in(['desactiver', 'reactiver'])],
        ]);

        $ids = array_map('intval', $data['ids']);
        $actif = $data['action'] === 'reactiver';

        return DB::transaction(function () use ($ids, $actif, $data) {
            // Lus SOUS le scope d'entreprise et verrouillés : ce qu'on compte
            // ici est ce qu'on modifiera.
            $etats = Tiers::query()->whereIn('id', $ids)->lockForUpdate()->pluck('is_active', 'id');

            $inconnus = array_diff($ids, $etats->keys()->map(fn ($id) => (int) $id)->all());
            if ($inconnus !== []) {
                throw ValidationException::withMessages([
                    'ids' => __("Tiers introuvables dans la sélection (:n) : supprimés entre-temps, ou d'une autre entreprise. Rien n'a été modifié.", [
                        'n' => count($inconnus),
                    ]),
                ]);
            }

            $aChanger = $etats->filter(fn ($etat) => (bool) $etat !== $actif)->keys()->all();
            if ($aChanger !== []) {
                Tiers::query()->whereIn('id', $aChanger)->update(['is_active' => $actif]);
            }

            return response()->json(['data' => [
                'action' => $data['action'],
                'modifies' => count($aChanger),
                'inchanges' => count($ids) - count($aChanger),
            ]]);
        });
    }

    /**
     * L'annuaire en CSV : les tiers COCHÉS (`ids[]`), sinon tous ceux que la
     * liste montre avec les mêmes filtres (recherche, type, origine, actif).
     *
     * Avec `ids[]`, les filtres sont IGNORÉS : on exporte ce qu'on a coché,
     * et l'écran vide la sélection à chaque changement de filtre — les deux ne
     * peuvent pas diverger. Un id hors de l'entreprise courante disparaît
     * simplement sous le scope : c'est une lecture, il n'y a rien à refuser
     * qu'on puisse dire sans révéler ce qui existe ailleurs, et un tiers
     * supprimé par un collègue entre-temps ne doit pas faire échouer l'export
     * des autres.
     *
     * Le solde est celui de la liste (EncoursService::soldesAffiches), lu par
     * quiconque lit les tiers — la liste le montre déjà au même public.
     */
    public function export(Request $request, ExportTiersService $export): StreamedResponse
    {
        $data = $request->validate([
            'ids' => ['sometimes', 'array', 'min:1', 'max:'.self::PAR_PAGE_MAX],
            'ids.*' => ['required', 'integer'],
        ]);

        $requete = isset($data['ids'])
            ? Tiers::query()->whereIn('id', array_map('intval', $data['ids']))->orderBy('name')->orderBy('id')
            : $this->requeteListe($request);

        // Le corps s'écrit APRÈS la sortie du contrôleur, pendant l'envoi : on
        // y repose l'entreprise de la requête au lieu de compter sur un
        // contexte qu'aucun middleware ne garantit encore à ce moment-là.
        $entreprise = app(TenantContext::class)->get();

        return response()->streamDownload(
            function () use ($export, $requete, $entreprise) {
                app(TenantContext::class)->runAs($entreprise, function () use ($export, $requete) {
                    $flux = fopen('php://output', 'w');
                    $export->ecrire($flux, $requete);
                    fclose($flux);
                });
            },
            sprintf('tiers-%s.csv', CarbonImmutable::now()->format('Y-m-d')),
            ['Content-Type' => 'text/csv; charset=UTF-8'],
        );
    }

    /**
     * Taille de page demandée, plafonnée. Une valeur nulle, négative ou non
     * numérique retombe sur 15, le défaut d'Eloquent : Laravel IGNORE une
     * limite négative — `per_page=-1` rendait toute la table, plafond
     * contourné — et un plancher à 1 aurait, lui, servi `per_page=0` ligne à
     * ligne, quinze fois plus de pages qu'avant sans que rien ne le signale.
     */
    private function parPage(Request $request): int
    {
        $demande = $request->integer('per_page', 15);

        return $demande > 0 ? min($demande, self::PAR_PAGE_MAX) : 15;
    }

    /**
     * Pose sur chaque tiers de la page son solde client signé, calculé pour
     * toute la page en UN SEUL agrégat du grand livre — pas un par ligne. La
     * règle (quels tiers, et quand `null`) est dans
     * EncoursService::soldesAffiches, partagée avec l'export CSV.
     *
     * @param  Collection<int, Tiers>  $page
     */
    private function joindreSoldes(Collection $page, EncoursService $encours): void
    {
        $soldes = $encours->soldesAffiches($page);

        foreach ($page as $tiers) {
            $solde = $soldes[$tiers->id];

            // Attribut calculé, comme un `withSum` : jamais sauvegardé (la page
            // n'est pas réécrite), il n'existe que pour TiersResource.
            $tiers->setAttribute('solde', $solde !== null ? $this->montant($solde) : null);
        }
    }

    public function store(StoreTiersRequest $request): TiersResource
    {
        return new TiersResource($this->service->create($request->validated()));
    }

    public function show(Tiers $tiers): TiersResource
    {
        return new TiersResource($tiers);
    }

    public function update(UpdateTiersRequest $request, Tiers $tiers): TiersResource
    {
        return new TiersResource($this->service->update($tiers, $request->validated()));
    }

    /** Encours et plafond de crédit d'un client (contrôle avant vente à crédit). */
    /**
     * La synthèse chiffrée d'un tiers : ce qu'on veut savoir avant d'ouvrir
     * quoi que ce soit.
     *
     * Des COMPTES, pas des listes. Les onglets de la fiche vont chercher leurs
     * pièces eux-mêmes, paginées, quand on les ouvre : charger ici les quatre
     * cents factures d'un gros client pour n'en afficher que le nombre serait
     * payer la page entière pour un chiffre.
     *
     * UNE garde (`tiers`), des montants filtrés BLOC PAR BLOC, comme la vue
     * d'ensemble : ce que le tiers nous rapporte (`ca_ttc`, `ca_12_mois`) est
     * OMIS sans le droit ventes, ce qu'on lui achète (`achats_ttc`) sans le
     * droit achats. Le caissier lit les tiers pour encaisser, pas pour voir
     * le chiffre d'affaires : l'écran le lui cachait, la réponse le lui
     * donnait. Les COMPTES de pièces restent (ils nomment des onglets que
     * l'écran filtre lui-même), et l'impayé aussi : ce que doit un client, la
     * caisse le dit déjà au caissier qui lui vend à crédit.
     */
    public function synthese(Request $request, Tiers $tiers): JsonResponse
    {
        $utilisateur = $request->user();
        // Un seul balayage des documents de vente pour tous les comptes par
        // type — cinq requêtes séparées diraient la même chose cinq fois.
        $parType = DocumentVente::query()
            ->where('tiers_id', $tiers->id)
            ->selectRaw('type, COUNT(*) AS total')
            ->groupBy('type')
            ->pluck('total', 'type');

        $facturesEmises = DocumentVente::query()
            ->where('tiers_id', $tiers->id)
            ->where('type', DocumentVente::TYPE_FACTURE)
            ->whereIn('statut', [DocumentVente::STATUT_VALIDE, DocumentVente::STATUT_PAYE]);

        // « Impayé » = facture émise et non soldée. VenteService bascule la
        // pièce en `paye` dès qu'elle l'est : `valide` SIGNIFIE donc « due »,
        // et il reste à retrancher les acomptes déjà encaissés.
        $duesTtc = (float) (clone $facturesEmises)->where('statut', DocumentVente::STATUT_VALIDE)->sum('total_ttc');
        $acomptes = (float) Paiement::query()
            ->whereHas('document', fn ($q) => $q
                ->where('tiers_id', $tiers->id)
                ->where('type', DocumentVente::TYPE_FACTURE)
                ->where('statut', DocumentVente::STATUT_VALIDE))
            ->sum('montant');

        $data = [
            'ventes' => [
                'devis' => (int) ($parType[DocumentVente::TYPE_DEVIS] ?? 0),
                'commandes' => (int) ($parType[DocumentVente::TYPE_COMMANDE] ?? 0),
                'bons_livraison' => (int) ($parType[DocumentVente::TYPE_BON_LIVRAISON] ?? 0),
                'factures' => (int) ($parType[DocumentVente::TYPE_FACTURE] ?? 0),
                'avoirs' => (int) ($parType[DocumentVente::TYPE_AVOIR] ?? 0),
            ],
            'achats' => (int) DocumentAchat::where('tiers_id', $tiers->id)->count(),
            'contacts' => (int) $tiers->contacts()->count(),
            // Le compteur de l'onglet Commentaires, lu avec les autres : le
            // fil lui-même ne se charge qu'à l'ouverture de l'onglet.
            'commentaires' => (int) $tiers->commentaires()->count(),

            'impaye' => $this->montant(max($duesTtc - $acomptes, 0)),

            'premier_document' => DocumentVente::where('tiers_id', $tiers->id)->min('date_document'),
            'dernier_document' => DocumentVente::where('tiers_id', $tiers->id)->max('date_document'),
        ];

        if ($utilisateur->hasPermission('ventes')) {
            // Les douze mois du graphique « 12 derniers mois », au jour près :
            // du 1er du mois M-11 au dernier jour du mois courant. Un an
            // glissant depuis aujourd'hui, sans borne haute, mettait sur la
            // même fiche deux « 12 mois » qui ne comptaient pas les mêmes
            // factures : celles d'entre J-365 et le 1er du mois M-11, et
            // celles datées d'avance.
            [$du, $au] = VueEnsembleService::bornes('12m', CarbonImmutable::now());

            $data['ca_ttc'] = $this->montant((clone $facturesEmises)->sum('total_ttc'));
            $data['ca_12_mois'] = $this->montant(
                (clone $facturesEmises)
                    ->whereBetween('date_document', [$du->toDateString(), $au->toDateString()])
                    ->sum('total_ttc'),
            );

            // La facture que le bouton « Relancer » de l'en-tête propose :
            // la plus ancienne échue ET réellement due (FacturesDues), lue
            // ici — un champ léger — plutôt que dans la vue 360 entière, qui
            // ne se charge que sur la vue d'ensemble.
            $aujourdhui = CarbonImmutable::now()->toDateString();
            $premiere = app(FacturesDues::class)->lignes(fn ($q) => $q
                ->where('tiers_id', $tiers->id)
                ->whereNotNull('date_echeance')
                ->whereDate('date_echeance', '<', $aujourdhui))->first();
            $data['relance_prioritaire'] = $premiere === null ? null : ['id' => $premiere->id, 'code' => $premiere->code];
        }

        // Le nom de la catégorie tarifaire, pour le badge de l'en-tête.
        $data['categorie_tarifaire'] = $tiers->categorie_tarifaire_id !== null
            ? CategorieTarifaire::query()->whereKey($tiers->categorie_tarifaire_id)->value('name')
            : null;

        if ($utilisateur->hasPermission('achats')) {
            $data['achats_ttc'] = $this->montant(
                DocumentAchat::where('tiers_id', $tiers->id)
                    ->where('type', DocumentAchat::TYPE_FACTURE)
                    ->whereIn('statut', ['valide', 'paye'])
                    ->sum('total_ttc'),
            );
        }

        return response()->json(['data' => $data]);
    }

    /**
     * La fiche « 360 » : indicateurs, série de 12 mois, pièces ouvertes,
     * articles, CRM et activité récente — chaque bloc sous son droit.
     */
    public function vue360(Request $request, Tiers $tiers, Vue360TiersService $service): JsonResponse
    {
        return response()->json($service->pour($tiers, $request->user()));
    }

    /**
     * La vue d'ensemble façon Zoho, en un seul appel : contact principal,
     * accès au portail, conditions de paiement, crédit, compte client et
     * revenus par mois. Compte et crédit n'y figurent que pour un tiers
     * client, les revenus en plus qu'avec le droit `ventes` — voir
     * VueEnsembleService.
     *
     * `periode` hors liste : 422, pas un repli silencieux sur six mois. L'écran
     * ne l'envoie jamais (il valide l'URL avant) ; un appel qui le fait se
     * trompe, et un graphique « 6 derniers mois » sous une demande « 24m »
     * mentirait sans rien dire.
     */
    public function vueEnsemble(Request $request, Tiers $tiers, VueEnsembleService $service): JsonResponse
    {
        $valide = $request->validate([
            'periode' => ['sometimes', 'string', Rule::in(VueEnsembleService::PERIODES)],
            // `revenus=0` : l'écran qui trace déjà le CA ailleurs (fiche 360)
            // ne fait pas calculer une seconde fois une série qu'il n'affiche pas.
            'revenus' => ['sometimes', 'boolean'],
        ]);

        return response()->json($service->pour(
            $tiers,
            $request->user(),
            $valide['periode'] ?? VueEnsembleService::PERIODE_DEFAUT,
            avecRevenus: (bool) ($valide['revenus'] ?? true),
        ));
    }

    /**
     * Relevé de compte d'un tiers, à l'écran (JSON) ou en PDF (`format=pdf`).
     *
     * Période par défaut : du 1er janvier de l'année de « au » à « au », et
     * « au » vaut aujourd'hui — le défaut de Zoho, « cette année ». Les
     * bornes sont INCLUSES. Une borne inversée est refusée (422) plutôt
     * qu'échangée : un relevé « du 31 au 1er » est une faute de saisie.
     *
     * Le compte FOURNISSEUR dit ce qu'on achète au tiers : le droit achats est
     * exigé, comme pour le résumé des achats de la fiche. Le compte client,
     * ce que le client doit, se lit avec les tiers (voir VueEnsembleService).
     */
    public function releve(Request $request, Tiers $tiers, ReleveService $service, SoldeOuvertureService $ouverture): JsonResponse|Response
    {
        $data = $request->validate([
            'du' => ['sometimes', 'date_format:Y-m-d'],
            'au' => ['sometimes', 'date_format:Y-m-d'],
            'compte' => ['sometimes', Rule::in([ReleveService::COMPTE_CLIENT, ReleveService::COMPTE_FOURNISSEUR])],
            'format' => ['sometimes', Rule::in(['json', 'pdf'])],
        ]);

        $au = isset($data['au']) ? CarbonImmutable::createFromFormat('!Y-m-d', $data['au']) : CarbonImmutable::today();
        $du = isset($data['du']) ? CarbonImmutable::createFromFormat('!Y-m-d', $data['du']) : $au->startOfYear();

        if ($du->greaterThan($au)) {
            throw ValidationException::withMessages([
                'du' => __('La date de début doit précéder la date de fin.'),
            ]);
        }

        $compte = $data['compte'] ?? ReleveService::compteParDefaut($tiers);

        if ($compte === ReleveService::COMPTE_FOURNISSEUR) {
            if (! $tiers->is_supplier) {
                throw ValidationException::withMessages([
                    'compte' => __("Ce tiers n'est pas fournisseur."),
                ]);
            }
            abort_unless($request->user()->hasPermission('achats'), 403, __('Votre rôle ne donne pas accès aux achats de ce fournisseur.'));
        }

        $releve = $service->pour($tiers, $compte, $du, $au);

        if (($data['format'] ?? 'json') !== 'pdf') {
            // L'état du solde d'ouverture voyage avec le relevé : l'onglet
            // propose de le saisir quand il manque, sans second appel. Sous la
            // règle de lecture du service : le relevé CLIENT d'un tiers dont
            // l'ouverture est au compte fournisseur ne la sert pas à qui n'a
            // ni achats ni compta. Pas de filtre sur le compte demandé, en
            // revanche : un comptable qui lit le relevé client d'un tiers mixte
            // ouvert côté fournisseur se verrait proposer une seconde saisie,
            // que le service refuserait (une par tiers).
            return response()->json(['data' => [...$releve, 'solde_ouverture' => $ouverture->existantPour($tiers, $request->user())]]);
        }

        if ($releve['trop_de_lignes']) {
            throw ValidationException::withMessages([
                'du' => __('Trop de mouvements sur la période (:n) : réduisez-la pour imprimer le relevé.', ['n' => $releve['nb_lignes']]),
            ]);
        }

        $tiers->loadMissing('tenant');

        return Pdf::loadView('pdf.releve-client', ['tiers' => $tiers, 'releve' => $releve, 'edite' => CarbonImmutable::now()])
            ->download(sprintf('releve-%s-%s-%s.pdf', $tiers->code, $releve['du'], $releve['au']));
    }

    /**
     * Ce que ce tiers achète — ou nous vend, s'il est fournisseur.
     *
     * La question qu'on se pose vraiment devant un client avant de l'appeler :
     * « qu'est-ce qu'il prend d'habitude, combien, et à quel prix la dernière
     * fois ». Elle demandait jusqu'ici de rouvrir ses factures une par une.
     */
    public function produits(Tiers $tiers, Request $request): JsonResponse
    {
        $sens = $request->string('sens')->toString() === 'achats' ? 'achats' : 'ventes';

        // On passe par `whereHas` sur le DOCUMENT et jamais par une jointure à
        // la main : les tables de lignes ne portent ni `tenant_id` ni
        // `deleted_at`, et refaire le filtre d'entreprise à la main est
        // exactement là où une fuite entre entreprises se glisse.
        $lignes = $sens === 'achats'
            ? DocumentAchatLigne::query()->whereHas('document', fn ($q) => $q
                ->where('tiers_id', $tiers->id)
                ->where('type', DocumentAchat::TYPE_FACTURE)
                ->whereIn('statut', ['valide', 'paye']))
            : DocumentVenteLigne::query()->whereHas('document', fn ($q) => $q
                ->where('tiers_id', $tiers->id)
                ->where('type', DocumentVente::TYPE_FACTURE)
                ->whereIn('statut', [DocumentVente::STATUT_VALIDE, DocumentVente::STATUT_PAYE]));

        $agrege = $lignes
            ->whereNotNull('produit_id')
            ->selectRaw('produit_id, SUM(quantite) AS quantite, SUM(montant_ht) AS montant_ht, COUNT(*) AS occurrences')
            ->groupBy('produit_id')
            ->orderByDesc('montant_ht')
            ->limit(100)
            ->get();

        // Les fiches produits en UNE requête, pas une par ligne.
        // Les colonnes de l'image (et l'entreprise, signée dans son lien) en plus.
        $produits = Produit::whereIn('id', $agrege->pluck('produit_id'))
            ->get(['id', 'tenant_id', 'code', 'name', 'unit', 'image_chemin', 'image_maj_at'])
            ->keyBy('id');

        return response()->json(['data' => $agrege->map(fn ($ligne) => [
            'produit_id' => (int) $ligne->produit_id,
            'code' => $produits[$ligne->produit_id]->code ?? null,
            'name' => $produits[$ligne->produit_id]->name ?? null,
            'unit' => $produits[$ligne->produit_id]->unit ?? null,
            'image_mini_url' => isset($produits[$ligne->produit_id])
                ? ImageProduitService::liens($produits[$ligne->produit_id])['image_mini_url']
                : null,
            'quantite' => number_format((float) $ligne->quantite, 3, '.', ''),
            'montant_ht' => $this->montant($ligne->montant_ht),
            'occurrences' => (int) $ligne->occurrences,
        ])->values()]);
    }

    private function montant(float|string|null $valeur): string
    {
        return number_format((float) $valeur, 2, '.', '');
    }

    public function encours(Tiers $tiers, EncoursService $service): JsonResponse
    {
        $controle = $service->verifier($tiers, 0);

        return response()->json(['data' => [
            'tiers_id' => $tiers->id,
            'encours' => number_format($controle['encours'], 2, '.', ''),
            'plafond' => $controle['plafond'] !== null ? number_format($controle['plafond'], 2, '.', '') : null,
            'disponible' => $controle['disponible'] !== null ? number_format($controle['disponible'], 2, '.', '') : null,
        ]]);
    }

    /** Convertit un prospect en client (le tiers garde son code et son historique). */
    public function convertir(Tiers $tiers): TiersResource
    {
        return new TiersResource($this->service->convertirEnClient($tiers));
    }

    /**
     * Supprimer n'est permis qu'à un tiers SANS TRACE. La suppression est
     * douce, mais les relations des pièces ne lisent pas la corbeille : un
     * client effacé avec ses factures faisait tomber leur PDF en erreur 500
     * (`$document->tiers` nul), un avoir tiré de l'une d'elles plantait la
     * comptabilisation, et l'impayé disparaissait de la liste avec lui. Celui
     * qui a des pièces se DÉSACTIVE : il garde son code, ses pièces et ce
     * qu'il doit.
     *
     * Les brouillons supprimés ne comptent pas : personne ne les voit plus,
     * et refuser au nom d'une pièce invisible ne s'expliquerait pas.
     */
    public function destroy(Tiers $tiers): JsonResponse
    {
        if ($this->aDesTraces($tiers)) {
            return response()->json([
                'message' => __('Ce tiers a des pièces ou des écritures : désactivez-le plutôt.'),
            ], 422);
        }

        // Une charge ou une recette récurrente qui le désigne, pas encore
        // payée, ne laisse aucune trace au grand livre ; mais mis à la
        // corbeille, il rendait ses échéances impayables (le paiement relit
        // le tiers hors corbeille) sans que rien ne le dise. Désactivé, il
        // reste payable.
        if (ChargeRecurrente::where('tiers_id', $tiers->id)->exists()) {
            return response()->json([
                'message' => __('Ce tiers est désigné sur une charge ou une recette récurrente de la trésorerie : désactivez-le plutôt.'),
            ], 422);
        }

        $tiers->delete();

        return response()->json(['message' => 'Tiers supprimé.']);
    }

    /**
     * Pièces de vente ou d'achat, effets, lignes d'écriture : tout ce qui
     * pointe vers ce tiers et se casserait sans lui. Les lignes d'écriture
     * n'ont pas d'entreprise à elles : on passe par leur écriture, qui en a
     * une — même règle que partout ailleurs.
     */
    private function aDesTraces(Tiers $tiers): bool
    {
        return DocumentVente::where('tiers_id', $tiers->id)->exists()
            || DocumentAchat::where('tiers_id', $tiers->id)->exists()
            || Effet::where('tiers_id', $tiers->id)->exists()
            || EcritureLigne::where('tiers_id', $tiers->id)->whereHas('ecriture')->exists();
    }
}
