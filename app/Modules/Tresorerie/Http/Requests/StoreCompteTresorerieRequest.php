<?php

namespace App\Modules\Tresorerie\Http\Requests;

use App\Modules\Tresorerie\Models\CompteTresorerie;
use App\Modules\Tresorerie\Rib;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Création d'une banque ou d'une caisse. Le RIB et le SWIFT sont normalisés
 * AVANT validation (espaces, tirets, casse) : la banque les imprime par
 * blocs, l'utilisateur les colle tels quels.
 */
class StoreCompteTresorerieRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(self::normaliser($this->all()));
    }

    public function rules(): array
    {
        return [
            'type' => ['required', Rule::in(CompteTresorerie::TYPES)],
            'libelle' => ['required', 'string', 'max:100'],
            'etablissement' => ['nullable', 'string', 'max:100'],
            'rib' => ['nullable', 'prohibited_if:type,caisse', ...self::regleRib(null)],
            'swift' => ['nullable', 'prohibited_if:type,caisse', ...self::regleSwift()],
            'est_defaut' => ['sometimes', 'boolean'],
            'ordre' => ['nullable', 'integer', 'min:0', 'max:65535'],
            // Compte du plan à rattacher au lieu d'un sous-compte généré ;
            // existence, classe et disponibilité vérifiées par le service
            // (modèle scopé : Rule::exists contournerait l'entreprise).
            'compte_id' => ['nullable', 'integer'],
        ];
    }

    public function messages(): array
    {
        return self::messagesCommuns();
    }

    /** @param  array<string, mixed>  $donnees */
    public static function normaliser(array $donnees): array
    {
        $normalise = [];

        if (array_key_exists('rib', $donnees)) {
            $normalise['rib'] = is_string($donnees['rib']) ? Rib::normaliser($donnees['rib']) : $donnees['rib'];
        }

        if (array_key_exists('swift', $donnees)) {
            $normalise['swift'] = is_string($donnees['swift'])
                ? (strtoupper(preg_replace('/\s+/', '', $donnees['swift']) ?? '') ?: null)
                : $donnees['swift'];
        }

        return $normalise;
    }

    /**
     * Format, clé et unicité dans l'entreprise (requête scopée : le même RIB
     * chez une autre entreprise ne regarde pas celle-ci).
     *
     * @return list<mixed>
     */
    public static function regleRib(?int $saufId): array
    {
        return ['bail', 'string', function (string $attribut, mixed $valeur, \Closure $echec) use ($saufId) {
            if (! Rib::formatValide($valeur)) {
                $echec('Un RIB marocain compte 24 chiffres : banque (3), localité (3), compte (16), clé (2).');

                return;
            }

            if (! Rib::cleValide($valeur)) {
                $echec('La clé de ce RIB ne correspond pas : vérifiez les 24 chiffres.');

                return;
            }

            $doublon = CompteTresorerie::where('rib', $valeur)
                ->when($saufId, fn ($q) => $q->whereKeyNot($saufId))
                ->value('libelle');

            if ($doublon !== null) {
                $echec("Ce RIB est déjà celui de « {$doublon} ».");
            }
        }];
    }

    /** @return list<mixed> */
    public static function regleSwift(): array
    {
        // BIC : banque (4 lettres), pays (2), localité (2), agence facultative (3).
        return ['string', 'regex:/^[A-Z]{4}[A-Z]{2}[A-Z0-9]{2}([A-Z0-9]{3})?$/'];
    }

    /** @return array<string, string> */
    public static function messagesCommuns(): array
    {
        return [
            'rib.prohibited_if' => 'Une caisse n\'a pas de RIB.',
            'rib.prohibited' => 'Une caisse n\'a pas de RIB.',
            'swift.prohibited_if' => 'Une caisse n\'a pas de code SWIFT.',
            'swift.prohibited' => 'Une caisse n\'a pas de code SWIFT.',
            'swift.regex' => 'Un code SWIFT (BIC) compte 8 ou 11 caractères, par exemple BCMAMAMC.',
        ];
    }
}
