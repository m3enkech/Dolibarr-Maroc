<?php

namespace App\Modules\Integrations\Zoho;

use App\Core\Format\CleDeRapprochement;
use App\Core\Tenancy\TenantScope;
use App\Modules\Compta\Models\Compte;
use App\Modules\Compta\Services\ComptaService;
use App\Modules\Integrations\Models\CorrespondanceCompte;
use App\Modules\Tresorerie\Models\CompteTresorerie;
use App\Modules\Tresorerie\Services\ComptesTresorerieService;
use InvalidArgumentException;
use RuntimeException;

/**
 * Le compte CGNC qui répond à un compte de Zoho Books.
 *
 * DEUX SOURCES, DANS CET ORDRE :
 *   1. la décision de l'entreprise (table `correspondances_comptes`, posée par
 *      `zoho:comptes --associer`) — y compris la décision de n'en avoir AUCUN ;
 *   2. la proposition versionnée (config/zoho.php, clés `comptes` et
 *      `tresorerie`).
 *
 * Rien d'autre. Un compte inconnu des deux n'est pas « rangé quelque part en
 * attendant » : la pièce qui le touche est REFUSÉE, avec le nom du compte, et
 * la simulation les liste. Un compte d'attente silencieux ferait un CPC juste
 * en apparence et faux en détail, et personne ne viendrait le vider.
 *
 * Le rapprochement des noms ignore casse, accents et espaces
 * (CleDeRapprochement) : « Office supplies » et « Office Supplies » sont le
 * même compte.
 */
class CorrespondanceComptesZoho
{
    public const ORIGINE_ENTREPRISE = 'entreprise';

    public const ORIGINE_PROPOSITION = 'proposition';

    public const ORIGINE_AUCUNE = 'aucune';

    public const FAMILLE_COMPTES = 'comptes';

    public const FAMILLE_TAXES = 'taxes';

    public const DEDUCTIBLE = 'deductible';

    public const NON_DEDUCTIBLE = 'non_deductible';

    /** Les types de comptes de Books d'où part un paiement (« Paid Through »). */
    public const TYPES_PAIEMENT = ['bank', 'cash', 'payment_clearing', 'credit_card'];

    /** @var array<int, array<string, ?string>> décisions de l'entreprise, par entreprise puis par clé */
    private array $decisions = [];

    /** @var array<int, array<string, ?string>> droit à déduction décidé par l'entreprise, par taxe */
    private array $decisionsTaxes = [];

    public function __construct(
        private ComptaService $compta,
        private ComptesTresorerieService $tresoreries,
    ) {}

    /* ------------------------------------------------------------------ */
    /*  Droit à déduction de la TVA, taxe par taxe */
    /* ------------------------------------------------------------------ */

    /**
     * La TVA portée par cette taxe de Books est-elle récupérable ?
     *
     * Par défaut oui : c'est la règle. Une taxe LISTÉE dans config/zoho.php
     * (clé `taxes`) avec `null` est « à trancher » : l'art. 106 du CGI exclut
     * du droit à déduction certains achats (produits pétroliers qui ne sont ni
     * matière première ni énergie de production, par exemple), et la réponse
     * dépend du métier de l'entreprise. La pièce est refusée tant que
     * l'entreprise n'a pas décidé (zoho:comptes --tva="…=non-deductible").
     *
     * @return array{deductible: ?bool, origine: string}
     */
    public function resoudreTva(string $nomTaxe): array
    {
        $cle = self::cle($nomTaxe);

        if ($cle === '') {
            return ['deductible' => true, 'origine' => self::ORIGINE_PROPOSITION];
        }

        $decisions = $this->decisionsTaxes();

        if (array_key_exists($cle, $decisions)) {
            return ['deductible' => $decisions[$cle] !== self::NON_DEDUCTIBLE, 'origine' => self::ORIGINE_ENTREPRISE];
        }

        foreach ((array) config('zoho.taxes', []) as $nom => $traitement) {
            if (self::cle((string) $nom) === $cle) {
                return $traitement === null
                    ? ['deductible' => null, 'origine' => self::ORIGINE_AUCUNE]
                    : ['deductible' => $traitement !== self::NON_DEDUCTIBLE, 'origine' => self::ORIGINE_PROPOSITION];
            }
        }

        return ['deductible' => true, 'origine' => self::ORIGINE_PROPOSITION];
    }

    /** @throws RuntimeException taxe dont le droit à déduction reste à trancher */
    public function tvaDeductible(string $nomTaxe): bool
    {
        ['deductible' => $deductible] = $this->resoudreTva($nomTaxe);

        if ($deductible === null) {
            $nom = trim($nomTaxe);

            throw new RuntimeException(sprintf(
                'taxe Zoho « %s » : droit à déduction à trancher (art. 106 du CGI) '
                .'— zoho:comptes --tva="%s=non-deductible" ou "=deductible"',
                $nom,
                $nom,
            ));
        }

        return $deductible;
    }

    /**
     * La décision de l'entreprise pour une taxe ; null = revenir à la proposition.
     *
     * @param  ?string  $traitement  self::DEDUCTIBLE, self::NON_DEDUCTIBLE ou null
     */
    public function deciderTva(string $nomTaxe, ?string $traitement): void
    {
        $nom = trim($nomTaxe);
        $cle = self::cle($nom);

        if ($cle === '') {
            throw new InvalidArgumentException('Nom de taxe Zoho vide.');
        }

        if ($traitement === null) {
            CorrespondanceCompte::where('source_systeme', ImportTiersZoho::SOURCE)
                ->where('famille', self::FAMILLE_TAXES)->where('cle', $cle)->delete();
        } elseif (in_array($traitement, [self::DEDUCTIBLE, self::NON_DEDUCTIBLE], true)) {
            CorrespondanceCompte::updateOrCreate(
                ['source_systeme' => ImportTiersZoho::SOURCE, 'famille' => self::FAMILLE_TAXES, 'cle' => $cle],
                ['compte_externe' => mb_substr($nom, 0, 150), 'compte_code' => $traitement],
            );
        } else {
            throw new InvalidArgumentException("Traitement « {$traitement} » inconnu : deductible ou non-deductible.");
        }

        $this->oublier();
    }

    /**
     * Les taxes de la proposition et celles que l'entreprise a tranchées.
     *
     * @return list<array{taxe: string, traitement: string, origine: string}>
     */
    public function tableauTva(): array
    {
        $noms = array_map('strval', array_keys((array) config('zoho.taxes', [])));

        foreach (CorrespondanceCompte::where('source_systeme', ImportTiersZoho::SOURCE)
            ->where('famille', self::FAMILLE_TAXES)->orderBy('compte_externe')->get() as $decision) {
            $noms[] = $decision->compte_externe;
        }

        $lignes = [];
        $vus = [];

        foreach ($noms as $nom) {
            if (isset($vus[self::cle($nom)])) {
                continue;
            }

            $vus[self::cle($nom)] = true;
            ['deductible' => $d, 'origine' => $origine] = $this->resoudreTva($nom);
            $lignes[] = [
                'taxe' => $nom,
                'traitement' => $d === null ? 'À TRANCHER : pièces refusées' : ($d ? 'déductible (34552 / 34551)' : 'NON déductible : laissée dans la charge'),
                'origine' => $origine,
            ];
        }

        return $lignes;
    }

    /**
     * Le code retenu pour ce compte et d'où il vient.
     *
     * @param  'comptes'|'tresorerie'  $famille
     * @return array{code: ?string, origine: string}
     */
    public function resoudre(string $nomZoho, string $famille = 'comptes'): array
    {
        $cle = self::cle($nomZoho);
        $decisions = $this->decisions();

        if ($cle !== '' && array_key_exists($cle, $decisions)) {
            return ['code' => $decisions[$cle], 'origine' => self::ORIGINE_ENTREPRISE];
        }

        foreach ((array) config("zoho.{$famille}", []) as $nom => $code) {
            if (self::cle((string) $nom) === $cle && $cle !== '') {
                return [
                    'code' => $code === null ? null : (string) $code,
                    'origine' => $code === null ? self::ORIGINE_AUCUNE : self::ORIGINE_PROPOSITION,
                ];
            }
        }

        return ['code' => null, 'origine' => self::ORIGINE_AUCUNE];
    }

    /**
     * Le compte de charge ou d'immobilisation d'une ligne d'achat.
     *
     * @throws RuntimeException avec une cause lisible, reprise telle quelle au rapport
     */
    public function compteDAchat(string $nomZoho): Compte
    {
        $nom = trim($nomZoho) !== '' ? trim($nomZoho) : '(sans compte)';
        ['code' => $code] = $this->resoudre($nom);

        if ($code === null) {
            throw new RuntimeException(sprintf(
                'compte Zoho « %s » sans correspondance CGNC (zoho:comptes --associer="%s=CODE")',
                $nom,
                $nom,
            ));
        }

        $compte = $this->compteActif($code, $nom);

        if (! in_array($compte->classe, [2, 6], true)) {
            throw new RuntimeException(sprintf(
                'compte Zoho « %s » associé à %s, ni charge (classe 6) ni immobilisation (classe 2)',
                $nom,
                $compte->code,
            ));
        }

        return $compte;
    }

    /**
     * Ce qui a payé : une banque ou une caisse de l'entreprise, OU le compte
     * courant d'un associé (4463) quand l'entreprise a décidé que ce compte de
     * paiement de Books (« Petty Cash » chez Media Desk) est l'argent d'un
     * associé, pas une caisse : aucune trésorerie n'a alors bougé.
     *
     * @param  ?string  $typeZoho  le type que Books donne au compte (bank, cash…), s'il est connu
     *
     * @throws RuntimeException
     */
    public function moyenDePaiement(string $nomZoho, ?string $typeZoho): CompteTresorerie|Compte
    {
        $nom = trim($nomZoho) !== '' ? trim($nomZoho) : '(sans compte de paiement)';
        ['code' => $code] = $this->resoudre($nom, 'tresorerie');

        if ($code !== null && Compte::estCompteCourantAssocie($code)) {
            return $this->compteActif($code, $nom);
        }

        return $this->tresorerie($nomZoho, $typeZoho);
    }

    /**
     * La banque ou la caisse d'où est parti l'argent.
     *
     * @param  ?string  $typeZoho  le type que Books donne au compte (bank, cash…), s'il est connu
     *
     * @throws RuntimeException
     */
    public function tresorerie(string $nomZoho, ?string $typeZoho): CompteTresorerie
    {
        $nom = trim($nomZoho) !== '' ? trim($nomZoho) : '(sans compte de paiement)';
        ['code' => $code, 'origine' => $origine] = $this->resoudre($nom, 'tresorerie');

        // Une banque est une banque : sans décision contraire, elle va sur la
        // banque par défaut. Un « null » explicite, lui, l'emporte.
        $refuseExpressement = $origine !== self::ORIGINE_AUCUNE || $this->estListe($nom, 'tresorerie');

        if ($code === null && $typeZoho === 'bank' && ! $refuseExpressement) {
            $code = $this->compta->compteParDefaut('banque')->code;
        }

        if ($code === null) {
            throw new RuntimeException(sprintf(
                'compte de paiement Zoho « %s »%s sans trésorerie correspondante (zoho:comptes --associer="%s=5141")',
                $nom,
                $typeZoho ? " ({$typeZoho})" : '',
                $nom,
            ));
        }

        $compte = $this->compteActif($code, $nom);
        $this->tresoreries->assurerComptesPrincipaux();
        $tresorerie = CompteTresorerie::where('compte_id', $compte->id)->where('actif', true)->first();

        if ($tresorerie === null) {
            throw new RuntimeException(sprintf(
                'compte de paiement Zoho « %s » associé à %s, qui n\'est ni une banque ni une caisse active, '
                .'ni un compte courant d\'associé (4463)',
                $nom,
                $compte->code,
            ));
        }

        return $tresorerie;
    }

    /**
     * Enregistre la décision de l'entreprise. `$code` null = « aucune
     * correspondance, refusez ».
     *
     * Un COMPTE DE PAIEMENT de Books (type bank, cash… ou listé sous
     * `tresorerie` dans config/zoho.php) ne peut répondre qu'à une trésorerie
     * (classe 5) ou au compte courant d'un associé (4463 et sous-comptes) :
     * l'argent est sorti de l'entreprise ou de la poche d'un associé, de nulle
     * part ailleurs. Aucun autre compte de tiers (classe 4) n'est accepté, pour
     * aucun compte de Books.
     *
     * @param  ?string  $typeZoho  le type que Books donne au compte, s'il est connu
     *
     * @throws InvalidArgumentException code absent du plan, ou interdit pour ce compte
     */
    public function associer(string $nomZoho, ?string $code, ?string $typeZoho = null): CorrespondanceCompte
    {
        $nom = trim($nomZoho);
        $cle = self::cle($nom);

        if ($cle === '') {
            throw new InvalidArgumentException('Nom de compte Zoho vide.');
        }

        if ($code !== null) {
            $code = trim($code);
            $this->compta->initialiserPlanComptable();
            $compte = Compte::where('code', $code)->first();

            if ($compte === null) {
                throw new InvalidArgumentException("Le compte {$code} n'existe pas au plan comptable de l'entreprise.");
            }

            $this->exigerCompteAdmis($nom, $compte, $typeZoho);
        }

        $correspondance = CorrespondanceCompte::updateOrCreate(
            ['source_systeme' => ImportTiersZoho::SOURCE, 'famille' => self::FAMILLE_COMPTES, 'cle' => $cle],
            ['compte_externe' => mb_substr($nom, 0, 150), 'compte_code' => $code],
        );

        $this->oublier();

        return $correspondance;
    }

    /** Un compte de Books de ce type est-il un compte de PAIEMENT (« Paid Through ») ? */
    public function estCompteDePaiement(string $nomZoho, ?string $typeZoho = null): bool
    {
        return in_array((string) $typeZoho, self::TYPES_PAIEMENT, true) || $this->estListe($nomZoho, 'tresorerie');
    }

    /** @throws InvalidArgumentException */
    private function exigerCompteAdmis(string $nom, Compte $compte, ?string $typeZoho): void
    {
        $associe = Compte::estCompteCourantAssocie($compte->code);

        if ($this->estCompteDePaiement($nom, $typeZoho)) {
            if ($compte->classe !== 5 && ! $associe) {
                throw new InvalidArgumentException(sprintf(
                    '« %s » est un compte de paiement : seule une trésorerie (classe 5) ou un compte courant '
                    .'d\'associé (4463) peut lui répondre, pas %s.',
                    $nom,
                    $compte->code,
                ));
            }

            return;
        }

        if ($compte->classe === 4 && ! $associe) {
            throw new InvalidArgumentException(sprintf(
                'Le compte de tiers %s ne peut répondre à aucun compte de Books : seul le compte courant d\'associé '
                .'(4463), et pour un compte de paiement seulement.',
                $compte->code,
            ));
        }

        // Type connu, et ce n'est pas un compte de paiement : 4463 n'y a pas sa place.
        if ($associe && $typeZoho !== null && $typeZoho !== '') {
            throw new InvalidArgumentException(sprintf(
                '« %s » (%s) n\'est pas un compte de paiement de Books : le compte courant d\'associé %s ne peut lui répondre.',
                $nom,
                $typeZoho,
                $compte->code,
            ));
        }
    }

    /** Revient à la proposition par défaut pour ce compte. */
    public function retirer(string $nomZoho): bool
    {
        $supprimes = CorrespondanceCompte::where('source_systeme', ImportTiersZoho::SOURCE)
            ->where('famille', self::FAMILLE_COMPTES)
            ->where('cle', self::cle($nomZoho))
            ->delete();

        $this->oublier();

        return $supprimes > 0;
    }

    /**
     * Le tableau de la correspondance pour une liste de comptes Zoho (ceux du
     * plan de Books), plus les décisions de l'entreprise sur des comptes que
     * la liste ne porte pas.
     *
     * @param  iterable<array{account_name?: string, account_type?: string}>  $comptesZoho
     * @return list<array{compte_zoho: string, type: string, code: string, libelle: string, origine: string}>
     */
    public function tableau(iterable $comptesZoho): array
    {
        $lignes = [];
        $vus = [];

        foreach ($comptesZoho as $compte) {
            $nom = trim((string) ($compte['account_name'] ?? ''));
            $type = (string) ($compte['account_type'] ?? '');

            if ($nom === '' || isset($vus[self::cle($nom)])) {
                continue;
            }

            $vus[self::cle($nom)] = true;
            $famille = in_array($type, self::TYPES_PAIEMENT, true) ? 'tresorerie' : 'comptes';
            $lignes[] = $this->ligne($nom, $type, $famille);
        }

        foreach (CorrespondanceCompte::where('source_systeme', ImportTiersZoho::SOURCE)->where('famille', self::FAMILLE_COMPTES)->orderBy('compte_externe')->get() as $decision) {
            if (! isset($vus[$decision->cle])) {
                $lignes[] = $this->ligne($decision->compte_externe, '', 'comptes');
            }
        }

        return $lignes;
    }

    public static function cle(string $nom): string
    {
        return mb_substr(CleDeRapprochement::nom($nom), 0, 150);
    }

    /* ------------------------------------------------------------------ */

    /** @return array{compte_zoho: string, type: string, code: string, libelle: string, origine: string} */
    private function ligne(string $nom, string $type, string $famille): array
    {
        ['code' => $code, 'origine' => $origine] = $this->resoudre($nom, $famille);

        if ($code === null && $famille === 'tresorerie' && $type === 'bank'
            && $origine === self::ORIGINE_AUCUNE && ! $this->estListe($nom, 'tresorerie')) {
            $code = $this->compta->compteParDefaut('banque')->code;
            $origine = self::ORIGINE_PROPOSITION;
        }

        $libelle = $code !== null ? (string) Compte::where('code', $code)->value('label') : '';

        return [
            'compte_zoho' => $nom,
            'type' => $type,
            'code' => $code ?? '—',
            'libelle' => $code === null ? 'AUCUNE : pièces refusées' : ($libelle !== '' ? $libelle : '⚠ absent du plan'),
            'origine' => $origine,
        ];
    }

    private function compteActif(string $code, string $nomZoho): Compte
    {
        $this->compta->initialiserPlanComptable();
        $compte = Compte::where('code', $code)->first();

        if ($compte === null) {
            throw new RuntimeException(sprintf(
                'compte Zoho « %s » associé à %s, absent du plan comptable de l\'entreprise',
                $nomZoho,
                $code,
            ));
        }

        if (! $compte->is_active) {
            throw new RuntimeException(sprintf('compte Zoho « %s » associé à %s, désactivé', $nomZoho, $code));
        }

        return $compte;
    }

    /** Le compte figure-t-il dans la proposition, fût-ce avec null ? */
    private function estListe(string $nom, string $famille): bool
    {
        $cle = self::cle($nom);

        foreach (array_keys((array) config("zoho.{$famille}", [])) as $candidat) {
            if (self::cle((string) $candidat) === $cle) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, ?string> */
    private function decisions(): array
    {
        $tenant = (int) TenantScope::currentTenantId();

        return $this->decisions[$tenant] ??= CorrespondanceCompte::where('source_systeme', ImportTiersZoho::SOURCE)
            ->where('famille', self::FAMILLE_COMPTES)
            ->pluck('compte_code', 'cle')
            ->all();
    }

    /** @return array<string, ?string> */
    private function decisionsTaxes(): array
    {
        $tenant = (int) TenantScope::currentTenantId();

        return $this->decisionsTaxes[$tenant] ??= CorrespondanceCompte::where('source_systeme', ImportTiersZoho::SOURCE)
            ->where('famille', self::FAMILLE_TAXES)
            ->pluck('compte_code', 'cle')
            ->all();
    }

    private function oublier(): void
    {
        $this->decisions = [];
        $this->decisionsTaxes = [];
    }
}
