<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Un achat payé par un ASSOCIÉ, de sa poche (« Petty Cash » chez Books) : ni la
 * banque ni la caisse de l'entreprise n'ont bougé, c'est le compte courant de
 * l'associé (4463) qui est crédité.
 *
 * 1. paiements_fournisseur.compte_contrepartie_id : le règlement d'une facture
 *    fournisseur qui ne sort d'AUCUNE trésorerie. Renseigné, l'écriture est
 *    D 4411 / C ce compte (journal OD) au lieu de D 4411 / C banque ou caisse ;
 *    `compte_tresorerie_id` reste alors vide. Le reste dû de la facture baisse
 *    comme pour tout règlement.
 *
 * 2. ecritures.source_systeme / source_id : la dépense hors facture payée par
 *    l'associé n'est pas une opération de trésorerie (aucune caisse n'est
 *    créditée, le contrôle « caisse jamais créditrice » n'a pas lieu d'être).
 *    Elle n'est qu'une écriture OD, et c'est l'écriture qui porte l'identité
 *    Books (expense_id) pour que le rejeu ne la passe pas deux fois. Index
 *    unique PAR ENTREPRISE, comme les autres tables de la reprise.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('paiements_fournisseur', function (Blueprint $table) {
            $table->foreignId('compte_contrepartie_id')->nullable()->constrained('comptes')->restrictOnDelete();
            $table->index('compte_contrepartie_id');
        });

        Schema::table('ecritures', function (Blueprint $table) {
            $table->string('source_systeme', 20)->nullable();
            $table->string('source_id', 64)->nullable();

            $table->unique(['tenant_id', 'source_systeme', 'source_id'], 'ecritures_source_unique');
        });
    }

    public function down(): void
    {
        Schema::table('ecritures', function (Blueprint $table) {
            $table->dropUnique('ecritures_source_unique');
            $table->dropColumn(['source_systeme', 'source_id']);
        });

        Schema::table('paiements_fournisseur', function (Blueprint $table) {
            $table->dropIndex(['compte_contrepartie_id']);
            $table->dropConstrainedForeignId('compte_contrepartie_id');
        });
    }
};
