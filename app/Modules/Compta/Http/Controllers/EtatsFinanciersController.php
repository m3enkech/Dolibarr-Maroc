<?php

namespace App\Modules\Compta\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Compta\Rapports\Export\ExportRapport;
use App\Modules\Compta\Rapports\Export\RapportsEnTableaux;
use App\Modules\Compta\Rapports\Periode;
use App\Modules\Compta\Services\BalanceService;
use App\Modules\Compta\Services\EtatsFinanciersService;
use App\Modules\Compta\Services\FluxTresorerieService;
use App\Modules\Compta\Services\GrandLivreService;
use App\Modules\Compta\Services\JournauxService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * États comptables sur période (sous `permission:compta`, lecture) :
 * CPC, bilan, balance, grand livre, journaux, flux de trésorerie réels,
 * et leur export PDF / CSV / XLSX.
 *
 * Période : du/au, mois, trimestre ou exercice (voir Periode) ; défaut :
 * l'exercice en cours. Comparaison (CPC, bilan) : n-1 (défaut), precedente,
 * aucune.
 */
class EtatsFinanciersController extends Controller
{
    public const ETATS = ['cpc', 'bilan', 'balance', 'grand-livre', 'journaux', 'flux-tresorerie'];

    public function __construct(
        private EtatsFinanciersService $etats,
        private BalanceService $balanceService,
        private GrandLivreService $grandLivreService,
        private JournauxService $journauxService,
        private FluxTresorerieService $fluxService,
    ) {}

    public function cpc(Request $request): JsonResponse
    {
        return response()->json($this->donneesCpc($request));
    }

    public function bilan(Request $request): JsonResponse
    {
        return response()->json($this->donneesBilan($request));
    }

    public function balance(Request $request): JsonResponse
    {
        return response()->json($this->balanceService->balance(Periode::depuisRequete($request), $this->filtres($request)));
    }

    public function grandLivre(Request $request): JsonResponse
    {
        $pagination = $this->pagination($request, GrandLivreService::PAR_PAGE_MAX, 100);

        return response()->json($this->grandLivreService->grandLivre(
            Periode::depuisRequete($request),
            $this->filtres($request),
            $pagination['page'],
            $pagination['par_page'],
        ));
    }

    public function journaux(Request $request): JsonResponse
    {
        $pagination = $this->pagination($request, JournauxService::PAR_PAGE_MAX, 50);

        return response()->json($this->journauxService->journaux(
            Periode::depuisRequete($request),
            $this->journal($request),
            $pagination['page'],
            $pagination['par_page'],
            $request->validate(['ecriture' => ['nullable', 'integer', 'min:1']])['ecriture'] ?? null,
        ));
    }

    public function flux(Request $request): JsonResponse
    {
        return response()->json($this->fluxService->flux(Periode::depuisRequete($request)));
    }

    /** GET compta/rapports/{etat}/export?format=pdf|csv|xlsx + les paramètres de l'état. */
    public function export(Request $request, string $etat, ExportRapport $export): Response
    {
        $format = $request->validate(['format' => ['nullable', 'in:'.implode(',', ExportRapport::FORMATS)]])['format'] ?? 'pdf';
        $periode = Periode::depuisRequete($request);

        $tableau = match ($etat) {
            'cpc' => RapportsEnTableaux::cpc($this->donneesCpc($request)),
            'bilan' => RapportsEnTableaux::bilan($this->donneesBilan($request)),
            'balance' => RapportsEnTableaux::balance($this->balanceService->balance($periode, $this->filtres($request))),
            'grand-livre' => RapportsEnTableaux::grandLivre($this->grandLivreService->pourExport($periode, $this->filtres($request), $format)),
            'journaux' => RapportsEnTableaux::journaux($this->journauxService->pourExport($periode, $this->journal($request), $format)),
            'flux-tresorerie' => RapportsEnTableaux::flux($this->fluxService->flux($periode)),
        };

        return $export->reponse($tableau, $format);
    }

    private function donneesCpc(Request $request): array
    {
        $periode = Periode::depuisRequete($request);

        return $this->etats->cpc($periode, $periode->reference(Periode::comparaisonDepuisRequete($request)));
    }

    private function donneesBilan(Request $request): array
    {
        $periode = Periode::depuisRequete($request);

        return $this->etats->bilan($periode, $periode->reference(Periode::comparaisonDepuisRequete($request), bornerAujourdhui: false));
    }

    /** @return array{classe: ?int, compte: ?string, compte_de: ?string, compte_a: ?string, tiers_id: ?int} */
    private function filtres(Request $request): array
    {
        $donnees = $request->validate([
            'classe' => ['nullable', 'integer', 'between:1,9'],
            'compte' => ['nullable', 'regex:/^\d{1,15}$/'],
            'compte_de' => ['nullable', 'regex:/^\d{1,15}$/'],
            'compte_a' => ['nullable', 'regex:/^\d{1,15}$/'],
            'tiers_id' => ['nullable', 'integer', 'min:1'],
        ], [
            'compte.regex' => 'Le compte s\'écrit en chiffres (code ou début de code).',
            'compte_de.regex' => 'Le compte s\'écrit en chiffres.',
            'compte_a.regex' => 'Le compte s\'écrit en chiffres.',
        ]);

        return [
            'classe' => isset($donnees['classe']) ? (int) $donnees['classe'] : null,
            'compte' => $donnees['compte'] ?? null,
            'compte_de' => $donnees['compte_de'] ?? null,
            'compte_a' => $donnees['compte_a'] ?? null,
            'tiers_id' => isset($donnees['tiers_id']) ? (int) $donnees['tiers_id'] : null,
        ];
    }

    private function journal(Request $request): ?string
    {
        return $request->validate(['journal' => ['nullable', 'regex:/^[A-Z]{2,5}$/']])['journal'] ?? null;
    }

    /** @return array{page: int, par_page: int} */
    private function pagination(Request $request, int $max, int $defaut): array
    {
        $donnees = $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'par_page' => ['nullable', 'integer', 'min:1', 'max:'.$max],
        ]);

        return ['page' => (int) ($donnees['page'] ?? 1), 'par_page' => (int) ($donnees['par_page'] ?? $defaut)];
    }
}
