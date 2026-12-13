<?php

namespace App\Modules\Parametres\Http\Controllers;

use App\Core\Images\ImageNonStockee;
use App\Core\Images\ImageRefusee;
use App\Core\Tenancy\LogoEntrepriseService;
use App\Core\Tenancy\Tenant;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class ParametresController extends Controller
{
    /**
     * Champs d'identité société stockés dans tenants.settings (au niveau
     * racine : les PDF, l'e-facture UBL et l'export SIMPL-TVA lisent déjà ces
     * clés — ice, if, rc, address, city…).
     */
    private const CHAMPS_SOCIETE = [
        'ice', 'if', 'rc', 'patente', 'cnss', 'capital', 'conditions_paiement',
        'address', 'city', 'postal_code', 'phone', 'email', 'website',
    ];

    /** Paramètres de l'entreprise courante (dont l'état des modules activables). */
    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->payload($request->user()->tenant)]);
    }

    /** Active/désactive les modules (feature flags). */
    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'features' => ['required', 'array'],
            'features.*' => ['boolean'],
        ]);

        /** @var Tenant $tenant */
        $tenant = $request->user()->tenant;

        // Sur les réglages relus sous verrou, pas sur la copie du début de
        // requête : un enregistrement simultané d'un autre écran reste.
        Tenant::modifierReglages($tenant->id, function (array $settings) use ($data) {
            // On ne persiste que les clés de features connues.
            $features = $settings['features'] ?? [];
            foreach ($data['features'] as $cle => $actif) {
                if (array_key_exists($cle, Tenant::FEATURES_DEFAUT)) {
                    $features[$cle] = (bool) $actif;
                }
            }
            $settings['features'] = $features;

            return $settings;
        });

        return response()->json(['data' => $this->payload($tenant->refresh())]);
    }

    /** Identité légale de l'entreprise (raison sociale + ICE/IF/RC… + coordonnées). */
    public function updateSociete(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'ice' => ['nullable', 'string', 'max:15'],
            'if' => ['nullable', 'string', 'max:20'],
            'rc' => ['nullable', 'string', 'max:30'],
            'patente' => ['nullable', 'string', 'max:30'],
            'cnss' => ['nullable', 'string', 'max:30'],
            // Le capital social et les conditions de reglement figurent sur
            // le bandeau legal et le bloc d'echeance de la facture.
            'capital' => ['nullable', 'string', 'max:40'],
            'conditions_paiement' => ['nullable', 'string', 'max:80'],
            'address' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:120'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'phone' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'email', 'max:255'],
            'website' => ['nullable', 'string', 'max:255'],
        ]);

        /** @var Tenant $tenant */
        $tenant = $request->user()->tenant;

        $colonnes = [];
        if (array_key_exists('name', $data) && trim($data['name']) !== '') {
            $colonnes['name'] = trim($data['name']);
        }

        // Comme update() : les réglages relus sous verrou, seuls les champs
        // de la société changent.
        Tenant::modifierReglages($tenant->id, function (array $settings) use ($data) {
            foreach (self::CHAMPS_SOCIETE as $champ) {
                if (array_key_exists($champ, $data)) {
                    $valeur = $data[$champ] !== null ? trim($data[$champ]) : null;
                    $settings[$champ] = $valeur === '' ? null : $valeur;
                }
            }

            return $settings;
        }, $colonnes);

        return response()->json(['data' => $this->payload($tenant->refresh())]);
    }

    /**
     * Pose (ou remplace) le logo de l'entreprise courante. Le type n'est PAS
     * jugé sur l'extension ni sur le Content-Type annoncé : le service lit
     * les octets eux-mêmes.
     */
    public function envoyerLogo(Request $request, LogoEntrepriseService $logos): JsonResponse
    {
        $request->validate([
            // `max` en kilo-octets.
            'logo' => ['required', 'file', 'max:'.(LogoEntrepriseService::OCTETS_MAX / 1024)],
        ], [
            'logo.required' => __('Choisissez un fichier image.'),
            'logo.max' => __('Le logo dépasse 2 Mo.'),
            'logo.uploaded' => __("Le logo n'a pas pu être envoyé (fichier trop lourd ?)."),
        ]);

        /** @var Tenant $tenant */
        $tenant = $request->user()->tenant;

        try {
            $logos->enregistrer($tenant, (string) $request->file('logo')->get());
        } catch (ImageRefusee $e) {
            throw ValidationException::withMessages(['logo' => $e->getMessage()]);
        } catch (ImageNonStockee $e) {
            // Le fichier était bon, c'est le serveur qui n'a pas pu l'écrire.
            Log::error('Logo d\'entreprise non stocké', ['tenant_id' => $tenant->id, 'raison' => $e->getMessage()]);

            abort(Response::HTTP_INTERNAL_SERVER_ERROR, __("Le logo n'a pas pu être enregistré sur le serveur. Réessayez plus tard ou prévenez l'administrateur."));
        }

        return response()->json(['data' => $this->payload($tenant->refresh())]);
    }

    public function retirerLogo(Request $request, LogoEntrepriseService $logos): JsonResponse
    {
        /** @var Tenant $tenant */
        $tenant = $request->user()->tenant;

        $logos->retirer($tenant);

        return response()->json(['data' => $this->payload($tenant->refresh())]);
    }

    private function payload(Tenant $tenant): array
    {
        $settings = $tenant->settings ?? [];

        $societe = ['name' => $tenant->name];
        foreach (self::CHAMPS_SOCIETE as $champ) {
            $societe[$champ] = $settings[$champ] ?? null;
        }

        return [
            'name' => $tenant->name,
            'plan' => $tenant->plan,
            'features' => $tenant->features(),
            'societe' => $societe,
            // Lien signé et temporaire : une <img> n'envoie pas le jeton.
            'logo_url' => LogoEntrepriseService::lien($tenant),
        ];
    }
}
