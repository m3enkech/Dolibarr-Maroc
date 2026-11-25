<?php

namespace App\Modules\Tresorerie\Http\Requests;

use App\Modules\Tresorerie\CategoriesOperations;
use App\Modules\Tresorerie\Models\OperationTresorerie;
use App\Modules\Tresorerie\Services\OperationsDiversesService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Dépense ou recette hors facture : la FORME de la saisie. Les règles de
 * gestion (compte de l'entreprise, contrepartie admise, TVA possible…) sont
 * dans OperationsDiversesService, que le paiement d'une échéance de charge
 * récurrente appelle sans passer par ici. Les identifiants ne sont que des
 * entiers à ce stade : leur existence se vérifie par le modèle scopé
 * (Rule::exists contournerait l'entreprise).
 */
class StoreOperationDiverseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'type' => ['required', Rule::in([OperationTresorerie::TYPE_DEPENSE, OperationTresorerie::TYPE_RECETTE])],
            'date' => ['required', 'date_format:Y-m-d'],
            'montant' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999999.99'],
            'mode' => ['required', Rule::in(OperationsDiversesService::MODES)],
            'taux_tva' => ['nullable', 'numeric', Rule::in(OperationsDiversesService::TAUX_TVA)],
            'compte_tresorerie_id' => ['nullable', 'integer'],
            'categorie' => ['nullable', 'string', Rule::in(array_keys(CategoriesOperations::CATEGORIES))],
            'compte_contrepartie_id' => ['nullable', 'integer', 'required_without:categorie'],
            'tiers_id' => ['nullable', 'integer'],
            'libelle' => ['nullable', 'string', 'max:255'],
            'reference' => ['nullable', 'string', 'max:100'],
        ];
    }

    public function messages(): array
    {
        return [
            'compte_contrepartie_id.required_without' => 'Choisissez une catégorie ou un compte de contrepartie.',
            'montant.decimal' => 'Le montant se saisit au centime près (deux décimales au plus).',
            'taux_tva.in' => 'Le taux de TVA doit être 0, 7, 10, 14 ou 20 %.',
        ];
    }
}
