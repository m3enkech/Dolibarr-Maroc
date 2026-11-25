<?php

namespace App\Modules\Tresorerie\Http\Requests;

use App\Modules\Tresorerie\CategoriesOperations;
use App\Modules\Tresorerie\EcheancierCharges;
use App\Modules\Tresorerie\Models\OperationTresorerie;
use App\Modules\Tresorerie\Services\OperationsDiversesService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Charge ou recette récurrente : la FORME de la saisie. Les règles (compte et
 * tiers de l'entreprise, contrepartie admise, TVA possible, jour selon la
 * périodicité…) sont dans ChargesRecurrentesService, qui reprend celles
 * d'une dépense ou recette (OperationsDiversesService). Les identifiants ne
 * sont que des entiers ici : Rule::exists contournerait l'entreprise.
 *
 * La modification (PUT) accepte les mêmes champs, tous facultatifs.
 */
class StoreChargeRecurrenteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $requis = $this->isMethod('put') ? 'sometimes' : 'required';

        return [
            'type' => [$requis, Rule::in([OperationTresorerie::TYPE_DEPENSE, OperationTresorerie::TYPE_RECETTE])],
            'libelle' => [$requis, 'string', 'max:255'],
            'categorie' => ['nullable', 'string', Rule::in(array_keys(CategoriesOperations::CATEGORIES))],
            'compte_contrepartie_id' => ['nullable', 'integer'],
            'montant' => [$requis, 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999999.99'],
            'taux_tva' => ['nullable', 'numeric', Rule::in(OperationsDiversesService::TAUX_TVA)],
            'compte_tresorerie_id' => ['nullable', 'integer'],
            'mode' => [$requis, Rule::in(OperationsDiversesService::MODES)],
            'tiers_id' => ['nullable', 'integer'],
            'periodicite' => [$requis, Rule::in(EcheancierCharges::PERIODICITES)],
            'jour_echeance' => [$requis, 'integer', 'min:1', 'max:31'],
            'date_debut' => [$requis, 'date_format:Y-m-d'],
            'date_fin' => ['nullable', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function messages(): array
    {
        return [
            'montant.decimal' => 'Le montant se saisit au centime près (deux décimales au plus).',
            'taux_tva.in' => 'Le taux de TVA doit être 0, 7, 10, 14 ou 20 %.',
            'jour_echeance.max' => 'Le jour d\'échéance va de 1 à 31.',
        ];
    }
}
