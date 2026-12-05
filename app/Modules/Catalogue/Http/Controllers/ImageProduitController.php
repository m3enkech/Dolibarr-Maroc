<?php

namespace App\Modules\Catalogue\Http\Controllers;

use App\Core\Tenancy\Tenant;
use App\Core\Tenancy\TenantScope;
use App\Http\Controllers\Controller;
use App\Modules\Catalogue\Http\Resources\ProduitResource;
use App\Modules\Catalogue\Models\Produit;
use App\Modules\Catalogue\Services\ImageNonStockee;
use App\Modules\Catalogue\Services\ImageProduitService;
use App\Modules\Catalogue\Services\ImageRefusee;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * L'image d'un produit : la poser, la retirer (API authentifiée), et la LIRE
 * par lien signé (route publique — une <img> n'envoie pas de jeton Bearer).
 */
class ImageProduitController extends Controller
{
    public function __construct(private ImageProduitService $images) {}

    public function store(Request $request, Produit $produit): ProduitResource
    {
        // `max` en kilo-octets. Le type n'est PAS jugé ici sur l'extension ni
        // sur le Content-Type annoncé par le navigateur : le service lit les
        // octets eux-mêmes.
        $request->validate([
            'image' => ['required', 'file', 'max:'.(ImageProduitService::OCTETS_MAX / 1024)],
        ], [
            'image.max' => __("L'image dépasse 5 Mo."),
            'image.uploaded' => __("L'image n'a pas pu être envoyée (fichier trop lourd ?)."),
        ]);

        try {
            $this->images->enregistrer($produit, (string) $request->file('image')->get());
        } catch (ImageRefusee $e) {
            throw ValidationException::withMessages(['image' => $e->getMessage()]);
        } catch (ImageNonStockee $e) {
            // Le fichier était bon, c'est le serveur qui n'a pas pu l'écrire :
            // un 500 qui le DIT, plutôt qu'un succès menteur ou un refus qui
            // ferait chercher la faute dans l'image.
            Log::error('Image de produit non stockée', ['produit_id' => $produit->id, 'raison' => $e->getMessage()]);

            abort(Response::HTTP_INTERNAL_SERVER_ERROR, __("L'image n'a pas pu être enregistrée sur le serveur. Réessayez plus tard ou prévenez l'administrateur."));
        }

        return new ProduitResource($produit->refresh());
    }

    public function destroy(Produit $produit): ProduitResource
    {
        $this->images->retirer($produit);

        return new ProduitResource($produit->refresh());
    }

    /**
     * Lecture par lien signé, SANS session ni jeton.
     *
     * La signature est vérifiée AVANT toute lecture en base. Un lien
     * correctement signé mais EXPIRÉ rend 410, distinct du 403 d'une
     * signature fausse : le limiteur ne compte que les seconds. Une caisse
     * restée ouverte toute la journée garde des liens périmés ; les compter
     * bloquerait, au-delà de 60 par minute, les images de toute l'adresse du
     * magasin — et seul un détenteur d'un vrai lien peut produire un 410. Le produit est
     * ensuite cherché sans le scope d'entreprise (aucune n'est posée sur une
     * requête anonyme) mais AVEC celui des suppressions logiques, et il doit
     * appartenir à l'entreprise SIGNÉE dans le lien : un lien valable pour le
     * produit 12 de l'entreprise A ne sert rien si le 12 est à B.
     */
    public function lire(Request $request): Response
    {
        if (! is_string($request->query('expires')) || ! URL::hasCorrectSignature($request, absolute: false)) {
            return $this->refus(Response::HTTP_FORBIDDEN);
        }

        if (! URL::signatureHasNotExpired($request)) {
            return $this->refus(Response::HTTP_GONE);
        }

        $taille = $request->route('taille');
        $id = $request->route('produit');
        $entreprise = $request->query('e');

        if (! in_array($taille, ImageProduitService::TAILLES, true)
            || ! is_string($id) || ! ctype_digit($id)
            || ! is_string($entreprise) || ! ctype_digit($entreprise)) {
            return $this->refus(Response::HTTP_NOT_FOUND);
        }

        $produit = Produit::withoutGlobalScope(TenantScope::class)->whereKey((int) $id)->first();

        if ($produit === null
            || (int) $produit->tenant_id !== (int) $entreprise
            || $produit->image_chemin === null
            || Tenant::find($produit->tenant_id)?->isSuspended() !== false) {
            return $this->refus(Response::HTTP_NOT_FOUND);
        }

        $chemin = ImageProduitService::cheminPour($produit->image_chemin, $taille);
        $contenu = Storage::disk('local')->get($chemin);

        if ($contenu === null) {
            return $this->refus(Response::HTTP_NOT_FOUND);
        }

        // Le navigateur garde l'image tant que le lien vit, pas au-delà ; une
        // image remplacée a une autre adresse (paramètre `v`).
        $restant = max(0, (int) $request->query('expires') - time());

        return response($contenu, Response::HTTP_OK, [
            'Content-Type' => ImageProduitService::typeMime($chemin),
            'Content-Length' => (string) strlen($contenu),
            'Cache-Control' => 'private, max-age='.min($restant, 6 * 3600),
            'Content-Disposition' => 'inline',
        ] + $this->entetesCommuns());
    }

    private function refus(int $statut): Response
    {
        return response('', $statut, ['Cache-Control' => 'no-store'] + $this->entetesCommuns());
    }

    /** @return array<string, string> */
    private function entetesCommuns(): array
    {
        return [
            // Le navigateur ne doit JAMAIS deviner un autre type que celui
            // annoncé : un octet mal interprété ne devient pas du HTML.
            'X-Content-Type-Options' => 'nosniff',
            // Ouverte seule dans un onglet, l'image n'exécute rien.
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            // Seule l'application elle-même affiche ces images.
            'Cross-Origin-Resource-Policy' => 'same-origin',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow',
        ];
    }
}
