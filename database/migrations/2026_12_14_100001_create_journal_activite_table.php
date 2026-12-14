<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Le journal d'activité des pièces (ventes et achats) : qui a fait quoi, et
 * quand — créé, validé, envoyé, accepté, converti, livré, payé, relancé.
 *
 * Une table pour les deux familles, distinguées par `document_type` (« vente »
 * ou « achat ») : pas de clé étrangère vers la pièce, puisqu'elle vise deux
 * tables. Le cloisonnement est porté par `tenant_id`, comme partout.
 *
 * Rien de rétroactif : la table naît VIDE. Ce qui précède se lit, à
 * l'affichage, dans ce qui est daté en base (created_at, validated_at,
 * règlements, relances, envois) — jamais réécrit ici.
 *
 * Une ligne de journal ne se modifie pas : pas d'updated_at.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('journal_activite', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();

            $table->string('document_type', 10); // vente | achat
            $table->unsignedBigInteger('document_id');
            $table->string('action', 30);
            // Détail court : code de la pièce liée, montant du règlement,
            // niveau de relance… jamais le corps d'un message.
            $table->json('detail')->nullable();

            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            // Le nom au moment du geste : un membre retiré de l'équipe garde
            // sa signature dans l'historique.
            $table->string('auteur_nom')->nullable();

            $table->timestamp('created_at')->nullable();

            // La seule lecture : l'historique d'une pièce, du plus récent au
            // plus ancien.
            $table->index(['tenant_id', 'document_type', 'document_id', 'id']);
            // ON DELETE SET NULL au retrait d'un membre : sans index, toute la
            // table de toutes les entreprises serait parcourue.
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('journal_activite');
    }
};
