<?php

namespace App\Modules\Integrations\Console;

use App\Core\Tenancy\TenantContext;
use App\Modules\Integrations\Zoho\ImportAchatsZoho;
use App\Modules\Integrations\Zoho\ZohoBooksClient;

/**
 * Rapatrie les achats de Zoho Books : factures fournisseurs, leurs règlements,
 * dépenses hors facture.
 *
 *   php artisan zoho:comptes client@exemple.ma                 (vérifier la correspondance d'abord)
 *   php artisan zoho:import-achats client@exemple.ma --simulation --journal=achats.csv
 *   php artisan zoho:import-achats client@exemple.ma
 *
 * À jouer APRÈS zoho:import-tiers (les fournisseurs) et zoho:import-articles.
 * Chaque compte de Books doit avoir son compte CGNC : un compte sans
 * correspondance fait refuser la pièce, et la simulation les liste tous.
 *
 * Rejouable : une pièce déjà reprise est passée, un règlement manquant est
 * ajouté à sa facture — y compris après un premier passage --sans-paiements.
 */
class ImporterAchatsZohoCommand extends CommandeImportZoho
{
    protected $signature = 'zoho:import-achats
        {email : un utilisateur de l\'entreprise de destination}
        {--simulation : joue tout puis annule ; affiche le résultat exact sans rien garder}
        {--depuis= : ne reprend que les pièces datées de ce jour ou après (AAAA-MM-JJ)}
        {--sans-paiements : n\'enregistre aucun règlement fournisseur (un rejeu sans l\'option les ajoutera)}
        {--sans-depenses : ne reprend pas les dépenses hors facture}
        {--journal= : écrit le détail ligne à ligne dans ce fichier CSV}';

    protected $description = 'Importe les factures fournisseurs, leurs règlements et les dépenses depuis Zoho Books';

    public function handle(TenantContext $contexte, ZohoBooksClient $zoho, ImportAchatsZoho $import): int
    {
        $depuis = trim((string) $this->option('depuis'));

        // Une date fausse partirait telle quelle chez Zoho, dont le refus
        // arrêterait la commande sans bilan ni journal.
        if ($depuis !== '' && ! self::dateValide($depuis)) {
            $this->error("--depuis={$depuis} : attendu une date AAAA-MM-JJ (par exemple 2025-01-01).");

            return self::FAILURE;
        }

        if ($this->preparer($contexte, $zoho) === null) {
            return self::FAILURE;
        }

        $this->line('Le stock ne bougera pas et aucune fiche d\'immobilisation ne sera créée : la reprise '
            .'écrit la comptabilité des pièces, rien d\'autre.');

        if ($depuis !== '') {
            $this->comment("--depuis borne la DATE DES PIÈCES : un règlement survenu depuis le {$depuis} sur une facture "
                .'plus ancienne n\'est pas ajouté, et les factures supprimées chez Books ne sont pas recherchées. '
                .'Un rejeu sans --depuis complète tout.');
        }

        $rapport = $import->executer([
            'simulation' => $this->simulation(),
            'avec_paiements' => ! $this->option('sans-paiements'),
            'avec_depenses' => ! $this->option('sans-depenses'),
            'depuis' => $depuis !== '' ? $depuis : null,
        ], $this->compteur('pièces'));

        $this->afficherLeBilan($rapport);

        return $this->terminer($rapport['details']);
    }

    protected function colonnesJournal(): array
    {
        return ['piece', 'zoho_id', 'numero', 'date', 'fournisseur', 'total', 'ht', 'tva', 'action', 'raison'];
    }

    protected function reserveDeSimulation(): ?string
    {
        return 'Une exception : le plan comptable, créé une fois s\'il manquait, pour que chaque transaction '
            .'annulée n\'ait pas à le refaire.';
    }

    /* ------------------------------------------------------------------ */

    private static function dateValide(string $date): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) !== 1) {
            return false;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    /** @param  array<string, mixed>  $rapport */
    private function afficherLeBilan(array $rapport): void
    {
        $f = $rapport['factures'];
        $d = $rapport['depenses'];
        $p = $rapport['paiements'];
        $mad = fn (float $v) => number_format($v, 2, ',', ' ').' MAD';

        $this->newLine();
        $this->table(
            ['', 'Reprises', 'Complétées', 'Déjà présentes', 'Ignorées', 'Refusées', 'HT', 'TVA', 'TTC'],
            [
                ['Factures fournisseurs', $f['reprises'], $f['completees'], $f['deja_presentes'], $f['ignorees'], $f['refusees'], $mad($f['ht']), $mad($f['tva']), $mad($f['ttc'])],
                ['Dépenses', $d['reprises'], '—', $d['deja_presentes'], $d['ignorees'], $d['refusees'], $mad($d['ht']), $mad($d['tva']), $mad($d['ttc'])],
            ],
        );

        $this->line(sprintf('Règlements fournisseurs repris : %d pour %s%s.', $p['repris'], $mad($p['montant']),
            $p['refuses'] > 0 ? sprintf(' — %d refusés (voir la colonne « raison »)', $p['refuses']) : ''));

        $cca = $rapport['compte_courant_associe'];

        if ($cca['depenses'] + $cca['reglements'] > 0) {
            $this->line(sprintf('Payé par un associé, passé au compte courant d\'associé (4463, journal OD, aucune trésorerie) : '
                .'%d dépense(s) et %d règlement(s) de facture pour %s.', $cca['depenses'], $cca['reglements'], $mad($cca['montant'])));
        }

        if ($rapport['avoirs_signales'] > 0) {
            $this->warn(sprintf('%d avoirs fournisseurs signalés, NON repris : le module Achats n\'a pas d\'avoir '
                .'fournisseur. Passez-les en OD ou attendez ce type de pièce.', $rapport['avoirs_signales']));
        }

        if ($rapport['avoirs_imputes']['factures'] > 0) {
            $this->warn(sprintf('%d factures soldées chez Books par avoir pour %s : leur reste dû Dolibarr (4411) dépasse '
                .'celui de Books d\'autant, jusqu\'à l\'OD de l\'avoir.', $rapport['avoirs_imputes']['factures'],
                $mad($rapport['avoirs_imputes']['montant'])));
        }

        if ($rapport['avances_signalees']['nombre'] > 0) {
            $this->warn(sprintf('%d règlements fournisseurs non imputés (avances) pour %s, NON repris : la trésorerie '
                .'de Dolibarr dépasse le relevé d\'autant. Voir les lignes « reglement » du journal.',
                $rapport['avances_signalees']['nombre'], $mad($rapport['avances_signalees']['montant'])));
        }

        foreach ($rapport['avertissements'] as $avertissement) {
            $this->warn($avertissement);
        }

        if ($rapport['exercice_clos'] !== null) {
            $this->warn(sprintf('L\'exercice %d est clôturé : toute pièce datée de %d ou avant a été refusée.',
                $rapport['exercice_clos'], $rapport['exercice_clos']));
        }

        $this->afficherLesComptesManquants($rapport['details']);
        $this->afficherQuelquesRefus($rapport['details']);
    }

    /**
     * Le refus le plus fréquent, et le seul que l'utilisateur règle d'un geste :
     * un compte de Books sans correspondance. On les rassemble.
     *
     * @param  list<array<string, string>>  $details
     */
    private function afficherLesComptesManquants(array $details): void
    {
        $manquants = [];

        foreach ($details as $d) {
            if (($d['action'] ?? '') !== 'refuse') {
                continue;
            }

            preg_match_all('/compte (?:de paiement )?Zoho « ([^»]+) »[^;]*sans (?:correspondance|trésorerie)/u', $d['raison'] ?? '', $m);

            foreach ($m[1] as $nom) {
                $manquants[$nom] = ($manquants[$nom] ?? 0) + 1;
            }
        }

        if ($manquants === []) {
            return;
        }

        arsort($manquants);
        $this->newLine();
        $this->error('Comptes de Books sans correspondance CGNC — les pièces qui les touchent sont refusées :');
        $this->table(['Compte Zoho', 'Pièces refusées'], array_map(fn ($n, $c) => [$n, $c], array_keys($manquants), $manquants));
        $this->line('  Associez-les : php artisan zoho:comptes '.$this->argument('email').' --associer="Nom du compte=CODE"');
    }

    /** @param  list<array<string, string>>  $details */
    private function afficherQuelquesRefus(array $details): void
    {
        $refus = array_values(array_filter($details, fn ($d) => ($d['action'] ?? '') === 'refuse'));

        if ($refus === []) {
            return;
        }

        $this->newLine();
        $this->error(sprintf('%d pièces refusées ou incomplètes. Ce qui est refusé n\'est PAS dans Dolibarr : '
            .'corrigez la cause puis relancez.', count($refus)));
        $this->table(
            ['Pièce', 'N°', 'Date', 'Fournisseur', 'Cause'],
            array_map(
                fn ($d) => [$d['piece'] ?? '', $d['numero'] ?? '', $d['date'] ?? '', $d['fournisseur'] ?? '', $d['raison'] ?? ''],
                array_slice($refus, 0, 10),
            ),
        );

        if (count($refus) > 10) {
            $this->line(sprintf('  … et %d autres. Le journal CSV les porte toutes.', count($refus) - 10));
        }
    }
}
