<?php

namespace App\Modules\Integrations\Zoho;

use App\Core\Images\ImageRefusee;
use App\Modules\Catalogue\Services\ImageProduitService;
use Generator;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

/**
 * Accès en lecture à Zoho Books.
 *
 * Volontairement minimal : s'authentifier, paginer, rien d'autre. La traduction
 * vers le domaine Dolibarr appartient aux services d'import, pas ici.
 *
 * TROIS PARTIS PRIS.
 *
 * 1. LE JETON D'ACCÈS EST MIS EN CACHE, PAS LE JETON DE RAFRAÎCHISSEMENT. Le
 *    premier vaut une heure et se redemande ; le second ne périme pas et reste
 *    dans .env. Les redemander à chaque appel épuiserait le quota d'API pour
 *    rien — et le cache est partagé entre instances (magasin `database`).
 *
 * 2. LA PAGINATION EST UN GÉNÉRATEUR. Un import de plusieurs milliers de
 *    factures ne doit jamais tenir en mémoire d'un coup : l'appelant consomme
 *    page par page et n'en garde que ce qu'il écrit.
 *
 * 3. AUCUN SECRET NE PART DANS UN JOURNAL. Les erreurs remontent le statut et
 *    le message de Zoho, jamais le corps de la requête d'authentification.
 */
class ZohoBooksClient
{
    /** Le jeton vaut une heure ; on le renouvelle un peu avant, par prudence. */
    private const DUREE_JETON_SECONDES = 3300;

    public function estConfigure(): bool
    {
        foreach (['client_id', 'client_secret', 'refresh_token', 'organization_id'] as $cle) {
            if (blank(config("zoho.books.{$cle}"))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Les contacts d'un type donné, page après page.
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function contacts(string $type): Generator
    {
        yield from $this->paginer('/contacts', 'contacts', ['contact_type' => $type]);
    }

    /**
     * Les articles du catalogue, page après page.
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function articles(array $filtres = []): Generator
    {
        yield from $this->paginer('/items', 'items', $filtres);
    }

    /**
     * Les factures, éventuellement bornées dans le temps.
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function factures(array $filtres = []): Generator
    {
        yield from $this->paginer('/invoices', 'invoices', $filtres);
    }

    /** Le détail d'une facture, avec ses lignes — la liste ne les porte pas. */
    public function facture(string $id): array
    {
        return $this->requete()->get($this->url("/invoices/{$id}"), [
            'organization_id' => config('zoho.books.organization_id'),
        ])->throw()->json('invoice', []);
    }

    /**
     * Les factures fournisseurs (« bills »), éventuellement bornées dans le temps.
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function facturesFournisseurs(array $filtres = []): Generator
    {
        yield from $this->paginer('/bills', 'bills', $filtres);
    }

    /** Le détail d'une facture fournisseur : ses lignes ET ses règlements. */
    public function factureFournisseur(string $id): array
    {
        return $this->detail('/bills/'.rawurlencode($id), 'bill');
    }

    /**
     * Les avoirs fournisseurs (« vendor credits »).
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function avoirsFournisseurs(array $filtres = []): Generator
    {
        yield from $this->paginer('/vendorcredits', 'vendorcredits', $filtres);
    }

    /**
     * Les règlements fournisseurs (« vendor payments ») — lus pour repérer
     * ceux qui ne sont imputés à aucune facture (avances, trop-versés).
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function reglementsFournisseurs(array $filtres = []): Generator
    {
        yield from $this->paginer('/vendorpayments', 'vendorpayments', $filtres);
    }

    /**
     * Les taxes de l'organisation : le nom d'une taxe quand une pièce n'en
     * donne que l'identifiant.
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function taxes(): Generator
    {
        yield from $this->paginer('/settings/taxes', 'taxes');
    }

    /**
     * Les dépenses hors facture (« expenses »).
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function depenses(array $filtres = []): Generator
    {
        yield from $this->paginer('/expenses', 'expenses', $filtres);
    }

    /** Le détail d'une dépense, avec ses lignes et sa TVA. */
    public function depense(string $id): array
    {
        return $this->detail('/expenses/'.rawurlencode($id), 'expense');
    }

    /**
     * Le plan des comptes de l'organisation.
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function planComptable(): Generator
    {
        yield from $this->paginer('/chartofaccounts', 'chartofaccounts', ['filter_by' => 'AccountType.All']);
    }

    /**
     * Les comptes de banque et de caisse — pour savoir de quel TYPE est le
     * compte « Paid Through » d'un règlement.
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function comptesBancaires(): Generator
    {
        yield from $this->paginer('/bankaccounts', 'bankaccounts', ['filter_by' => 'Status.All']);
    }

    /**
     * L'image d'un article : ses octets et le type annoncé par Zoho, ou null
     * quand l'article n'en a pas (404).
     *
     * GET /items/{item_id}/image rend le FICHIER lui-même (pas du JSON) ; un
     * refus, lui, revient en JSON (`code`, `message`). On ne fait pas confiance
     * au type annoncé pour autant : c'est ImageProduitService qui lit les
     * octets et décide.
     *
     * La réponse est lue EN FLUX et coupée au-delà de 5 Mo : sans cela, un
     * fichier anormalement lourd chez Books serait chargé en entier en mémoire
     * avant le moindre contrôle, et l'erreur fatale qui s'ensuivrait
     * arrêterait toute la reprise au lieu d'écarter une image.
     *
     * @return array{octets: string, type: string}|null
     *
     * @throws ImageRefusee image trop lourde
     * @throws RuntimeException refus de Zoho
     */
    public function imageArticle(string $itemId): ?array
    {
        $reponse = Http::withHeaders(['Authorization' => 'Zoho-oauthtoken '.$this->jeton()])
            ->timeout(30)
            ->withOptions(['stream' => true])
            // Pas de `retry()` qui LÈVE au dernier échec : un 404 (« pas
            // d'image ») est une réponse attendue, pas une erreur.
            ->retry(2, 500, fn ($e) => ! $e instanceof RequestException || $e->response->serverError(), throw: false)
            ->get($this->url('/items/'.rawurlencode($itemId).'/image'), [
                'organization_id' => config('zoho.books.organization_id'),
            ]);

        if ($reponse->status() === 404) {
            return null;
        }

        $type = strtolower(trim(explode(';', (string) $reponse->header('Content-Type'))[0]));

        $annonce = $reponse->header('Content-Length');

        if (is_numeric($annonce) && (int) $annonce > ImageProduitService::OCTETS_MAX) {
            throw new ImageRefusee(__("L'image dépasse 5 Mo."));
        }

        // Un octet de plus que le plafond suffit à savoir qu'il est dépassé.
        $octets = $this->lireAuPlus($reponse->toPsrResponse()->getBody(), ImageProduitService::OCTETS_MAX + 1);

        if ($reponse->failed() || $type === 'application/json') {
            $json = $type === 'application/json' ? json_decode($octets, true) : null;
            $message = is_array($json) ? ($json['message'] ?? '') : '';

            throw new RuntimeException(sprintf(
                'Zoho Books a refusé l\'image de l\'article %s : %s %s',
                $itemId,
                $reponse->status(),
                is_string($message) ? $message : '',
            ));
        }

        if (strlen($octets) > ImageProduitService::OCTETS_MAX) {
            throw new ImageRefusee(__("L'image dépasse 5 Mo."));
        }

        return ['octets' => $octets, 'type' => $type];
    }

    /** Lit au plus $plafond octets du flux, sans jamais charger le reste. */
    private function lireAuPlus(StreamInterface $flux, int $plafond): string
    {
        $octets = '';

        // Un flux déjà lu ailleurs (journal des requêtes) repart du début.
        if ($flux->isSeekable()) {
            $flux->rewind();
        }

        while (! $flux->eof() && strlen($octets) < $plafond) {
            $morceau = $flux->read(min(65536, $plafond - strlen($octets)));

            if ($morceau === '') {
                break;
            }

            $octets .= $morceau;
        }

        return $octets;
    }

    /* ------------------------------------------------------------------ */

    /** Un enregistrement seul ; un refus remonte statut et message de Zoho. */
    private function detail(string $chemin, string $cle): array
    {
        $reponse = $this->requete()->get($this->url($chemin), [
            'organization_id' => config('zoho.books.organization_id'),
        ]);

        if ($reponse->failed()) {
            throw new RuntimeException(sprintf(
                'Zoho Books a refusé %s : %s %s',
                $chemin,
                $reponse->status(),
                (string) $reponse->json('message', ''),
            ));
        }

        return (array) $reponse->json($cle, []);
    }

    /**
     * @return Generator<int, array<string, mixed>>
     */
    private function paginer(string $chemin, string $cleListe, array $params = []): Generator
    {
        $page = 1;
        $pause = (int) config('zoho.books.pause_entre_pages_ms');

        do {
            $reponse = $this->requete()->get($this->url($chemin), array_merge($params, [
                'organization_id' => config('zoho.books.organization_id'),
                'page' => $page,
                'per_page' => 200,
            ]));

            if ($reponse->failed()) {
                throw new RuntimeException(sprintf(
                    'Zoho Books a refusé %s (page %d) : %s %s',
                    $chemin,
                    $page,
                    $reponse->status(),
                    (string) $reponse->json('message', ''),
                ));
            }

            // Un `yield from` sur un tableau réémettrait les clés 0, 1, 2… à
            // chaque page : les pages s'écraseraient mutuellement dès qu'un
            // appelant rassemble le générateur en tableau, et l'import ne
            // verrait qu'un enregistrement par page sans rien signaler.
            foreach ($reponse->json($cleListe, []) as $enregistrement) {
                yield $enregistrement;
            }

            $encore = (bool) $reponse->json('page_context.has_more_page', false);
            $page++;

            if ($encore && $pause > 0) {
                usleep($pause * 1000);
            }
        } while ($encore);
    }

    /**
     * Jeton d'accès, obtenu du jeton de rafraîchissement.
     *
     * La clé de cache porte l'empreinte du client : changer d'application Zoho
     * dans .env ne doit pas ressusciter le jeton de la précédente.
     */
    private function jeton(): string
    {
        $empreinte = substr(sha1((string) config('zoho.books.client_id')), 0, 12);

        return Cache::remember("zoho:books:jeton:{$empreinte}", self::DUREE_JETON_SECONDES, function (): string {
            $reponse = Http::asForm()->post(
                rtrim((string) config('zoho.books.accounts_url'), '/').'/oauth/v2/token',
                [
                    'grant_type' => 'refresh_token',
                    'client_id' => config('zoho.books.client_id'),
                    'client_secret' => config('zoho.books.client_secret'),
                    'refresh_token' => config('zoho.books.refresh_token'),
                ],
            );

            $jeton = $reponse->json('access_token');

            if (! $reponse->successful() || blank($jeton)) {
                // ⚠️ Zoho répond 200 même pour un refus : c'est l'absence
                // d'access_token qui fait foi, pas le code HTTP.
                //
                // On remonte le code d'erreur de Zoho et sa cause probable,
                // jamais le corps envoyé : il contient le secret.
                $erreur = (string) $reponse->json('error', 'réponse sans access_token');

                throw new RuntimeException(sprintf(
                    'Zoho a refusé le jeton (%s) : %s. %s',
                    $reponse->status(),
                    $erreur,
                    $this->causeProbable($erreur),
                ));
            }

            return $jeton;
        });
    }

    /**
     * Traduire le code d'erreur de Zoho en cause concrète.
     *
     * Ces trois refus se ressemblent et n'ont rien à voir : envoyer quelqu'un
     * vérifier le centre de données alors que son jeton est simplement périmé
     * lui fait perdre une heure. Chaque cas a sa piste.
     */
    private function causeProbable(string $erreur): string
    {
        return match ($erreur) {
            'invalid_client' => 'Le plus souvent le CENTRE DE DONNÉES : un compte européen ne répond pas sur '
                .'accounts.zoho.com. Vérifiez ZOHO_ACCOUNTS_URL, puis le client_id et le client_secret.',

            'invalid_code' => 'ZOHO_REFRESH_TOKEN n\'est pas un jeton de rafraîchissement valide. Deux causes '
                .'fréquentes : (1) c\'est le CODE D\'AUTORISATION qui a été collé — il a exactement la même forme, '
                .'mais ne sert qu\'une fois et expire en quelques minutes ; (2) le client_secret a été régénéré '
                .'APRÈS la création du jeton, ce qui l\'invalide. Dans les deux cas : régénérez un code, '
                .'échangez-le, et collez le champ « refresh_token » de la réponse.',

            'invalid_grant' => 'Le jeton a été révoqué côté Zoho, ou l\'application a été supprimée. Il faut en '
                .'engendrer un nouveau.',

            default => 'Vérifiez ZOHO_ACCOUNTS_URL, le client_id, le client_secret et le refresh_token.',
        };
    }

    private function requete(): PendingRequest
    {
        return Http::withHeaders(['Authorization' => 'Zoho-oauthtoken '.$this->jeton()])
            ->timeout(30)
            ->withOptions(['stream' => true])
            ->retry(2, 500);
    }

    private function url(string $chemin): string
    {
        return rtrim((string) config('zoho.books.api_url'), '/').$chemin;
    }
}
