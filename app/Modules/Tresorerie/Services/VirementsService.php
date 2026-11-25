<?php

namespace App\Modules\Tresorerie\Services;

use App\Modules\Compta\Models\Ecriture;
use App\Modules\Tresorerie\Models\CompteTresorerie;
use App\Modules\Tresorerie\Models\OperationTresorerie;
use Illuminate\Support\Facades\DB;

/**
 * Virements entre deux comptes de trésorerie de l'entreprise : banque →
 * banque, banque → caisse (retrait d'espèces), caisse → banque (versement
 * d'espèces), et caisse → caisse (transfert de fonds).
 *
 * LE SCHÉMA CGNC RETENU : une écriture DIRECTE, au journal BQ,
 *   D compte de destination / C compte source.
 * Le CGNC prévoit 5115 « Virements de fonds » comme compte de LIAISON quand
 * chaque banque et chaque caisse tient SON journal : le journal de la source
 * passe C banque A / D 5115 sur l'avis de débit, celui de la destination
 * D banque B / C 5115 sur l'avis de crédit, et 5115 revient à zéro — sans
 * lui, chacun des deux journaux enregistrerait le virement entier, en
 * double. Ici, toutes les banques et caisses partagent le journal BQ (comme
 * les règlements) et le virement naît d'UNE saisie : une seule écriture le
 * porte, il n'y a rien à dédoublonner. Passer par 5115 ajouterait deux
 * écritures pour la même pièce, un solde transitoire hors position (classe 5
 * sans fiche) et deux lignes de plus à rapprocher, pour aucune information.
 * Les deux banques voient leur mouvement à la même date ; si la banque
 * créditrice le passe un jour plus tard, le rapprochement le montre (date du
 * relevé), le montant reste juste.
 *
 * UNE CAISSE N'EST JAMAIS CRÉDITRICE : un versement ou un transfert qui en
 * part ne prend pas plus qu'elle ne porte (comme une dépense en espèces).
 */
class VirementsService
{
    public const NATURES = ['virement', 'retrait', 'versement', 'transfert'];

    public function __construct(private OperationsTresorerieService $operations) {}

    /** banque→banque = virement, banque→caisse = retrait, caisse→banque = versement, caisse→caisse = transfert. */
    public static function nature(?string $source, ?string $destination): string
    {
        return match ([$source, $destination]) {
            [CompteTresorerie::TYPE_BANQUE, CompteTresorerie::TYPE_CAISSE] => 'retrait',
            [CompteTresorerie::TYPE_CAISSE, CompteTresorerie::TYPE_BANQUE] => 'versement',
            [CompteTresorerie::TYPE_CAISSE, CompteTresorerie::TYPE_CAISSE] => 'transfert',
            default => 'virement',
        };
    }

    /**
     * @param  array{
     *     compte_source_id: int|string, compte_destination_id: int|string, date: string,
     *     montant: float|int|string, libelle?: string|null, reference?: string|null,
     * }  $data
     */
    public function virer(array $data, ?int $auteurId = null): OperationTresorerie
    {
        $date = $this->operations->date($data['date'] ?? null, 'date');
        $montant = $this->operations->montant($data['montant'] ?? null, 'montant');
        // Scopées et actives : le compte d'une autre entreprise est « inexistant ».
        $source = $this->operations->tresorerie($data['compte_source_id'] ?? null, 'compte_source_id');
        $destination = $this->operations->tresorerie($data['compte_destination_id'] ?? null, 'compte_destination_id');

        if ($source->id === $destination->id || (int) $source->compte_id === (int) $destination->compte_id) {
            $this->operations->refuser('compte_destination_id', 'Un virement va d\'un compte vers un AUTRE compte.');
        }

        $nature = self::nature($source->type, $destination->type);
        $libelle = trim((string) ($data['libelle'] ?? ''));
        $libelle = $libelle !== '' ? mb_substr($libelle, 0, 255) : mb_substr(sprintf(
            '%s %s → %s',
            ['virement' => 'Virement', 'retrait' => 'Retrait d\'espèces', 'versement' => 'Versement d\'espèces', 'transfert' => 'Transfert de fonds'][$nature],
            $source->libelle,
            $destination->libelle,
        ), 0, 255);
        $reference = trim((string) ($data['reference'] ?? ''));

        $this->operations->exigerExerciceOuvert($date, 'date');

        // Une caisse n'est jamais créditrice : un versement ou un transfert ne
        // prend pas plus que ce qu'elle porte, à sa date et ensuite. Contrôlé
        // dans la transaction, caisse verrouillée jusqu'à l'écriture.
        return DB::transaction(fn () => $this->enregistrer($source, $destination, $date, $montant, $nature, $libelle, $reference, $auteurId));
    }

    private function enregistrer(
        CompteTresorerie $source,
        CompteTresorerie $destination,
        string $date,
        float $montant,
        string $nature,
        string $libelle,
        string $reference,
        ?int $auteurId,
    ): OperationTresorerie {
        $this->operations->exigerCaisseCouverte($source, $date, $montant, 'montant');

        return $this->operations->enregistrer(
            OperationTresorerie::TYPE_VIREMENT,
            [
                'date_operation' => $date,
                'compte_tresorerie_id' => $source->id,
                'compte_tresorerie_destination_id' => $destination->id,
                'mode' => $nature === 'virement' ? 'virement' : 'especes',
                'libelle' => $libelle,
                'reference' => $reference !== '' ? mb_substr($reference, 0, 100) : null,
                'montant' => $montant,
            ],
            Ecriture::JOURNAL_TRESORERIE,
            $libelle,
            [
                ['compte' => $destination->compte, 'debit' => $montant, 'credit' => 0, 'libelle' => mb_substr("{$libelle} (reçu de {$source->libelle})", 0, 255)],
                ['compte' => $source->compte, 'debit' => 0, 'credit' => $montant, 'libelle' => mb_substr("{$libelle} (vers {$destination->libelle})", 0, 255)],
            ],
            $auteurId,
        );
    }
}
