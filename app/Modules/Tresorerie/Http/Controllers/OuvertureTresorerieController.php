<?php

namespace App\Modules\Tresorerie\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Tresorerie\Http\Requests\OuvertureTresorerieRequest;
use App\Modules\Tresorerie\Models\CompteTresorerie;
use App\Modules\Tresorerie\Services\OperationsTresorerieService;
use App\Modules\Tresorerie\Services\OuvertureTresorerieService;
use Illuminate\Http\JsonResponse;

/**
 * Solde d'ouverture d'une banque ou d'une caisse : lecture du contexte,
 * saisie, modification. L'annulation passe par l'annulation commune des
 * opérations (POST /tresorerie/operations/{id}/annuler).
 */
class OuvertureTresorerieController extends Controller
{
    public function __construct(
        private OuvertureTresorerieService $ouvertures,
        private OperationsTresorerieService $operations,
    ) {}

    public function show(CompteTresorerie $compteTresorerie): JsonResponse
    {
        return response()->json(['data' => $this->ouvertures->contexte($compteTresorerie)]);
    }

    public function store(OuvertureTresorerieRequest $request, CompteTresorerie $compteTresorerie): JsonResponse
    {
        $operation = $this->ouvertures->saisir($compteTresorerie, $request->validated(), $request->user()->id);

        return response()->json(['data' => $this->operations->presenter($operation->refresh(), detail: true)], 201);
    }

    public function update(OuvertureTresorerieRequest $request, CompteTresorerie $compteTresorerie): JsonResponse
    {
        $operation = $this->ouvertures->modifier($compteTresorerie, $request->validated(), $request->user()->id);

        return response()->json(['data' => $this->operations->presenter($operation->refresh(), detail: true)]);
    }
}
