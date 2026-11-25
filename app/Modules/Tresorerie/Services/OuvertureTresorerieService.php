<?php

namespace App\Modules\Tresorerie\Services;

use App\Core\Tenancy\TenantScope;
use App\Modules\Compta\Models\Ecriture;
use App\Modules\Compta\Services\ComptaService;
use App\Modules\Compta\Services\SoldeOuvertureService;
use App\Modules\Tresorerie\Models\CompteTresorerie;
use App\Modules\Tresorerie\Models\OperationTresorerie;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Solde d'ouverture d'UNE banque ou d'UNE caisse : ce qu'elle portait le jour
 * où l'on a commencé à la tenir ici. Le pendant, pour la trésorerie, du
 * solde d'ouverture d'un tiers (SoldeOuvertureService), dont il reprend les
 * choix :
 *
 * LA CONTREPARTIE : un compte TRANSITOIRE OU D'ATTENTE — 4497 (créditeur, au
 * passif) quand la banque est débitrice (de l'argent dessus), 3497
 * (débiteur, à l'actif) quand elle est à découvert. Pas un compte définitif :
 * la vraie contrepartie d'un solde de banque d'ouverture est TOUT le bilan
 * d'ouverture (capital, dettes, créances…), qu'une reprise de balance
 * (OuvertureService) importe d'un bloc ; une contrepartie en capital ou en
 * report à nouveau compterait ce solde deux fois ce jour-là. Le compte
 * d'attente rend l'écart VISIBLE, et le comptable le solde quand la balance
 * d'ouverture arrive — un compte d'attente doit être nul à la clôture.
 *
 * LE JOURNAL : OD, comme le solde d'ouverture d'un tiers. Ce n'est pas un
 * mouvement d'argent (journal BQ), et le journal AN est celui des clôtures et
 * des reprises de balance : le rapprochement et la position écartent les
 * à-nouveaux de CLÔTURE, il ne faut pas qu'un solde saisi ici puisse être
 * pris pour eux.
 *
 * UNE SEULE FOIS PAR COMPTE, et jamais après des mouvements : un solde
 * d'ouverture dit ce que portait le compte AVANT tout ce qu'on y tient.
 * Daté après un mouvement, il compterait deux fois ce que ce mouvement a déjà
 * apporté. Les écritures d'un solde d'ouverture ANNULÉ ne comptent pas comme
 * des mouvements (elles s'annulent). Jamais dans le futur non plus, comme
 * celui d'un tiers.
 *
 * NI SUR UN COMPTE DÉJÀ REPRIS : l'à-nouveau d'une reprise de balance
 * (OuvertureService, journal AN) EST le solde d'ouverture de ce compte. En
 * saisir un second, même daté avant lui, compterait la banque deux fois.
 *
 * MODIFIABLE ET ANNULABLE tant qu'il n'est pas pointé ni dans un exercice
 * clôturé : la modification contre-passe l'ancien À SA DATE et en passe un
 * nouveau — le grand livre garde les deux, la position ne voit que le
 * dernier.
 *
 * Verrou sur la fiche de trésorerie le temps de la saisie : deux clics
 * simultanés ne posent pas deux soldes d'ouverture (sans effet sous SQLite,
 * qui sérialise déjà les écritures).
 */
class OuvertureTresorerieService
{
    public function __construct(
        private OperationsTresorerieService $operations,
        private SoldesTresorerieService $soldes,
        private ComptaService $compta,
        private SoldeOuvertureService $ouverturesTiers,
    ) {}

    /** Le solde d'ouverture en vigueur du compte, ou null. */
    public function enVigueur(CompteTresorerie $compte): ?OperationTresorerie
    {
        return OperationTresorerie::query()
            ->where('type', OperationTresorerie::TYPE_OUVERTURE)
            ->where('compte_tresorerie_id', $compte->id)
            ->where('statut', OperationTresorerie::STATUT_VALIDE)
            ->latest('id')
            ->first();
    }

    /**
     * Ce qu'il faut à l'écran avant la saisie : le solde en vigueur, le
     * premier mouvement, et la date proposée (la veille de ce mouvement, la
     * règle de SoldeOuvertureService::dateProposee).
     *
     * @return array{ouverture: ?array<string, mixed>, premier_mouvement: ?string, date_proposee: string, date_max: string, reprise_de_balance: ?array{numero: string, date: string}}
     */
    public function contexte(CompteTresorerie $compte): array
    {
        $premier = $this->premierMouvement($compte);
        $actuelle = $this->enVigueur($compte);
        $aujourdhui = now()->toDateString();

        return [
            'ouverture' => $actuelle === null ? null : $this->operations->presenter($actuelle, detail: true),
            'premier_mouvement' => $premier,
            'date_proposee' => $this->ouverturesTiers->dateProposee($premier),
            // Au plus tard le jour du premier mouvement (aucun mouvement ne
            // doit le précéder), et jamais après aujourd'hui.
            'date_max' => $premier !== null && $premier < $aujourdhui ? $premier : $aujourdhui,
            // Non null : la reprise de balance a déjà ouvert ce compte, la
            // saisie sera refusée — l'écran le dit avant.
            'reprise_de_balance' => $this->repriseDeBalance($compte),
        ];
    }

    /**
     * @param  array{date: string, montant: float|int|string, sens?: string|null}  $data
     */
    public function saisir(CompteTresorerie $compte, array $data, ?int $auteurId = null): OperationTresorerie
    {
        return DB::transaction(function () use ($compte, $data, $auteurId) {
            $compte = $this->verrouiller($compte);

            if (($existante = $this->enVigueur($compte)) !== null) {
                $this->operations->refuser('ouverture', "Ce compte a déjà un solde d'ouverture ({$existante->code}) : modifiez-le ou annulez-le.");
            }

            return $this->ecrire($compte, $data, $auteurId);
        });
    }

    /**
     * Remplace le solde d'ouverture en vigueur : contre-passation de l'ancien
     * à sa date, puis le nouveau — tout ou rien.
     *
     * @param  array{date: string, montant: float|int|string, sens?: string|null}  $data
     */
    public function modifier(CompteTresorerie $compte, array $data, ?int $auteurId = null): OperationTresorerie
    {
        return DB::transaction(function () use ($compte, $data, $auteurId) {
            $compte = $this->verrouiller($compte);
            $existante = $this->enVigueur($compte);

            if ($existante === null) {
                $this->operations->refuser('ouverture', 'Ce compte n\'a pas de solde d\'ouverture à modifier.');
            }

            $this->operations->annuler($existante, ['motif' => 'Solde d\'ouverture modifié'], $auteurId);

            return $this->ecrire($compte, $data, $auteurId);
        });
    }

    /* ------------------------------------------------------------------ */

    private function ecrire(CompteTresorerie $compte, array $data, ?int $auteurId): OperationTresorerie
    {
        $date = $this->operations->date($data['date'] ?? null, 'date');
        $montant = $this->operations->montant($data['montant'] ?? null, 'montant');
        $sens = $data['sens'] ?? OperationTresorerie::SENS_DEBITEUR;

        if (! in_array($sens, [OperationTresorerie::SENS_DEBITEUR, OperationTresorerie::SENS_CREDITEUR], true)) {
            $this->operations->refuser('sens', 'Le sens doit être « debiteur » (de l\'argent sur le compte) ou « crediteur » (découvert).');
        }

        if (! $compte->actif) {
            $this->operations->refuser('compte', "Le compte « {$compte->libelle} » est désactivé.");
        }

        if ($sens === OperationTresorerie::SENS_CREDITEUR && ! $compte->estBanque()) {
            $this->operations->refuser('sens', 'Une caisse ne peut pas être à découvert : son solde d\'ouverture est débiteur.');
        }

        if ($date > now()->toDateString()) {
            $this->operations->refuser('date', 'Un solde d\'ouverture ne peut pas être daté dans le futur.');
        }

        if (($reprise = $this->repriseDeBalance($compte)) !== null) {
            $this->operations->refuser('ouverture', sprintf(
                'Ce compte a déjà son solde d\'ouverture : la reprise de balance %s du %s. En saisir un autre le compterait deux fois.',
                $reprise['numero'],
                Carbon::parse($reprise['date'])->format('d/m/Y'),
            ));
        }

        $premier = $this->premierMouvement($compte);

        if ($premier !== null && $premier < $date) {
            $this->operations->refuser('date', sprintf(
                'Le compte a des mouvements depuis le %s : un solde d\'ouverture se date au plus tard ce jour-là, il dit ce que le compte portait AVANT eux.',
                Carbon::parse($premier)->format('d/m/Y'),
            ));
        }

        $debiteur = $sens === OperationTresorerie::SENS_DEBITEUR;
        // Le compte d'attente prend le sens OPPOSÉ à celui de la banque.
        $attente = $this->compta->compteParCode($debiteur ? SoldeOuvertureService::ATTENTE_CREDITEUR : SoldeOuvertureService::ATTENTE_DEBITEUR);
        $compte->loadMissing('compte');

        return $this->operations->enregistrer(
            OperationTresorerie::TYPE_OUVERTURE,
            [
                'date_operation' => $date,
                'compte_tresorerie_id' => $compte->id,
                'compte_contrepartie_id' => $attente->id,
                'libelle' => mb_substr("Solde d'ouverture — {$compte->libelle}", 0, 255),
                'montant' => $montant,
                'sens' => $sens,
            ],
            Ecriture::JOURNAL_DIVERS,
            "Solde d'ouverture — {$compte->libelle}",
            [
                ['compte' => $compte->compte, 'debit' => $debiteur ? $montant : 0, 'credit' => $debiteur ? 0 : $montant, 'libelle' => "Solde d'ouverture"],
                ['compte' => $attente, 'debit' => $debiteur ? 0 : $montant, 'credit' => $debiteur ? $montant : 0, 'libelle' => mb_substr("Solde d'ouverture {$compte->libelle} — à régulariser", 0, 255)],
            ],
            $auteurId,
        );
    }

    /**
     * Date du premier mouvement du compte comptable de la trésorerie, hors
     * écritures des soldes d'ouverture (annulés : ils s'annulent ; en
     * vigueur : refusé avant d'arriver ici). Les à-nouveaux de clôture sont
     * déjà écartés par SoldesTresorerieService::lignes ; ceux d'une reprise de
     * balance comptent — ils SONT un solde d'ouverture.
     */
    private function premierMouvement(CompteTresorerie $compte): ?string
    {
        $entreprise = TenantScope::currentTenantId();

        $date = $this->soldes->lignes()
            ->where('el.compte_id', $compte->compte_id)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')
                ->from('operations_tresorerie as ot')
                ->whereColumn('ot.id', 'e.operation_tresorerie_id')
                ->where('ot.tenant_id', $entreprise)
                ->where('ot.type', OperationTresorerie::TYPE_OUVERTURE))
            ->min('e.date_ecriture');

        return $date === null ? null : substr((string) $date, 0, 10);
    }

    /**
     * L'à-nouveau d'une reprise de balance qui porte ce compte, ou null. Ceux
     * d'une CLÔTURE sont déjà écartés par SoldesTresorerieService::lignes :
     * eux reportent un historique, ils n'ouvrent rien.
     *
     * @return array{numero: string, date: string}|null
     */
    private function repriseDeBalance(CompteTresorerie $compte): ?array
    {
        $ecriture = $this->soldes->lignes()
            ->where('el.compte_id', $compte->compte_id)
            ->where('e.journal', Ecriture::JOURNAL_A_NOUVEAUX)
            ->orderBy('e.date_ecriture')
            ->orderBy('e.id')
            ->first(['e.numero', 'e.date_ecriture']);

        return $ecriture === null ? null : ['numero' => $ecriture->numero, 'date' => substr((string) $ecriture->date_ecriture, 0, 10)];
    }

    private function verrouiller(CompteTresorerie $compte): CompteTresorerie
    {
        return CompteTresorerie::whereKey($compte->id)->lockForUpdate()->with('compte')->firstOrFail();
    }
}
