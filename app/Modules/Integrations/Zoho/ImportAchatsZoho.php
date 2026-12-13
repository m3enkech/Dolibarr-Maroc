<?php

namespace App\Modules\Integrations\Zoho;

use App\Core\Format\CleDeRapprochement;
use App\Modules\Achats\Models\DocumentAchat;
use App\Modules\Achats\Models\PaiementFournisseur;
use App\Modules\Achats\Services\AchatService;
use App\Modules\Catalogue\Models\Produit;
use App\Modules\Compta\Models\Compte;
use App\Modules\Compta\Models\Ecriture;
use App\Modules\Compta\Models\Exercice;
use App\Modules\Compta\Services\ComptaService;
use App\Modules\Tiers\Models\Tiers;
use App\Modules\Tresorerie\Models\CompteTresorerie;
use App\Modules\Tresorerie\Models\OperationTresorerie;
use App\Modules\Tresorerie\Services\OperationsDiversesService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Rapatrie les ACHATS de Zoho Books : factures fournisseurs, leurs règlements,
 * et les dépenses payées hors facture.
 *
 * Sans eux, le CPC n'a que des produits : un bénéfice égal au chiffre
 * d'affaires, et des dettes fournisseurs à zéro. Les partis pris sont ceux de
 * la reprise des ventes (ImportFacturesZoho), plus ceux qui tiennent aux
 * achats.
 *
 * 1. LE COMPTE DE CHARGE VIENT DE LA LIGNE, PAS DE L'ARTICLE. Books range
 *    chaque ligne d'achat dans un compte (« Rent Expense », « Office
 *    Supplies »…) ; c'est lui qui dit si l'on a payé un loyer ou du papier. Il
 *    est traduit en CGNC par CorrespondanceComptesZoho — et un compte SANS
 *    correspondance fait refuser la pièce, jamais atterrir dans un compte
 *    d'attente. L'écriture est donc écrite ici, ligne à ligne, et non par
 *    ComptaService::ecrireAchat qui déduit le compte de la catégorie d'article.
 *
 * 2. ON NE PASSE PAS PAR `valider()`. Valider une facture fournisseur fait
 *    entrer la marchandise en stock, crée des fiches d'immobilisation et
 *    écrit l'achat sous le compte de la catégorie : trois effets du présent.
 *    Une reprise écrit la comptabilité de la pièce, et rien d'autre.
 *
 * 3. LES RÈGLEMENTS ONT CHACUN LEUR IDENTITÉ. Chaque règlement porte son
 *    `source_id` (bill_payment_id) et le rejeu les AJOUTE à la facture déjà
 *    reprise, même après un passage --sans-paiements. Pour ne pas payer un
 *    appel réseau par facture à chaque rejeu, on ne lit le détail que si le
 *    montant réglé EN ARGENT chez Books (total − solde − avoirs imputés)
 *    dépasse celui déjà repris.
 *
 * 4. LA TVA N'EST PAS TOUJOURS RÉCUPÉRABLE. Le taux doit être du barème du
 *    CGI (sinon pièce refusée, factures et dépenses pareil) ; une taxe que
 *    l'entreprise a déclarée non déductible (« TVA GASOIL », art. 106-I)
 *    reste dans la charge ; une taxe « à trancher » fait refuser la pièce. La
 *    TVA reprise est comparée à celle de Books : une TVA perdue en route ne
 *    passe pas en silence.
 *
 * 5. CE QUE LA REPRISE NE MODÉLISE PAS, ELLE LE DIT. Remise d'en-tête :
 *    refusée. Avoir imputé à une facture : la facture est reprise, son reste
 *    dû est plus élevé que chez Books, et le rapport le chiffre. Règlement
 *    fournisseur non imputé (avance) : signalé. Facture reprise puis
 *    supprimée ou annulée chez Books : signalée.
 *
 * 6. CE QU'UN ASSOCIÉ A PAYÉ DE SA POCHE N'EST PAS UNE SORTIE DE CAISSE. Un
 *    compte de paiement de Books que l'entreprise a associé au compte courant
 *    d'un associé (zoho:comptes --associer="Petty Cash=4463") ne touche aucune
 *    trésorerie : la dépense est une écriture OD (D charge + TVA / C 4463),
 *    le règlement d'une facture un règlement sans trésorerie (D 4411 / C
 *    4463). Rejouables comme le reste ; comptés à part au rapport.
 *
 * Le reste comme pour les ventes : le total de Books fait foi (écart toléré =
 * ce que l'arrondi EFFECTIVEMENT fait peut produire ; au delà, pièce refusée) ;
 * exercice clos → pièce refusée, l'import continue ; simulation = le vrai
 * chemin dans une transaction annulée ; l'annuaire en mémoire n'est alimenté
 * qu'APRÈS commit.
 */
class ImportAchatsZoho
{
    /** Ni un brouillon ni une pièce annulée n'ont d'existence comptable. */
    private const STATUTS_IGNORES = ['draft', 'void'];

    private const DEVISE = 'MAD';

    /**
     * Art. 106-II du CGI : la TVA d'un achat réglé en espèces à partir de ce
     * montant n'est pas déductible.
     */
    private const SEUIL_ESPECES = 5000.0;

    /** @var array<string, string> nom ou identifiant du compte de paiement → type Books (bank, cash…) */
    private array $typesTresorerie = [];

    /** Pourquoi les types des comptes de paiement n'ont pu être lus, s'ils ne l'ont pas été. */
    private ?string $typesIllisibles = null;

    /** @var array<string, string> identifiant de taxe → nom */
    private array $nomsTaxes = [];

    /** @var list<string> */
    private array $avertissements = [];

    public function __construct(
        private ZohoBooksClient $zoho,
        private AchatService $achats,
        private ComptaService $compta,
        private OperationsDiversesService $operations,
        private CorrespondanceComptesZoho $correspondance,
    ) {}

    /**
     * @param  array{simulation?: bool, avec_paiements?: bool, avec_depenses?: bool, depuis?: ?string}  $options
     * @return array<string, mixed>
     */
    public function executer(array $options = [], ?callable $progression = null): array
    {
        $simulation = (bool) ($options['simulation'] ?? false);
        $avecPaiements = (bool) ($options['avec_paiements'] ?? true);
        $avecDepenses = (bool) ($options['avec_depenses'] ?? true);
        $filtres = ! empty($options['depuis']) ? ['date_start' => $options['depuis']] : [];

        $clos = Exercice::max('annee');
        $this->avertissements = [];

        $rapport = [
            'factures' => ['reprises' => 0, 'deja_presentes' => 0, 'completees' => 0, 'ignorees' => 0, 'refusees' => 0,
                'ht' => 0.0, 'tva' => 0.0, 'ttc' => 0.0],
            'paiements' => ['repris' => 0, 'refuses' => 0, 'montant' => 0.0],
            'depenses' => ['reprises' => 0, 'deja_presentes' => 0, 'ignorees' => 0, 'refusees' => 0,
                'ht' => 0.0, 'tva' => 0.0, 'ttc' => 0.0],
            // Payé par un associé de sa poche (compte de paiement associé à 4463) :
            // dépenses passées en OD et règlements de factures, et leur montant.
            'compte_courant_associe' => ['depenses' => 0, 'reglements' => 0, 'montant' => 0.0],
            'avoirs_signales' => 0,
            'avoirs_imputes' => ['factures' => 0, 'montant' => 0.0],
            'avances_signalees' => ['nombre' => 0, 'montant' => 0.0],
            'factures_disparues' => 0,
            'exercice_clos' => $clos !== null ? (int) $clos : null,
            'avertissements' => [],
            'details' => [],
        ];

        // Voir ImportFacturesZoho : le plan comptable est la seule chose
        // qu'une simulation laisse, pour ne pas le recréer à chaque pièce.
        $this->compta->initialiserPlanComptable();
        $this->typesTresorerie = $this->lireTypesTresorerie();
        $this->nomsTaxes = $this->lireTaxes();

        $index = $this->chargerIndex();
        $vues = [];

        foreach ($this->zoho->facturesFournisseurs($filtres) as $resume) {
            $vues[(string) ($resume['bill_id'] ?? '')] = true;
            $this->noter($rapport, $this->traiterFacture($resume, $index, $simulation, $avecPaiements), $progression);
        }

        // Bornée par --depuis, la liste ne dit rien des pièces plus anciennes.
        if ($filtres === []) {
            $this->signalerFacturesDisparues($rapport, $index, $vues, $progression);
        }

        $this->signalerAvoirs($rapport, $filtres, $progression);
        $this->signalerAvances($rapport, $filtres, $progression);

        if ($avecDepenses) {
            foreach ($this->zoho->depenses($filtres) as $resume) {
                $this->noter($rapport, $this->traiterDepense($resume, $index, $simulation), $progression);
            }
        }

        $rapport['avertissements'] = $this->avertissements;

        return $rapport;
    }

    /* ------------------------------------------------------------------ */
    /*  Factures fournisseurs */
    /* ------------------------------------------------------------------ */

    /**
     * @return array{famille: string, issue: string, detail: array<string, string>, montants?: array{ht: float, tva: float, ttc: float}, paiements?: array{repris: int, refuses: int, montant: float}, avoir_impute?: float}
     */
    private function traiterFacture(array $resume, array &$index, bool $simulation, bool $avecPaiements): array
    {
        $zohoId = (string) ($resume['bill_id'] ?? '');

        $detail = [
            'piece' => 'facture',
            'zoho_id' => $zohoId,
            'numero' => (string) ($resume['bill_number'] ?? ''),
            'date' => (string) ($resume['date'] ?? ''),
            'fournisseur' => (string) ($resume['vendor_name'] ?? ''),
            'total' => (string) ($resume['total'] ?? ''),
            'ht' => '', 'tva' => '',
        ];
        $issue = fn (string $issue, string $action, string $raison, array $extra = []) => [
            'famille' => 'factures', 'issue' => $issue,
            'detail' => $detail + ['action' => $action, 'raison' => $raison],
        ] + $extra;

        $statut = (string) ($resume['status'] ?? '');

        if (in_array($statut, self::STATUTS_IGNORES, true)) {
            if ($statut === 'void' && $index['factures']->has($zohoId)) {
                return $issue('ignorees', 'signale', 'annulée chez Books APRÈS sa reprise : la facture et son écriture '
                    .'sont toujours dans Dolibarr, à contre-passer');
            }

            return $issue('ignorees', 'ignore', $statut === 'void' ? 'facture annulée chez Books' : 'brouillon chez Books');
        }

        if ($index['factures']->has($zohoId)) {
            return $this->completerFacture($resume, $index, $simulation, $avecPaiements, $issue);
        }

        try {
            $facture = $this->lireDetail(fn () => $this->zoho->factureFournisseur($zohoId));
        } catch (Throwable $e) {
            return $issue('refusees', 'refuse', 'détail illisible : '.$e->getMessage());
        }

        try {
            return $this->ecrireFacture($facture, $index, $simulation, $avecPaiements, $issue);
        } catch (Throwable $e) {
            return $issue('refusees', 'refuse', Str::limit($this->messageLisible($e), 250));
        }
    }

    /**
     * Facture déjà reprise : on lui ajoute les règlements qui manquent — et
     * seulement s'il en manque, pour ne pas payer un appel réseau par facture.
     */
    private function completerFacture(array $resume, array &$index, bool $simulation, bool $avecPaiements, callable $issue): array
    {
        if (! $avecPaiements) {
            return $issue('deja_presentes', 'inchange', 'déjà reprise');
        }

        $document = DocumentAchat::find($index['factures']->get((string) $resume['bill_id']));

        if ($document === null) {
            return $issue('deja_presentes', 'inchange', 'déjà reprise ; pièce supprimée depuis');
        }

        // Ce que Books a soldé par avoir n'est pas un règlement à reprendre.
        $avoirConnu = round((float) ($document->source_solde_par_avoir ?? 0), 2);
        $regleChezBooks = round((float) ($resume['total'] ?? 0) - (float) ($resume['balance'] ?? 0) - $avoirConnu, 2);
        $dejaRepris = round((float) PaiementFournisseur::where('document_achat_id', $document->id)->sum('montant'), 2);

        if ($regleChezBooks - $dejaRepris <= 0.005) {
            return $issue('deja_presentes', 'inchange', 'déjà reprise');
        }

        try {
            $facture = $this->lireDetail(fn () => $this->zoho->factureFournisseur((string) $resume['bill_id']));
        } catch (Throwable $e) {
            // Visible : la dette fournisseur de Dolibarr reste entière alors
            // que Books la dit (en partie) réglée.
            return $issue('deja_presentes', 'refuse', sprintf(
                'déjà reprise, mais %.2f réglés chez Books n\'ont pu être relus : %s',
                $regleChezBooks - $dejaRepris,
                Str::limit($e->getMessage(), 160),
            ), ['paiements' => ['repris' => 0, 'refuses' => 1, 'montant' => 0.0]]);
        }

        $raison = [];
        $compteurs = ['repris' => 0, 'refuses' => 0, 'montant' => 0.0];
        $extra = [];

        $avoir = $this->soldeParAvoir($facture);

        if (abs($avoir - $avoirConnu) > 0.005) {
            if (! $simulation) {
                $document->forceFill(['source_solde_par_avoir' => $avoir > 0 ? $avoir : null])->save();
            }

            $raison[] = $this->raisonAvoir($avoir, $facture);
            $extra['avoir_impute'] = round($avoir - $avoirConnu, 2);
        }

        // Une vraie fermeture, pas une fonction fléchée : celle-ci copierait
        // $raison et $compteurs, et le rapport ne verrait aucun règlement.
        $travail = function () use ($document, $facture, &$index, $simulation, &$raison, &$compteurs): void {
            $this->reglements($document, $facture, $index, $simulation, $raison, $compteurs);
        };

        if ($simulation) {
            $this->executerEnSimulationOuPas(true, $travail);
        } else {
            // Chaque règlement a déjà sa transaction : une enveloppe commune
            // ferait annuler les bons avec le mauvais.
            $travail();
        }

        if ($compteurs['repris'] === 0) {
            return $issue('deja_presentes', $compteurs['refuses'] > 0 ? 'refuse' : 'inchange',
                implode(' ; ', ['déjà reprise', ...$raison]), ['paiements' => $compteurs] + $extra);
        }

        return $issue('completees', 'complete', implode(' ; ', [
            sprintf('%d règlement(s) ajouté(s) à la facture déjà reprise', $compteurs['repris']),
            ...$raison,
        ]), ['paiements' => $compteurs] + $extra);
    }

    private function ecrireFacture(array $facture, array &$index, bool $simulation, bool $avecPaiements, callable $issue): array
    {
        $numero = trim((string) ($facture['bill_number'] ?? ''));
        $date = (string) ($facture['date'] ?? '');
        $zohoId = (string) ($facture['bill_id'] ?? '');

        if ($date === '') {
            throw new RuntimeException('facture sans date');
        }

        $this->exigerDirhams($facture);
        $this->refuserRemiseDEntete($facture);
        $fournisseur = $this->fournisseur($facture, $index);
        [$lignes, $comptes, $deductibles, $budget] = $this->lignesDeFacture($facture, $index['produits']);

        $attendu = round((float) ($facture['total'] ?? 0), 2);
        $tvaAttendue = array_key_exists('tax_total', $facture) ? round((float) $facture['tax_total'], 2) : null;
        $avoir = $this->soldeParAvoir($facture);
        $raison = [];
        $montants = ['ht' => 0.0, 'tva' => 0.0, 'ttc' => 0.0];
        $compteurs = ['repris' => 0, 'refuses' => 0, 'montant' => 0.0];
        $document = null;

        $ecriture = function () use ($facture, $numero, $date, $zohoId, $fournisseur, $lignes, $comptes, $deductibles, $budget, $attendu, $tvaAttendue, $avoir, &$raison, &$montants, &$document): void {
            $this->refuserDoublon($fournisseur, $numero, $attendu, $zohoId);

            // Requête plutôt que modèle : l'objet de l'annuaire en mémoire ne
            // doit pas garder un drapeau qu'un rollback aurait effacé.
            Tiers::whereKey($fournisseur->id)->where('is_supplier', false)->update(['is_supplier' => true]);

            $document = $this->achats->create([
                'type' => DocumentAchat::TYPE_FACTURE,
                'tiers_id' => $fournisseur->id,
                'ref_fournisseur' => $numero !== '' ? Str::limit($numero, 250, '') : null,
                'date_document' => $date,
                'date_echeance' => ($facture['due_date'] ?? '') ?: null,
                'notes' => $this->notes($facture),
                'lignes' => $lignes,
            ]);

            $document->forceFill([
                'source_systeme' => ImportTiersZoho::SOURCE,
                'source_id' => $zohoId,
                'source_solde_par_avoir' => $avoir > 0 ? $avoir : null,
            ])->save();

            $obtenu = round((float) $document->total_ttc, 2);
            $ecart = round($attendu - $obtenu, 2);

            if (abs($ecart) > $budget) {
                throw new RuntimeException(sprintf(
                    'total incohérent : %.2f chez Books, %.2f une fois les lignes reprises '
                    .'(écart de %+.2f, au-delà des %.2f que l\'arrondi peut expliquer)',
                    $attendu, $obtenu, $ecart, $budget,
                ));
            }

            if (abs($ecart) > 0.004) {
                $this->absorberEcart($document, $ecart);
                $raison[] = sprintf('écart d\'arrondi de %+.2f absorbé', $ecart);
            }

            // Le total juste ne suffit pas : une TVA « perdue » (ligne sans
            // taux, taux mal lu) déplace de l'argent de 34552 vers la charge
            // sans changer le TTC.
            $tvaObtenue = round((float) $document->total_tva, 2);

            if ($tvaAttendue !== null && abs($tvaAttendue - $tvaObtenue) > $budget) {
                throw new RuntimeException(sprintf(
                    'TVA incohérente : %.2f chez Books, %.2f une fois les lignes reprises (écart de %+.2f, au-delà des %.2f de l\'arrondi)',
                    $tvaAttendue, $tvaObtenue, $tvaAttendue - $tvaObtenue, $budget,
                ));
            }

            // Validation explicite, sans valider() : voir le parti pris n° 2.
            $document->update([
                'statut' => DocumentAchat::STATUT_VALIDE,
                'validated_at' => Carbon::parse($date),
            ]);

            $document = $document->fresh(['lignes', 'tiers']);
            $tvaLaissee = $this->ecrireAchat($document, $comptes, $deductibles);

            if ($tvaLaissee > 0) {
                $raison[] = sprintf('TVA non déductible de %.2f laissée dans la charge', $tvaLaissee);
            }

            if ($avoir > 0) {
                $raison[] = $this->raisonAvoir($avoir, $facture);
            }

            $montants = [
                'ht' => round((float) $document->total_ht, 2),
                'tva' => round((float) $document->total_tva, 2),
                'ttc' => round((float) $document->total_ttc, 2),
            ];
        };

        if ($simulation) {
            $this->executerEnSimulationOuPas(true, function () use ($ecriture, &$document, $facture, &$index, &$raison, &$compteurs, $avecPaiements) {
                $ecriture();

                if ($avecPaiements) {
                    $this->reglements($document, $facture, $index, true, $raison, $compteurs);
                }
            });
        } else {
            DB::transaction($ecriture);

            // APRÈS le commit : voir ImportFacturesZoho, l'annuaire en mémoire
            // ne doit jamais retenir une ligne qu'un rollback a fait disparaître.
            $index['factures']->put($zohoId, $document->id);

            // Chaque règlement dans sa propre transaction : un règlement daté
            // d'un exercice clos ne doit pas emporter la facture, qui est juste.
            if ($avecPaiements) {
                $this->reglements($document, $facture, $index, false, $raison, $compteurs);
            }
        }

        return $issue('reprises', 'importe', $raison === [] ? 'reprise' : implode(' ; ', $raison), [
            'montants' => $montants,
            'paiements' => $compteurs,
            'avoir_impute' => $avoir,
        ]);
    }

    /**
     * Les lignes du document et, en regard, le compte CGNC de chacune, le
     * droit à déduction de sa TVA, et le budget d'arrondi de la pièce.
     * TOUS les motifs de refus sont nommés d'un coup : corriger l'un pour
     * découvrir le suivant au passage d'après ferait perdre un tour.
     *
     * Le budget d'arrondi est celui de l'arrondi EFFECTIVEMENT fait : un prix
     * de Books à deux décimales, saisi hors taxes, n'en produit aucun — seul
     * l'arrondi du montant de chaque ligne joue. Une borne « maximale »
     * (un demi-centime par unité) laisserait passer une remise de 50 MAD
     * pour un écart d'arrondi dès 10 000 unités.
     *
     * @return array{0: list<array<string, mixed>>, 1: list<Compte>, 2: list<bool>, 3: float}
     */
    private function lignesDeFacture(array $facture, Collection $produits): array
    {
        $lignes = [];
        $comptes = [];
        $deductibles = [];
        $erreurs = [];
        $taxesIncluses = (bool) ($facture['is_inclusive_tax'] ?? false);
        $plusGrosse = null;
        $budget = 0.02;

        foreach ($facture['line_items'] ?? [] as $item) {
            $quantite = round((float) ($item['quantity'] ?? 0), 3);

            if (abs($quantite) < 0.0005) {
                continue; // ligne de commentaire
            }

            try {
                $compte = $this->correspondance->compteDAchat((string) ($item['account_name'] ?? ''));
            } catch (RuntimeException $e) {
                $erreurs[$e->getMessage()] = true;

                continue;
            }

            $tauxLu = $item['tax_percentage'] ?? null;

            if ($tauxLu === null || $tauxLu === '') {
                if (trim((string) ($item['tax_id'] ?? '')) !== '') {
                    $erreurs[sprintf('ligne « %s » : taxe %s sans taux (tax_percentage absent)', $this->designation($item), $item['tax_id'])] = true;

                    continue;
                }

                $tauxLu = 0;
            }

            $taux = round((float) $tauxLu, 2);

            if (! $this->tauxDuBareme($taux)) {
                $erreurs[$this->messageHorsBareme($taux)] = true;

                continue;
            }

            try {
                $deductible = $taux == 0.0 || $this->correspondance->tvaDeductible($this->nomTaxe($item));
            } catch (RuntimeException $e) {
                $erreurs[$e->getMessage()] = true;

                continue;
            }

            $prix = (float) ($item['rate'] ?? 0);
            $brut = round($quantite * $prix, 2);
            // `item_total` est dans la même base que `rate` (taxes comprises
            // ou non) : leur rapport donne la remise sans dépendre du réglage.
            $net = round((float) ($item['item_total'] ?? $brut), 2);
            $remise = abs($brut) > 0.005 ? round((1 - $net / $brut) * 100, 2) : 0.0;

            if ($remise < 0 || $remise > 100) {
                $remise = 0.0; // hors barème : l'écart de total le signalera
            }

            $prixHt = $taxesIncluses ? $prix / (1 + $taux / 100) : $prix;
            $prixRetenu = round($prixHt, 2);
            $facteur = 1 + $taux / 100;

            // Arrondi du montant HT et de la TVA de la ligne…
            $budget += 0.01 * $facteur;
            // …celui du prix unitaire, seulement s'il a eu lieu…
            $budget += abs($quantite * ($prixHt - $prixRetenu)) * (1 - $remise / 100) * $facteur;
            // …et celui du taux de remise, ramené à deux décimales.
            $budget += $remise > 0 ? abs($brut) * 0.00005 * $facteur : 0.0;

            $lignes[] = [
                'produit_id' => $produits->get((string) ($item['item_id'] ?? ''))?->id,
                'designation' => $this->designation($item),
                'quantite' => $quantite,
                'prix_unitaire' => $prixRetenu,
                'remise_percent' => $remise,
                'tva_rate' => $taux,
            ];
            $comptes[] = $compte;
            $deductibles[] = $deductible;

            if ($plusGrosse === null || abs($net) > $plusGrosse[0]) {
                $plusGrosse = [abs($net), $compte];
            }
        }

        if ($erreurs !== []) {
            throw new RuntimeException(implode(' ; ', array_keys($erreurs)));
        }

        // L'ajustement d'en-tête de Books n'a pas de compte propre : il suit la
        // ligne principale de la facture, hors TVA.
        $ajustement = round((float) ($facture['adjustment'] ?? 0), 2);

        if (abs($ajustement) > 0.005 && $plusGrosse !== null) {
            $lignes[] = [
                'produit_id' => null,
                'designation' => Str::limit(trim((string) ($facture['adjustment_description'] ?? '')) ?: 'Ajustement', 250, ''),
                'quantite' => 1,
                'prix_unitaire' => $ajustement,
                'remise_percent' => 0,
                'tva_rate' => 0,
            ];
            $comptes[] = $plusGrosse[1];
            $deductibles[] = true;
        }

        if ($lignes === []) {
            throw new RuntimeException('facture sans aucune ligne exploitable');
        }

        return [$lignes, $comptes, $deductibles, round($budget, 2)];
    }

    /**
     * Une remise globale de Books (« entity level ») porte sur le total, pas
     * sur une ligne : la répartir entre les comptes de charge et la TVA est
     * un choix comptable que la reprise ne fait pas à la place de l'entreprise.
     * Pièce refusée, et dite comme telle — jamais confondue avec un arrondi.
     */
    private function refuserRemiseDEntete(array $facture): void
    {
        if ((string) ($facture['discount_type'] ?? '') === 'item_level') {
            return; // remises de ligne : `item_total` les porte déjà
        }

        $montant = round(abs((float) ($facture['discount_amount'] ?? 0)), 2);
        $remise = abs((float) str_replace('%', '', (string) ($facture['discount'] ?? '0')));

        if ($montant > 0.005 || $remise > 0.0001) {
            throw new RuntimeException(sprintf(
                'remise d\'en-tête de %s non modélisée : à saisir à la main',
                $montant > 0.005 ? number_format($montant, 2, '.', '').' MAD' : rtrim((string) ($facture['discount'] ?? ''), ' '),
            ));
        }
    }

    /**
     * L'écriture au journal des achats, compte par compte :
     *   D 6xxx / 2xxx  HT de chaque ligne, sous le compte de sa correspondance
     *                  (+ sa TVA si elle n'est pas déductible)
     *   D 34552        TVA déductible des charges (mapping `tva_recuperable`)
     *   D 34551        TVA déductible des immobilisations (22, 23)
     *   C 4411         TTC, au fournisseur
     *
     * @param  list<Compte>  $comptes  dans l'ordre des lignes du document
     * @param  list<bool>  $deductibles  idem
     * @return float la TVA laissée dans la charge
     */
    private function ecrireAchat(DocumentAchat $document, array $comptes, array $deductibles): float
    {
        $parCompte = [];
        $tvaCharges = 0.0;
        $tvaImmos = 0.0;
        $tvaLaissee = 0.0;

        foreach ($document->lignes->values() as $i => $ligne) {
            $compte = $comptes[$i] ?? throw new RuntimeException('ligne sans compte');
            $tva = (float) $ligne->montant_tva;
            $deductible = $deductibles[$i] ?? true;
            $montant = (float) $ligne->montant_ht + ($deductible ? 0.0 : $tva);

            $parCompte[$compte->id] = [
                'compte' => $compte,
                'montant' => round(($parCompte[$compte->id]['montant'] ?? 0) + $montant, 2),
            ];

            if (abs($tva) < 0.005) {
                continue;
            }

            if (! $deductible) {
                $tvaLaissee = round($tvaLaissee + $tva, 2);

                continue;
            }

            if ($compte->classe === 2) {
                if (preg_match('/^2[23]/', $compte->code) !== 1) {
                    throw new RuntimeException("ligne taxée sur {$compte->code}, immobilisation hors champ de la TVA");
                }

                $tvaImmos = round($tvaImmos + $tva, 2);
            } else {
                $tvaCharges = round($tvaCharges + $tva, 2);
            }
        }

        $total = round((float) $document->total_ttc, 2);

        if ($total <= 0) {
            throw new RuntimeException('facture de total nul ou négatif : c\'est un avoir, non repris');
        }

        $lignes = [];

        foreach ($parCompte as ['compte' => $compte, 'montant' => $montant]) {
            $lignes[] = $this->ligneEcriture($compte, $montant);
        }

        if (abs($tvaCharges) >= 0.005) {
            $lignes[] = $this->ligneEcriture($this->compta->compteParDefaut('tva_recuperable'), $tvaCharges);
        }

        if (abs($tvaImmos) >= 0.005) {
            $lignes[] = $this->ligneEcriture($this->compta->compteParCode('34551'), $tvaImmos);
        }

        $lignes = array_values(array_filter($lignes));
        $lignes[] = [
            'compte' => $this->compta->compteParDefaut('fournisseurs'),
            'tiers_id' => $document->tiers_id,
            'debit' => 0,
            'credit' => $total,
        ];

        $reference = $document->ref_fournisseur ? "{$document->code} / {$document->ref_fournisseur}" : $document->code;

        $this->compta->ecrire(
            Ecriture::JOURNAL_ACHATS,
            $document->date_document->format('Y-m-d'),
            Str::limit("Facture fournisseur {$reference} — {$document->tiers->name}", 255, ''),
            $lignes,
            $document->code,
        );

        return $tvaLaissee;
    }

    /** Débit si positif, crédit si négatif (ajustement) ; rien si nul. */
    private function ligneEcriture(Compte $compte, float $montant): ?array
    {
        if (abs($montant) < 0.005) {
            return null;
        }

        return $montant > 0
            ? ['compte' => $compte, 'debit' => $montant, 'credit' => 0]
            : ['compte' => $compte, 'debit' => 0, 'credit' => -$montant];
    }

    /**
     * Les règlements de la facture que Dolibarr n'a pas encore — chacun dans
     * sa transaction (un point de sauvegarde en simulation) : un règlement
     * refusé n'emporte ni la facture ni les autres règlements.
     *
     * @param  list<string>  $raison
     * @param  array{repris: int, refuses: int, montant: float}  $compteurs
     */
    private function reglements(DocumentAchat $document, array $facture, array &$index, bool $simulation, array &$raison, array &$compteurs): void
    {
        foreach ($facture['payments'] ?? [] as $paiement) {
            $sourceId = $this->idReglement($paiement, $facture);
            $montant = round((float) ($paiement['amount'] ?? 0), 2);
            $date = (string) ($paiement['date'] ?? '');

            if ($sourceId === '' || $montant <= 0.005 || $index['paiements']->has($sourceId)) {
                continue;
            }

            $tresorerie = null;
            $associe = null;

            try {
                DB::transaction(function () use ($document, $paiement, $sourceId, $montant, $date, &$tresorerie, &$associe) {
                    $document = $document->fresh();
                    $reste = $document->resteAPayer();

                    if ($montant > $reste + 0.005) {
                        throw new RuntimeException(sprintf('au-delà du reste dû (%.2f)', $reste));
                    }

                    $nomCompte = (string) ($paiement['paid_through_account_name'] ?? '');
                    $moyen = $this->moyenDePaiement($nomCompte, (string) ($paiement['paid_through_account_id'] ?? ''));
                    $reference = trim((string) ($paiement['reference_number'] ?? ''));

                    if ($moyen instanceof Compte) {
                        // Payée par un associé, de sa poche : D 4411 / C 4463 au
                        // journal OD, aucune banque ni caisse ne bouge.
                        // Le MODE reste celui de Books (espèces, chèque…) : il
                        // compte pour l'art. 106-II et le relevé de déduction.
                        $associe = $moyen;
                        $donnees = [
                            'mode' => $this->associeEnEspeces($paiement, $nomCompte)
                                ? 'especes'
                                : $this->modeDeZoho((string) ($paiement['payment_mode'] ?? '')),
                            'compte_contrepartie_id' => $associe->id,
                            'note' => sprintf('Reprise Zoho Books — réglé par compte courant d\'associé (%s) via « %s »',
                                $associe->code, trim($nomCompte)),
                        ];
                    } else {
                        $tresorerie = $moyen;
                        $donnees = [
                            'mode' => $this->mode((string) ($paiement['payment_mode'] ?? ''), $tresorerie),
                            'compte_tresorerie_id' => $tresorerie->id,
                            'note' => 'Reprise Zoho Books'.($reference !== '' ? '' : ' — '.($paiement['payment_mode'] ?? '')),
                        ];
                    }

                    $cree = $this->achats->ajouterPaiement($document, $donnees + [
                        'date_paiement' => $date ?: $document->date_document->format('Y-m-d'),
                        'montant' => $montant,
                        'reference' => Str::limit($reference !== '' ? $reference : 'Reprise Zoho Books', 100, ''),
                    ]);

                    $cree->forceFill(['source_systeme' => ImportTiersZoho::SOURCE, 'source_id' => $sourceId])->save();
                });
            } catch (Throwable $e) {
                $compteurs['refuses']++;
                $raison[] = sprintf('règlement du %s (%.2f) refusé : %s', $date, $montant, Str::limit($this->messageLisible($e), 160));

                continue;
            }

            $compteurs['repris']++;
            $compteurs['montant'] = round($compteurs['montant'] + $montant, 2);

            if ($associe !== null) {
                $compteurs['associe'] = ($compteurs['associe'] ?? 0) + 1;
                $compteurs['montant_associe'] = round(($compteurs['montant_associe'] ?? 0) + $montant, 2);
                $raison[] = sprintf('règlement du %s (%.2f) passé au compte courant d\'associé %s', $date, $montant, $associe->code);
            }

            // Art. 106-II du CGI : réglée en espèces au-delà du seuil, la TVA
            // de la facture n'est pas déductible. L'écriture d'achat est déjà
            // passée (et juste à sa date) : la régularisation est à faire.
            $enEspeces = $tresorerie?->type === CompteTresorerie::TYPE_CAISSE
                || ($associe !== null && $this->associeEnEspeces($paiement, (string) ($paiement['paid_through_account_name'] ?? '')));

            if ($enEspeces && $montant >= self::SEUIL_ESPECES
                && (float) $document->total_tva > 0.005) {
                $raison[] = sprintf(
                    'règlement en espèces de %.2f (seuil de %d MAD, art. 106-II du CGI) : la TVA de %.2f n\'est pas déductible, à régulariser',
                    $montant, (int) self::SEUIL_ESPECES, (float) $document->total_tva,
                );
            }

            if (! $simulation) {
                $index['paiements']->put($sourceId, true);
            }
        }
    }

    /** Un règlement Books peut solder plusieurs factures : c'est son APPLICATION à celle-ci qui compte. */
    private function idReglement(array $paiement, array $facture): string
    {
        $id = (string) ($paiement['bill_payment_id'] ?? '');

        if ($id !== '') {
            return $id;
        }

        $paiementId = (string) ($paiement['payment_id'] ?? '');

        return $paiementId !== '' ? $paiementId.':'.($facture['bill_id'] ?? '') : '';
    }

    /**
     * Ce que Books a soldé SANS argent : total − solde − règlements. C'est le
     * montant des avoirs imputés (« vendor credits »), que le module Achats ne
     * sait pas porter : le reste dû de Dolibarr est plus élevé d'autant.
     */
    private function soldeParAvoir(array $facture): float
    {
        $regle = 0.0;

        foreach ($facture['payments'] ?? [] as $paiement) {
            $regle += round((float) ($paiement['amount'] ?? 0), 2);
        }

        return max(0.0, round((float) ($facture['total'] ?? 0) - (float) ($facture['balance'] ?? 0) - $regle, 2));
    }

    private function raisonAvoir(float $avoir, array $facture): string
    {
        $numeros = array_filter(array_map(
            fn ($c) => (string) ($c['vendor_credit_number'] ?? ''),
            (array) ($facture['vendor_credits'] ?? []),
        ));

        return sprintf(
            'soldée chez Books à hauteur de %.2f par avoir%s NON repris : le reste dû Dolibarr (4411) dépasse celui de Books '
            .'d\'autant — passez l\'avoir en OD (D 4411 / C charge et TVA) et lettrez',
            $avoir,
            $numeros !== [] ? ' '.implode(', ', $numeros) : '',
        );
    }

    /**
     * Le mode Dolibarr. La trésorerie décide d'abord : une caisse ne sort que
     * des espèces. Sur une banque, le libellé de Books (« Check », « Bank
     * Transfer »…) ; un « Cash » tiré sur une banque devient « autre ».
     */
    private function mode(string $modeZoho, CompteTresorerie $tresorerie): string
    {
        if ($tresorerie->type === CompteTresorerie::TYPE_CAISSE) {
            return 'especes';
        }

        return $this->modeDeZoho($modeZoho);
    }

    /** Le mode de Books seul, sans trésorerie pour le trancher. */
    private function modeDeZoho(string $modeZoho): string
    {
        $mode = Str::lower(Str::ascii($modeZoho));

        return match (true) {
            str_contains($mode, 'check'), str_contains($mode, 'cheque') => 'cheque',
            str_contains($mode, 'transfer'), str_contains($mode, 'virement'), str_contains($mode, 'remittance') => 'virement',
            str_contains($mode, 'card'), str_contains($mode, 'carte') => 'carte',
            default => 'autre',
        };
    }

    /**
     * Une facture déjà dans Dolibarr — même fournisseur, même numéro, même
     * montant — serait comptée deux fois : saisie à la main avant la reprise,
     * ou reprise de Books sous un AUTRE bill_id (supprimée puis ressaisie chez
     * Books). On refuse et on le dit ; c'est à l'utilisateur de choisir.
     */
    private function refuserDoublon(Tiers $fournisseur, string $numero, float $total, string $zohoId): void
    {
        if ($numero === '') {
            return;
        }

        $doublon = DocumentAchat::query()
            ->where('type', DocumentAchat::TYPE_FACTURE)
            ->where('tiers_id', $fournisseur->id)
            ->where('ref_fournisseur', $numero)
            ->where(fn ($q) => $q->whereNull('source_id')->orWhere('source_id', '!=', $zohoId))
            ->get(['code', 'total_ttc', 'source_id'])
            ->first(fn (DocumentAchat $d) => abs((float) $d->total_ttc - $total) < 0.01);

        if ($doublon === null) {
            return;
        }

        if ($doublon->source_id === null) {
            throw new RuntimeException(sprintf(
                'doublon probable de la facture %s saisie à la main (même fournisseur, même numéro, même montant)',
                $doublon->code,
            ));
        }

        throw new RuntimeException(sprintf(
            'doublon probable de la facture %s, déjà reprise de Books sous l\'identifiant %s (même fournisseur, même numéro, '
            .'même montant) : ressaisie chez Books ? à trancher à la main',
            $doublon->code,
            $doublon->source_id,
        ));
    }

    /**
     * Le fournisseur : son identifiant Zoho (repris par zoho:import-tiers),
     * sinon son nom. Introuvable, la facture est REFUSÉE : créer un tiers au
     * passage fabriquerait des doublons que personne ne verrait, et l'import
     * des tiers est fait pour cela.
     */
    private function fournisseur(array $piece, array $index): Tiers
    {
        $tiers = $this->tiersDe($piece, $index);

        if ($tiers === null) {
            throw new RuntimeException(sprintf(
                'fournisseur « %s » absent de Dolibarr : jouez d\'abord zoho:import-tiers',
                (string) ($piece['vendor_name'] ?? '?'),
            ));
        }

        return $tiers;
    }

    private function tiersDe(array $piece, array $index): ?Tiers
    {
        $zohoId = (string) ($piece['vendor_id'] ?? '');
        $cleNom = CleDeRapprochement::nom((string) ($piece['vendor_name'] ?? ''));

        return ($zohoId !== '' ? $index['tiers_source']->get($zohoId) : null)
            ?? ($cleNom !== '' ? $index['tiers_nom']->get($cleNom) : null);
    }

    private function notes(array $facture): string
    {
        $notes = 'Reprise Zoho Books — facture fournisseur '.(($facture['bill_number'] ?? '') ?: '?').'.';

        if ($reference = trim((string) ($facture['reference_number'] ?? ''))) {
            $notes .= ' Réf. '.$reference.'.';
        }

        return $notes;
    }

    /**
     * Une facture reprise que Books ne liste plus (supprimée) est toujours
     * dans la comptabilité de Dolibarr. Personne ne le saurait sans ceci.
     *
     * @param  array<string, true>  $vues
     */
    private function signalerFacturesDisparues(array &$rapport, array $index, array $vues, ?callable $progression): void
    {
        $disparues = $index['factures']->reject(fn ($id, $sourceId) => isset($vues[(string) $sourceId]));

        if ($disparues->isEmpty()) {
            return;
        }

        $documents = DocumentAchat::with('tiers')->whereIn('id', $disparues->values())->get()->keyBy('id');

        foreach ($disparues as $sourceId => $documentId) {
            $document = $documents->get($documentId);

            if ($document === null) {
                continue;
            }

            $rapport['factures_disparues']++;
            $this->signaler($rapport, [
                'piece' => 'facture',
                'zoho_id' => (string) $sourceId,
                'numero' => (string) $document->ref_fournisseur,
                'date' => $document->date_document?->format('Y-m-d') ?? '',
                'fournisseur' => (string) $document->tiers?->name,
                'total' => number_format((float) $document->total_ttc, 2, '.', ''),
                'ht' => '', 'tva' => '',
                'action' => 'signale',
                'raison' => sprintf('facture %s reprise de Books mais absente de Books aujourd\'hui (supprimée ?) : '
                    .'à contre-passer ou à garder, à trancher', $document->code),
            ], $progression);
        }

        $this->avertissements[] = sprintf('%d facture(s) reprise(s) ne figurent plus dans Books : voir les lignes « signale » du journal.',
            $rapport['factures_disparues']);
    }

    /* ------------------------------------------------------------------ */
    /*  Avoirs fournisseurs, avances */
    /* ------------------------------------------------------------------ */

    /**
     * Le module Achats n'a pas d'avoir fournisseur : les « vendor credits » de
     * Books sont LISTÉS, pas repris. Les écrire en facture négative
     * fausserait le statut des factures et la balance âgée.
     */
    private function signalerAvoirs(array &$rapport, array $filtres, ?callable $progression): void
    {
        try {
            foreach ($this->zoho->avoirsFournisseurs($filtres) as $avoir) {
                if (in_array((string) ($avoir['status'] ?? ''), self::STATUTS_IGNORES, true)) {
                    continue;
                }

                $rapport['avoirs_signales']++;
                $this->signaler($rapport, [
                    'piece' => 'avoir',
                    'zoho_id' => (string) ($avoir['vendor_credit_id'] ?? ''),
                    'numero' => (string) ($avoir['vendor_credit_number'] ?? ''),
                    'date' => (string) ($avoir['date'] ?? ''),
                    'fournisseur' => (string) ($avoir['vendor_name'] ?? ''),
                    'total' => (string) ($avoir['total'] ?? ''),
                    'ht' => '', 'tva' => '',
                    'action' => 'signale',
                    'raison' => 'avoir fournisseur non repris (pas d\'avoir au module Achats) : à passer en OD',
                ], $progression);
            }
        } catch (Throwable $e) {
            $this->illisible($rapport, 'avoir', 'avoirs fournisseurs illisibles', $e, 'ZohoBooks.debitnotes.READ');
        }
    }

    /**
     * Un règlement fournisseur de Books qui n'est imputé à aucune facture
     * (avance, acompte, trop-versé) n'apparaît dans aucune facture : il n'est
     * pas repris, et la banque de Dolibarr est plus haute d'autant que le
     * relevé. On le dit, montant compris.
     */
    private function signalerAvances(array &$rapport, array $filtres, ?callable $progression): void
    {
        try {
            foreach ($this->zoho->reglementsFournisseurs($filtres) as $reglement) {
                $libre = round((float) ($reglement['unused_amount'] ?? $reglement['balance'] ?? 0), 2);

                if ($libre <= 0.005) {
                    continue;
                }

                $rapport['avances_signalees']['nombre']++;
                $rapport['avances_signalees']['montant'] = round($rapport['avances_signalees']['montant'] + $libre, 2);
                $this->signaler($rapport, [
                    'piece' => 'reglement',
                    'zoho_id' => (string) ($reglement['payment_id'] ?? ''),
                    'numero' => (string) ($reglement['payment_number'] ?? $reglement['reference_number'] ?? ''),
                    'date' => (string) ($reglement['date'] ?? ''),
                    'fournisseur' => (string) ($reglement['vendor_name'] ?? ''),
                    'total' => (string) ($reglement['amount'] ?? ''),
                    'ht' => '', 'tva' => '',
                    'action' => 'signale',
                    'raison' => sprintf(
                        'règlement fournisseur dont %.2f ne sont imputés à aucune facture (avance, 4091) : NON repris — '
                        .'la trésorerie « %s » de Dolibarr dépasse le relevé d\'autant, à saisir en OD',
                        $libre,
                        (string) ($reglement['paid_through_account_name'] ?? '?'),
                    ),
                ], $progression);
            }
        } catch (Throwable $e) {
            $this->illisible($rapport, 'reglement', 'règlements fournisseurs illisibles (avances non vérifiées)', $e, 'ZohoBooks.vendorpayments.READ');
        }
    }

    /* ------------------------------------------------------------------ */
    /*  Dépenses hors facture */
    /* ------------------------------------------------------------------ */

    private function traiterDepense(array $resume, array &$index, bool $simulation): array
    {
        $zohoId = (string) ($resume['expense_id'] ?? '');
        $detail = [
            'piece' => 'depense',
            'zoho_id' => $zohoId,
            'numero' => (string) ($resume['reference_number'] ?? ''),
            'date' => (string) ($resume['date'] ?? ''),
            'fournisseur' => (string) ($resume['vendor_name'] ?? ''),
            'total' => (string) ($resume['total'] ?? ''),
            'ht' => '', 'tva' => '',
        ];
        $issue = fn (string $issue, string $action, string $raison, array $extra = []) => [
            'famille' => 'depenses', 'issue' => $issue,
            'detail' => $detail + ['action' => $action, 'raison' => $raison],
        ] + $extra;

        if ((bool) ($resume['is_personal'] ?? false)) {
            return $issue('ignorees', 'ignore', 'dépense personnelle chez Books');
        }

        if ($index['depenses']->has($zohoId)) {
            return $issue('deja_presentes', 'inchange', 'déjà reprise');
        }

        try {
            $depense = $this->lireDetail(fn () => $this->zoho->depense($zohoId));
        } catch (Throwable $e) {
            return $issue('refusees', 'refuse', 'détail illisible : '.$e->getMessage());
        }

        try {
            ['montants' => $montants, 'raison' => $raison, 'associe' => $associe] = $this->ecrireDepense($depense, $index, $simulation);
        } catch (Throwable $e) {
            return $issue('refusees', 'refuse', Str::limit($this->messageLisible($e), 250));
        }

        return $issue('reprises', 'importe', $raison === [] ? 'reprise' : implode(' ; ', $raison), ['montants' => $montants]
            + ($associe ? ['compte_courant_associe' => ['depenses' => 1, 'reglements' => 0, 'montant' => $montants['ttc']]] : []));
    }

    /**
     * Une dépense de Books devient une dépense de trésorerie (lot 2) : même
     * écriture qu'une saisie à l'écran, mêmes contrôles (exercice ouvert,
     * caisse jamais créditrice, taux de TVA du CGI). Une TVA non déductible
     * (taxe déclarée telle, ou dépense réglée en espèces au-delà du seuil de
     * l'art. 106-II) est passée à taux 0 : elle reste dans la charge.
     *
     * Payée par un compte de Books que l'entreprise a associé au compte
     * courant d'un associé (4463) : écriture OD, sans opération de trésorerie
     * (ecrireDepenseParAssocie).
     *
     * @return array{montants: array{ht: float, tva: float, ttc: float}, raison: list<string>, associe: bool}
     */
    private function ecrireDepense(array $depense, array &$index, bool $simulation): array
    {
        $zohoId = (string) ($depense['expense_id'] ?? '');
        $date = (string) ($depense['date'] ?? '');

        if ($date === '') {
            throw new RuntimeException('dépense sans date');
        }

        $this->exigerDirhams($depense);

        $lignes = $depense['line_items'] ?? [];

        if ($lignes === []) {
            $lignes = [[
                'account_name' => $depense['account_name'] ?? '',
                'tax_percentage' => $depense['tax_percentage'] ?? 0,
            ]];
        }

        $comptesDistincts = array_unique(array_map(fn ($l) => CorrespondanceComptesZoho::cle((string) ($l['account_name'] ?? '')), $lignes));
        $tauxDistincts = array_unique(array_map(fn ($l) => round((float) ($l['tax_percentage'] ?? 0), 2), $lignes));

        if (count($comptesDistincts) > 1 || count($tauxDistincts) > 1) {
            throw new RuntimeException(sprintf(
                'dépense ventilée sur %d comptes / %d taux : une dépense de trésorerie n\'a qu\'une contrepartie, à saisir à la main',
                count($comptesDistincts),
                count($tauxDistincts),
            ));
        }

        $compte = $this->correspondance->compteDAchat((string) ($lignes[0]['account_name'] ?? ''));
        $taux = (float) reset($tauxDistincts);

        if (! $this->tauxDuBareme($taux)) {
            throw new RuntimeException($this->messageHorsBareme($taux));
        }

        $ttc = round((float) ($depense['total'] ?? 0), 2);

        if ($ttc <= 0) {
            throw new RuntimeException('dépense de montant nul ou négatif');
        }

        // Le total de Books fait foi ; la TVA, recalculée du TTC au centime
        // (OperationsDiversesService::ventiler), ne peut s'écarter de celle de
        // Books que d'UN arrondi : au-delà, la dépense ne dit pas ce qu'on croit.
        [$ht, $tva] = OperationsDiversesService::ventiler($ttc, $taux);
        $tvaBooks = round((float) ($depense['tax_amount'] ?? $tva), 2);

        if (abs($tvaBooks - $tva) > 0.01) {
            throw new RuntimeException(sprintf('TVA incohérente : %.2f chez Books, %.2f pour %.2f TTC à %s %%', $tvaBooks, $tva, $ttc, $taux));
        }

        $raison = [];
        $tauxRetenu = $taux;

        if ($taux > 0) {
            $nomTaxe = $this->nomTaxe($lignes[0]) ?: $this->nomTaxe($depense);

            if (! $this->correspondance->tvaDeductible($nomTaxe)) {
                $tauxRetenu = 0.0;
                $raison[] = sprintf('TVA « %s » de %.2f non déductible, laissée dans la charge', $nomTaxe, $tva);
            }
        }

        $tiers = $this->tiersDe($depense, $index);
        $libelle = trim((string) ($depense['description'] ?? ''));
        $libelle = $libelle !== '' ? $libelle : trim((string) ($lignes[0]['account_name'] ?? 'Dépense')).' (Zoho Books)';

        $associe = null;

        $ecriture = function () use ($depense, $date, $ttc, $tva, &$tauxRetenu, $compte, $tiers, $libelle, $zohoId, &$raison, &$associe): void {
            $moyen = $this->moyenDePaiement(
                (string) ($depense['paid_through_account_name'] ?? ''),
                (string) ($depense['paid_through_account_id'] ?? ''),
            );

            if ($moyen instanceof Compte) {
                $associe = $moyen;

                // Même règle qu'à la caisse : réglée en espèces au-delà du seuil,
                // la TVA n'est pas déductible — que l'argent vienne de la caisse
                // de l'entreprise ou de la poche de l'associé.
                if ($tauxRetenu > 0 && $this->associeEnEspeces($depense, (string) ($depense['paid_through_account_name'] ?? '')) && $ttc >= self::SEUIL_ESPECES) {
                    $tauxRetenu = 0.0;
                    $raison[] = sprintf('réglée en espèces pour %.2f (seuil de %d MAD, art. 106-II du CGI) : TVA de %.2f non déductible, laissée dans la charge',
                        $ttc, (int) self::SEUIL_ESPECES, $tva);
                }

                $this->ecrireDepenseParAssocie($date, $ttc, $tauxRetenu, $compte, $associe, $tiers, $libelle, $zohoId,
                    trim((string) ($depense['paid_through_account_name'] ?? '')));
                $raison[] = sprintf('payée par l\'associé : passée au compte courant %s (OD), aucune trésorerie', $associe->code);

                return;
            }

            $tresorerie = $moyen;

            if ($tauxRetenu > 0 && $tresorerie->type === CompteTresorerie::TYPE_CAISSE && $ttc >= self::SEUIL_ESPECES) {
                $tauxRetenu = 0.0;
                $raison[] = sprintf('réglée en espèces pour %.2f (seuil de %d MAD, art. 106-II du CGI) : TVA de %.2f non déductible, laissée dans la charge',
                    $ttc, (int) self::SEUIL_ESPECES, $tva);
            }

            $this->operations->enregistrer([
                'type' => OperationTresorerie::TYPE_DEPENSE,
                'date' => $date,
                'montant' => $ttc,
                'mode' => $this->mode((string) ($depense['payment_mode'] ?? ''), $tresorerie),
                'taux_tva' => $tauxRetenu,
                'compte_tresorerie_id' => $tresorerie->id,
                'compte_contrepartie_id' => $compte->id,
                'tiers_id' => $tiers?->id,
                'libelle' => Str::limit($libelle, 250, ''),
                'reference' => Str::limit(trim((string) ($depense['reference_number'] ?? '')), 100, '') ?: null,
            ], null, ['source_systeme' => ImportTiersZoho::SOURCE, 'source_id' => $zohoId]);
        };

        $this->executerEnSimulationOuPas($simulation, $ecriture);

        if (! $simulation) {
            $index['depenses']->put($zohoId, true);
        }

        $montants = $tauxRetenu > 0 ? ['ht' => $ht, 'tva' => $tva, 'ttc' => $ttc] : ['ht' => $ttc, 'tva' => 0.0, 'ttc' => $ttc];

        return ['montants' => $montants, 'raison' => $raison, 'associe' => $associe !== null];
    }

    /**
     * Une dépense payée par un ASSOCIÉ, de sa poche : ce n'est pas une
     * opération de trésorerie (aucune caisse n'est créditée, le contrôle
     * « caisse jamais créditrice » n'a pas d'objet), c'est une écriture OD :
     *   D 6xxx / 2xxx  HT (TTC si la TVA n'est pas déductible)
     *   D 34552        TVA déductible des charges (34551 pour 22, 23)
     *   C 4463         TTC, au compte courant de l'associé
     * L'écriture porte l'identité Books (expense_id) : le rejeu la reconnaît.
     */
    private function ecrireDepenseParAssocie(string $date, float $ttc, float $taux, Compte $charge, Compte $associe,
        ?Tiers $tiers, string $libelle, string $zohoId, string $compteZoho): void
    {
        [$ht, $tva] = OperationsDiversesService::ventiler($ttc, $taux);
        $libelle = Str::limit($libelle, 200, '');
        $lignes = [['compte' => $charge, 'tiers_id' => $tiers?->id, 'libelle' => $libelle, 'debit' => $ht, 'credit' => 0]];

        if ($tva > 0) {
            $compteTva = match (true) {
                $charge->classe === 6 => $this->compta->compteParDefaut('tva_recuperable'),
                preg_match('/^2[23]/', $charge->code) === 1 => $this->compta->compteParCode('34551'),
                default => throw new RuntimeException("dépense taxée sur {$charge->code}, hors champ de la TVA récupérable"),
            };
            $lignes[] = ['compte' => $compteTva, 'libelle' => "TVA — {$libelle}", 'debit' => $tva, 'credit' => 0];
        }

        $lignes[] = ['compte' => $associe, 'libelle' => $libelle, 'debit' => 0, 'credit' => $ttc];

        $ecriture = $this->compta->ecrire(
            Ecriture::JOURNAL_DIVERS,
            $date,
            Str::limit(sprintf('Dépense payée par compte courant d\'associé (%s, « %s ») — %s%s',
                $associe->code, $compteZoho, $libelle, $tiers !== null ? " — {$tiers->name}" : ''), 255, ''),
            $lignes,
        );

        $ecriture->forceFill(['source_systeme' => ImportTiersZoho::SOURCE, 'source_id' => $zohoId])->save();
    }

    /**
     * Payé par l'associé, en espèces ? Le mode de Books le dit (« Cash ») ;
     * sans mode, le type Books du compte de paiement (« cash ») le dit —
     * comme la caisse 5161 le disait avant que ce compte passe en 4463.
     */
    private function associeEnEspeces(array $piece, string $nomCompte): bool
    {
        $mode = trim((string) ($piece['payment_mode'] ?? ''));

        if ($mode !== '') {
            return $this->enEspeces($mode);
        }

        $id = (string) ($piece['paid_through_account_id'] ?? '');
        $type = $this->typesTresorerie[$id] ?? $this->typesTresorerie[CorrespondanceComptesZoho::cle($nomCompte)] ?? '';

        return Str::lower($type) === 'cash';
    }

    private function enEspeces(string $modeZoho): bool
    {
        $mode = Str::lower(Str::ascii($modeZoho));

        return str_contains($mode, 'cash') || str_contains($mode, 'espece');
    }

    /* ------------------------------------------------------------------ */
    /*  Outils */
    /* ------------------------------------------------------------------ */

    /** @return array<string, Collection> */
    private function chargerIndex(): array
    {
        $tiers = Tiers::query()->get(['id', 'name', 'is_supplier', 'source_systeme', 'source_id']);

        return [
            'factures' => DocumentAchat::query()
                ->where('source_systeme', ImportTiersZoho::SOURCE)
                ->whereNotNull('source_id')
                ->pluck('id', 'source_id'),

            'paiements' => PaiementFournisseur::query()
                ->where('source_systeme', ImportTiersZoho::SOURCE)
                ->whereNotNull('source_id')
                ->pluck('source_id')
                ->flip(),

            // Une dépense reprise est une opération de trésorerie, ou — payée par
            // un associé — une simple écriture OD qui porte l'identité Books.
            'depenses' => OperationTresorerie::query()
                ->where('source_systeme', ImportTiersZoho::SOURCE)
                ->whereNotNull('source_id')
                ->pluck('source_id')
                ->merge(Ecriture::query()
                    ->where('source_systeme', ImportTiersZoho::SOURCE)
                    ->whereNotNull('source_id')
                    ->pluck('source_id'))
                ->flip(),

            'tiers_source' => $tiers
                ->where('source_systeme', ImportTiersZoho::SOURCE)
                ->whereNotNull('source_id')
                ->keyBy('source_id'),

            'tiers_nom' => $tiers
                ->keyBy(fn (Tiers $t) => CleDeRapprochement::nom($t->name))
                ->forget(''),

            'produits' => Produit::query()
                ->where('source_systeme', ImportTiersZoho::SOURCE)
                ->whereNotNull('source_id')
                ->get(['id', 'source_id'])
                ->keyBy('source_id'),
        ];
    }

    /**
     * Le type (bank, cash…) de chaque compte de paiement de Books, par
     * identifiant et par nom. Illisible, on s'en passe — seules les
     * correspondances explicites joueront — mais on le DIT : sans lui, un
     * compte « bank » n'est plus rapproché de la banque par défaut, et chaque
     * règlement sur ce compte est refusé.
     *
     * @return array<string, string>
     */
    private function lireTypesTresorerie(): array
    {
        $types = [];
        $this->typesIllisibles = null;

        try {
            foreach ($this->zoho->comptesBancaires() as $compte) {
                $type = (string) ($compte['account_type'] ?? '');

                if ($id = (string) ($compte['account_id'] ?? '')) {
                    $types[$id] = $type;
                }

                if ($cle = CorrespondanceComptesZoho::cle((string) ($compte['account_name'] ?? ''))) {
                    $types[$cle] = $type;
                }
            }
        } catch (Throwable $e) {
            $this->typesIllisibles = Str::limit($e->getMessage(), 160);
            $this->avertissements[] = sprintf(
                'Types des comptes de paiement illisibles (%s) — scope ZohoBooks.banking.READ ? Sans eux, un compte '
                .'« bank » sans décision n\'est pas rapproché de la banque par défaut et ses règlements sont refusés.',
                $this->typesIllisibles,
            );

            return [];
        }

        return $types;
    }

    /** @return array<string, string> identifiant de taxe → nom */
    private function lireTaxes(): array
    {
        $noms = [];

        try {
            foreach ($this->zoho->taxes() as $taxe) {
                if ($id = (string) ($taxe['tax_id'] ?? '')) {
                    $noms[$id] = (string) ($taxe['tax_name'] ?? '');
                }
            }
        } catch (Throwable $e) {
            $this->avertissements[] = sprintf(
                'Taxes de Books illisibles (%s) : une ligne qui ne porte que l\'identifiant de sa taxe sera traitée comme '
                .'une TVA déductible ordinaire.',
                Str::limit($e->getMessage(), 160),
            );
        }

        return $noms;
    }

    private function nomTaxe(array $piece): string
    {
        $nom = trim((string) ($piece['tax_name'] ?? ''));

        return $nom !== '' ? $nom : ($this->nomsTaxes[(string) ($piece['tax_id'] ?? '')] ?? '');
    }

    /**
     * Ce qui a payé, pour un compte de paiement de Books : sa banque ou sa
     * caisse, ou le compte courant d'associé (4463) que l'entreprise lui a
     * associé. Le refus dit aussi pourquoi le type manque.
     */
    private function moyenDePaiement(string $nom, string $id): CompteTresorerie|Compte
    {
        try {
            return $this->correspondance->moyenDePaiement(
                $nom,
                $this->typesTresorerie[$id] ?? $this->typesTresorerie[CorrespondanceComptesZoho::cle($nom)] ?? null,
            );
        } catch (RuntimeException $e) {
            if ($this->typesIllisibles === null) {
                throw $e;
            }

            throw new RuntimeException($e->getMessage().' — types des comptes de paiement de Books illisibles : '.$this->typesIllisibles, 0, $e);
        }
    }

    private function tauxDuBareme(float $taux): bool
    {
        return in_array(round($taux, 2), array_map('floatval', OperationsDiversesService::TAUX_TVA), true);
    }

    private function messageHorsBareme(float $taux): string
    {
        return sprintf(
            'taux de TVA de %s %% hors barème du CGI (%s)',
            rtrim(rtrim(number_format($taux, 2, '.', ''), '0'), '.'),
            implode(', ', OperationsDiversesService::TAUX_TVA),
        );
    }

    private function exigerDirhams(array $piece): void
    {
        $devise = strtoupper((string) ($piece['currency_code'] ?? self::DEVISE));
        $taux = (float) ($piece['exchange_rate'] ?? 1);

        if ($devise !== self::DEVISE || abs($taux - 1) > 0.000001) {
            throw new RuntimeException(sprintf('pièce en %s (taux %s) : seules les pièces en dirhams sont reprises', $devise, $taux));
        }
    }

    /** Un appel de détail, puis une pause : Books borne ses appels par minute. */
    private function lireDetail(callable $appel): array
    {
        $piece = $appel();
        $pause = (int) config('zoho.books.pause_entre_details_ms', 0);

        if ($pause > 0) {
            usleep($pause * 1000);
        }

        if ($piece === []) {
            throw new RuntimeException('réponse vide');
        }

        return $piece;
    }

    /**
     * La simulation emprunte le chemin réel, puis l'annule. Imbriquée dans une
     * autre simulation, la transaction devient un point de sauvegarde : rien
     * n'en sort non plus.
     */
    private function executerEnSimulationOuPas(bool $simulation, callable $travail): void
    {
        if (! $simulation) {
            DB::transaction($travail);

            return;
        }

        try {
            DB::transaction(function () use ($travail) {
                $travail();

                throw new SimulationTerminee;
            });
        } catch (SimulationTerminee) {
            // Annulation voulue.
        }
    }

    private function noter(array &$rapport, array $resultat, ?callable $progression): void
    {
        $famille = $resultat['famille'];
        $rapport[$famille][$resultat['issue']]++;

        if (isset($resultat['montants'])) {
            foreach (['ht', 'tva', 'ttc'] as $cle) {
                $rapport[$famille][$cle] = round($rapport[$famille][$cle] + $resultat['montants'][$cle], 2);
            }

            $resultat['detail']['ht'] = number_format($resultat['montants']['ht'], 2, '.', '');
            $resultat['detail']['tva'] = number_format($resultat['montants']['tva'], 2, '.', '');
        }

        if (isset($resultat['paiements'])) {
            $rapport['paiements']['repris'] += $resultat['paiements']['repris'];
            $rapport['paiements']['refuses'] += $resultat['paiements']['refuses'];
            $rapport['paiements']['montant'] = round($rapport['paiements']['montant'] + $resultat['paiements']['montant'], 2);

            if (($resultat['paiements']['associe'] ?? 0) > 0) {
                $resultat['compte_courant_associe'] = [
                    'depenses' => 0,
                    'reglements' => $resultat['paiements']['associe'],
                    'montant' => $resultat['paiements']['montant_associe'] ?? 0.0,
                ];
            }
        }

        // Payé par un associé, de sa poche : ce que le compte courant (4463) a reçu.
        if (isset($resultat['compte_courant_associe'])) {
            $cca = &$rapport['compte_courant_associe'];
            $cca['depenses'] += $resultat['compte_courant_associe']['depenses'];
            $cca['reglements'] += $resultat['compte_courant_associe']['reglements'];
            $cca['montant'] = round($cca['montant'] + $resultat['compte_courant_associe']['montant'], 2);
            unset($cca);
        }

        if (($resultat['avoir_impute'] ?? 0) > 0.005) {
            $rapport['avoirs_imputes']['factures']++;
            $rapport['avoirs_imputes']['montant'] = round($rapport['avoirs_imputes']['montant'] + $resultat['avoir_impute'], 2);
        }

        $this->signaler($rapport, $resultat['detail'], $progression);
    }

    /** @param  array<string, string>  $detail */
    private function signaler(array &$rapport, array $detail, ?callable $progression): void
    {
        $rapport['details'][] = $detail;

        if ($progression !== null) {
            $progression($detail);
        }
    }

    private function illisible(array &$rapport, string $piece, string $quoi, Throwable $e, string $scope): void
    {
        $message = sprintf('%s : %s — scope %s ?', $quoi, Str::limit($e->getMessage(), 160), $scope);
        $this->avertissements[] = ucfirst($message);
        $rapport['details'][] = [
            'piece' => $piece, 'zoho_id' => '', 'numero' => '', 'date' => '', 'fournisseur' => '',
            'total' => '', 'ht' => '', 'tva' => '', 'action' => 'signale', 'raison' => $message,
        ];
    }

    private function designation(array $item): string
    {
        $nom = trim((string) ($item['name'] ?? ''));

        if ($nom === '') {
            $nom = trim((string) ($item['description'] ?? '')) ?: (trim((string) ($item['account_name'] ?? '')) ?: 'Achat');
        }

        return Str::limit($nom, 250, '');
    }

    /** Fait tomber le document sur le montant de Books, sur sa plus grosse ligne. */
    private function absorberEcart(DocumentAchat $document, float $ecart): void
    {
        $document->load('lignes');
        $ligne = $document->lignes->sortByDesc(fn ($l) => abs((float) $l->montant_ttc))->first();

        if ($ligne === null) {
            return;
        }

        $deltaHt = round($ecart / (1 + (float) $ligne->tva_rate / 100), 2);
        $deltaTva = round($ecart - $deltaHt, 2);

        $ligne->update([
            'montant_ht' => round((float) $ligne->montant_ht + $deltaHt, 2),
            'montant_tva' => round((float) $ligne->montant_tva + $deltaTva, 2),
            'montant_ttc' => round((float) $ligne->montant_ttc + $ecart, 2),
        ]);

        $document->load('lignes');

        $document->update([
            'total_ht' => round($document->lignes->sum(fn ($l) => (float) $l->montant_ht), 2),
            'total_tva' => round($document->lignes->sum(fn ($l) => (float) $l->montant_tva), 2),
            'total_ttc' => round($document->lignes->sum(fn ($l) => (float) $l->montant_ttc), 2),
        ]);
    }

    private function messageLisible(Throwable $e): string
    {
        if ($e instanceof ValidationException) {
            return implode(' ', array_merge(...array_values($e->errors())));
        }

        return $e->getMessage();
    }
}
