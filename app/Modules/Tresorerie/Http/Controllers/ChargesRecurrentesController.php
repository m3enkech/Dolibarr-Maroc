<?php

namespace App\Modules\Tresorerie\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Tresorerie\Http\Requests\PayerEcheanceRequest;
use App\Modules\Tresorerie\Http\Requests\StoreChargeRecurrenteRequest;
use App\Modules\Tresorerie\Models\ChargeRecurrente;
use App\Modules\Tresorerie\Models\OperationTresorerie;
use App\Modules\Tresorerie\Services\ChargesRecurrentesService;
use App\Modules\Tresorerie\Services\OperationsTresorerieService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * Charges et recettes récurrentes, leurs échéances et les gestes posés sur
 * elles (payer, ignorer). Forme ici, règles dans ChargesRecurrentesService.
 *
 * Sous `permission:compta` (posé par le provider) : GET en lecture, le reste
 * en écriture. Une charge d'une autre entreprise n'existe pas (liaison de
 * route sur le modèle scopé : 404).
 */
class ChargesRecurrentesController extends Controller
{
    public function __construct(private ChargesRecurrentesService $charges) {}

    public function index(Request $request): JsonResponse
    {
        $filtres = $request->validate([
            'type' => ['nullable', Rule::in([OperationTresorerie::TYPE_DEPENSE, OperationTresorerie::TYPE_RECETTE])],
            'statut' => ['nullable', Rule::in([ChargeRecurrente::STATUT_ACTIVE, ChargeRecurrente::STATUT_SUSPENDUE])],
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        return response()->json(['data' => $this->charges->liste($filtres)]);
    }

    public function store(StoreChargeRecurrenteRequest $request): JsonResponse
    {
        $charge = $this->charges->creer($request->validated(), $request->user()->id);

        return response()->json(['data' => $this->charges->detail($charge->refresh())], 201);
    }

    /** La charge, son résumé et son échéancier (retards des 12 derniers mois, à venir sur 13 semaines). */
    public function show(ChargeRecurrente $charge): JsonResponse
    {
        return response()->json(['data' => $this->charges->detail($charge) + [
            'echeancier' => $this->charges->echeancier(['charge_recurrente_id' => $charge->id]),
        ]]);
    }

    public function update(StoreChargeRecurrenteRequest $request, ChargeRecurrente $charge): JsonResponse
    {
        $charge = $this->charges->modifier($charge, $request->validated());

        return response()->json(['data' => $this->charges->detail($charge->refresh())]);
    }

    public function destroy(ChargeRecurrente $charge): Response
    {
        $this->charges->supprimer($charge);

        return response()->noContent();
    }

    public function suspendre(Request $request, ChargeRecurrente $charge): JsonResponse
    {
        $date = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']])['date'] ?? null;

        return response()->json(['data' => $this->charges->detail($this->charges->suspendre($charge, $date))]);
    }

    public function reprendre(Request $request, ChargeRecurrente $charge): JsonResponse
    {
        $date = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']])['date'] ?? null;

        return response()->json(['data' => $this->charges->detail($this->charges->reprendre($charge, $date))]);
    }

    /** L'échéancier de toutes les charges (ou d'une), filtrable par état. */
    public function echeances(Request $request): JsonResponse
    {
        $filtres = $request->validate([
            'charge_recurrente_id' => ['nullable', 'integer'],
            'type' => ['nullable', Rule::in([OperationTresorerie::TYPE_DEPENSE, OperationTresorerie::TYPE_RECETTE])],
            // Un état, ou plusieurs séparés par des virgules (« en_retard,a_venir »).
            'etat' => ['nullable', 'string', 'max:60', 'regex:/^(a_venir|en_retard|payee|ignoree)(,(a_venir|en_retard|payee|ignoree))*$/'],
            'du' => ['nullable', 'date_format:Y-m-d'],
            'au' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:du', 'before_or_equal:'.now()->addYears(2)->toDateString()],
        ]);

        if (isset($filtres['etat'])) {
            $filtres['etat'] = explode(',', $filtres['etat']);
        }

        return response()->json($this->charges->echeancier($filtres));
    }

    /** Paie l'échéance : crée la dépense (ou recette), liée à la charge et à la période. */
    public function payer(PayerEcheanceRequest $request, ChargeRecurrente $charge, string $periode, OperationsTresorerieService $operations): JsonResponse
    {
        $operation = $this->charges->payer($charge, $periode, $request->validated(), $request->user()->id);

        return response()->json([
            'data' => $operations->presenter($operation->refresh(), detail: true),
            'echeance' => $this->charges->echeancePresentee($charge, $periode),
        ], 201);
    }

    public function ignorer(Request $request, ChargeRecurrente $charge, string $periode): JsonResponse
    {
        $motif = $request->validate(['motif' => ['nullable', 'string', 'max:255']])['motif'] ?? null;
        $this->charges->ignorer($charge, $periode, $motif, $request->user()->id);

        return response()->json(['data' => $this->charges->echeancePresentee($charge, $periode)], 201);
    }

    public function annulerIgnorance(ChargeRecurrente $charge, string $periode): JsonResponse
    {
        $this->charges->annulerIgnorance($charge, $periode);

        return response()->json(['data' => $this->charges->echeancePresentee($charge, $periode)]);
    }
}
