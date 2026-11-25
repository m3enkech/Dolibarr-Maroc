<?php

namespace App\Modules\Tresorerie\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Tresorerie\Http\Requests\StoreOperationDiverseRequest;
use App\Modules\Tresorerie\Http\Requests\StoreRemiseChequesRequest;
use App\Modules\Tresorerie\Http\Requests\StoreVirementRequest;
use App\Modules\Tresorerie\Models\OperationTresorerie;
use App\Modules\Tresorerie\Services\OperationsDiversesService;
use App\Modules\Tresorerie\Services\OperationsTresorerieService;
use App\Modules\Tresorerie\Services\RemisesChequesService;
use App\Modules\Tresorerie\Services\VirementsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Opérations de trésorerie : liste, détail, saisie (dépense, recette,
 * virement, remise de chèques) et annulation. Le contrôleur ne fait que
 * valider la forme et présenter : chaque règle de gestion vit dans un
 * service, que le paiement d'une échéance de charge récurrente appelle aussi.
 *
 * Sous `permission:compta` (posé par le provider) : GET en lecture, le reste
 * en écriture.
 */
class OperationsTresorerieController extends Controller
{
    public function __construct(private OperationsTresorerieService $operations) {}

    public function index(Request $request): JsonResponse
    {
        $filtres = $request->validate([
            'compte_tresorerie_id' => ['nullable', 'integer'],
            'charge_recurrente_id' => ['nullable', 'integer'],
            // Un type, ou plusieurs séparés par des virgules (« depense,recette »).
            'type' => ['nullable', 'string', 'max:60', 'regex:/^(depense|recette|virement|remise|ouverture)(,(depense|recette|virement|remise|ouverture))*$/'],
            'statut' => ['nullable', Rule::in([OperationTresorerie::STATUT_VALIDE, OperationTresorerie::STATUT_ANNULEE])],
            'du' => ['nullable', 'date_format:Y-m-d'],
            'au' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:du'],
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        if (isset($filtres['type'])) {
            $filtres['type'] = explode(',', $filtres['type']);
        }

        $page = $this->operations->liste($filtres, (int) ($filtres['page'] ?? 1), (int) ($filtres['per_page'] ?? 30));

        return response()->json([
            // Avec `annulable`, calculé pour toute la page en quelques requêtes.
            'data' => $this->operations->presenterListe($page->getCollection()),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'from' => $page->firstItem(),
                'to' => $page->lastItem(),
            ],
            // Sur TOUT le filtre (pas seulement la page), opérations annulées exclues.
            'totaux' => $this->operations->totaux($filtres),
        ]);
    }

    public function show(OperationTresorerie $operation): JsonResponse
    {
        return response()->json(['data' => $this->operations->presenter($operation, detail: true)]);
    }

    /** Catégories rapides, avec le compte qu'elles visent dans le plan de l'entreprise. */
    public function categories(Request $request): JsonResponse
    {
        $type = $request->validate([
            'type' => ['nullable', Rule::in([OperationTresorerie::TYPE_DEPENSE, OperationTresorerie::TYPE_RECETTE])],
        ])['type'] ?? null;

        return response()->json(['data' => $this->operations->categories($type)]);
    }

    /** Dépense ou recette. */
    public function store(StoreOperationDiverseRequest $request, OperationsDiversesService $diverses): JsonResponse
    {
        $operation = $diverses->enregistrer($request->validated(), $request->user()->id);

        return response()->json(['data' => $this->operations->presenter($operation->refresh(), detail: true)], 201);
    }

    public function virement(StoreVirementRequest $request, VirementsService $virements): JsonResponse
    {
        $operation = $virements->virer($request->validated(), $request->user()->id);

        return response()->json(['data' => $this->operations->presenter($operation->refresh(), detail: true)], 201);
    }

    /** Chèques reçus qui attendent en 5111, et l'état du transit. */
    public function chequesARemettre(Request $request, RemisesChequesService $remises): JsonResponse
    {
        $au = $request->validate(['au' => ['nullable', 'date_format:Y-m-d']])['au'] ?? null;

        return response()->json($remises->aRemettre($au));
    }

    public function remise(StoreRemiseChequesRequest $request, RemisesChequesService $remises): JsonResponse
    {
        $operation = $remises->remettre($request->validated(), $request->user()->id);

        return response()->json(['data' => $this->operations->presenter($operation->refresh(), detail: true)], 201);
    }

    /**
     * Chèques en attente déjà remis en banque par une écriture manuelle :
     * constatés, ils quittent la liste (voir RemisesChequesService). Rend la
     * liste à jour.
     */
    public function horsBordereau(Request $request, RemisesChequesService $remises): JsonResponse
    {
        $data = $request->validate([
            'paiement_ids' => ['nullable', 'array', 'max:500'],
            'paiement_ids.*' => ['integer', 'distinct'],
            'recette_ids' => ['nullable', 'array', 'max:500'],
            'recette_ids.*' => ['integer', 'distinct'],
        ]);

        $constat = $remises->marquerRemisHorsBordereau($data);

        return response()->json(['constat' => $constat] + $remises->aRemettre());
    }

    public function annuler(Request $request, OperationTresorerie $operation): JsonResponse
    {
        $data = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'motif' => ['nullable', 'string', 'max:255'],
        ]);

        $operation = $this->operations->annuler($operation, $data, $request->user()->id);

        return response()->json(['data' => $this->operations->presenter($operation->refresh(), detail: true)]);
    }
}
