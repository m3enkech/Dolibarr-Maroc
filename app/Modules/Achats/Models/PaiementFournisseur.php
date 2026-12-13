<?php

namespace App\Modules\Achats\Models;

use App\Core\Tenancy\BelongsToTenant;
use App\Modules\Compta\Models\Compte;
use App\Modules\Tresorerie\Models\CompteTresorerie;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['document_achat_id', 'compte_tresorerie_id', 'compte_contrepartie_id', 'date_paiement', 'montant', 'mode', 'reference', 'note'])]
class PaiementFournisseur extends Model
{
    use BelongsToTenant;

    public const MODES = ['especes', 'cheque', 'virement', 'carte', 'autre'];

    protected $table = 'paiements_fournisseur';

    protected function casts(): array
    {
        return [
            'date_paiement' => 'date:Y-m-d',
            'montant' => 'decimal:2',
            'compte_tresorerie_id' => 'integer',
            'compte_contrepartie_id' => 'integer',
        ];
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(DocumentAchat::class, 'document_achat_id');
    }

    /** Banque ou caisse choisie ; null = compte par défaut du mode. */
    public function compteTresorerie(): BelongsTo
    {
        return $this->belongsTo(CompteTresorerie::class);
    }

    /**
     * Règlement qui ne sort d'AUCUNE trésorerie : le compte crédité à la place
     * de la banque ou de la caisse — le compte courant d'un associé (4463) qui
     * a payé le fournisseur de sa poche. Null pour un règlement ordinaire.
     */
    public function compteContrepartie(): BelongsTo
    {
        return $this->belongsTo(Compte::class, 'compte_contrepartie_id');
    }
}
