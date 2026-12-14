<?php

namespace App\Modules\Dashboard\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Dashboard\Services\Dashboard360Service;
use App\Modules\Dashboard\Services\DashboardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DashboardController extends Controller
{
    public function __construct(private readonly DashboardService $service) {}

    /** Indicateurs du tableau de bord, adaptés aux droits de l'utilisateur. */
    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->service->pour($request->user())]);
    }

    /** Le tableau de bord « 360 » sur une période : mois, exercice ou 12 mois. */
    public function vue360(Request $request, Dashboard360Service $service): JsonResponse
    {
        $valide = $request->validate([
            'periode' => ['sometimes', 'string', Rule::in(Dashboard360Service::PERIODES)],
            // `blocs=periode` ou `blocs=fixes` : l'écran sépare ce qui dépend
            // de la période de ce qui n'en dépend pas, pour ne recalculer à
            // chaque changement de période que le premier.
            'blocs' => ['sometimes', 'string', Rule::in(Dashboard360Service::BLOCS)],
        ]);

        return response()->json($service->pour(
            $request->user(),
            $valide['periode'] ?? Dashboard360Service::PERIODE_DEFAUT,
            blocs: isset($valide['blocs']) ? [$valide['blocs']] : Dashboard360Service::BLOCS,
        ));
    }
}
