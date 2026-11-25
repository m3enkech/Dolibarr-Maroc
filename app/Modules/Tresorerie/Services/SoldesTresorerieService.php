<?php

namespace App\Modules\Tresorerie\Services;

use App\Core\Tenancy\TenantScope;
use App\Modules\Achats\Models\DocumentAchat;
use App\Modules\Compta\Models\Ecriture;
use App\Modules\Compta\Models\Exercice;
use App\Modules\Effets\Models\Effet;
use App\Modules\Tiers\Models\Tiers;
use App\Modules\Tresorerie\Models\OperationTresorerie;
use App\Modules\Ventes\Models\DocumentVente;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Soldes, flux et mouvements des comptes de trésorerie, lus au grand livre.
 *
 * Toujours sur des `compte_id` EXACTS, jamais sur un préfixe : 5141 et son
 * sous-compte 514101 sont deux banques distinctes, et `code LIKE '5141%'`
 * ferait avaler la seconde par la première.
 *
 * Service volontairement indépendant de l'écran de position : le prévisionnel
 * (lot 3) y reprendra le solde de départ et le réalisé par période (`serie`)
 * avant d'y ajouter ses échéances.
 */
class SoldesTresorerieService
{
    /** Nombre de points par défaut de chaque pas de série. */
    public const PAS = ['jour' => 90, 'semaine' => 13, 'mois' => 12];

    /** @var array<int, list<int>> écritures d'à-nouveaux de clôture, par entreprise */
    private array $aNouveauxDeCloture = [];

    /**
     * Lignes d'écriture de l'entreprise courante.
     *
     * Le filtre d'entreprise est EXPLICITE, par la jointure sur `ecritures` :
     * `ecriture_lignes` n'a pas de tenant_id, et DB::table n'applique aucun
     * scope global — l'oublier ferait lire les banques de tout le monde.
     *
     * Les à-nouveaux posés par une CLÔTURE sont écartés : ils recopient au 01/01
     * le solde que l'historique porte déjà, et le compter deux fois doublerait
     * chaque solde sommé depuis l'origine. Les à-nouveaux d'une reprise de
     * balance (OuvertureService, même journal AN) restent : eux n'ont pas
     * d'historique derrière eux. Le résultat est le solde de la balance, qui
     * part de la période ouverte À-nouveaux compris.
     */
    public function lignes(): Builder
    {
        $entreprise = TenantScope::currentTenantId()
            ?? throw new \RuntimeException('Trésorerie lue sans entreprise courante.');

        $requete = DB::table('ecriture_lignes as el')
            ->join('ecritures as e', 'e.id', '=', 'el.ecriture_id')
            ->where('e.tenant_id', $entreprise);

        $aNouveaux = $this->aNouveauxDeCloture[$entreprise] ??= Exercice::ecrituresANouveauDeCloture();

        return $aNouveaux === [] ? $requete : $requete->whereNotIn('el.ecriture_id', $aNouveaux);
    }

    /**
     * Solde (Σ débit − crédit) de chaque compte à la date incluse. Un compte
     * sans mouvement vaut 0, il est présent dans le résultat.
     *
     * @param  list<int>  $compteIds
     * @return array<int, float>
     */
    public function soldes(array $compteIds, string $au): array
    {
        $soldes = array_fill_keys($compteIds, 0.0);

        if ($compteIds === []) {
            return $soldes;
        }

        $this->lignes()
            ->whereIn('el.compte_id', $compteIds)
            ->whereDate('e.date_ecriture', '<=', $au)
            ->groupBy('el.compte_id')
            ->selectRaw('el.compte_id, SUM(el.debit) - SUM(el.credit) as solde')
            ->get()
            ->each(function ($ligne) use (&$soldes) {
                $soldes[(int) $ligne->compte_id] = round((float) $ligne->solde, 2);
            });

        return $soldes;
    }

    /**
     * Le plus bas solde du compte à partir de la date incluse : son solde ce
     * jour-là, puis après chaque jour mouvementé ensuite. C'est ce qu'une
     * sortie datée de ce jour peut prendre sans rendre le compte créditeur,
     * ni ce jour-là ni plus tard — une dépense antidatée ne doit pas creuser
     * un trou sous une sortie déjà passée.
     */
    public function soldeMinimalDepuis(int $compteId, string $date): float
    {
        $solde = $this->soldes([$compteId], $date)[$compteId];
        $minimum = $solde;

        $this->lignes()
            ->where('el.compte_id', $compteId)
            ->whereDate('e.date_ecriture', '>', $date)
            ->groupBy('e.date_ecriture')
            ->orderBy('e.date_ecriture')
            ->selectRaw('e.date_ecriture as jour, SUM(el.debit) - SUM(el.credit) as flux')
            ->get()
            ->each(function ($jour) use (&$solde, &$minimum) {
                $solde = round($solde + (float) $jour->flux, 2);
                $minimum = min($minimum, $solde);
            });

        return $minimum;
    }

    /**
     * Lignes non pointées sur un relevé bancaire, par compte, jusqu'à la date.
     *
     * Hors écritures d'une opération de trésorerie ANNULÉE (l'origine et sa
     * contre-passation) : elles s'annulent l'une l'autre et aucune banque ne
     * les portera sur un relevé — comptées, elles resteraient « à pointer »
     * pour toujours. Le rapprochement les écarte de même
     * (RapprochementBancaireService::lignesDuCompte).
     *
     * Hors écritures qui POSENT un solde (solde d'ouverture de trésorerie en
     * vigueur, à-nouveaux d'une reprise de balance) : un relevé porte des
     * mouvements, son solde de départ est un en-tête — aucune ligne ne leur
     * répond, elles resteraient « à pointer » pour toujours
     * (OperationTresorerie::ecrituresDeSoldeInitial, même règle au
     * rapprochement).
     *
     * @param  list<int>  $compteIds
     * @return array<int, int>
     */
    public function lignesNonPointees(array $compteIds, string $au): array
    {
        $nombres = array_fill_keys($compteIds, 0);

        if ($compteIds === []) {
            return $nombres;
        }

        $entreprise = TenantScope::currentTenantId();

        $this->lignes()
            ->whereIn('el.compte_id', $compteIds)
            ->whereDate('e.date_ecriture', '<=', $au)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')
                ->from('bank_statement_lines as bsl')
                ->whereColumn('bsl.ecriture_ligne_id', 'el.id'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')
                ->from('operations_tresorerie as ot')
                ->whereColumn('ot.id', 'e.operation_tresorerie_id')
                ->where('ot.tenant_id', $entreprise)
                ->where('ot.statut', OperationTresorerie::STATUT_ANNULEE))
            ->where('e.journal', '<>', Ecriture::JOURNAL_A_NOUVEAUX)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')
                ->from('operations_tresorerie as ouv')
                ->whereColumn('ouv.ecriture_id', 'e.id')
                ->where('ouv.tenant_id', $entreprise)
                ->where('ouv.type', OperationTresorerie::TYPE_OUVERTURE)
                ->where('ouv.statut', OperationTresorerie::STATUT_VALIDE))
            ->groupBy('el.compte_id')
            ->selectRaw('el.compte_id, COUNT(*) as nombre')
            ->get()
            ->each(function ($ligne) use (&$nombres) {
                $nombres[(int) $ligne->compte_id] = (int) $ligne->nombre;
            });

        return $nombres;
    }

    /**
     * Évolution du solde cumulé des comptes donnés : un point par période, y
     * compris sans mouvement, la dernière période s'arrêtant à `$au`.
     *
     * Trois requêtes quel que soit le nombre de points : le solde avant la
     * première période, puis les flux agrégés PAR JOUR (au plus 366 lignes
     * pour un an), redistribués en PHP. Regrouper par mois en SQL demanderait
     * strftime sur SQLite et to_char sur PostgreSQL.
     *
     * ENTRÉES ET SORTIES sont des flux NETS PAR ÉCRITURE sur l'ensemble des
     * comptes demandés : un virement entre deux d'entre eux (banque → caisse)
     * n'entre ni ne sort rien de l'ensemble, il pèse 0 — sur un seul compte,
     * il reste une sortie ou une entrée. Les deux écritures d'une opération
     * ANNULÉE (origine et contre-passation, souvent à des jours différents)
     * sont écartées des flux : rien n'est entré ni sorti. Sommer débits et
     * crédits gonflait les deux colonnes de chaque virement et de chaque
     * annulation, et le prévisionnel (lot 3) doit reprendre ces flux comme
     * « réalisé ». Le SOLDE, lui, suit tout le grand livre jour par jour :
     * entre une dépense et son annulation, l'argent manquait bel et bien.
     *
     * @param  list<int>  $compteIds
     * @return list<array{periode: string, debut: string, fin: string, entrees: string, sorties: string, solde: string}>
     */
    public function serie(array $compteIds, string $pas, string $au, ?int $nombre = null): array
    {
        $periodes = $this->periodes($pas, Carbon::parse($au)->startOfDay(), $nombre ?? self::PAS[$pas]);
        $debut = $periodes[0]['debut']->toDateString();

        $solde = 0.0;
        $netParJour = [];
        $fluxParJour = [];

        if ($compteIds !== []) {
            $solde = round((float) $this->lignes()
                ->whereIn('el.compte_id', $compteIds)
                ->whereDate('e.date_ecriture', '<', $debut)
                ->sum(DB::raw('el.debit - el.credit')), 2);

            // Le net de chaque écriture sur l'ensemble des comptes, puis, par
            // jour dans la base (un rang par jour, pas un par écriture) : la
            // variation du solde (tout), les entrées et les sorties (hors
            // écritures d'une opération annulée — l'origine comme la
            // contre-passation portent `operation_tresorerie_id`).
            $parEcriture = $this->lignes()
                ->whereIn('el.compte_id', $compteIds)
                ->whereDate('e.date_ecriture', '>=', $debut)
                ->whereDate('e.date_ecriture', '<=', $au)
                ->groupBy('e.date_ecriture', 'el.ecriture_id', 'e.operation_tresorerie_id')
                ->selectRaw('e.date_ecriture as jour, e.operation_tresorerie_id as operation, SUM(el.debit) - SUM(el.credit) as net');

            $neutre = 'o.id IS NOT NULL';

            DB::query()
                ->fromSub($parEcriture, 'f')
                // Entreprise répétée : DB::table n'a pas de scope.
                ->leftJoin('operations_tresorerie as o', fn ($j) => $j
                    ->on('o.id', '=', 'f.operation')
                    ->where('o.tenant_id', '=', TenantScope::currentTenantId())
                    ->where('o.statut', '=', OperationTresorerie::STATUT_ANNULEE))
                ->groupBy('f.jour')
                ->selectRaw(
                    "f.jour, SUM(f.net) as net,
                    SUM(CASE WHEN {$neutre} THEN 0 WHEN f.net > 0 THEN f.net ELSE 0 END) as entrees,
                    SUM(CASE WHEN {$neutre} THEN 0 WHEN f.net < 0 THEN -f.net ELSE 0 END) as sorties",
                )
                ->get()
                ->each(function ($ligne) use (&$netParJour, &$fluxParJour) {
                    $jour = substr((string) $ligne->jour, 0, 10);
                    $netParJour[$jour] = (float) $ligne->net;
                    $fluxParJour[$jour] = [(float) $ligne->entrees, (float) $ligne->sorties];
                });
        }

        $points = [];

        foreach ($periodes as $periode) {
            $entrees = 0.0;
            $sorties = 0.0;
            $net = 0.0;

            for ($jour = $periode['debut']->copy(); $jour->lte($periode['fin']); $jour->addDay()) {
                [$entree, $sortie] = $fluxParJour[$jour->toDateString()] ?? [0.0, 0.0];
                $entrees += $entree;
                $sorties += $sortie;
                $net += $netParJour[$jour->toDateString()] ?? 0.0;
            }

            $solde = round($solde + $net, 2);

            $points[] = [
                'periode' => $periode['cle'],
                'debut' => $periode['debut']->toDateString(),
                'fin' => $periode['fin']->toDateString(),
                'entrees' => self::montant($entrees),
                'sorties' => self::montant($sorties),
                'solde' => self::montant($solde),
            ];
        }

        return $points;
    }

    /**
     * Mouvements d'UN compte, paginés, avec le solde cumulé après chaque ligne.
     *
     * L'ordre est chronologique strict (date, écriture, ligne) : c'est lui qui
     * définit le solde cumulé, et il départage deux écritures du même jour. Le
     * solde de la première ligne d'une page est relu en base (somme de tout ce
     * qui la précède dans cet ordre), puis déroulé ligne à ligne : il est donc
     * juste d'une page à l'autre, quel que soit le sens de lecture ou la
     * période filtrée — la période restreint ce qu'on montre, pas le solde.
     *
     * @return array{data: list<array<string, mixed>>, meta: array<string, mixed>}
     */
    public function mouvements(int $compteId, ?string $du, ?string $au, int $page, int $parPage, bool $recentsDabord): array
    {
        $requete = $this->lignes()
            ->where('el.compte_id', $compteId)
            ->when($du, fn ($q) => $q->whereDate('e.date_ecriture', '>=', $du))
            ->when($au, fn ($q) => $q->whereDate('e.date_ecriture', '<=', $au));

        $total = (clone $requete)->count();
        $sens = $recentsDabord ? 'desc' : 'asc';

        $lignes = (clone $requete)
            ->select([
                'el.id', 'el.ecriture_id', 'el.libelle as libelle_ligne', 'el.debit', 'el.credit', 'el.tiers_id',
                'e.date_ecriture', 'e.journal', 'e.numero', 'e.libelle', 'e.reference', 'e.document_vente_id',
                'e.operation_tresorerie_id',
            ])
            ->orderBy('e.date_ecriture', $sens)
            ->orderBy('el.ecriture_id', $sens)
            ->orderBy('el.id', $sens)
            ->forPage($page, $parPage)
            ->get();

        $data = [];

        if ($lignes->isNotEmpty()) {
            $premiere = $lignes->first();
            $solde = $this->soldeApres($compteId, $premiere);
            $pieces = $this->piecesLiees($lignes);
            $tiers = $this->tiersDesEcritures($lignes);
            $pointees = DB::table('bank_statement_lines')
                ->whereIn('ecriture_ligne_id', $lignes->pluck('id'))
                ->pluck('ecriture_ligne_id')
                ->map(fn ($id) => (int) $id)
                ->flip();
            $fluxPrecedent = 0.0;

            foreach ($lignes as $i => $ligne) {
                $flux = round((float) $ligne->debit - (float) $ligne->credit, 2);

                if ($i > 0) {
                    // Récent d'abord : on remonte le temps, la ligne précédente
                    // (plus récente) est retirée. Chronologique : on l'ajoute.
                    $solde = $recentsDabord
                        ? round($solde - $fluxPrecedent, 2)
                        : round($solde + $flux, 2);
                }
                $fluxPrecedent = $flux;

                $data[] = [
                    'id' => (int) $ligne->id,
                    'ecriture_id' => (int) $ligne->ecriture_id,
                    'date' => substr((string) $ligne->date_ecriture, 0, 10),
                    'journal' => $ligne->journal,
                    'numero' => $ligne->numero,
                    'libelle' => $ligne->libelle_ligne ?: $ligne->libelle,
                    'reference' => $ligne->reference,
                    'piece' => $pieces[(int) $ligne->ecriture_id] ?? null,
                    'tiers' => $tiers[(int) $ligne->ecriture_id] ?? null,
                    'debit' => self::montant((float) $ligne->debit),
                    'credit' => self::montant((float) $ligne->credit),
                    'solde' => self::montant($solde),
                    'pointee' => $pointees->has((int) $ligne->id),
                ];
            }
        }

        $derniere = max(1, (int) ceil($total / $parPage));
        $veille = $du !== null ? Carbon::parse($du)->subDay()->toDateString() : null;

        return [
            'data' => $data,
            'meta' => [
                'current_page' => $page,
                'last_page' => $derniere,
                'per_page' => $parPage,
                'total' => $total,
                'from' => $data === [] ? null : ($page - 1) * $parPage + 1,
                'to' => $data === [] ? null : ($page - 1) * $parPage + count($data),
                'ordre' => $recentsDabord ? 'desc' : 'asc',
                // Solde avant la période affichée et à sa fin : les bornes du
                // relevé, quel que soit le nombre de pages.
                'solde_debut' => self::montant($veille !== null ? $this->soldes([$compteId], $veille)[$compteId] : 0.0),
                'solde_fin' => self::montant($this->soldes([$compteId], $au ?? now()->toDateString())[$compteId]),
            ],
        ];
    }

    /**
     * Le compte de transit des chèques (5111) décomposé : ce qu'il porte en
     * chèques REÇUS pas encore remis, et en chèques ÉMIS qu'aucune banque n'a
     * encore supportés.
     *
     * Un solde net ne suffit pas : jusqu'au 24/11/2026, un chèque émis sans
     * banque choisie (règlement fournisseur, remboursement d'avoir) était
     * crédité en 5111. Depuis, il part sur la banque par défaut
     * (ComptaService::cleDuMode), mais ces écritures-là ne sont pas réécrites
     * et restent en 5111 jusqu'à ce que le comptable constate leur débit.
     * 5 000 reçus et 3 000 émis donnaient « 2 000 de chèques reçus », et les
     * 3 000 qui sortiront de la banque n'apparaissaient nulle part.
     *
     * Chaque ligne est classée par son écriture :
     *   - écriture d'une REMISE de chèques (bordereau de la trésorerie) ou de
     *     son annulation : elle ne touche que les chèques REÇUS — crédit =
     *     reçus remis, débit = reçus rendus au transit par la contre-passation.
     *     Sans cette règle, l'annulation (D 5111 / C banque) passait pour le
     *     débit d'un chèque émis et faisait tomber les « émis » sous zéro ;
     *   - écriture d'une RECETTE hors facture reçue par chèque (D 5111) ou de
     *     son annulation : de même, que des chèques REÇUS — débit = reçu,
     *     crédit = reçu annulé (et non un chèque émis) ;
     *   - à-nouveau de reprise : un solde d'ouverture, débiteur = reçus,
     *     créditeur = émis ;
     *   - contrepartie en classe 5 (remise saisie à la main, ou débit du
     *     chèque émis constaté par une OD) : un VIREMENT, qui SOLDE la part
     *     concernée — crédit = reçus remis, débit = émis débités ;
     *   - sinon (contrepartie client, fournisseur…) : un RÈGLEMENT, débit =
     *     chèque reçu, crédit = chèque émis.
     * reçus − émis redonne exactement le solde du compte.
     *
     * @return array{recus: float, emis: float}
     */
    public function transitCheques(int $compteId, string $au): array
    {
        // Entreprise répétée dans la sous-requête : DB::table n'a pas de scope,
        // et rien ici ne doit pouvoir lire la pièce d'une autre entreprise.
        $remise = '(EXISTS (SELECT 1 FROM operations_tresorerie o WHERE o.id = e.operation_tresorerie_id'
            .' AND o.tenant_id = e.tenant_id AND o.type IN (?, ?)))';
        $virement = '(e.journal <> ? AND EXISTS (SELECT 1 FROM ecriture_lignes t JOIN comptes c ON c.id = t.compte_id'
            .' WHERE t.ecriture_id = el.ecriture_id AND t.id <> el.id AND c.classe = 5))';

        $sommes = $this->lignes()
            ->where('el.compte_id', $compteId)
            ->whereDate('e.date_ecriture', '<=', $au)
            ->selectRaw(
                "COALESCE(SUM(CASE WHEN {$remise} THEN el.debit WHEN {$virement} THEN 0 ELSE el.debit END), 0) as recus,"
                ." COALESCE(SUM(CASE WHEN {$remise} THEN el.credit WHEN {$virement} THEN el.credit ELSE 0 END), 0) as remis,"
                ." COALESCE(SUM(CASE WHEN {$remise} THEN 0 WHEN {$virement} THEN 0 ELSE el.credit END), 0) as emis,"
                ." COALESCE(SUM(CASE WHEN {$remise} THEN 0 WHEN {$virement} THEN el.debit ELSE 0 END), 0) as debites",
                array_merge(...array_fill(0, 4, [OperationTresorerie::TYPE_REMISE, OperationTresorerie::TYPE_RECETTE, Ecriture::JOURNAL_A_NOUVEAUX])),
            )
            ->first();

        return [
            'recus' => round((float) $sommes->recus - (float) $sommes->remis, 2),
            'emis' => round((float) $sommes->emis - (float) $sommes->debites, 2),
        ];
    }

    /**
     * Un montant tel qu'un MESSAGE le dit à l'utilisateur : « 3 600,00 MAD »,
     * à la française, espaces insécables (le montant ne se coupe pas en fin
     * de ligne), et non le « 3600.00 » de l'API. Le seul format des montants
     * dans les messages d'erreur de la trésorerie : l'écran les affiche tels
     * quels, sans pouvoir les reformater.
     */
    public static function lisible(float $valeur): string
    {
        $arrondi = round($valeur, 2);

        return number_format($arrondi == 0 ? 0.0 : $arrondi, 2, ',', "\u{00A0}")."\u{00A0}MAD";
    }

    public static function montant(float $valeur): string
    {
        // round() d'abord : number_format d'un -0.004 afficherait « -0.00 ».
        $arrondi = round($valeur, 2);

        return number_format($arrondi == 0 ? 0.0 : $arrondi, 2, '.', '');
    }

    /** Solde du compte après la ligne donnée, dans l'ordre chronologique strict. */
    private function soldeApres(int $compteId, object $ligne): float
    {
        $date = substr((string) $ligne->date_ecriture, 0, 10);
        $ecriture = (int) $ligne->ecriture_id;
        $id = (int) $ligne->id;

        return round((float) $this->lignes()
            ->where('el.compte_id', $compteId)
            ->where(fn ($q) => $q
                ->whereDate('e.date_ecriture', '<', $date)
                ->orWhere(fn ($meme) => $meme
                    ->whereDate('e.date_ecriture', '=', $date)
                    ->where(fn ($avant) => $avant
                        ->where('el.ecriture_id', '<', $ecriture)
                        ->orWhere(fn ($x) => $x->where('el.ecriture_id', $ecriture)->where('el.id', '<=', $id)))))
            ->sum(DB::raw('el.debit - el.credit')), 2);
    }

    /**
     * Pièce à ouvrir depuis chaque écriture de la page. Une écriture de vente
     * porte document_vente_id ; un règlement fournisseur et le mouvement d'un
     * effet ne portent que leur référence (code de la facture d'achat, de
     * l'effet), que l'on résout ici ; une opération de trésorerie (dépense,
     * virement, remise…) porte operation_tresorerie_id, sur son écriture
     * d'origine comme sur sa contre-passation — quatre requêtes par page,
     * scopées.
     *
     * @return array<int, array{type: string, id: int, code: string, nature: string, annulee?: bool}>
     */
    private function piecesLiees($lignes): array
    {
        $ventes = DocumentVente::withTrashed()
            ->whereIn('id', $lignes->pluck('document_vente_id')->filter()->unique())
            ->get(['id', 'code', 'type'])
            ->keyBy('id');

        $operations = OperationTresorerie::query()
            ->whereIn('id', $lignes->pluck('operation_tresorerie_id')->filter()->unique())
            ->get(['id', 'code', 'type', 'statut'])
            ->keyBy('id');

        $references = $lignes->whereNull('document_vente_id')->whereNull('operation_tresorerie_id')->pluck('reference')->filter()->unique()->values();
        $achats = $references->isEmpty() ? collect() : DocumentAchat::withTrashed()
            ->whereIn('code', $references)->get(['id', 'code', 'type'])->keyBy('code');
        $effets = $references->isEmpty() ? collect() : Effet::query()
            ->whereIn('code', $references)->get(['id', 'code', 'type'])->keyBy('code');

        $pieces = [];

        foreach ($lignes as $ligne) {
            $piece = null;

            if ($ligne->document_vente_id !== null && ($vente = $ventes->get((int) $ligne->document_vente_id))) {
                $piece = ['type' => 'vente', 'id' => $vente->id, 'code' => $vente->code, 'nature' => $vente->type];
            } elseif ($ligne->operation_tresorerie_id !== null && ($operation = $operations->get((int) $ligne->operation_tresorerie_id))) {
                $piece = [
                    'type' => 'operation',
                    'id' => $operation->id,
                    'code' => $operation->code,
                    'nature' => $operation->type,
                    'annulee' => $operation->estAnnulee(),
                ];
            } elseif ($ligne->reference !== null && ($achat = $achats->get($ligne->reference))) {
                $piece = ['type' => 'achat', 'id' => $achat->id, 'code' => $achat->code, 'nature' => $achat->type];
            } elseif ($ligne->reference !== null && ($effet = $effets->get($ligne->reference))) {
                $piece = ['type' => 'effet', 'id' => $effet->id, 'code' => $effet->code, 'nature' => $effet->type];
            }

            $pieces[(int) $ligne->ecriture_id] = $piece;
        }

        return $pieces;
    }

    /**
     * Tiers de chaque écriture : la ligne de banque n'en porte pas, c'est la
     * contrepartie (3421 client, 4411 fournisseur…) qui le désigne.
     *
     * @return array<int, array{id: int, name: string}>
     */
    private function tiersDesEcritures($lignes): array
    {
        $parEcriture = [];

        $this->lignes()
            ->whereIn('el.ecriture_id', $lignes->pluck('ecriture_id')->unique()->values())
            ->whereNotNull('el.tiers_id')
            ->orderBy('el.id')
            ->get(['el.ecriture_id', 'el.tiers_id'])
            ->each(function ($l) use (&$parEcriture) {
                $parEcriture[(int) $l->ecriture_id] ??= (int) $l->tiers_id;
            });

        $noms = Tiers::withTrashed()->whereIn('id', array_unique($parEcriture))->pluck('name', 'id');

        return collect($parEcriture)
            ->filter(fn ($tiersId) => $noms->has($tiersId))
            ->map(fn ($tiersId) => ['id' => $tiersId, 'name' => $noms[$tiersId]])
            ->all();
    }

    /** @return list<array{cle: string, debut: Carbon, fin: Carbon}> */
    private function periodes(string $pas, Carbon $fin, int $nombre): array
    {
        $periodes = [];

        for ($i = $nombre - 1; $i >= 0; $i--) {
            [$debut, $finPeriode, $cle] = match ($pas) {
                'jour' => [$j = $fin->copy()->subDays($i), $j->copy(), $j->toDateString()],
                'semaine' => [
                    $d = $fin->copy()->startOfWeek(Carbon::MONDAY)->subWeeks($i),
                    $d->copy()->addDays(6),
                    $d->format('o-\WW'),
                ],
                'mois' => [
                    $d = $fin->copy()->startOfMonth()->subMonthsNoOverflow($i),
                    $d->copy()->endOfMonth()->startOfDay(),
                    $d->format('Y-m'),
                ],
            };

            // La période en cours s'arrête à la date demandée : pas de futur.
            $periodes[] = ['cle' => $cle, 'debut' => $debut, 'fin' => $finPeriode->gt($fin) ? $fin->copy() : $finPeriode];
        }

        return $periodes;
    }
}
