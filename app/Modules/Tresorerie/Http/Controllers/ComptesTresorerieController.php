<?php

namespace App\Modules\Tresorerie\Http\Controllers;

use App\Core\Auth\Roles;
use App\Http\Controllers\Controller;
use App\Modules\Tresorerie\Http\Requests\StoreCompteTresorerieRequest;
use App\Modules\Tresorerie\Http\Requests\UpdateCompteTresorerieRequest;
use App\Modules\Tresorerie\Models\CompteTresorerie;
use App\Modules\Tresorerie\Rib;
use App\Modules\Tresorerie\Services\CompteDeReglement;
use App\Modules\Tresorerie\Services\ComptesTresorerieService;
use App\Modules\Tresorerie\Services\PositionTresorerieService;
use App\Modules\Ventes\Models\Paiement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ComptesTresorerieController extends Controller
{
    /** Domaines dont le droit de lecture ouvre la liste des comptes de règlement. */
    private const DOMAINES_DE_REGLEMENT = ['ventes', 'achats', 'effets', 'compta'];

    public function __construct(private ComptesTresorerieService $service) {}

    /** Gestion : toutes les banques et caisses, désactivées comprises. */
    public function index(Request $request): JsonResponse
    {
        $tresoreries = $this->service->liste();
        $defauts = $this->service->defauts();
        $mouvementes = $this->service->comptesMouvementes($tresoreries->pluck('compte_id')->map(fn ($id) => (int) $id)->all());
        $ribEnClair = $this->ribEnClair($request);

        return response()->json([
            'data' => $tresoreries->map(fn (CompteTresorerie $t) => $this->presenter($t, $defauts, $mouvementes, $ribEnClair))->values(),
        ]);
    }

    public function show(Request $request, CompteTresorerie $compteTresorerie, PositionTresorerieService $position): JsonResponse
    {
        $au = $this->date($request);
        $mouvementes = $this->service->comptesMouvementes([(int) $compteTresorerie->compte_id]);

        return response()->json([
            'data' => $this->presenter($compteTresorerie->load('compte:id,code,label,classe'), $this->service->defauts(), $mouvementes, $this->ribEnClair($request))
                + ['position' => $position->pourCompte($compteTresorerie, $au)],
        ]);
    }

    public function store(StoreCompteTresorerieRequest $request): JsonResponse
    {
        $tresorerie = $this->service->creer($request->validated());

        return response()->json(['data' => $this->presenter($tresorerie, $this->service->defauts(), [], ribEnClair: true)], 201);
    }

    public function update(UpdateCompteTresorerieRequest $request, CompteTresorerie $compteTresorerie): JsonResponse
    {
        $tresorerie = $this->service->modifier($compteTresorerie, $request->validated());
        $mouvementes = $this->service->comptesMouvementes([(int) $tresorerie->compte_id]);

        return response()->json(['data' => $this->presenter($tresorerie, $this->service->defauts(), $mouvementes, ribEnClair: true)]);
    }

    public function destroy(CompteTresorerie $compteTresorerie): JsonResponse
    {
        $this->service->supprimer($compteTresorerie);

        return response()->json(['data' => ['deleted' => true]]);
    }

    /**
     * Comptes proposés au moment d'un règlement : id, libellé, type, défaut —
     * aucun solde, aucun RIB.
     *
     * La route ne porte AUCUN `permission:` — délibérément, comme le tableau de
     * bord et l'écran de suivi : le middleware est un ET logique, et la liste
     * doit s'ouvrir au commercial qui encaisse (ventes) comme à l'acheteur qui
     * règle (achats), sans leur ouvrir la position (compta). La garde est donc
     * ici : lecture sur l'UN des domaines de règlement.
     */
    public function choix(Request $request): JsonResponse
    {
        $utilisateur = $request->user();
        abort_unless(
            collect(self::DOMAINES_DE_REGLEMENT)->contains(fn (string $domaine) => $utilisateur->hasPermission($domaine)),
            403,
            __("Vous n'avez pas les droits nécessaires sur ce module."),
        );

        $modes = [...Paiement::MODES, CompteDeReglement::MODE_EFFET];
        $filtre = $request->validate([
            'mode' => ['nullable', Rule::in($modes)],
            'sens' => ['nullable', Rule::in([CompteDeReglement::ENCAISSEMENT, CompteDeReglement::DECAISSEMENT])],
        ]);

        $sensDemande = $filtre['sens'] ?? CompteDeReglement::ENCAISSEMENT;
        $types = isset($filtre['mode'])
            ? CompteDeReglement::typesCompatibles($filtre['mode'], $sensDemande)
            : CompteTresorerie::TYPES;
        $defauts = $this->service->defauts();

        $regles = [];
        $sansChoixParSens = [];
        foreach ($modes as $mode) {
            foreach ([CompteDeReglement::ENCAISSEMENT, CompteDeReglement::DECAISSEMENT] as $sens) {
                $regles[$mode][$sens] = CompteDeReglement::typesCompatibles($mode, $sens);
                $sansChoixParSens[$sens][$mode] = CompteDeReglement::cleParDefaut($mode, $sens);
            }
        }

        return response()->json([
            'data' => $this->service->liste(actifsSeulement: true)
                ->filter(fn (CompteTresorerie $t) => in_array($t->type, $types, true))
                ->map(fn (CompteTresorerie $t) => [
                    'id' => $t->id,
                    'libelle' => $t->libelle,
                    'type' => $t->type,
                    'est_defaut' => $defauts[$t->type] === (int) $t->compte_id,
                ])
                ->values(),
            // Types admis par mode et par sens : l'écran filtre lui-même
            // quand le mode change, sans redemander la liste.
            'regles' => $regles,
            // Ce que fait le serveur quand rien n'est choisi, par mode, pour
            // le SENS demandé (encaissement si absent) : « banque »/« caisse »
            // = le compte est_defaut de ce type ; « cheques » = le transit
            // 5111, aucune fiche de la liste. Le chèque dépend du sens : reçu,
            // il attend en 5111 ; émis, il part sur la banque par défaut.
            'sans_choix' => $sansChoixParSens[$sensDemande],
            // Les deux sens d'un coup, pour un écran qui les mêle.
            'sans_choix_par_sens' => $sansChoixParSens,
        ]);
    }

    /**
     * @param  array{banque: ?int, caisse: ?int}  $defauts
     * @param  array<int, true>  $mouvementes
     * @return array<string, mixed>
     */
    private function presenter(CompteTresorerie $t, array $defauts, array $mouvementes, bool $ribEnClair): array
    {
        $estDefaut = $defauts[$t->type] === (int) $t->compte_id;
        $mouvemente = isset($mouvementes[(int) $t->compte_id]);

        return [
            'id' => $t->id,
            'type' => $t->type,
            'libelle' => $t->libelle,
            'etablissement' => $t->etablissement,
            // Le RIB complet sert à MODIFIER la fiche : il ne part qu'à qui peut
            // la modifier. La lecture seule reçoit sa forme masquée, de quoi
            // reconnaître le compte.
            'rib' => $ribEnClair ? $t->rib : null,
            'rib_formate' => $ribEnClair ? Rib::formater($t->rib) : null,
            'rib_masque' => Rib::masquer($t->rib),
            'swift' => $t->swift,
            'actif' => $t->actif,
            'est_defaut' => $estDefaut,
            'ordre' => $t->ordre,
            'compte' => [
                'id' => (int) $t->compte_id,
                'code' => $t->compte?->code,
                'label' => $t->compte?->label,
            ],
            'compte_genere' => $t->compte_genere,
            'a_des_mouvements' => $mouvemente,
            // Indicatif pour l'écran (le service tranche à la suppression) :
            // ni défaut, ni mouvement. La dernière active d'un type est
            // toujours le défaut, elle est donc couverte.
            'supprimable' => ! $estDefaut && ! $mouvemente,
            'created_at' => $t->created_at,
            'updated_at' => $t->updated_at,
        ];
    }

    /** Écriture sur la compta : le droit qui ouvre le formulaire de modification. */
    private function ribEnClair(Request $request): bool
    {
        return $request->user()->hasPermission('compta', Roles::WRITE);
    }

    private function date(Request $request): string
    {
        return $request->validate(['au' => ['nullable', 'date_format:Y-m-d']])['au'] ?? now()->toDateString();
    }
}
