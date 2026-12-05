<?php

namespace App\Modules\Integrations\Console;

use App\Core\Tenancy\TenantContext;
use App\Modules\Integrations\Zoho\ImportArticlesZoho;
use App\Modules\Integrations\Zoho\ZohoBooksClient;

/**
 * Rapatrie le catalogue de Zoho Books, images comprises.
 *
 *   php artisan zoho:import-articles client@exemple.ma --simulation
 *   php artisan zoho:import-articles client@exemple.ma
 *   php artisan zoho:import-articles client@exemple.ma --sans-images
 *
 * À jouer APRÈS les tiers et AVANT les factures : une ligne de facture qui ne
 * retrouve pas son article reste un simple libellé, invisible pour le stock et
 * pour le réappro.
 *
 * Rejouable : un article dont l'image n'a pas changé chez Books n'est pas
 * retéléchargé.
 */
class ImporterArticlesZohoCommand extends CommandeImportZoho
{
    protected $signature = 'zoho:import-articles
        {email : un utilisateur de l\'entreprise de destination}
        {--simulation : lit Zoho et affiche le résultat sans rien écrire ni télécharger}
        {--sans-images : ne reprend pas les images des articles}
        {--journal= : écrit le détail ligne à ligne dans ce fichier CSV}';

    protected $description = 'Importe le catalogue (articles et leurs images) depuis Zoho Books';

    public function handle(TenantContext $contexte, ZohoBooksClient $zoho, ImportArticlesZoho $import): int
    {
        if ($this->preparer($contexte, $zoho) === null) {
            return self::FAILURE;
        }

        $avecImages = ! $this->option('sans-images');

        $rapport = $import->executer($this->simulation(), $this->compteur('articles'), $avecImages);

        $this->afficherTotaux($rapport);

        if ($avecImages) {
            $images = $rapport['images'];
            $this->table(
                [
                    $this->simulation() ? 'Images à reprendre' : 'Images reprises',
                    'Déjà à jour',
                    'Refusées',
                    // Books n'a plus d'image pour l'article : celle qu'il avait fournie part.
                    $this->simulation() ? 'À retirer' : 'Retirées',
                ],
                [[$images['reprises'], $images['a_jour'], $images['refusees'], $images['retirees']]],
            );

            if ($images['refusees'] > 0) {
                $this->warn(sprintf(
                    '%d images refusées (voir la colonne « image » du journal et storage/logs) : '
                    .'les articles sont importés, seule leur image manque.',
                    $images['refusees'],
                ));
            }
        }

        // Une référence attribuée par la séquence, c'est un SKU que les équipes
        // ne retrouveront pas : elles chercheront « T-TN211 » et liront
        // « PR-0042 ». Ça se corrige à la main, encore faut-il le savoir.
        $sansSku = array_filter(
            $rapport['details'],
            fn ($d) => str_starts_with($d['raison'] ?? '', 'référence attribuée'),
        );

        if ($sansSku !== []) {
            $this->warn(sprintf(
                '%d articles n\'ont pas gardé leur SKU comme référence (voir la colonne « raison » du journal).',
                count($sansSku),
            ));
        }

        return $this->terminer($rapport['details']);
    }

    protected function colonnesJournal(): array
    {
        return ['zoho_id', 'sku', 'nom', 'action', 'raison', 'image'];
    }
}
