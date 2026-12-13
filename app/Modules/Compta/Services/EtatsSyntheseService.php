<?php

namespace App\Modules\Compta\Services;

use App\Modules\Compta\Rapports\Montant;
use App\Modules\Compta\Rapports\Periode;
use Carbon\CarbonImmutable;

/**
 * États de synthèse CONDENSÉS (CPC et bilan par masses, clés plates) : la
 * forme historique de GET compta/etats-synthese, désormais calculée par
 * EtatsFinanciersService sur une PÉRIODE — et non plus sur « la période
 * ouverte », qui cumulait tout depuis la reprise tant qu'aucun exercice
 * n'était clôturé.
 *
 * Sans période : l'exercice en cours, du 01/01 à la date `au` (défaut :
 * aujourd'hui). C'est le « Résultat (année) » du tableau de bord.
 */
class EtatsSyntheseService
{
    public function __construct(private EtatsFinanciersService $etats) {}

    public function calculer(?string $au = null, ?Periode $periode = null): array
    {
        if ($periode === null) {
            $fin = CarbonImmutable::parse($au ?? now()->toDateString())->startOfDay();
            $periode = new Periode($fin->startOfYear(), $fin, 'libre');
        }

        $cpc = $this->etats->cpc($periode, null);
        $bilan = $this->etats->bilan($periode, null);

        $s = $cpc['synthese'];
        $masse = function (array $masses, string $cle): int {
            foreach ($masses as $m) {
                if ($m['cle'] === $cle) {
                    return Montant::centimes($m['montant']);
                }
            }

            return 0;
        };

        return [
            'periode' => $periode->toArray(),
            'cpc' => [
                'produits_exploitation' => $s['produits_exploitation'],
                'charges_exploitation' => $s['charges_exploitation'],
                'resultat_exploitation' => $s['resultat_exploitation'],
                'produits_financiers' => $s['produits_financiers'],
                'charges_financieres' => $s['charges_financieres'],
                'resultat_financier' => $s['resultat_financier'],
                'resultat_courant' => $s['resultat_courant'],
                'produits_non_courants' => $s['produits_non_courants'],
                'charges_non_courantes' => $s['charges_non_courantes'],
                'resultat_non_courant' => $s['resultat_non_courant'],
                'resultat_avant_impot' => $s['resultat_avant_impot'],
                'impot_resultat' => $s['impots_resultat'],
                'resultat_net' => $s['resultat_net'],
            ],
            'bilan' => [
                'actif_immobilise' => Montant::texte($masse($bilan['actif'], 'actif_immobilise')),
                'actif_circulant' => Montant::texte($masse($bilan['actif'], 'actif_circulant')),
                'tresorerie_actif' => Montant::texte($masse($bilan['actif'], 'tresorerie_actif')),
                'total_actif' => $bilan['totaux']['actif']['montant'],
                'financement_permanent' => Montant::texte($masse($bilan['passif'], 'financement_permanent')),
                'dont_resultat_net' => $bilan['resultat_exercice']['montant'],
                'passif_circulant' => Montant::texte($masse($bilan['passif'], 'passif_circulant') + $masse($bilan['passif'], 'hors_nomenclature')),
                'tresorerie_passif' => Montant::texte($masse($bilan['passif'], 'tresorerie_passif')),
                'total_passif' => $bilan['totaux']['passif']['montant'],
                'equilibre' => $bilan['equilibre'],
            ],
        ];
    }
}
