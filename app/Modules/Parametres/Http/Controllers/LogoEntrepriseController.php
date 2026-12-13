<?php

namespace App\Modules\Parametres\Http\Controllers;

use App\Core\Images\LectureSignee;
use App\Core\Tenancy\LogoEntrepriseService;
use App\Core\Tenancy\Tenant;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lecture du logo d'une entreprise par LIEN SIGNÉ (route publique : une <img>
 * n'envoie pas de jeton Bearer).
 *
 * La signature couvre le chemin, donc l'identifiant de l'entreprise : le lien
 * du logo de A, retouché pour viser B, est refusé (403) avant toute lecture en
 * base. Le fichier lu est celui des réglages de l'entreprise SIGNÉE, revalidé
 * (forme exacte, rangé sous son dossier) par LogoEntrepriseService::chemin().
 */
class LogoEntrepriseController extends Controller
{
    public function lire(Request $request): Response
    {
        if (($refus = LectureSignee::refusDe($request)) !== null) {
            return $refus;
        }

        $id = $request->route('entreprise');
        $entreprise = is_string($id) && ctype_digit($id) ? Tenant::find((int) $id) : null;

        if ($entreprise === null || $entreprise->isSuspended()) {
            return LectureSignee::refus(Response::HTTP_NOT_FOUND);
        }

        $chemin = LogoEntrepriseService::chemin($entreprise);
        $contenu = $chemin === null ? null : Storage::disk('local')->get($chemin);

        if ($contenu === null) {
            return LectureSignee::refus(Response::HTTP_NOT_FOUND);
        }

        return LectureSignee::image($request, $contenu, LogoEntrepriseService::typeMime($chemin));
    }
}
