<?php

namespace App\Modules\Tresorerie\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Bordereau de remise de chèques : la forme. Quels chèques sont remettables,
 * la banque, la garde du transit 5111 : RemisesChequesService.
 */
class StoreRemiseChequesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'compte_tresorerie_id' => ['required', 'integer'],
            'date' => ['required', 'date_format:Y-m-d'],
            'paiement_ids' => ['nullable', 'array', 'max:500'],
            'paiement_ids.*' => ['integer', 'distinct'],
            // Recettes hors facture reçues par chèque (elles aussi en 5111).
            'recette_ids' => ['nullable', 'array', 'max:500'],
            'recette_ids.*' => ['integer', 'distinct'],
            'montant_hors_pieces' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999.99'],
            'libelle' => ['nullable', 'string', 'max:255'],
            'reference' => ['nullable', 'string', 'max:100'],
        ];
    }

    public function messages(): array
    {
        return [
            'montant_hors_pieces.decimal' => 'Le montant se saisit au centime près (deux décimales au plus).',
        ];
    }
}
