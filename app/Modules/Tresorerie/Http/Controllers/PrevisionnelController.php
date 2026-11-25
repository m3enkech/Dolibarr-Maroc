<?php

namespace App\Modules\Tresorerie\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Tresorerie\Services\ParametresTresorerieService;
use App\Modules\Tresorerie\Services\PrevisionnelService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Prévisionnel de trésorerie sur 13 semaines, le détail d'une case, et ses
 * réglages (seuil d'alerte, TVA). Sous `permission:compta` : GET en lecture,
 * PUT en écriture.
 */
class PrevisionnelController extends Controller
{
    public function __construct(private PrevisionnelService $previsionnel) {}

    public function previsionnel(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->previsionnel->previsionnel($this->inclureRetards($request))]);
    }

    public function detail(Request $request): JsonResponse
    {
        $filtre = $request->validate([
            'semaine' => ['required', 'string', 'regex:/^(\d{4}-\d{2}-\d{2}|en_retard|au_dela)$/'],
            'rubrique' => ['required', 'string', 'max:40'],
        ]);

        return response()->json(['data' => $this->previsionnel->detail($filtre['semaine'], $filtre['rubrique'], $this->inclureRetards($request))]);
    }

    public function parametres(ParametresTresorerieService $parametres): JsonResponse
    {
        return response()->json(['data' => ParametresTresorerieService::presenter($parametres->lire())]);
    }

    public function modifierParametres(Request $request, ParametresTresorerieService $parametres): JsonResponse
    {
        $data = $request->validate([
            // Négatif admis : une autorisation de découvert.
            'seuil_alerte' => ['sometimes', 'required', 'numeric', 'decimal:0,2', 'min:-9999999999.99', 'max:9999999999.99'],
            'tva_previsionnel' => ['sometimes', 'required', 'boolean'],
            'tva_periodicite' => ['sometimes', 'required', Rule::in(ParametresTresorerieService::PERIODICITES_TVA)],
        ], [
            'seuil_alerte.decimal' => 'Le seuil se saisit au centime près (deux décimales au plus).',
        ]);

        return response()->json(['data' => ParametresTresorerieService::presenter($parametres->modifier($data))]);
    }

    /** Créances en retard : exclues du solde projeté, sauf demande. */
    private function inclureRetards(Request $request): bool
    {
        $choix = $request->validate(['retards_clients' => ['nullable', Rule::in(['exclure', 'inclure'])]])['retards_clients'] ?? 'exclure';

        return $choix === 'inclure';
    }
}
