<?php

namespace App\Modules\Compta\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Compta\Http\Requests\StoreCompteRequest;
use App\Modules\Compta\Models\ComptaMapping;
use App\Modules\Compta\Models\Compte;
use App\Modules\Compta\PlanComptableMarocain;
use App\Modules\Compta\Services\ComptaService;
use App\Modules\Tresorerie\Models\CompteTresorerie;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ComptesController extends Controller
{
    public function __construct(private ComptaService $service) {}

    public function index(Request $request): JsonResponse
    {
        $this->service->initialiserPlanComptable();

        $comptes = Compte::query()
            ->when($request->integer('classe'), fn ($q, $classe) => $q->where('classe', $classe))
            ->when($request->string('search')->isNotEmpty(), function ($query) use ($request) {
                $search = '%'.$request->string('search').'%';
                $query->where(fn ($q) => $q->whereLike('code', $search)->orWhereLike('label', $search));
            })
            ->orderBy('code')
            ->get();

        return response()->json([
            'data' => $comptes->map(fn (Compte $compte) => [
                'id' => $compte->id,
                'code' => $compte->code,
                'label' => $compte->label,
                'classe' => $compte->classe,
                'classe_label' => PlanComptableMarocain::CLASSES[$compte->classe] ?? '',
                'is_system' => $compte->is_system,
                'is_active' => $compte->is_active,
            ]),
            'classes' => PlanComptableMarocain::CLASSES,
        ]);
    }

    public function store(StoreCompteRequest $request): JsonResponse
    {
        $this->service->initialiserPlanComptable();
        $data = $request->validated();

        $compte = Compte::create([
            'code' => $data['code'],
            'label' => $data['label'],
            'classe' => (int) $data['code'][0],
            'is_system' => false,
        ]);

        return response()->json(['data' => $compte], 201);
    }

    public function mappings(): JsonResponse
    {
        $this->service->initialiserPlanComptable();

        $mappings = ComptaMapping::with('compte')->get()->keyBy('cle');

        return response()->json([
            'data' => collect(PlanComptableMarocain::MAPPING_LABELS)->map(fn ($label, $cle) => [
                'cle' => $cle,
                'label' => $label,
                'compte_id' => $mappings->get($cle)?->compte_id,
                'compte_code' => $mappings->get($cle)?->compte?->code,
                'compte_label' => $mappings->get($cle)?->compte?->label,
            ])->values(),
        ]);
    }

    public function updateMapping(Request $request): JsonResponse
    {
        $data = $request->validate([
            'cle' => ['required', 'string', 'in:'.implode(',', array_keys(PlanComptableMarocain::MAPPINGS_DEFAUT))],
            'compte_id' => ['required', 'integer', function (string $attribute, mixed $value, \Closure $fail) {
                if (! Compte::whereKey($value)->where('is_active', true)->exists()) {
                    $fail('Ce compte n\'existe pas.');
                }
            }],
        ]);

        $this->service->initialiserPlanComptable(); // la ligne à verrouiller existe

        DB::transaction(function () use ($data) {
            // Les mappings banque et caisse SONT les comptes de trésorerie par
            // défaut (ComptesTresorerieService). Les pointer sur la fiche d'une
            // caisse pour les banques, ou sur une fiche désactivée, rendrait le
            // « défaut » d'un type introuvable dans sa propre liste.
            //
            // Contrôle et écriture sous le verrou du type, dans l'ordre de
            // ComptesTresorerieService::verrouiller (mapping, puis fiche) : une
            // désactivation envoyée en même temps ne peut pas passer entre les deux.
            if (in_array($data['cle'], CompteTresorerie::TYPES, true)) {
                ComptaMapping::where('cle', $data['cle'])->lockForUpdate()->first();
                $fiche = CompteTresorerie::where('compte_id', $data['compte_id'])->lockForUpdate()->first();

                if ($fiche !== null && ($fiche->type !== $data['cle'] || ! $fiche->actif)) {
                    throw ValidationException::withMessages([
                        'compte_id' => $fiche->type !== $data['cle']
                            ? "Ce compte porte la {$fiche->type} « {$fiche->libelle} » : il ne peut pas recevoir les règlements par défaut d'un autre type."
                            : "Ce compte porte « {$fiche->libelle} », désactivée : réactivez-la d'abord.",
                    ]);
                }
            }

            ComptaMapping::updateOrCreate(['cle' => $data['cle']], ['compte_id' => $data['compte_id']]);
        });

        return $this->mappings();
    }
}
