<?php

namespace App\Modules\Tresorerie\Http\Requests;

use App\Modules\Tresorerie\Models\OperationTresorerie;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Solde d'ouverture d'une banque ou d'une caisse (saisie ou modification) : la forme. */
class OuvertureTresorerieRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'date' => ['required', 'date_format:Y-m-d'],
            'montant' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999999.99'],
            'sens' => ['nullable', Rule::in([OperationTresorerie::SENS_DEBITEUR, OperationTresorerie::SENS_CREDITEUR])],
        ];
    }

    public function messages(): array
    {
        return [
            'montant.decimal' => 'Le montant se saisit au centime près (deux décimales au plus).',
        ];
    }
}
