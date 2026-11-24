<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Compte de trésorerie CHOISI pour un règlement client, fournisseur ou pour
 * le mouvement bancaire d'un effet.
 *
 * NULL = rien n'a été choisi : l'écriture est passée sur le compte par défaut
 * du mode (mapping), exactement comme avant ce lot. Les règlements existants
 * restent donc à NULL, sans réécriture — leurs écritures sont déjà au grand
 * livre et c'est là que la position les lit.
 *
 * Pas de `nullOnDelete` : une trésorerie qui a servi à un règlement a des
 * mouvements et ne se supprime pas (ComptesTresorerieService::supprimer) ;
 * effacer le lien en silence perdrait la trace du choix.
 */
return new class extends Migration
{
    private const TABLES = ['paiements', 'paiements_fournisseur', 'effets'];

    public function up(): void
    {
        foreach (self::TABLES as $nom) {
            Schema::table($nom, function (Blueprint $table) {
                $table->foreignId('compte_tresorerie_id')->nullable()->constrained('comptes_tresorerie');
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $nom) {
            Schema::table($nom, function (Blueprint $table) {
                $table->dropConstrainedForeignId('compte_tresorerie_id');
            });
        }
    }
};
