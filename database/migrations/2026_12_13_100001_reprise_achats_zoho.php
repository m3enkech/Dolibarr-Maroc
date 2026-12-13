<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reprise des ACHATS de Zoho Books : factures fournisseurs, leurs règlements et
 * les dépenses hors facture.
 *
 * 1. D'OÙ VIENT LA PIÈCE. Même principe que pour les tiers, les articles et les
 *    ventes (2026_09_18_100001) : `source_systeme` + `source_id`, index unique
 *    PAR ENTREPRISE, pour qu'une reprise interrompue se relance sans doublon.
 *    Il vaut ici pour trois tables :
 *      - documents_achat       : la facture fournisseur (bill_id) ;
 *      - paiements_fournisseur : CHAQUE règlement de cette facture
 *        (bill_payment_id). C'est ce qui permet au rejeu d'AJOUTER un
 *        règlement manquant à une facture déjà reprise, au lieu de passer la
 *        facture entière parce qu'elle « existe déjà » ;
 *      - operations_tresorerie : la dépense hors facture (expense_id).
 *
 * 2. LA CORRESPONDANCE DES COMPTES. Chaque ligne d'achat de Books porte son
 *    compte (« Rent Expense », « Office Supplies »…) ; il faut le compte CGNC
 *    qui lui répond. Une proposition par défaut est versionnée
 *    (config/zoho.php) ; ce que l'entreprise décide d'autre vit ici, par
 *    entreprise : deux sociétés peuvent ranger « Lodging » différemment.
 *    Un compte qui n'a de correspondance NI ici NI dans la proposition fait
 *    refuser la pièce : jamais de compte d'attente silencieux.
 *    La même table range, sous la famille `taxes`, le droit à déduction d'une
 *    taxe de Books (« TVA GASOIL » : déductible ou non, art. 106 du CGI).
 *
 * 3. CE QUE BOOKS A SOLDÉ SANS ARGENT. Une facture fournisseur peut être
 *    soldée chez Books par un avoir imputé : `source_solde_par_avoir` en garde
 *    le montant, pour que le reste dû de Dolibarr (plus élevé d'autant, faute
 *    d'avoir au module Achats) soit expliqué, et que le rejeu ne relise pas la
 *    facture à chaque passage pour un règlement qui n'existe pas.
 */
return new class extends Migration
{
    private const TABLES = ['documents_achat', 'paiements_fournisseur', 'operations_tresorerie'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $blueprint) use ($table) {
                $blueprint->string('source_systeme', 20)->nullable();
                $blueprint->string('source_id', 64)->nullable();

                $blueprint->unique(['tenant_id', 'source_systeme', 'source_id'], $table.'_source_unique');
            });
        }

        Schema::table('documents_achat', function (Blueprint $table) {
            $table->decimal('source_solde_par_avoir', 15, 2)->nullable();
        });

        Schema::create('correspondances_comptes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('source_systeme', 20);
            // `comptes` : comptes de charge, d'immobilisation et de trésorerie ;
            // `taxes`   : droit à déduction d'une taxe (compte_code vaut alors
            //             `deductible` ou `non_deductible`).
            $table->string('famille', 20)->default('comptes');
            // Le nom du compte chez la source, tel qu'elle l'affiche…
            $table->string('compte_externe', 150);
            // …et sa clé de rapprochement (casse, accents, espaces neutralisés).
            $table->string('cle', 150);
            // Le code CGNC retenu. NULL = « volontairement sans correspondance » :
            // la pièce reste refusée même si la proposition par défaut en avait une.
            $table->string('compte_code', 20)->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'source_systeme', 'famille', 'cle'], 'correspondances_comptes_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('correspondances_comptes');

        Schema::table('documents_achat', function (Blueprint $table) {
            $table->dropColumn('source_solde_par_avoir');
        });

        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $blueprint) use ($table) {
                $blueprint->dropUnique($table.'_source_unique');
                $blueprint->dropColumn(['source_systeme', 'source_id']);
            });
        }
    }
};
