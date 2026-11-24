<?php

namespace App\Modules\Tresorerie\Http\Requests;

use App\Modules\Tresorerie\Models\CompteTresorerie;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Modification partielle : seuls les champs envoyés changent. Le type et le
 * compte comptable ne se modifient pas — ils portent déjà des écritures.
 */
class UpdateCompteTresorerieRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(StoreCompteTresorerieRequest::normaliser($this->all()));
    }

    public function rules(): array
    {
        /** @var CompteTresorerie $tresorerie */
        $tresorerie = $this->route('compteTresorerie');
        $caisse = ! $tresorerie->estBanque();

        return [
            'libelle' => ['sometimes', 'required', 'string', 'max:100'],
            'etablissement' => ['sometimes', 'nullable', 'string', 'max:100'],
            'rib' => $caisse
                ? ['sometimes', 'nullable', 'prohibited']
                : ['sometimes', 'nullable', ...StoreCompteTresorerieRequest::regleRib($tresorerie->id)],
            'swift' => $caisse
                ? ['sometimes', 'nullable', 'prohibited']
                : ['sometimes', 'nullable', ...StoreCompteTresorerieRequest::regleSwift()],
            'est_defaut' => ['sometimes', 'boolean'],
            'ordre' => ['sometimes', 'integer', 'min:0', 'max:65535'],
            'actif' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return StoreCompteTresorerieRequest::messagesCommuns();
    }
}
