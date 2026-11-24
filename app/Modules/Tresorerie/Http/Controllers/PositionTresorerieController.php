<?php

namespace App\Modules\Tresorerie\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Tresorerie\Models\CompteTresorerie;
use App\Modules\Tresorerie\Services\ComptesTresorerieService;
use App\Modules\Tresorerie\Services\PositionTresorerieService;
use App\Modules\Tresorerie\Services\SoldesTresorerieService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Lectures de la trésorerie : position, mouvements d'un compte, évolution. */
class PositionTresorerieController extends Controller
{
    public function __construct(private SoldesTresorerieService $soldes) {}

    public function position(Request $request, PositionTresorerieService $position): JsonResponse
    {
        $filtre = $request->validate(['au' => ['nullable', 'date_format:Y-m-d']]);

        return response()->json(['data' => $position->position($filtre['au'] ?? now()->toDateString())]);
    }

    public function mouvements(Request $request, CompteTresorerie $compteTresorerie): JsonResponse
    {
        $filtre = $request->validate([
            'du' => ['nullable', 'date_format:Y-m-d'],
            'au' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:du'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
            'ordre' => ['nullable', Rule::in(['asc', 'desc'])],
        ]);

        return response()->json($this->soldes->mouvements(
            (int) $compteTresorerie->compte_id,
            $filtre['du'] ?? null,
            $filtre['au'] ?? null,
            (int) ($filtre['page'] ?? 1),
            (int) ($filtre['per_page'] ?? 50),
            ($filtre['ordre'] ?? 'desc') === 'desc',
        ));
    }

    /** Évolution du solde d'un compte. */
    public function evolution(Request $request, CompteTresorerie $compteTresorerie): JsonResponse
    {
        [$pas, $au] = $this->parametresSerie($request);

        return response()->json(['data' => [
            'pas' => $pas,
            'au' => $au,
            'points' => $this->soldes->serie([(int) $compteTresorerie->compte_id], $pas, $au),
        ]]);
    }

    /**
     * Évolution du total des banques et caisses (ou d'un seul type). Les
     * comptes désactivés en font partie : leur historique compte dans le
     * passé, et un solde résiduel dans le présent.
     */
    public function evolutionGlobale(Request $request, ComptesTresorerieService $comptes): JsonResponse
    {
        [$pas, $au] = $this->parametresSerie($request);
        $type = $request->validate(['type' => ['nullable', Rule::in(CompteTresorerie::TYPES)]])['type'] ?? null;

        $ids = $comptes->liste()
            ->when($type, fn ($liste) => $liste->where('type', $type))
            ->pluck('compte_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        return response()->json(['data' => [
            'pas' => $pas,
            'au' => $au,
            'type' => $type,
            'points' => $this->soldes->serie($ids, $pas, $au),
        ]]);
    }

    /** @return array{0: string, 1: string} */
    private function parametresSerie(Request $request): array
    {
        $filtre = $request->validate([
            // jour = 90 jours, semaine = 13 semaines, mois = 12 mois.
            'pas' => ['nullable', Rule::in(array_keys(SoldesTresorerieService::PAS))],
            'au' => ['nullable', 'date_format:Y-m-d'],
        ]);

        return [$filtre['pas'] ?? 'jour', $filtre['au'] ?? now()->toDateString()];
    }
}
