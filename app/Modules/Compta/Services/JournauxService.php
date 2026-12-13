<?php

namespace App\Modules\Compta\Services;

use App\Modules\Compta\Models\Ecriture;
use App\Modules\Compta\Rapports\LignesComptables;
use App\Modules\Compta\Rapports\Montant;
use App\Modules\Compta\Rapports\NomenclatureCgnc;
use App\Modules\Compta\Rapports\Periode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Journaux sur une période : la récapitulation de chaque journal (nombre
 * d'écritures, total débit = total crédit) et, pour le journal choisi (ou
 * tous), les écritures avec leurs lignes, paginées côté serveur.
 *
 * Un journal est une liste de PIÈCES : les à-nouveaux de clôture en font
 * partie (le journal AN les montre), contrairement aux cumuls de soldes.
 */
class JournauxService
{
    public const PAR_PAGE_MAX = 200;

    public const ECRITURES_EXPORT_MAX = 10000;

    /** DomPDF ne tient pas plus : au-delà, le PDF renvoie vers le CSV ou l'Excel. */
    public const ECRITURES_EXPORT_PDF_MAX = 1000;

    public function __construct(private LignesComptables $lignes) {}

    /**
     * Récapitulatif et écritures paginées. Avec $ecritureVisee, la page
     * demandée est remplacée par celle qui CONTIENT cette écriture (même tri),
     * pour que le renvoi « pièce » du grand livre tombe juste au-delà de la
     * première page d'un jour chargé ; meta.ecriture_trouvee dit si elle
     * figure dans la période et le journal choisis.
     *
     * @return array<string, mixed>
     */
    public function journaux(Periode $periode, ?string $journal, int $page = 1, int $parPage = 50, ?int $ecritureVisee = null): array
    {
        return $this->construire($periode, $journal, $page, min($parPage, self::PAR_PAGE_MAX), $ecritureVisee);
    }

    /**
     * Sans le plafond PAR_PAGE_MAX : l'export y passe avec toutes ses
     * écritures (sa propre limite est vérifiée avant), sinon il serait
     * tronqué en silence alors que la récapitulation porte sur la période.
     *
     * @return array<string, mixed>
     */
    private function construire(Periode $periode, ?string $journal, int $page, int $parPage, ?int $ecritureVisee = null): array
    {
        $parPage = max(1, $parPage);
        $page = max(1, $page);
        $trouvee = null;
        if ($ecritureVisee !== null) {
            // Une colonne d'entiers dans le tri exact de la liste : pas de
            // comparaison de tuples (numero, id) à écrire pour SQLite et PG.
            $rang = $this->ordonner($this->ecritures($periode, $journal))->pluck('id')->search($ecritureVisee);
            $trouvee = $rang !== false;
            if ($trouvee) {
                $page = intdiv((int) $rang, $parPage) + 1;
            }
        }

        $recap = $this->lignes->requete(avecANouveauxDeCloture: true)
            ->where('e.date_ecriture', '>=', $periode->debut())
            ->where('e.date_ecriture', '<', $periode->finExclue())
            ->groupBy('e.journal')
            ->selectRaw('e.journal, COUNT(DISTINCT e.id) as nb_ecritures, SUM(el.debit) as total_debit, SUM(el.credit) as total_credit')
            ->get()
            ->keyBy('journal');

        $journaux = [];
        $codes = array_unique([...array_keys(NomenclatureCgnc::JOURNAUX), ...$recap->keys()->all()]);
        foreach ($codes as $code) {
            $r = $recap->get($code);
            if ($r === null && ! in_array($code, Ecriture::JOURNAUX, true)) {
                continue;
            }
            $debit = Montant::centimes($r->total_debit ?? 0);
            $credit = Montant::centimes($r->total_credit ?? 0);
            $journaux[] = [
                'code' => $code,
                'libelle' => NomenclatureCgnc::JOURNAUX[$code] ?? $code,
                'nb_ecritures' => (int) ($r->nb_ecritures ?? 0),
                'total_debit' => Montant::texte($debit),
                'total_credit' => Montant::texte($credit),
                'equilibre' => $debit === $credit,
            ];
        }

        $requete = $this->ecritures($periode, $journal);
        $total = (clone $requete)->count();
        $ecritures = $this->ordonner($requete)
            ->with(['lignes' => fn ($q) => $q->orderBy('id'), 'lignes.compte:id,code,label', 'lignes.tiers:id,name'])
            ->offset(($page - 1) * $parPage)
            ->limit($parPage)
            ->get();

        $totalDebit = 0;
        $totalCredit = 0;
        foreach ($journaux as $j) {
            if ($journal === null || $j['code'] === $journal) {
                $totalDebit += Montant::centimes($j['total_debit']);
                $totalCredit += Montant::centimes($j['total_credit']);
            }
        }

        return [
            'periode' => $periode->toArray(),
            'journal' => $journal,
            'journaux' => $journaux,
            'data' => $ecritures->map(fn (Ecriture $e) => $this->ecriture($e))->all(),
            'totaux' => [
                'debit' => Montant::texte($totalDebit),
                'credit' => Montant::texte($totalCredit),
                'equilibre' => $totalDebit === $totalCredit,
            ],
            'meta' => [
                'current_page' => $page,
                'per_page' => $parPage,
                'total' => $total,
                'last_page' => max(1, (int) ceil($total / $parPage)),
                'ecriture_trouvee' => $trouvee,
            ],
        ];
    }

    /**
     * TOUTES les écritures pour l'export. Bornée selon le format :
     * ECRITURES_EXPORT_PDF_MAX pour le PDF, ECRITURES_EXPORT_MAX sinon.
     *
     * @return array<string, mixed>
     */
    public function pourExport(Periode $periode, ?string $journal, string $format = 'csv'): array
    {
        $total = $this->ecritures($periode, $journal)->count();
        if ($format === 'pdf' && $total > self::ECRITURES_EXPORT_PDF_MAX) {
            throw ValidationException::withMessages([
                'format' => sprintf('Trop d\'écritures pour un PDF (%d, au plus %d) : exportez en Excel ou en CSV, resserrez la période ou choisissez un journal.', $total, self::ECRITURES_EXPORT_PDF_MAX),
            ]);
        }
        if ($total > self::ECRITURES_EXPORT_MAX) {
            throw ValidationException::withMessages([
                'du' => sprintf('Trop d\'écritures sur la période (%d, au plus %d) : resserrez la période ou choisissez un journal.', $total, self::ECRITURES_EXPORT_MAX),
            ]);
        }

        return $this->construire($periode, $journal, 1, max(1, $total));
    }

    private function ordonner(Builder $requete): Builder
    {
        return $requete->orderBy('date_ecriture')->orderBy('numero')->orderBy('id');
    }

    private function ecritures(Periode $periode, ?string $journal): Builder
    {
        // Ecriture porte le scope d'entreprise (BelongsToTenant).
        return Ecriture::query()
            ->where('date_ecriture', '>=', $periode->debut())
            ->where('date_ecriture', '<', $periode->finExclue())
            ->when($journal !== null, fn ($q) => $q->where('journal', $journal));
    }

    /** @return array<string, mixed> */
    private function ecriture(Ecriture $e): array
    {
        $debit = 0;
        $credit = 0;
        $lignes = $e->lignes->map(function ($l) use (&$debit, &$credit) {
            $d = Montant::centimes($l->debit);
            $c = Montant::centimes($l->credit);
            $debit += $d;
            $credit += $c;

            return [
                'id' => $l->id,
                'compte' => $l->compte ? ['id' => $l->compte->id, 'code' => $l->compte->code, 'label' => $l->compte->label] : null,
                'tiers' => $l->tiers ? ['id' => $l->tiers->id, 'nom' => $l->tiers->name] : null,
                'libelle' => $l->libelle,
                'debit' => Montant::texte($d),
                'credit' => Montant::texte($c),
                'lettrage' => $l->lettrage,
            ];
        })->all();

        return [
            'id' => $e->id,
            'journal' => $e->journal,
            'numero' => $e->numero,
            'date' => $e->date_ecriture?->format('Y-m-d'),
            'libelle' => $e->libelle,
            'reference' => $e->reference,
            'total_debit' => Montant::texte($debit),
            'total_credit' => Montant::texte($credit),
            'equilibree' => $debit === $credit,
            'lignes' => $lignes,
        ];
    }
}
