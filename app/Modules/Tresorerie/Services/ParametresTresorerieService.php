<?php

namespace App\Modules\Tresorerie\Services;

use App\Core\Tenancy\Tenant;
use App\Core\Tenancy\TenantContext;

/**
 * Réglages du prévisionnel, rangés dans `tenants.settings.tresorerie` :
 *   - seuil_alerte (MAD, défaut 0) : l'alerte de découvert se lève à la
 *     première semaine dont le solde de fin passe SOUS ce seuil. Il peut être
 *     négatif — une entreprise qui a une autorisation de découvert de 50 000
 *     ne veut être prévenue qu'en deçà de −50 000 ;
 *   - tva_previsionnel (défaut vrai) : projeter la TVA à payer, estimée ;
 *   - tva_periodicite (mensuelle | trimestrielle, défaut mensuelle) : le
 *     régime de déclaration de l'entreprise (CGI art. 108 : mensuel dès
 *     1 000 000 MAD de chiffre d'affaires taxable, trimestriel en deçà).
 *
 * Écrits par Tenant::modifierReglages, sous le verrou de la ligne de
 * l'entreprise et sur ses réglages relus — le chemin que prennent aussi les
 * modules et l'identité de la société (ParametresController) : `settings` est
 * un seul JSON, et un enregistrement simultané de l'un n'efface pas l'autre.
 */
class ParametresTresorerieService
{
    public const PERIODICITES_TVA = ['mensuelle', 'trimestrielle'];

    /** @return array{seuil_alerte: float, tva_previsionnel: bool, tva_periodicite: string} */
    public function lire(?Tenant $entreprise = null): array
    {
        $stockes = ($entreprise ?? $this->contexte()->get())?->settings['tresorerie'] ?? [];
        $periodicite = $stockes['tva_periodicite'] ?? null;

        return [
            'seuil_alerte' => round((float) ($stockes['seuil_alerte'] ?? 0), 2),
            'tva_previsionnel' => (bool) ($stockes['tva_previsionnel'] ?? true),
            'tva_periodicite' => in_array($periodicite, self::PERIODICITES_TVA, true) ? $periodicite : 'mensuelle',
        ];
    }

    /**
     * @param  array{seuil_alerte?: float|int|string, tva_previsionnel?: bool, tva_periodicite?: string}  $data
     * @return array{seuil_alerte: float, tva_previsionnel: bool, tva_periodicite: string}
     */
    public function modifier(array $data): array
    {
        $id = $this->contexte()->id() ?? throw new \RuntimeException('Paramètres de trésorerie écrits sans entreprise courante.');

        $entreprise = Tenant::modifierReglages($id, function (array $settings, Tenant $entreprise) use ($data) {
            $actuels = $this->lire($entreprise);

            $settings['tresorerie'] = [
                'seuil_alerte' => array_key_exists('seuil_alerte', $data) ? round((float) $data['seuil_alerte'], 2) : $actuels['seuil_alerte'],
                'tva_previsionnel' => array_key_exists('tva_previsionnel', $data) ? (bool) $data['tva_previsionnel'] : $actuels['tva_previsionnel'],
                'tva_periodicite' => $data['tva_periodicite'] ?? $actuels['tva_periodicite'],
            ];

            return $settings;
        });

        // L'entreprise du contexte a été lue en début de requête : elle suit.
        $this->contexte()->get()?->setRawAttributes($entreprise->getAttributes(), true);
        PrevisionnelService::oublierAlerte($id);

        return $this->lire($entreprise);
    }

    /**
     * Le contexte de la requête EN COURS, relu à chaque appel et non gardé
     * depuis la construction : un contrôleur (et les services qu'il a reçus)
     * peut servir plusieurs requêtes — tests, Octane — et lirait sinon
     * l'entreprise, et ses réglages, de la première.
     */
    private function contexte(): TenantContext
    {
        return app(TenantContext::class);
    }

    /**
     * @param  array{seuil_alerte: float, tva_previsionnel: bool, tva_periodicite: string}  $parametres
     * @return array<string, mixed>
     */
    public static function presenter(array $parametres): array
    {
        return [
            'seuil_alerte' => SoldesTresorerieService::montant($parametres['seuil_alerte']),
            'tva_previsionnel' => $parametres['tva_previsionnel'],
            'tva_periodicite' => $parametres['tva_periodicite'],
        ];
    }
}
