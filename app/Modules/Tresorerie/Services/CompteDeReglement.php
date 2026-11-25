<?php

namespace App\Modules\Tresorerie\Services;

use App\Modules\Compta\Services\ComptaService;
use App\Modules\Tresorerie\Models\CompteTresorerie;
use Illuminate\Validation\ValidationException;

/**
 * Compte de trésorerie choisi pour un règlement : existe chez l'entreprise
 * courante, actif, et compatible avec le mode.
 *
 * Appelé par les services de règlement (ventes, achats, effets), donc sous le
 * droit du RÈGLEMENT et non sous celui de la compta : un commercial qui
 * encaisse une facture choisit sa banque sans voir la position.
 *
 * Compatibilité mode → type :
 *   - espèces                     → caisse ;
 *   - virement, carte, autre      → banque ;
 *   - effet (LCN à l'échéance)    → banque : une traite est domiciliée ;
 *   - chèque ÉMIS (fournisseur, remboursement d'avoir) → banque : il est tiré
 *     sur un compte bancaire — sans choix, la banque par défaut (cleParDefaut) ;
 *   - chèque REÇU d'un client     → aucun : il transite par 5111 « Chèques à
 *     encaisser » jusqu'à sa remise, et c'est à la remise qu'on choisit la
 *     banque (RemisesChequesService). Le poser d'emblée en banque
 *     court-circuiterait ce circuit.
 */
class CompteDeReglement
{
    public const ENCAISSEMENT = 'encaissement';

    public const DECAISSEMENT = 'decaissement';

    /** Pseudo-mode du mouvement bancaire d'un effet à l'échéance. */
    public const MODE_EFFET = 'effet';

    private const LIBELLES_MODES = [
        'especes' => 'en espèces',
        'cheque' => 'par chèque',
        'virement' => 'par virement',
        'carte' => 'par carte',
        'autre' => 'de ce mode',
        self::MODE_EFFET => 'd\'effet',
    ];

    /** @return list<string> types de trésorerie admis pour ce mode et ce sens */
    public static function typesCompatibles(string $mode, string $sens): array
    {
        return match ($mode) {
            'especes' => [CompteTresorerie::TYPE_CAISSE],
            'cheque' => $sens === self::ENCAISSEMENT ? [] : [CompteTresorerie::TYPE_BANQUE],
            default => [CompteTresorerie::TYPE_BANQUE],
        };
    }

    /**
     * Où va un règlement de ce mode et de ce sens SANS compte choisi : la clé
     * de mapping (« banque », « caisse » ou « cheques »). L'écran en a besoin
     * pour présélectionner ce que le serveur fera vraiment : un chèque reçu
     * attend en 5111, un chèque émis part sur la banque par défaut.
     */
    public static function cleParDefaut(string $mode, string $sens = self::ENCAISSEMENT): string
    {
        return $mode === self::MODE_EFFET ? 'banque' : ComptaService::cleDuMode($mode, $sens);
    }

    /**
     * Le compte choisi, validé — ou null si rien n'est choisi : l'écriture
     * prendra alors le compte par défaut du mode, comme avant ce module.
     */
    public function resoudre(mixed $id, string $mode, string $sens): ?CompteTresorerie
    {
        if ($id === null || $id === '') {
            return null;
        }

        // Scopé par l'entreprise : l'id d'une autre entreprise est « inexistant ».
        $compte = filter_var($id, FILTER_VALIDATE_INT) !== false
            ? CompteTresorerie::whereKey((int) $id)->first()
            : null;

        if ($compte === null) {
            $this->refuser('Ce compte de trésorerie n\'existe pas.');
        }

        if (! $compte->actif) {
            $this->refuser("Le compte « {$compte->libelle} » est désactivé.");
        }

        $types = self::typesCompatibles($mode, $sens);

        if ($types === []) {
            $this->refuser(
                'Un chèque reçu passe par le compte 5111 « Chèques à encaisser » : la banque se choisit '
                .'à la remise du chèque, pas à sa réception. Laissez le compte vide.',
            );
        }

        if (! in_array($compte->type, $types, true)) {
            $this->refuser(sprintf(
                '« %s » est une %s : un règlement %s passe par une %s.',
                $compte->libelle,
                $compte->type,
                self::LIBELLES_MODES[$mode] ?? $mode,
                $types[0],
            ));
        }

        return $compte;
    }

    private function refuser(string $message): never
    {
        throw ValidationException::withMessages(['compte_tresorerie_id' => $message]);
    }
}
