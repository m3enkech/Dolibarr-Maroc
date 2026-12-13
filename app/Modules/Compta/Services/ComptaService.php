<?php

namespace App\Modules\Compta\Services;

use App\Core\Sequences\SequenceService;
use App\Modules\Achats\Models\DocumentAchat;
use App\Modules\Achats\Models\PaiementFournisseur;
use App\Modules\Compta\Models\ComptaMapping;
use App\Modules\Compta\Models\Compte;
use App\Modules\Compta\Models\Ecriture;
use App\Modules\Compta\Models\EcritureLigne;
use App\Modules\Compta\Models\Exercice;
use App\Modules\Compta\PlanComptableMarocain;
use App\Modules\Tresorerie\Models\CompteTresorerie;
use App\Modules\Tresorerie\Services\CompteDeReglement;
use App\Modules\Ventes\Models\DocumentVente;
use App\Modules\Ventes\Models\Paiement;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ComptaService
{
    /**
     * Mode de paiement → clé de mapping (compte de trésorerie) d'un règlement
     * sans compte choisi. Le chèque y vaut pour un chèque REÇU : un chèque
     * ÉMIS va en banque (voir cleDuMode).
     */
    private const MODE_VERS_MAPPING = [
        'especes' => 'caisse',
        'cheque' => 'cheques',
        'virement' => 'banque',
        'carte' => 'banque',
        'autre' => 'banque',
    ];

    public function __construct(private SequenceService $sequences) {}

    /**
     * Charge le plan comptable PCGM (sous-ensemble PME) et les comptes par
     * défaut pour le tenant courant. Idempotent, appelé à la volée : aucune
     * configuration n'est demandée à l'entreprise.
     */
    public function initialiserPlanComptable(): void
    {
        // Rattrapage inclus : un tenant existant dont le plan est déjà seedé
        // reçoit les comptes système ET les mappings ajoutés par les versions
        // suivantes (achats, immobilisations…).
        //
        // Complet = chaque CODE du plan est présent, système ou non. Compter
        // les seuls comptes système ne finissait jamais chez une entreprise
        // qui avait déjà créé l'un de ces codes à la main (un 4497 d'attente,
        // un compte importé par la balance d'ouverture) : la boucle ne le
        // recréait pas, le compte restait court d'un, et les 87 requêtes du
        // rattrapage se rejouaient à CHAQUE appel — liste, caisse, relevé,
        // chaque écriture. Mesuré : 11 requêtes pour lister les tiers, 98
        // chez cette entreprise-là.
        $codes = array_column(PlanComptableMarocain::COMPTES, 0);
        $comptesComplets = Compte::whereIn('code', $codes)->count() >= count($codes);
        $mappingsComplets = ComptaMapping::count() >= count(PlanComptableMarocain::MAPPINGS_DEFAUT);

        if ($comptesComplets && $mappingsComplets) {
            return;
        }

        DB::transaction(function () {
            foreach (PlanComptableMarocain::COMPTES as [$code, $label]) {
                if (! Compte::where('code', $code)->exists()) {
                    Compte::create([
                        'code' => $code,
                        'label' => $label,
                        'classe' => (int) $code[0],
                        'is_system' => true,
                    ]);
                }
            }

            foreach (PlanComptableMarocain::MAPPINGS_DEFAUT as $cle => $code) {
                if (! ComptaMapping::where('cle', $cle)->exists()) {
                    ComptaMapping::create([
                        'cle' => $cle,
                        'compte_id' => Compte::where('code', $code)->firstOrFail()->id,
                    ]);
                }
            }
        });
    }

    public function compteParCode(string $code): Compte
    {
        $this->initialiserPlanComptable();

        return Compte::where('code', $code)->firstOrFail();
    }

    public function compteParDefaut(string $cle): Compte
    {
        $this->initialiserPlanComptable();

        $mapping = ComptaMapping::with('compte')->where('cle', $cle)->first();

        if ($mapping === null) {
            throw new \RuntimeException("Compte par défaut introuvable pour la clé [{$cle}].");
        }

        return $mapping->compte;
    }

    /**
     * Clé de mapping qui reçoit un règlement de ce mode et de ce sens quand
     * aucun compte n'est choisi.
     *
     * Le chèque dépend du SENS (décision du 24/11/2026, règle CGNC) :
     *   - REÇU d'un client, il attend en 5111 « Chèques à encaisser » jusqu'à
     *     sa remise en banque (bordereau de remise, module Trésorerie) ;
     *   - ÉMIS (fournisseur, remboursement d'avoir, dépense), il est tiré sur
     *     la banque, CRÉDITÉE dès l'émission : la provision est engagée, et le
     *     rapprochement attend le débit du relevé sur ce compte-là. Jusqu'au
     *     24/11/2026 il était crédité en 5111 ; ces écritures-là restent
     *     telles quelles (SoldesTresorerieService::transitCheques les montre
     *     comme chèques émis), seuls les règlements suivants changent.
     */
    public static function cleDuMode(string $mode, string $sens = CompteDeReglement::ENCAISSEMENT): string
    {
        if ($mode === 'cheque' && $sens === CompteDeReglement::DECAISSEMENT) {
            return 'banque';
        }

        return self::MODE_VERS_MAPPING[$mode] ?? 'banque';
    }

    /**
     * Compte comptable d'un règlement : celui de la trésorerie CHOISIE, sinon
     * le compte par défaut de la clé (mapping) — exactement le comportement
     * d'avant les comptes de trésorerie, mapping modifié compris.
     *
     * Le choix a été validé à l'enregistrement du règlement (existe chez
     * l'entreprise, actif, compatible avec le mode : CompteDeReglement) ; ici
     * on ne fait que le suivre. findOrFail scopé : un id étranger n'écrit rien.
     */
    public function compteDeTresorerie(?int $compteTresorerieId, string $cleParDefaut): Compte
    {
        if ($compteTresorerieId === null) {
            return $this->compteParDefaut($cleParDefaut);
        }

        return CompteTresorerie::with('compte')->findOrFail($compteTresorerieId)->compte;
    }

    /**
     * Balance âgée : solde ouvert (lignes NON lettrées) du compte collectif
     * clients (créances) ou fournisseurs (dettes), ventilé par tiers et par
     * tranche d'ancienneté (0-30 / 31-60 / 61-90 / +90 jours) calculée depuis
     * la date de pièce jusqu'à la date de référence.
     *
     * @return array<string, mixed>
     */
    public function balanceAgee(string $type, ?string $dateReference = null): array
    {
        $this->initialiserPlanComptable();

        $compte = $this->compteParDefaut($type === 'fournisseurs' ? 'fournisseurs' : 'clients');
        $sensCreance = $type !== 'fournisseurs'; // clients : débiteur ; fournisseurs : créditeur
        $dateRef = $dateReference !== null ? Carbon::parse($dateReference) : now();

        $lignes = EcritureLigne::query()
            ->where('compte_id', $compte->id)
            ->whereNull('lettrage')
            ->whereHas('ecriture')
            ->with(['ecriture:id,date_ecriture', 'tiers:id,code,name'])
            ->get();

        $tranches = ['t0_30', 't31_60', 't61_90', 't90_plus'];
        $vide = fn () => array_fill_keys([...$tranches, 'total'], 0.0);

        $parTiers = [];
        $totaux = $vide();

        foreach ($lignes as $ligne) {
            $montant = $sensCreance
                ? (float) $ligne->debit - (float) $ligne->credit
                : (float) $ligne->credit - (float) $ligne->debit;

            if (abs($montant) < 0.005) {
                continue;
            }

            $date = $ligne->ecriture->date_ecriture;
            $age = $date ? max(0, $date->diffInDays($dateRef, false)) : 0;
            $tranche = $age <= 30 ? 't0_30' : ($age <= 60 ? 't31_60' : ($age <= 90 ? 't61_90' : 't90_plus'));

            $tiersId = $ligne->tiers_id ?? 0;
            if (! isset($parTiers[$tiersId])) {
                $parTiers[$tiersId] = [
                    'tiers_id' => $ligne->tiers_id,
                    'code' => $ligne->tiers?->code,
                    'name' => $ligne->tiers?->name ?? 'Sans tiers',
                    ...$vide(),
                ];
            }

            $parTiers[$tiersId][$tranche] += $montant;
            $parTiers[$tiersId]['total'] += $montant;
            $totaux[$tranche] += $montant;
            $totaux['total'] += $montant;
        }

        $fmt = fn (array $row): array => array_map(
            fn ($v) => is_float($v) ? number_format(round($v, 2), 2, '.', '') : $v,
            $row,
        );

        // On n'affiche que les tiers dont le solde ouvert n'est pas nul.
        $data = collect($parTiers)
            ->filter(fn ($row) => abs($row['total']) >= 0.005)
            ->sortByDesc('total')
            ->map($fmt)
            ->values();

        return [
            'type' => $sensCreance ? 'clients' : 'fournisseurs',
            'date_reference' => $dateRef->format('Y-m-d'),
            'data' => $data,
            'totaux' => $fmt($totaux),
        ];
    }

    /**
     * Écriture de vente (journal VT) générée à la validation d'une facture :
     *   Débit  3421 Clients (TTC)
     *   Crédit 7111 Ventes de marchandises (HT lignes produits)
     *   Crédit 7114 Ventes de services (HT lignes services et lignes libres)
     *   Crédit 4441 TVA facturée (total TVA)
     */
    public function ecrireVente(DocumentVente $document): Ecriture
    {
        $document->loadMissing(['lignes.produit.categorieProduit', 'tiers']);

        // Compte de vente résolu ligne par ligne : compte de la catégorie du
        // produit, sinon repli sur le mapping global (marchandises/services).
        $htParCompte = [];
        foreach ($document->lignes as $ligne) {
            $compte = $this->compteVenteLigne($ligne);
            $htParCompte[$compte->id] = round(($htParCompte[$compte->id] ?? 0) + (float) $ligne->montant_ht, 2);
        }

        $lignes = [
            ['compte' => $this->compteParDefaut('clients'), 'debit' => (float) $document->total_ttc, 'credit' => 0, 'tiers_id' => $document->tiers_id],
        ];

        foreach ($htParCompte as $compteId => $ht) {
            // Un compte de vente NÉGATIF est un débit, pas une ligne à jeter.
            // Le cas se présente dès qu'une pièce porte un arrondi ou un geste
            // commercial en moins sur un compte qui lui est propre : ignorer la
            // ligne déséquilibrait l'écriture, qui était alors rejetée en bloc
            // et la facture avec elle.
            if (abs($ht) < 0.005) {
                continue;
            }

            $lignes[] = $ht > 0
                ? ['compte' => Compte::find($compteId), 'debit' => 0, 'credit' => $ht]
                : ['compte' => Compte::find($compteId), 'debit' => -$ht, 'credit' => 0];
        }
        if ((float) $document->total_tva > 0) {
            $lignes[] = ['compte' => $this->compteParDefaut('tva_facturee'), 'debit' => 0, 'credit' => (float) $document->total_tva];
        }

        return $this->creerEcriture(
            journal: Ecriture::JOURNAL_VENTES,
            date: $document->date_document->format('Y-m-d'),
            libelle: "Facture {$document->code} — {$document->tiers->name}",
            lignes: $lignes,
            reference: $document->code,
            documentVenteId: $document->id,
            isAuto: true,
        );
    }

    /**
     * Écriture d'avoir (journal VT) : contrepassation exacte de la facture.
     *   Débit  7111/7124 Ventes (HT, ligne par ligne comme la facture)
     *   Débit  4441 TVA facturée
     *   Crédit 3421 Clients (TTC)
     */
    public function ecrireAvoir(DocumentVente $document): Ecriture
    {
        $document->loadMissing(['lignes.produit.categorieProduit', 'tiers']);

        $htParCompte = [];
        foreach ($document->lignes as $ligne) {
            $compte = $this->compteVenteLigne($ligne);
            $htParCompte[$compte->id] = round(($htParCompte[$compte->id] ?? 0) + (float) $ligne->montant_ht, 2);
        }

        $lignes = [];
        foreach ($htParCompte as $compteId => $ht) {
            if ($ht > 0) {
                $lignes[] = ['compte' => Compte::find($compteId), 'debit' => $ht, 'credit' => 0];
            }
        }
        if ((float) $document->total_tva > 0) {
            $lignes[] = ['compte' => $this->compteParDefaut('tva_facturee'), 'debit' => (float) $document->total_tva, 'credit' => 0];
        }
        $lignes[] = ['compte' => $this->compteParDefaut('clients'), 'debit' => 0, 'credit' => (float) $document->total_ttc, 'tiers_id' => $document->tiers_id];

        return $this->creerEcriture(
            journal: Ecriture::JOURNAL_VENTES,
            date: $document->date_document->format('Y-m-d'),
            libelle: "Avoir {$document->code} — {$document->tiers->name}",
            lignes: $lignes,
            reference: $document->code,
            documentVenteId: $document->id,
            isAuto: true,
        );
    }

    /**
     * Écriture d'encaissement (journal BQ) :
     *   Débit  compte de la trésorerie choisie, sinon 5141/5161/5111 selon le mode
     *   Crédit 3421 Clients
     * Pour un avoir, le paiement est un remboursement : écriture inversée
     * (débit clients, crédit trésorerie) — et un chèque de remboursement est
     * ÉMIS, donc tiré sur la banque, jamais sur 5111 (cleDuMode).
     */
    public function ecrireEncaissement(Paiement $paiement, DocumentVente $document): Ecriture
    {
        $montant = (float) $paiement->montant;
        $estAvoir = $document->type === DocumentVente::TYPE_AVOIR;
        $cle = self::cleDuMode($paiement->mode, $estAvoir ? CompteDeReglement::DECAISSEMENT : CompteDeReglement::ENCAISSEMENT);

        $tresorerie = ['compte' => $this->compteDeTresorerie($paiement->compte_tresorerie_id, $cle), 'debit' => $estAvoir ? 0 : $montant, 'credit' => $estAvoir ? $montant : 0];
        $clients = ['compte' => $this->compteParDefaut('clients'), 'debit' => $estAvoir ? $montant : 0, 'credit' => $estAvoir ? 0 : $montant, 'tiers_id' => $document->tiers_id];

        return $this->creerEcriture(
            journal: Ecriture::JOURNAL_TRESORERIE,
            date: $paiement->date_paiement->format('Y-m-d'),
            libelle: ($estAvoir ? 'Remboursement ' : 'Encaissement ')."{$document->code} — ".($paiement->reference ?: $paiement->mode),
            lignes: [$tresorerie, $clients],
            reference: $document->code,
            documentVenteId: $document->id,
            isAuto: true,
        );
    }

    /**
     * Écriture d'achat (journal AC) à la validation d'une facture fournisseur :
     *   Débit  6111 Achats de marchandises (HT lignes produits)
     *   Débit  6117 Achats de services (HT lignes services et libres)
     *   Débit  3442 TVA récupérable sur charges
     *   Crédit 4411 Fournisseurs (TTC)
     */
    public function ecrireAchat(DocumentAchat $document): Ecriture
    {
        $document->loadMissing(['lignes.produit.categorieProduit', 'tiers']);

        // Compte de charge/immobilisation résolu par ligne (catégorie → mapping).
        // La TVA d'une ligne d'immobilisation va en 3441, celle des charges en 3442.
        $htParCompte = [];
        $tvaCharges = 0.0;
        $tvaImmos = 0.0;

        foreach ($document->lignes as $ligne) {
            [$compte, $estImmo] = $this->compteAchatLigne($ligne);
            $htParCompte[$compte->id] = round(($htParCompte[$compte->id] ?? 0) + (float) $ligne->montant_ht, 2);

            if ($estImmo) {
                $tvaImmos = round($tvaImmos + (float) $ligne->montant_tva, 2);
            } else {
                $tvaCharges = round($tvaCharges + (float) $ligne->montant_tva, 2);
            }
        }

        $lignes = [];
        foreach ($htParCompte as $compteId => $ht) {
            if ($ht > 0) {
                $lignes[] = ['compte' => Compte::find($compteId), 'debit' => $ht, 'credit' => 0];
            }
        }
        if ($tvaCharges > 0) {
            $lignes[] = ['compte' => $this->compteParDefaut('tva_recuperable'), 'debit' => $tvaCharges, 'credit' => 0];
        }
        if ($tvaImmos > 0) {
            $lignes[] = ['compte' => $this->compteParCode('34551'), 'debit' => $tvaImmos, 'credit' => 0];
        }

        $lignes[] = ['compte' => $this->compteParDefaut('fournisseurs'), 'debit' => 0, 'credit' => (float) $document->total_ttc, 'tiers_id' => $document->tiers_id];

        $reference = $document->ref_fournisseur
            ? "{$document->code} / {$document->ref_fournisseur}"
            : $document->code;

        return $this->creerEcriture(
            journal: Ecriture::JOURNAL_ACHATS,
            date: $document->date_document->format('Y-m-d'),
            libelle: "Facture fournisseur {$reference} — {$document->tiers->name}",
            lignes: $lignes,
            reference: $document->code,
            isAuto: true,
        );
    }

    /**
     * Écriture de décaissement (journal BQ) :
     *   Débit  4411 Fournisseurs
     *   Crédit compte de la trésorerie choisie, sinon 5141/5161 selon le mode —
     *          un chèque émis sans banque choisie part sur la banque par défaut
     */
    public function ecrireDecaissement(
        PaiementFournisseur $paiement,
        DocumentAchat $document,
    ): Ecriture {
        // Réglée par un associé, de sa poche : aucune trésorerie ne bouge. La
        // dette fournisseur devient une dette envers l'associé (journal OD) :
        //   Débit  4411 Fournisseurs
        //   Crédit 4463 Comptes courants des associés créditeurs
        if ($paiement->compte_contrepartie_id !== null) {
            $associe = Compte::findOrFail($paiement->compte_contrepartie_id);

            return $this->creerEcriture(
                journal: Ecriture::JOURNAL_DIVERS,
                date: $paiement->date_paiement->format('Y-m-d'),
                libelle: "Règlement fournisseur {$document->code} — réglé par compte courant d'associé ({$associe->code})"
                    .($paiement->reference ? " — {$paiement->reference}" : ''),
                lignes: [
                    ['compte' => $this->compteParDefaut('fournisseurs'), 'debit' => (float) $paiement->montant, 'credit' => 0, 'tiers_id' => $document->tiers_id],
                    ['compte' => $associe, 'debit' => 0, 'credit' => (float) $paiement->montant],
                ],
                reference: $document->code,
                isAuto: true,
            );
        }

        $cle = self::cleDuMode($paiement->mode, CompteDeReglement::DECAISSEMENT);

        return $this->creerEcriture(
            journal: Ecriture::JOURNAL_TRESORERIE,
            date: $paiement->date_paiement->format('Y-m-d'),
            libelle: "Règlement fournisseur {$document->code} — ".($paiement->reference ?: $paiement->mode),
            lignes: [
                ['compte' => $this->compteParDefaut('fournisseurs'), 'debit' => (float) $paiement->montant, 'credit' => 0, 'tiers_id' => $document->tiers_id],
                ['compte' => $this->compteDeTresorerie($paiement->compte_tresorerie_id, $cle), 'debit' => 0, 'credit' => (float) $paiement->montant],
            ],
            reference: $document->code,
            isAuto: true,
        );
    }

    /** Écriture manuelle (journal OD) — pour le comptable. */
    public function ecritureManuelle(array $data): Ecriture
    {
        $this->initialiserPlanComptable();

        $lignes = collect($data['lignes'])->map(fn (array $ligne) => [
            'compte' => Compte::findOrFail($ligne['compte_id']),
            'tiers_id' => $ligne['tiers_id'] ?? null,
            'libelle' => $ligne['libelle'] ?? null,
            'debit' => (float) ($ligne['debit'] ?? 0),
            'credit' => (float) ($ligne['credit'] ?? 0),
        ])->all();

        return $this->creerEcriture(
            journal: Ecriture::JOURNAL_DIVERS,
            date: $data['date_ecriture'] ?? now()->toDateString(),
            libelle: $data['libelle'],
            lignes: $lignes,
            reference: $data['reference'] ?? null,
        );
    }

    /** Compte de vente d'une ligne : catégorie du produit, sinon mapping global. */
    private function compteVenteLigne($ligne): Compte
    {
        $categorie = $ligne->produit?->categorieProduit;

        if ($categorie && $categorie->compte_vente_id) {
            return Compte::find($categorie->compte_vente_id);
        }

        $estProduit = $ligne->produit && $ligne->produit->type === 'product';

        return $this->compteParDefaut($estProduit ? 'ventes_marchandises' : 'ventes_services');
    }

    /** Compte d'achat d'une ligne + indicateur immobilisation : [Compte, bool]. */
    private function compteAchatLigne($ligne): array
    {
        $categorie = $ligne->produit?->categorieProduit;

        if ($categorie && $categorie->compte_achat_id) {
            return [Compte::find($categorie->compte_achat_id), (bool) $categorie->is_immobilisation];
        }

        $estProduit = $ligne->produit && $ligne->produit->type === 'product';

        return [$this->compteParDefaut($estProduit ? 'achats_marchandises' : 'achats_services'), false];
    }

    /**
     * Point d'entrée réservé aux services du module (clôture d'exercice…).
     * Le format des lignes est celui de creerEcriture : ['compte' => Compte, 'debit', 'credit', …].
     */
    public function ecrire(string $journal, string $date, string $libelle, array $lignes, ?string $reference = null): Ecriture
    {
        return $this->creerEcriture($journal, $date, $libelle, $lignes, $reference, null, true);
    }

    /**
     * Création d'une écriture — partie double garantie ici et nulle part
     * ailleurs : toute écriture déséquilibrée est rejetée, et aucun exercice
     * clôturé ne peut recevoir d'écriture.
     */
    private function creerEcriture(
        string $journal,
        string $date,
        string $libelle,
        array $lignes,
        ?string $reference = null,
        ?int $documentVenteId = null,
        bool $isAuto = false,
    ): Ecriture {
        // Verrou de clôture : la dernière année clôturée (clôture chronologique)
        // définit l'horizon en dessous duquel plus rien ne peut être écrit.
        $derniereAnneeCloturee = Exercice::max('annee');

        if ($derniereAnneeCloturee !== null && (int) substr($date, 0, 4) <= (int) $derniereAnneeCloturee) {
            throw ValidationException::withMessages([
                'date_ecriture' => sprintf(
                    'L\'exercice %s est clôturé : aucune écriture ne peut y être ajoutée (datez au plus tôt du 01/01/%d).',
                    substr($date, 0, 4),
                    (int) $derniereAnneeCloturee + 1,
                ),
            ]);
        }

        $totalDebit = round(array_sum(array_map(fn ($l) => $l['debit'], $lignes)), 2);
        $totalCredit = round(array_sum(array_map(fn ($l) => $l['credit'], $lignes)), 2);

        if (abs($totalDebit - $totalCredit) > 0.005 || $totalDebit <= 0) {
            throw ValidationException::withMessages([
                'lignes' => sprintf(
                    'Écriture déséquilibrée : débit %.2f ≠ crédit %.2f.',
                    $totalDebit,
                    $totalCredit,
                ),
            ]);
        }

        foreach ($lignes as $ligne) {
            if ($ligne['debit'] > 0 && $ligne['credit'] > 0) {
                throw ValidationException::withMessages([
                    'lignes' => 'Une ligne ne peut pas être à la fois au débit et au crédit.',
                ]);
            }
        }

        return DB::transaction(function () use ($journal, $date, $libelle, $lignes, $reference, $documentVenteId, $isAuto) {
            $this->initialiserPlanComptable();

            $ecriture = Ecriture::create([
                'journal' => $journal,
                // La série suit l'année de la PIÈCE, jamais celle du jour où on
                // la saisit. Sans cette année, une facture de 2022 reprise en
                // 2026 recevait « VT-2026-01195 » : la date était juste, le
                // numéro non — et une série de journal doit appartenir à son
                // exercice. Deux mille cinquante-neuf écritures l'ont appris.
                'numero' => $this->sequences->next($journal, (int) substr($date, 0, 4)),
                'date_ecriture' => $date,
                'libelle' => $libelle,
                'reference' => $reference,
                'document_vente_id' => $documentVenteId,
                'is_auto' => $isAuto,
            ]);

            foreach ($lignes as $ligne) {
                $ecriture->lignes()->create([
                    'compte_id' => $ligne['compte']->id,
                    'tiers_id' => $ligne['tiers_id'] ?? null,
                    'libelle' => $ligne['libelle'] ?? null,
                    'debit' => $ligne['debit'],
                    'credit' => $ligne['credit'],
                ]);
            }

            return $ecriture->load('lignes.compte');
        });
    }
}
