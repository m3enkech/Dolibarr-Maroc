<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Opérations de trésorerie hors facture : dépenses et recettes diverses,
 * virements entre comptes, remises de chèques, soldes d'ouverture d'une
 * banque ou d'une caisse.
 *
 * L'opération est la PIÈCE ; le montant qui compte est au grand livre, dans
 * l'écriture qu'elle a passée (`ecriture_id`). Comme pour les comptes de
 * trésorerie, aucun solde n'est stocké ici.
 *
 * Une opération ne se supprime jamais : son annulation passe une écriture de
 * CONTRE-PASSATION (`ecriture_annulation_id`), l'écriture d'origine reste.
 *
 * Les deux écritures portent `ecritures.operation_tresorerie_id` : c'est le
 * lien que lisent les mouvements d'un compte (lien vers la pièce), le transit
 * des chèques (une remise solde des chèques REÇUS, son annulation les rend) et
 * le rapprochement (les écritures d'une opération annulée ne sont plus à
 * pointer). Lien dans les deux sens, donc : l'opération connaît ses
 * écritures, chaque écriture connaît son opération.
 *
 * `paiements.remise_id` : le bordereau qui a remis ce chèque client en
 * banque. NULL = le chèque attend encore en 5111. L'annulation de la remise
 * le remet à NULL : le chèque redevient remettable — la composition du
 * bordereau reste, elle, dans `operations_tresorerie.paiement_ids`. Même
 * lien pour une RECETTE reçue par chèque (`operations_tresorerie.remise_id`,
 * composition dans `recette_ids`) : elle aussi attend en 5111.
 *
 * `remis_hors_bordereau_at` (paiements et recettes) : un chèque reçu que
 * 5111 ne porte plus parce qu'une écriture saisie À LA MAIN l'en a sorti
 * (remise passée en OD avant les bordereaux). Marqué, il quitte la liste des
 * chèques à remettre, sans écriture : l'argent est déjà en banque.
 *
 * Index : PostgreSQL n'en crée aucun derrière une clé étrangère. Ceux des
 * utilisateurs et du tiers servent leur ON DELETE SET NULL (retirer un membre
 * de l'équipe supprime sa ligne `users`) ; ceux des écritures, le leur quand
 * la réouverture d'un exercice supprime ses à-nouveaux (ClotureService) ;
 * ceux des comptes, les filtres de la liste et le contrôle de la clé
 * étrangère quand un compte ou une fiche de trésorerie est supprimé.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('operations_tresorerie', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30); // DEP-2026-00001, VIR-…, REM-…
            $table->string('type', 12); // depense | recette | virement | remise | ouverture
            $table->string('statut', 10)->default('valide'); // valide | annulee
            $table->date('date_operation');

            // Dépense, recette, ouverture : LE compte ; virement : la SOURCE ;
            // remise : la banque qui reçoit les chèques. NULL pour une recette
            // reçue par CHÈQUE : elle attend en 5111, qui n'a pas de fiche, et
            // la banque ne se choisit qu'au bordereau de remise.
            $table->foreignId('compte_tresorerie_id')->nullable()->constrained('comptes_tresorerie');
            // Virement : la destination.
            $table->foreignId('compte_tresorerie_destination_id')->nullable()->constrained('comptes_tresorerie');
            // Dépense, recette : la charge, le produit, l'emprunt… ;
            // ouverture : le compte d'attente (3497 / 4497).
            $table->foreignId('compte_contrepartie_id')->nullable()->constrained('comptes');
            $table->foreignId('tiers_id')->nullable()->constrained('tiers')->nullOnDelete();

            $table->string('categorie', 40)->nullable();
            $table->string('mode', 20)->nullable();
            $table->string('libelle');
            $table->string('reference', 100)->nullable();

            $table->decimal('montant', 14, 2); // TTC, ou total de la remise
            $table->decimal('taux_tva', 5, 2)->nullable();
            $table->decimal('montant_ht', 14, 2)->nullable();
            $table->decimal('montant_tva', 14, 2)->nullable();
            // Remise : la part du solde historique de 5111, hors chèques rattachés.
            $table->decimal('montant_hors_pieces', 14, 2)->nullable();
            // Remise : les règlements qu'elle a portés, figés à la saisie. Le
            // lien vivant est `paiements.remise_id`, que l'annulation efface
            // pour rendre les chèques remettables ; sans cette liste, un
            // bordereau annulé ne dirait plus ce qu'il contenait.
            $table->json('paiement_ids')->nullable();
            // Remise : les recettes reçues par chèque qu'elle a portées, de même.
            $table->json('recette_ids')->nullable();
            // Recette par chèque : le bordereau qui l'a remise en banque (NULL :
            // elle attend en 5111), ou sa sortie de 5111 par une écriture
            // manuelle, constatée sans écriture.
            $table->foreignId('remise_id')->nullable()->constrained('operations_tresorerie')->nullOnDelete();
            $table->timestamp('remis_hors_bordereau_at')->nullable();
            $table->string('sens', 10)->nullable(); // ouverture : debiteur | crediteur

            $table->foreignId('ecriture_id')->nullable()->constrained('ecritures')->nullOnDelete();
            $table->foreignId('ecriture_annulation_id')->nullable()->constrained('ecritures')->nullOnDelete();
            $table->date('date_annulation')->nullable();
            $table->string('motif_annulation')->nullable();

            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('annule_par_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'code']);
            $table->index(['tenant_id', 'date_operation']);
            $table->index(['tenant_id', 'type', 'statut']);
            $table->index(['tenant_id', 'compte_tresorerie_id']);
            $table->index(['tenant_id', 'compte_tresorerie_destination_id']);
            $table->index('compte_tresorerie_id');
            $table->index('compte_tresorerie_destination_id');
            $table->index('compte_contrepartie_id');
            $table->index('ecriture_id');
            $table->index('ecriture_annulation_id');
            $table->index('tiers_id');
            $table->index('user_id');
            $table->index('annule_par_id');
            $table->index('remise_id');
        });

        Schema::table('ecritures', function (Blueprint $table) {
            $table->foreignId('operation_tresorerie_id')->nullable()
                ->constrained('operations_tresorerie')->nullOnDelete();
            $table->index('operation_tresorerie_id');
        });

        Schema::table('paiements', function (Blueprint $table) {
            $table->foreignId('remise_id')->nullable()
                ->constrained('operations_tresorerie')->nullOnDelete();
            $table->timestamp('remis_hors_bordereau_at')->nullable();
            $table->index('remise_id');
        });
    }

    public function down(): void
    {
        Schema::table('paiements', function (Blueprint $table) {
            $table->dropIndex(['remise_id']);
            $table->dropConstrainedForeignId('remise_id');
            $table->dropColumn('remis_hors_bordereau_at');
        });

        Schema::table('ecritures', function (Blueprint $table) {
            $table->dropIndex(['operation_tresorerie_id']);
            $table->dropConstrainedForeignId('operation_tresorerie_id');
        });

        Schema::dropIfExists('operations_tresorerie');
    }
};
