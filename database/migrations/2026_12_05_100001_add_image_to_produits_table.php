<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Une image par produit.
 *
 * `image_chemin` : le fichier de la grande image sur le disque PRIVÉ
 * (produits/<entreprise>/<uuid>.webp) ; la miniature en dérive
 * (<uuid>-mini.webp). On ne stocke que le chemin : les octets n'ont rien à
 * faire dans la base, ni dans ses sauvegardes quotidiennes.
 *
 * `image_source` : d'où vient l'image quand elle n'a pas été déposée à la main
 * — l'`image_document_id` de Zoho Books. C'est ce qui rend la reprise
 * REJOUABLE : un article dont le document n'a pas changé n'est pas retéléchargé.
 *
 * `image_maj_at` : la date de la dernière pose. Elle entre dans le lien signé
 * comme numéro de version : une image remplacée change d'adresse, et le
 * navigateur ne ressert pas l'ancienne depuis son cache.
 *
 * Trois colonnes nullables, sans défaut ni index : sûr sur SQLite comme sur
 * PostgreSQL, sans réécriture de la table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('produits', function (Blueprint $table) {
            $table->string('image_chemin')->nullable();
            $table->string('image_source', 100)->nullable();
            $table->timestamp('image_maj_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('produits', function (Blueprint $table) {
            $table->dropColumn(['image_chemin', 'image_source', 'image_maj_at']);
        });
    }
};
