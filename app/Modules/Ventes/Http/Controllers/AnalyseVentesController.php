<?php

namespace App\Modules\Ventes\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Compta\Rapports\Export\ExportRapport;
use App\Modules\Compta\Rapports\Export\RapportsEnTableaux;
use App\Modules\Compta\Rapports\Periode;
use App\Modules\Ventes\Services\AnalyseVentesService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Analyse des ventes — sous `permission:ventes` (celle du module, et une
 * seule) : le comptable y a la lecture, comme le commercial et le manager.
 */
class AnalyseVentesController extends Controller
{
    public function __construct(private AnalyseVentesService $service) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->donnees($request));
    }

    public function export(Request $request, ExportRapport $export): Response
    {
        $format = $request->validate(['format' => ['nullable', 'in:'.implode(',', ExportRapport::FORMATS)]])['format'] ?? 'pdf';

        return $export->reponse(RapportsEnTableaux::ventes($this->donnees($request)), $format);
    }

    private function donnees(Request $request): array
    {
        $periode = Periode::depuisRequete($request);
        $top = $request->validate(['top' => ['nullable', 'integer', 'between:1,'.AnalyseVentesService::TOP_MAX]])['top'] ?? AnalyseVentesService::TOP_DEFAUT;

        return $this->service->analyse($periode, $periode->reference(Periode::comparaisonDepuisRequete($request)), (int) $top);
    }
}
