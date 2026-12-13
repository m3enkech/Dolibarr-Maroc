<?php

namespace App\Modules\Compta\Services;

use App\Modules\Compta\Rapports\LignesComptables;
use App\Modules\Compta\Rapports\Montant;
use App\Modules\Compta\Rapports\NomenclatureCgnc;
use App\Modules\Compta\Rapports\Periode;
use Carbon\CarbonImmutable;

/**
 * CPC et bilan CGNC détaillés, sur une PÉRIODE, avec comparaison.
 *
 * CPC (du → au) : mouvements des classes 6 et 7 de la période, SANS
 * à-nouveaux et SANS l'écriture de détermination du résultat d'une clôture
 * (elle solde les comptes : le CPC d'un exercice clos serait nul).
 *
 * Bilan (à la date `au`) : cumul de TOUTES les lignes datées jusqu'à `au`,
 * à-nouveaux de reprise compris, à-nouveaux de clôture écartés (ils doublent
 * l'historique). L'écriture de détermination du résultat de l'exercice de `au`
 * est écartée elle aussi : le résultat de l'exercice se lit alors sur les
 * classes 6 et 7, et vaut EXACTEMENT le CPC du 01/01 à `au`. Le bilan est
 * équilibré par construction (somme d'écritures équilibrées), le contrôle le
 * vérifie quand même.
 */
class EtatsFinanciersService
{
    public function __construct(
        private ComptaService $compta,
        private LignesComptables $lignes,
    ) {}

    // ------------------------------------------------------------------ CPC

    /** @return array<string, mixed> */
    public function cpc(Periode $periode, ?Periode $reference): array
    {
        $this->compta->initialiserPlanComptable();

        $courant = $this->arbreCpc($this->soldesResultat($periode->debut(), $periode->finExclue()));
        $ref = $reference ? $this->arbreCpc($this->soldesResultat($reference->debut(), $reference->finExclue())) : null;

        $totauxCourant = $this->totauxCpc($courant);
        $totauxRef = $ref ? $this->totauxCpc($ref) : null;

        $etat = [];
        $masses = $this->sortieMasses(NomenclatureCgnc::CPC, $courant, $ref);
        $resultatsApres = [];
        foreach (NomenclatureCgnc::RESULTATS as $cle => [$numero, $libelle, $apres]) {
            $resultatsApres[$apres][] = [
                'type' => 'resultat',
                'cle' => $cle,
                'numero' => $numero,
                'libelle' => $libelle,
                ...Montant::comparaison($totauxCourant[$cle], $totauxRef[$cle] ?? null),
            ];
        }
        $ajouterResultats = function (string $apres) use (&$etat, &$resultatsApres, &$ajouterResultats) {
            foreach ($resultatsApres[$apres] ?? [] as $resultat) {
                $etat[] = $resultat;
                $ajouterResultats($resultat['cle']);
            }
        };
        foreach ($masses as $masse) {
            $etat[] = ['type' => 'masse', ...$masse];
            $ajouterResultats($masse['cle']);
        }

        return [
            'periode' => $periode->toArray(),
            'reference' => $reference?->toArray(),
            'etat' => $etat,
            'synthese' => array_map(fn (int $c) => Montant::texte($c), $totauxCourant),
            'synthese_reference' => $totauxRef ? array_map(fn (int $c) => Montant::texte($c), $totauxRef) : null,
            'resultat_net' => Montant::comparaison($totauxCourant['resultat_net'], $totauxRef['resultat_net'] ?? null),
        ];
    }

    /** Résultat net (centimes) d'un intervalle — le chiffre du tableau de bord. */
    public function resultatNet(string $du, string $au): int
    {
        $finExclue = CarbonImmutable::parse($au)->addDay()->format('Y-m-d');

        return $this->totauxCpc($this->arbreCpc($this->soldesResultat($du, $finExclue)))['resultat_net'];
    }

    /**
     * Soldes (débit − crédit, centimes) des comptes de classes 6 et 7.
     *
     * @return list<array{compte_id: int, code: string, label: string, classe: int, solde: int}>
     */
    private function soldesResultat(string $du, string $finExclue): array
    {
        return $this->lignes->requeteResultat($du, $finExclue)
            ->groupBy('el.compte_id', 'c.code', 'c.label', 'c.classe')
            ->selectRaw('el.compte_id, c.code, c.label, c.classe, SUM(el.debit) as total_debit, SUM(el.credit) as total_credit')
            ->get()
            ->map(fn ($r) => [
                'compte_id' => (int) $r->compte_id,
                'code' => (string) $r->code,
                'label' => (string) $r->label,
                'classe' => (int) $r->classe,
                'solde' => Montant::centimes($r->total_debit) - Montant::centimes($r->total_credit),
            ])
            ->all();
    }

    /** @param list<array{compte_id: int, code: string, label: string, classe: int, solde: int}> $soldes */
    private function arbreCpc(array $soldes): array
    {
        $arbre = $this->arbreVide(NomenclatureCgnc::CPC);
        foreach ($soldes as $s) {
            if ($s['solde'] === 0) {
                continue;
            }
            $masse = NomenclatureCgnc::masseCpc($s['code'], $s['classe']);
            [$rubrique, $libelle] = NomenclatureCgnc::rubriqueCpc($masse, $s['code']);
            // Produit : solde créditeur ; charge : solde débiteur — chacun en positif.
            $montant = NomenclatureCgnc::CPC[$masse]['sens'] === 'produit' ? -$s['solde'] : $s['solde'];
            $this->ajouter($arbre, $masse, $rubrique, $libelle, $s, $montant, 'brut');
        }

        return $arbre;
    }

    /** @return array<string, int> masses et soldes intermédiaires, en centimes */
    private function totauxCpc(array $arbre): array
    {
        $totaux = [];
        foreach (array_keys(NomenclatureCgnc::CPC) as $masse) {
            $totaux[$masse] = $this->totalMasse($arbre[$masse]);
        }
        foreach (NomenclatureCgnc::RESULTATS as $cle => [, , , $composantes]) {
            $totaux[$cle] = 0;
            foreach ($composantes as $composante => $signe) {
                $totaux[$cle] += $signe * $totaux[$composante];
            }
        }

        return $totaux;
    }

    // ---------------------------------------------------------------- BILAN

    /** @return array<string, mixed> */
    public function bilan(Periode $periode, ?Periode $reference): array
    {
        $this->compta->initialiserPlanComptable();

        $courant = $this->arbreBilan($periode->au);
        $ref = $reference ? $this->arbreBilan($reference->au) : null;

        $actif = $this->sortieMasses(NomenclatureCgnc::ACTIF, $courant['arbre'], $ref['arbre'] ?? null);
        $passif = $this->sortieMasses(NomenclatureCgnc::PASSIF, $courant['arbre'], $ref['arbre'] ?? null);

        $ecart = $courant['total_actif'] - $courant['total_passif'];

        return [
            'periode' => $periode->toArray(),
            'reference' => $reference?->toArray(),
            'au' => $periode->fin(),
            'reference_au' => $reference?->fin(),
            'actif' => $actif,
            'passif' => $passif,
            'totaux' => [
                'actif' => Montant::comparaison($courant['total_actif'], $ref['total_actif'] ?? null),
                'passif' => Montant::comparaison($courant['total_passif'], $ref['total_passif'] ?? null),
            ],
            'resultat_exercice' => Montant::comparaison($courant['resultat_exercice'], $ref['resultat_exercice'] ?? null),
            'exercice_du_resultat' => $periode->debutExerciceDeFin()->year,
            'equilibre' => $ecart === 0,
            'ecart' => Montant::texte($ecart),
            'avertissements' => $courant['avertissements'],
        ];
    }

    /**
     * Arbre du bilan à une date.
     *
     * @return array{arbre: array, total_actif: int, total_passif: int, resultat_exercice: int, avertissements: list<string>}
     */
    private function arbreBilan(CarbonImmutable $au): array
    {
        $finExclue = $au->addDay()->format('Y-m-d');
        $debutExercice = $au->startOfYear()->format('Y-m-d');

        $requete = $this->lignes->requete()->where('e.date_ecriture', '<', $finExclue);
        $resultatDeLAnnee = $this->lignes->ecrituresResultat()[$au->year] ?? null;
        if ($resultatDeLAnnee !== null) {
            $requete->where('el.ecriture_id', '!=', $resultatDeLAnnee);
        }

        $soldes = $requete
            ->groupBy('el.compte_id', 'c.code', 'c.label', 'c.classe')
            ->selectRaw('el.compte_id, c.code, c.label, c.classe, SUM(el.debit) as total_debit, SUM(el.credit) as total_credit')
            ->get();

        $resultatExercice = -array_sum(array_column($this->soldesResultat($debutExercice, $finExclue), 'solde'));

        $arbre = $this->arbreVide(NomenclatureCgnc::ACTIF + NomenclatureCgnc::PASSIF);
        $soldeClasses67 = 0;
        $avertissements = [];

        foreach ($soldes as $r) {
            $s = [
                'compte_id' => (int) $r->compte_id,
                'code' => (string) $r->code,
                'label' => (string) $r->label,
                'classe' => (int) $r->classe,
                'solde' => Montant::centimes($r->total_debit) - Montant::centimes($r->total_credit),
            ];
            if ($s['solde'] === 0) {
                continue;
            }
            if (in_array($s['classe'], [6, 7], true)) {
                $soldeClasses67 += $s['solde'];

                continue;
            }
            $place = NomenclatureCgnc::placeBilan($s['code'], $s['classe'], $s['solde']);
            $montant = $place['cote'] === 'actif' ? $s['solde'] : -$s['solde'];
            $this->ajouter($arbre, $place['masse'], $place['rubrique'], $place['libelle'], $s, $montant, $place['nature']);
            if ($place['masse'] === 'hors_nomenclature') {
                $avertissements[] = "Le compte {$s['code']} (classe {$s['classe']}) n'appartient à aucune masse du bilan CGNC.";
            }
        }

        // Classes 6 et 7 non soldées : résultat de l'exercice de `au` (le CPC
        // du 01/01 à `au`), et le reste — des exercices antérieurs jamais
        // clôturés — sur sa propre ligne.
        $resultatsAnterieurs = -$soldeClasses67 - $resultatExercice;
        $this->ajouterLigneCalculee($arbre, 'financement_permanent', 'resultat_exercice', 'Résultat net de l\'exercice '.$au->year.' (CPC du 01/01 au '.$au->format('d/m/Y').')', $resultatExercice);
        if ($resultatsAnterieurs !== 0) {
            $this->ajouterLigneCalculee($arbre, 'financement_permanent', 'resultats_anterieurs', 'Classes 6 et 7 des exercices antérieurs non clôturés', $resultatsAnterieurs);
            $avertissements[] = 'Des exercices antérieurs à '.$au->year.' ne sont pas clôturés : leur résultat figure sur une ligne à part.';
        }

        $totalActif = 0;
        foreach (array_keys(NomenclatureCgnc::ACTIF) as $masse) {
            $totalActif += $this->totalMasse($arbre[$masse]);
        }
        $totalPassif = 0;
        foreach (array_keys(NomenclatureCgnc::PASSIF) as $masse) {
            $totalPassif += $this->totalMasse($arbre[$masse]);
        }

        return [
            'arbre' => $arbre,
            'total_actif' => $totalActif,
            'total_passif' => $totalPassif,
            'resultat_exercice' => $resultatExercice,
            'avertissements' => $avertissements,
        ];
    }

    // -------------------------------------------------------- arbre commun

    /** @param array<string, array{libelle: string, rubriques: array<string, string>}> $nomenclature */
    private function arbreVide(array $nomenclature): array
    {
        $arbre = [];
        foreach ($nomenclature as $cle => $masse) {
            $arbre[$cle] = ['rubriques' => []];
            foreach ($masse['rubriques'] as $code => $libelle) {
                $arbre[$cle]['rubriques'][(string) $code] = ['libelle' => $libelle, 'comptes' => [], 'calcule' => null];
            }
        }

        return $arbre;
    }

    private function ajouter(array &$arbre, string $masse, string $rubrique, string $libelle, array $compte, int $montant, string $nature): void
    {
        $arbre[$masse]['rubriques'][$rubrique] ??= ['libelle' => $libelle, 'comptes' => [], 'calcule' => null];
        $arbre[$masse]['rubriques'][$rubrique]['comptes'][$compte['code']] = [
            'compte_id' => $compte['compte_id'],
            'code' => $compte['code'],
            'label' => $compte['label'],
            'montant' => $montant,
            'nature' => $nature,
        ];
    }

    private function ajouterLigneCalculee(array &$arbre, string $masse, string $rubrique, string $libelle, int $montant): void
    {
        $arbre[$masse]['rubriques'][$rubrique]['calcule'] = ['libelle' => $libelle, 'montant' => $montant];
    }

    private function totalRubrique(array $rubrique): int
    {
        return array_sum(array_column($rubrique['comptes'], 'montant')) + ($rubrique['calcule']['montant'] ?? 0);
    }

    private function totalMasse(array $masse): int
    {
        return array_sum(array_map(fn (array $r) => $this->totalRubrique($r), $masse['rubriques']));
    }

    /**
     * Sortie JSON des masses : courant et référence fusionnés, rubriques
     * vides des deux côtés retirées, comptes triés par code.
     */
    private function sortieMasses(array $nomenclature, array $courant, ?array $ref): array
    {
        $sortie = [];
        foreach ($nomenclature as $cle => $definition) {
            $masseC = $courant[$cle];
            $masseR = $ref[$cle] ?? null;
            $rubriques = [];
            $codesRubriques = array_unique([...array_keys($masseC['rubriques']), ...array_keys($masseR['rubriques'] ?? [])]);
            foreach ($codesRubriques as $code) {
                $rc = $masseC['rubriques'][$code] ?? ['libelle' => null, 'comptes' => [], 'calcule' => null];
                $rr = $masseR['rubriques'][$code] ?? ['libelle' => null, 'comptes' => [], 'calcule' => null];
                if ($rc['comptes'] === [] && $rr['comptes'] === [] && $rc['calcule'] === null && $rr['calcule'] === null) {
                    continue;
                }
                $comptes = [];
                $codes = array_unique([...array_keys($rc['comptes']), ...array_keys($rr['comptes'])]);
                sort($codes, SORT_STRING);
                foreach ($codes as $codeCompte) {
                    $c = $rc['comptes'][$codeCompte] ?? null;
                    $r = $rr['comptes'][$codeCompte] ?? null;
                    $info = $c ?? $r;
                    $comptes[] = [
                        'compte_id' => $info['compte_id'],
                        'code' => $info['code'],
                        'label' => $info['label'],
                        'nature' => $info['nature'],
                        ...Montant::comparaison($c['montant'] ?? 0, $ref !== null ? ($r['montant'] ?? 0) : null),
                    ];
                }
                $calcule = $rc['calcule'] ?? $rr['calcule'];
                if ($calcule !== null) {
                    $comptes[] = [
                        'compte_id' => null,
                        'code' => null,
                        'label' => $calcule['libelle'],
                        'nature' => 'calcule',
                        ...Montant::comparaison($rc['calcule']['montant'] ?? 0, $ref !== null ? ($rr['calcule']['montant'] ?? 0) : null),
                    ];
                }

                $ligne = [
                    'code' => (string) $code,
                    'libelle' => $rc['libelle'] ?? $rr['libelle'] ?? (string) $code,
                    ...Montant::comparaison($this->totalRubrique($rc), $ref !== null ? $this->totalRubrique($rr) : null),
                    'comptes' => $comptes,
                ];
                // Actif immobilisé et circulant : brut, amortissements et provisions, net.
                $amortissements = array_filter($rc['comptes'], fn ($c) => $c['nature'] === 'amortissement');
                if ($amortissements !== [] || array_filter($rr['comptes'], fn ($c) => $c['nature'] === 'amortissement') !== []) {
                    $amort = -array_sum(array_column($amortissements, 'montant'));
                    $ligne['brut'] = Montant::texte($this->totalRubrique($rc) + $amort);
                    $ligne['amortissements'] = Montant::texte($amort);
                }
                $rubriques[] = $ligne;
            }

            if ($cle === 'hors_nomenclature' && $rubriques === []) {
                continue;
            }

            $sortie[] = [
                'cle' => $cle,
                'numero' => $definition['numero'] ?? null,
                'libelle' => $definition['libelle'],
                'sens' => $definition['sens'] ?? null,
                ...Montant::comparaison($this->totalMasse($masseC), $masseR !== null ? $this->totalMasse($masseR) : null),
                'rubriques' => $rubriques,
            ];
        }

        return $sortie;
    }
}
