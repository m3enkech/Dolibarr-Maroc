<?php

namespace App\Modules\Compta\Rapports;

use App\Core\Tenancy\TenantScope;
use App\Modules\Compta\Models\Ecriture;
use App\Modules\Compta\Models\Exercice;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Point d'entrée UNIQUE des états sur les lignes d'écriture.
 *
 * `ecriture_lignes` n'a pas de tenant_id et DB::table n'applique aucun scope
 * global : le filtre d'entreprise passe par la jointure `ecritures.tenant_id`,
 * posé ici et nulle part ailleurs. Une requête d'état qui ne part pas d'ici
 * risque de lire la comptabilité de toutes les entreprises.
 *
 * Deux familles d'écritures de clôture demandent un traitement à part :
 *   - les À-NOUVEAUX DE CLÔTURE recopient au 01/01 des soldes que l'historique
 *     porte déjà : tout cumul depuis l'origine (bilan, balance, grand livre,
 *     trésorerie) les écarte, sinon il doublerait. Les à-nouveaux d'une REPRISE
 *     de balance (OuvertureService), sans historique derrière eux, restent ;
 *   - la DÉTERMINATION DU RÉSULTAT (OD du 31/12) solde les classes 6 et 7 :
 *     le CPC d'un exercice clos l'écarte, sinon il serait nul.
 */
class LignesComptables
{
    /** @var array<int, array{an: list<int>, resultats: array<int, int>}> */
    private array $clotures = [];

    public function entreprise(): int
    {
        return TenantScope::currentTenantId()
            ?? throw new \RuntimeException('État comptable lu sans entreprise courante.');
    }

    /**
     * Lignes de l'entreprise courante, jointes à leur écriture (`e`) et à leur
     * compte (`c`), à-nouveaux de clôture écartés par défaut.
     */
    public function requete(bool $avecANouveauxDeCloture = false): Builder
    {
        $requete = DB::table('ecriture_lignes as el')
            ->join('ecritures as e', 'e.id', '=', 'el.ecriture_id')
            ->join('comptes as c', 'c.id', '=', 'el.compte_id')
            ->where('e.tenant_id', $this->entreprise());

        $an = $this->aNouveauxDeCloture();

        return $avecANouveauxDeCloture || $an === [] ? $requete : $requete->whereNotIn('el.ecriture_id', $an);
    }

    /** @return list<int> */
    public function aNouveauxDeCloture(): array
    {
        return $this->clotures()['an'];
    }

    /** @return array<int, int> année clôturée → écriture de détermination du résultat */
    public function ecrituresResultat(): array
    {
        return $this->clotures()['resultats'];
    }

    /**
     * Lignes de CHARGES et PRODUITS (classes 6 et 7) d'un intervalle, sans
     * à-nouveaux ni détermination du résultat : la matière du CPC.
     */
    public function requeteResultat(string $du, string $finExclue): Builder
    {
        $requete = $this->requete()
            ->whereIn('c.classe', [6, 7])
            ->where('e.journal', '!=', Ecriture::JOURNAL_A_NOUVEAUX)
            ->where('e.date_ecriture', '>=', $du)
            ->where('e.date_ecriture', '<', $finExclue);

        $resultats = array_values($this->ecrituresResultat());

        return $resultats === [] ? $requete : $requete->whereNotIn('el.ecriture_id', $resultats);
    }

    /** @return array{an: list<int>, resultats: array<int, int>} */
    private function clotures(): array
    {
        return $this->clotures[$this->entreprise()] ??= (function () {
            $exercices = Exercice::query()->get(['annee', 'ecriture_an_id', 'ecriture_resultat_id']);

            return [
                'an' => $exercices->pluck('ecriture_an_id')->filter()->map(fn ($id) => (int) $id)->values()->all(),
                'resultats' => $exercices->filter(fn ($e) => $e->ecriture_resultat_id !== null)
                    ->mapWithKeys(fn ($e) => [(int) $e->annee => (int) $e->ecriture_resultat_id])
                    ->all(),
            ];
        })();
    }

    /** Date SQL (« AAAA-MM-JJ » ou « AAAA-MM-JJ 00:00:00 ») → « AAAA-MM-JJ ». */
    public static function jour(mixed $date): string
    {
        return substr((string) $date, 0, 10);
    }
}
