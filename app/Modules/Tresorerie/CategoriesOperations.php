<?php

namespace App\Modules\Tresorerie;

use App\Modules\Tresorerie\Models\OperationTresorerie;

/**
 * Catégories rapides des dépenses et recettes de trésorerie : un libellé, le
 * compte CGNC de contrepartie, et un taux de TVA SUGGÉRÉ quand il est d'usage
 * constant. Ce ne sont que des pré-remplissages : la saisie peut toujours
 * désigner un autre compte (un sous-compte créé par le comptable, 61251…).
 *
 * Chaque code existe dans PlanComptableMarocain (6125 et 7381 y ont été
 * ajoutés pour elles) — un test le vérifie : une catégorie qui viserait un
 * code absent ferait échouer chaque dépense saisie sous son nom.
 *
 * Choix de comptes à connaître :
 *   - électricité, eau, carburant, fournitures → 6125 « Achats non stockés de
 *     matières et fournitures », le compte CGNC des consommations qu'on ne
 *     stocke pas ; le détail (61251 eau-électricité, 61254 fournitures de
 *     bureau…) est au choix du comptable, qui créera le sous-compte ;
 *   - salaires et charges sociales → 6171 / 6174 directement : c'est la
 *     comptabilisation SIMPLIFIÉE d'une entreprise sans module de paie. La
 *     paie, quand elle viendra, passera par 4432 « Rémunérations dues » et
 *     4441 « Organismes sociaux », et ces catégories devront y pointer ;
 *   - TVA → 4456 « TVA due » : on paie la TVA DUE de la déclaration, que le
 *     comptable a soldée contre 4455/3455 ;
 *   - emprunt et compte courant d'associé : capital emprunté (1481) et
 *     apports remboursables (4463), jamais une charge ni un produit.
 *
 * Taux suggérés (CGI marocain) : 20 % taux normal (télécom, honoraires,
 * fournitures, publicité), 14 % transport, 10 % opérations bancaires. Aucun
 * pour l'électricité et l'eau (14 % et 7 % sur la même facture), le carburant
 * (déductibilité limitée selon le véhicule), le loyer (locaux nus hors champ),
 * l'assurance (hors champ de la TVA) : la saisie décide.
 */
class CategoriesOperations
{
    /** cle => [libellé, type d'opération, code du compte de contrepartie, taux de TVA suggéré]. */
    public const CATEGORIES = [
        // Dépenses
        'loyer' => ['Loyer et charges locatives', OperationTresorerie::TYPE_DEPENSE, '6131', null],
        'electricite_eau' => ['Électricité et eau', OperationTresorerie::TYPE_DEPENSE, '6125', null],
        'carburant' => ['Carburant', OperationTresorerie::TYPE_DEPENSE, '6125', null],
        'fournitures' => ['Fournitures et petit matériel', OperationTresorerie::TYPE_DEPENSE, '6125', 20],
        'telecom' => ['Téléphone et internet', OperationTresorerie::TYPE_DEPENSE, '6145', 20],
        'frais_bancaires' => ['Frais et commissions bancaires', OperationTresorerie::TYPE_DEPENSE, '6147', 10],
        'honoraires' => ['Honoraires (comptable, avocat, conseil)', OperationTresorerie::TYPE_DEPENSE, '6136', 20],
        'assurances' => ['Assurances', OperationTresorerie::TYPE_DEPENSE, '6134', null],
        'transport' => ['Transports', OperationTresorerie::TYPE_DEPENSE, '6142', 14],
        'deplacements' => ['Déplacements, missions et réceptions', OperationTresorerie::TYPE_DEPENSE, '6143', null],
        'publicite' => ['Publicité', OperationTresorerie::TYPE_DEPENSE, '6144', 20],
        'impots_taxes' => ['Impôts et taxes (taxe professionnelle, TSC…)', OperationTresorerie::TYPE_DEPENSE, '6161', null],
        'salaires' => ['Salaires versés', OperationTresorerie::TYPE_DEPENSE, '6171', null],
        'charges_sociales' => ['Charges sociales (CNSS, AMO)', OperationTresorerie::TYPE_DEPENSE, '6174', null],
        'interets_payes' => ['Intérêts et agios', OperationTresorerie::TYPE_DEPENSE, '6311', null],
        'tva_due' => ['Paiement de la TVA due', OperationTresorerie::TYPE_DEPENSE, '4456', null],
        'remboursement_emprunt' => ['Remboursement d\'emprunt (capital)', OperationTresorerie::TYPE_DEPENSE, '1481', null],
        'remboursement_associe' => ['Remboursement de compte courant d\'associé', OperationTresorerie::TYPE_DEPENSE, '4463', null],

        // Recettes
        'apport_associe' => ['Apport en compte courant d\'associé', OperationTresorerie::TYPE_RECETTE, '4463', null],
        'apport_capital' => ['Apport en capital', OperationTresorerie::TYPE_RECETTE, '1111', null],
        'emprunt_recu' => ['Déblocage d\'emprunt', OperationTresorerie::TYPE_RECETTE, '1481', null],
        'interets_recus' => ['Intérêts reçus', OperationTresorerie::TYPE_RECETTE, '7381', null],
        'produits_divers' => ['Autres produits d\'exploitation', OperationTresorerie::TYPE_RECETTE, '7181', null],
    ];

    /** @return array{label: string, type: string, code: string, taux_tva: ?int}|null */
    public static function get(string $cle): ?array
    {
        if (! isset(self::CATEGORIES[$cle])) {
            return null;
        }

        [$label, $type, $code, $taux] = self::CATEGORIES[$cle];

        return ['label' => $label, 'type' => $type, 'code' => $code, 'taux_tva' => $taux];
    }

    /** @return list<array{cle: string, label: string, type: string, compte_code: string, taux_tva: ?int}> */
    public static function liste(?string $type = null): array
    {
        return collect(self::CATEGORIES)
            ->filter(fn ($v) => $type === null || $v[1] === $type)
            ->map(fn ($v, $cle) => [
                'cle' => $cle,
                'label' => $v[0],
                'type' => $v[1],
                'compte_code' => $v[2],
                'taux_tva' => $v[3],
            ])
            ->values()
            ->all();
    }
}
