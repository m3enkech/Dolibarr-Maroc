<?php

namespace App\Modules\Compta\Services;

use App\Modules\Compta\Rapports\LignesComptables;
use App\Modules\Compta\Rapports\Montant;
use App\Modules\Compta\Rapports\Periode;
use Illuminate\Database\Query\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Grand livre : pour chaque compte retenu (un compte, une plage, une classe,
 * un tiers), le solde à la date de début puis chaque ligne de la période avec
 * son solde progressif. Paginé CÔTÉ SERVEUR : le solde progressif de la
 * première ligne d'une page part du solde d'ouverture du compte augmenté de
 * toutes les lignes qui la précèdent (une requête d'agrégat, pas un parcours).
 *
 * Ordre : code du compte, date, écriture, ligne — stable d'une page à l'autre.
 */
class GrandLivreService
{
    public const PAR_PAGE_MAX = 500;

    /** Au-delà, l'export CSV / XLSX demande de resserrer la période. */
    public const LIGNES_EXPORT_MAX = 20000;

    /** DomPDF ne tient pas plus : au-delà, le PDF renvoie vers le CSV ou l'Excel. */
    public const LIGNES_EXPORT_PDF_MAX = 3000;

    public function __construct(
        private ComptaService $compta,
        private LignesComptables $lignes,
        private BalanceService $balance,
    ) {}

    /**
     * @param  array{classe?: ?int, compte?: ?string, compte_de?: ?string, compte_a?: ?string, tiers_id?: ?int}  $filtres
     * @return array<string, mixed>
     */
    public function grandLivre(Periode $periode, array $filtres, int $page = 1, int $parPage = 100): array
    {
        return $this->construire($periode, $filtres, $page, min($parPage, self::PAR_PAGE_MAX));
    }

    /**
     * Le grand livre sur une page de $parPage lignes. Le plafond PAR_PAGE_MAX
     * est posé par grandLivre() ; l'export passe ici SANS lui (il a sa propre
     * limite), sinon il serait tronqué en silence alors que les totaux par
     * compte, eux, portent sur toute la période.
     *
     * @return array<string, mixed>
     */
    private function construire(Periode $periode, array $filtres, int $page, int $parPage): array
    {
        $this->compta->initialiserPlanComptable();
        $parPage = max(1, $parPage);
        $page = max(1, $page);

        $comptes = $this->balance->soldesParCompte($periode, $filtres);
        $parId = [];
        foreach ($comptes as $c) {
            $parId[$c['compte_id']] = $c;
        }

        $total = $this->lignesPeriode($periode, $filtres)->count();
        $rangees = $this->lignesPeriode($periode, $filtres)
            ->leftJoin('tiers as t', 't.id', '=', 'el.tiers_id')
            ->select([
                'el.id', 'el.compte_id', 'el.ecriture_id', 'el.libelle', 'el.debit', 'el.credit', 'el.lettrage', 'el.tiers_id',
                'e.date_ecriture', 'e.journal', 'e.numero', 'e.reference', 'e.libelle as ecriture_libelle',
                'c.code', 't.name as tiers_nom',
            ])
            ->tap(fn (Builder $q) => $this->ordonner($q))
            ->offset(($page - 1) * $parPage)
            ->limit($parPage)
            ->get();

        // Solde de départ de la première ligne : ouverture + lignes antérieures
        // du même compte dans la période. Les comptes suivants de la page
        // commencent à leur première ligne, donc à leur ouverture.
        // Si des lignes du même compte précèdent la première de la page, la
        // page CONTINUE ce compte (meta.suite_compte_id) : l'interface n'y
        // répète pas le solde d'ouverture.
        $soldes = [];
        $suiteCompteId = null;
        if ($rangees->isNotEmpty()) {
            $premiere = $rangees->first();
            [$cumul, $nbAvant] = $this->cumulAvant($periode, $filtres, $premiere);
            $soldes[(int) $premiere->compte_id] = ($parId[(int) $premiere->compte_id]['ouverture'] ?? 0) + $cumul;
            $suiteCompteId = $nbAvant > 0 ? (int) $premiere->compte_id : null;
        }

        $lignes = $rangees->map(function ($r) use (&$soldes, $parId) {
            $compteId = (int) $r->compte_id;
            $soldes[$compteId] ??= $parId[$compteId]['ouverture'] ?? 0;
            $debit = Montant::centimes($r->debit);
            $credit = Montant::centimes($r->credit);
            $soldes[$compteId] += $debit - $credit;

            return [
                'id' => (int) $r->id,
                'compte_id' => $compteId,
                'compte' => (string) $r->code,
                'date' => LignesComptables::jour($r->date_ecriture),
                'journal' => (string) $r->journal,
                'ecriture_id' => (int) $r->ecriture_id,
                'piece' => (string) $r->numero,
                'reference' => $r->reference,
                'libelle' => $r->libelle ?: $r->ecriture_libelle,
                'tiers' => $r->tiers_id ? ['id' => (int) $r->tiers_id, 'nom' => $r->tiers_nom] : null,
                'debit' => Montant::texte($debit),
                'credit' => Montant::texte($credit),
                'solde' => Montant::texte($soldes[$compteId]),
                'lettrage' => $r->lettrage,
            ];
        })->values()->all();

        $totaux = ['ouverture' => 0, 'debit' => 0, 'credit' => 0];
        foreach ($comptes as $c) {
            $totaux['ouverture'] += $c['ouverture'];
            $totaux['debit'] += $c['debit'];
            $totaux['credit'] += $c['credit'];
        }

        return [
            'periode' => $periode->toArray(),
            'filtres' => $filtres,
            'comptes' => array_map(fn (array $c) => [
                'compte_id' => $c['compte_id'],
                'code' => $c['code'],
                'label' => $c['label'],
                'classe' => $c['classe'],
                'solde_ouverture' => Montant::texte($c['ouverture']),
                'total_debit' => Montant::texte($c['debit']),
                'total_credit' => Montant::texte($c['credit']),
                'solde_cloture' => Montant::texte($c['ouverture'] + $c['debit'] - $c['credit']),
            ], $comptes),
            'data' => $lignes,
            'totaux' => [
                'solde_ouverture' => Montant::texte($totaux['ouverture']),
                'debit' => Montant::texte($totaux['debit']),
                'credit' => Montant::texte($totaux['credit']),
                'solde_cloture' => Montant::texte($totaux['ouverture'] + $totaux['debit'] - $totaux['credit']),
            ],
            'meta' => [
                'current_page' => $page,
                'per_page' => $parPage,
                'total' => $total,
                'last_page' => max(1, (int) ceil($total / $parPage)),
                'suite_compte_id' => $suiteCompteId,
            ],
        ];
    }

    /**
     * TOUTES les lignes, groupées par compte, pour l'export. Bornée selon le
     * format : LIGNES_EXPORT_PDF_MAX pour le PDF, LIGNES_EXPORT_MAX sinon.
     *
     * @return array<string, mixed>
     */
    public function pourExport(Periode $periode, array $filtres, string $format = 'csv'): array
    {
        $total = $this->lignesPeriode($periode, $filtres)->count();
        if ($format === 'pdf' && $total > self::LIGNES_EXPORT_PDF_MAX) {
            throw ValidationException::withMessages([
                'format' => sprintf('Trop de lignes pour un PDF (%d, au plus %d) : exportez en Excel ou en CSV, ou resserrez la période ou les comptes.', $total, self::LIGNES_EXPORT_PDF_MAX),
            ]);
        }
        if ($total > self::LIGNES_EXPORT_MAX) {
            throw ValidationException::withMessages([
                'du' => sprintf('Trop de lignes sur la période (%d, au plus %d) : resserrez la période ou les comptes pour exporter le grand livre.', $total, self::LIGNES_EXPORT_MAX),
            ]);
        }

        return $this->construire($periode, $filtres, 1, max(1, $total));
    }

    private function lignesPeriode(Periode $periode, array $filtres): Builder
    {
        $requete = $this->lignes->requete()
            ->where('e.date_ecriture', '>=', $periode->debut())
            ->where('e.date_ecriture', '<', $periode->finExclue());
        BalanceService::filtrer($requete, $filtres);

        return $requete;
    }

    private function ordonner(Builder $requete): void
    {
        $requete->orderBy('c.code')->orderBy('e.date_ecriture')->orderBy('e.id')->orderBy('el.id');
    }

    /**
     * Σ (débit − crédit) et nombre des lignes du même compte qui précèdent
     * $ligne dans la période.
     *
     * @return array{0: int, 1: int}
     */
    private function cumulAvant(Periode $periode, array $filtres, object $ligne): array
    {
        $date = $ligne->date_ecriture;
        $ecriture = (int) $ligne->ecriture_id;
        $id = (int) $ligne->id;

        $somme = $this->lignesPeriode($periode, $filtres)
            ->where('el.compte_id', (int) $ligne->compte_id)
            ->where(fn (Builder $q) => $q
                ->where('e.date_ecriture', '<', $date)
                ->orWhere(fn (Builder $q) => $q->where('e.date_ecriture', '=', $date)->where('e.id', '<', $ecriture))
                ->orWhere(fn (Builder $q) => $q->where('e.date_ecriture', '=', $date)->where('e.id', '=', $ecriture)->where('el.id', '<', $id)))
            ->selectRaw('SUM(el.debit) - SUM(el.credit) as solde, COUNT(*) as nb')
            ->first();

        return [Montant::centimes($somme->solde ?? 0), (int) ($somme->nb ?? 0)];
    }
}
