<?php

namespace App\Modules\Tresorerie\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Virement entre deux comptes de trésorerie : la forme. Entreprise, état
 * actif et distinction des deux comptes : VirementsService.
 */
class StoreVirementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'compte_source_id' => ['required', 'integer'],
            'compte_destination_id' => ['required', 'integer', 'different:compte_source_id'],
            'date' => ['required', 'date_format:Y-m-d'],
            'montant' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999999.99'],
            'libelle' => ['nullable', 'string', 'max:255'],
            'reference' => ['nullable', 'string', 'max:100'],
        ];
    }

    public function messages(): array
    {
        return [
            'compte_destination_id.different' => 'Un virement va d\'un compte vers un AUTRE compte.',
            'montant.decimal' => 'Le montant se saisit au centime près (deux décimales au plus).',
        ];
    }
}
