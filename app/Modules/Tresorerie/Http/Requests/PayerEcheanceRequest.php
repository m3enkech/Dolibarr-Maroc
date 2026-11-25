<?php

namespace App\Modules\Tresorerie\Http\Requests;

use App\Modules\Tresorerie\Services\OperationsDiversesService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Paiement d'une échéance : tout est facultatif, la charge donne les
 * défauts (montant prévu, mode, compte, TVA ; date du jour). Un
 * `compte_tresorerie_id` ENVOYÉ À NULL demande le compte par défaut du mode,
 * absent il reprend celui de la charge.
 */
class PayerEcheanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'montant' => ['nullable', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999999.99'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'compte_tresorerie_id' => ['nullable', 'integer'],
            'mode' => ['nullable', Rule::in(OperationsDiversesService::MODES)],
            'taux_tva' => ['nullable', 'numeric', Rule::in(OperationsDiversesService::TAUX_TVA)],
            'reference' => ['nullable', 'string', 'max:100'],
            'libelle' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return [
            'montant.decimal' => 'Le montant se saisit au centime près (deux décimales au plus).',
            'taux_tva.in' => 'Le taux de TVA doit être 0, 7, 10, 14 ou 20 %.',
        ];
    }
}
