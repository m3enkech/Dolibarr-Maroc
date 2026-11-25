<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Pose 6125 et 7381, comptes des catégories rapides des dépenses et recettes
 * de trésorerie (CategoriesOperations), dans le plan de CHAQUE entreprise qui
 * en a un.
 *
 * Même raison que pour 3497/4497 (2026_10_08_100004) : le rattrapage
 * d'initialiserPlanComptable les poserait à la volée, pendant un GET, et deux
 * lectures parallèles juste après le déploiement inséreraient le même code —
 * la seconde répondrait 500. `insertOrIgnore` laisse en place un code déjà
 * créé à la main. Libellés recopiés de PlanComptableMarocain, pas lus chez
 * lui : une migration ne change pas de sens quand la classe change.
 */
return new class extends Migration
{
    private const COMPTES = [
        ['6125', 'Achats non stockés de matières et fournitures', 6],
        ['7381', 'Intérêts et produits assimilés', 7],
    ];

    public function up(): void
    {
        $maintenant = now();

        DB::table('comptes')->distinct()->orderBy('tenant_id')->pluck('tenant_id')
            ->chunk(500)
            ->each(function ($entreprises) use ($maintenant) {
                $lignes = [];

                foreach ($entreprises as $tenantId) {
                    foreach (self::COMPTES as [$code, $libelle, $classe]) {
                        $lignes[] = [
                            'tenant_id' => $tenantId,
                            'code' => $code,
                            'label' => $libelle,
                            'classe' => $classe,
                            'is_system' => true,
                            'is_active' => true,
                            'created_at' => $maintenant,
                            'updated_at' => $maintenant,
                        ];
                    }
                }

                DB::table('comptes')->insertOrIgnore($lignes);
            });
    }

    /** Rien : ces comptes portent peut-être déjà des écritures. */
    public function down(): void {}
};
