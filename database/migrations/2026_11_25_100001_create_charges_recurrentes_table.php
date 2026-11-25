<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Charges et recettes récurrentes (loyer payé ou perçu, abonnement, prime
 * d'assurance…) et le lien entre chacune de leurs échéances et l'opération de
 * trésorerie qui l'a payée.
 *
 * LES ÉCHÉANCES NE SONT PAS STOCKÉES : elles se calculent à la volée depuis
 * la périodicité, le jour, la date de début et de fin (EcheancierCharges). La
 * production ne fait tourner aucun planificateur, et une échéance pré-générée
 * deviendrait fausse au premier changement de jour ou de montant. Seuls
 * existent en base les GESTES de l'utilisateur : le paiement (une dépense ou
 * une recette du lot 2, liée par `charge_recurrente_id` + `periode`) et
 * l'ignorance (`echeances_ignorees`).
 *
 * LA PÉRIODE est le libellé de la période de la charge — « 2026-12 »
 * (mensuelle), « 2026-T4 » (trimestrielle), « 2026-S2 » (semestrielle),
 * « 2026 » (annuelle), « 2026-W48 » (hebdomadaire, semaine ISO) — et non la
 * date d'échéance : changer le jour d'échéance (le 5 au lieu du 1er) déplace
 * les dates mais garde les périodes, donc les paiements déjà faits restent
 * attachés à la bonne échéance au lieu de la laisser « à payer » une seconde
 * fois.
 *
 * L'UNICITÉ D'UN PAIEMENT, EN BASE ET SUR TOUS LES MOTEURS : un index unique
 * partiel (« WHERE statut = 'valide' ») n'existe pas partout, et un index
 * unique sur (charge, période) interdirait de repayer une échéance dont le
 * paiement a été annulé. D'où `echeance_valide` : la période, recopiée tant
 * que l'opération est VALIDE, remise à NULL par son annulation. L'index
 * unique (charge_recurrente_id, echeance_valide) refuse un second paiement
 * valide ; deux NULL ne s'y heurtent jamais (SQLite, PostgreSQL et MySQL
 * traitent les NULL comme distincts dans un index unique). Le service
 * verrouille en plus la ligne de la charge pour rendre un message lisible ;
 * l'index est le filet si deux requêtes passent quand même (SQLite ignore
 * FOR UPDATE).
 *
 * `suspensions` : la liste des intervalles [du, au[ pendant lesquels la
 * charge ne produit aucune échéance (au = null : suspendue en ce moment).
 * Garder l'historique évite qu'une reprise fasse réapparaître, « en
 * retard », les mois sautés pendant la suspension.
 *
 * Index : PostgreSQL n'en crée aucun derrière une clé étrangère.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('charges_recurrentes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('type', 10); // depense | recette
            $table->string('libelle');
            $table->string('categorie', 40)->nullable();
            $table->foreignId('compte_contrepartie_id')->nullable()->constrained('comptes');
            $table->decimal('montant', 14, 2); // TTC prévu
            $table->decimal('taux_tva', 5, 2)->nullable();
            // NULL : le compte par défaut du mode, résolu au paiement.
            $table->foreignId('compte_tresorerie_id')->nullable()->constrained('comptes_tresorerie');
            $table->string('mode', 20);
            $table->foreignId('tiers_id')->nullable()->constrained('tiers')->nullOnDelete();
            $table->string('periodicite', 15); // hebdomadaire | mensuelle | trimestrielle | semestrielle | annuelle
            // 1-31 (ramené au dernier jour d'un mois plus court) ; 1-7 (lundi = 1) en hebdomadaire.
            $table->unsignedTinyInteger('jour_echeance');
            $table->date('date_debut');
            $table->date('date_fin')->nullable();
            $table->string('statut', 10)->default('active'); // active | suspendue
            $table->json('suspensions')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['tenant_id', 'type']);
            $table->index('compte_contrepartie_id');
            $table->index('compte_tresorerie_id');
            $table->index('tiers_id');
            $table->index('user_id');
        });

        Schema::create('echeances_ignorees', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('charge_recurrente_id')->constrained('charges_recurrentes')->cascadeOnDelete();
            $table->string('periode', 10);
            $table->string('motif')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['charge_recurrente_id', 'periode']);
            $table->index('tenant_id');
            $table->index('user_id');
        });

        Schema::table('operations_tresorerie', function (Blueprint $table) {
            $table->foreignId('charge_recurrente_id')->nullable()
                ->constrained('charges_recurrentes')->nullOnDelete();
            // La période payée, gardée après une annulation (historique).
            $table->string('periode', 10)->nullable();
            // La même, tant que l'opération est valide : voir l'en-tête.
            $table->string('echeance_valide', 10)->nullable();

            $table->unique(['charge_recurrente_id', 'echeance_valide']);
            $table->index('charge_recurrente_id');
        });
    }

    public function down(): void
    {
        Schema::table('operations_tresorerie', function (Blueprint $table) {
            $table->dropUnique(['charge_recurrente_id', 'echeance_valide']);
            $table->dropIndex(['charge_recurrente_id']);
            $table->dropConstrainedForeignId('charge_recurrente_id');
            $table->dropColumn(['periode', 'echeance_valide']);
        });

        Schema::dropIfExists('echeances_ignorees');
        Schema::dropIfExists('charges_recurrentes');
    }
};
