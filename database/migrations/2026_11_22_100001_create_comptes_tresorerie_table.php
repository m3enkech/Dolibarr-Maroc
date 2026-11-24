<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Comptes de trésorerie : les banques et les caisses de l'entreprise, chacune
 * adossée à SON compte comptable de classe 5.
 *
 * Le solde ne vit pas ici : il se lit sur les lignes d'écriture du compte
 * (`compte_id`), comme tout le reste du grand livre — une colonne de solde
 * dupliquerait la comptabilité et finirait par la contredire.
 *
 * - unique(tenant_id, compte_id) : un compte comptable ne porte qu'UNE
 *   trésorerie, sinon deux positions additionneraient les mêmes lignes. C'est
 *   aussi la garde de la création paresseuse des comptes principaux : deux
 *   lectures simultanées ne peuvent pas créer deux « Banque principale ».
 * - unique(tenant_id, rib) : le même RIB saisi deux fois est une erreur de
 *   saisie. SQLite et PostgreSQL admettent plusieurs NULL sous un index
 *   unique : les caisses, sans RIB, ne se gênent pas.
 * - `compte_genere` : le sous-compte a été créé POUR cette trésorerie ; lui
 *   seul suit le libellé et disparaît avec elle. Un compte existant rattaché
 *   (5141, 5161, ou un compte saisi à la main) n'est jamais renommé.
 * - Le « compte par défaut » d'un type n'est PAS une colonne : c'est le
 *   mapping banque/caisse (compta_mappings), déjà lu par toutes les écritures
 *   de règlement. Une seconde source de vérité finirait par diverger.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('comptes_tresorerie', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('type', 10); // banque | caisse
            $table->string('libelle', 100);
            $table->string('etablissement', 100)->nullable();
            $table->string('rib', 24)->nullable(); // 24 chiffres, sans espace
            $table->string('swift', 11)->nullable();
            $table->foreignId('compte_id')->constrained('comptes');
            $table->boolean('compte_genere')->default(false);
            $table->boolean('actif')->default(true);
            $table->unsignedSmallInteger('ordre')->default(0);
            $table->timestamps();

            $table->unique(['tenant_id', 'compte_id']);
            $table->unique(['tenant_id', 'rib']);
            $table->index(['tenant_id', 'type', 'actif']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('comptes_tresorerie');
    }
};
