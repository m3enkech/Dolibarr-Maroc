<?php

namespace App\Core\Activite;

use App\Models\User;
use App\Modules\Achats\Models\DocumentAchat;
use App\Modules\Achats\Models\PaiementFournisseur;
use App\Modules\Communications\Models\Communication;
use App\Modules\Relances\Models\Relance;
use App\Modules\Ventes\Models\DocumentVente;
use App\Modules\Ventes\Models\Paiement;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Le journal d'activité des pièces : l'écrire aux points où les choses se
 * passent (services de vente, d'achat, relances, envois), et le relire pour
 * la fiche d'une pièce.
 *
 * L'AUTEUR est celui de la requête : un membre de l'équipe (user_id et son
 * nom), un acheteur du portail (son nom seul, `origine: portail`), ou
 * personne (commande en console, reprise) — jamais deviné.
 *
 * LA RELECTURE COMPLÈTE SANS RIEN INVENTER. La table naît vide : pour les
 * pièces d'avant, et pour ce qu'un chemin d'écriture aurait manqué, la fiche
 * déduit ce qui est DATÉ en base — création (created_at), validation
 * (validated_at), règlements, relances, envois, pièces tirées de celle-ci.
 * Chaque entrée déduite le dit (`origine: deduit`) et n'est ajoutée que si le
 * journal ne porte pas déjà le même fait : pas de doublon. Ce qui n'a pas de
 * date en base (l'acceptation d'un devis d'avant le journal) n'est pas
 * reconstitué.
 */
class JournalActivite
{
    public const CREE = 'cree';

    public const VALIDE = 'valide';

    public const ACCEPTE = 'accepte';

    public const REFUSE = 'refuse';

    /** Une pièce a été tirée de celle-ci (devis → commande, commande → BL…). */
    public const CONVERTI = 'converti';

    /** Un bon de livraison validé a sorti tout ou partie de cette commande. */
    public const LIVRE = 'livre';

    /** Une facture validée a été émise à partir de cette pièce. */
    public const FACTURE = 'facture';

    /** Une réception validée a fait entrer tout ou partie de cette commande fournisseur. */
    public const RECU = 'recu';

    public const PAIEMENT = 'paiement';

    /** Le reste à payer est tombé à zéro. */
    public const PAYE = 'paye';

    public const RELANCE = 'relance';

    public const ENVOI_WHATSAPP = 'envoi_whatsapp';

    public const SUPPRIME = 'supprime';

    /** Au-delà, l'historique d'une seule pièce est illisible ; personne n'en est là. */
    private const LIMITE = 200;

    /** @param  array<string, mixed>  $detail */
    public function vente(DocumentVente $document, string $action, array $detail = []): void
    {
        $this->ecrire(EntreeJournal::VENTE, $document, $action, $detail);
    }

    /** @param  array<string, mixed>  $detail */
    public function achat(DocumentAchat $document, string $action, array $detail = []): void
    {
        $this->ecrire(EntreeJournal::ACHAT, $document, $action, $detail);
    }

    /** Référence courte d'une pièce, pour le détail d'une entrée. */
    public static function reference(DocumentVente|DocumentAchat $piece): array
    {
        return ['id' => $piece->id, 'type' => $piece->type, 'code' => $piece->code];
    }

    /** @param  array<string, mixed>  $detail */
    private function ecrire(string $type, Model $document, string $action, array $detail): void
    {
        $auteur = auth()->user();
        $membre = $auteur instanceof User ? $auteur : null;

        if ($auteur !== null && $membre === null) {
            $detail['origine'] = 'portail';
        }

        if ($document->getAttribute('source_systeme') !== null) {
            $detail['reprise'] = $document->getAttribute('source_systeme');
        }

        EntreeJournal::create([
            // L'entreprise DE LA PIÈCE, pas celle du contexte : les deux
            // coïncident derrière `tenant`, et c'est la pièce qui fait foi.
            'tenant_id' => $document->getAttribute('tenant_id'),
            'document_type' => $type,
            'document_id' => $document->getKey(),
            'action' => $action,
            'detail' => $detail === [] ? null : $detail,
            'user_id' => $membre?->id,
            'auteur_nom' => $auteur?->name,
        ]);
    }

    /* ------------------------------------------------------------------ */
    /* Relecture */
    /* ------------------------------------------------------------------ */

    /**
     * L'historique d'une pièce de vente, du plus récent au plus ancien.
     * Six requêtes, quel que soit le nombre d'entrées.
     *
     * @return list<array<string, mixed>>
     */
    public function historiqueVente(DocumentVente $document): array
    {
        $journal = $this->journal(EntreeJournal::VENTE, $document->id);
        $couvert = $this->couverture($journal);
        $entrees = $journal->map(fn (EntreeJournal $e) => $this->presenterJournal($e))->all();

        $entrees = [...$entrees, ...$this->deduitsCommuns($document, $couvert)];

        $paiements = Paiement::query()->where('document_vente_id', $document->id)->orderBy('id')->get();
        foreach ($paiements as $p) {
            if (! isset($couvert['paiement'][$p->id])) {
                $entrees[] = $this->deduit(self::PAIEMENT, $p->created_at, null, null, [
                    'paiement_id' => $p->id,
                    'montant' => number_format((float) $p->montant, 2, '.', ''),
                    'mode' => $p->mode,
                    'date_paiement' => $this->jour($p->date_paiement),
                ]);
            }
        }
        $entrees = [...$entrees, ...$this->paye($document->statut === DocumentVente::STATUT_PAYE, $couvert, $paiements)];

        foreach (Relance::query()->where('document_vente_id', $document->id)->orderBy('id')->get() as $r) {
            if (! isset($couvert['relance'][$r->id])) {
                $entrees[] = $this->deduit(self::RELANCE, $r->created_at, $r->user_id, null, [
                    'relance_id' => $r->id, 'niveau' => (int) $r->niveau, 'canal' => $r->canal,
                ]);
            }
        }

        $envois = Communication::query()->where('document_vente_id', $document->id)->orderBy('id')
            ->get(['id', 'type', 'relance_id', 'user_id', 'auteur_nom', 'niveau', 'destinataire', 'created_at']);
        foreach ($envois as $c) {
            if (! isset($couvert['communication'][$c->id])) {
                $entrees[] = $this->deduit(self::ENVOI_WHATSAPP, $c->created_at, $c->user_id, $c->auteur_nom, [
                    'communication_id' => $c->id, 'type' => $c->type, 'niveau' => $c->niveau, 'destinataire' => $c->destinataire,
                ]);
            }
        }

        return $this->finaliser($this->fusionnerRelancesEnvoyees($entrees, $envois), (int) $document->tenant_id);
    }

    /**
     * Une relance envoyée par WhatsApp crée une relance ET un envoi : un seul
     * geste, une seule ligne. L'envoi rattaché à une relance présente est
     * retiré, et la relance porte son destinataire.
     *
     * @param  list<array<string, mixed>>  $entrees
     * @param  Collection<int, Communication>  $envois
     * @return list<array<string, mixed>>
     */
    private function fusionnerRelancesEnvoyees(array $entrees, Collection $envois): array
    {
        $relanceDeLEnvoi = $envois->whereNotNull('relance_id')->pluck('relance_id', 'id')->map(fn ($r) => (int) $r)->all();
        if ($relanceDeLEnvoi === []) {
            return $entrees;
        }

        $relancesPresentes = [];
        foreach ($entrees as $e) {
            if ($e['action'] === self::RELANCE && isset(((array) $e['detail'])['relance_id'])) {
                $relancesPresentes[(int) ((array) $e['detail'])['relance_id']] = true;
            }
        }
        $destinataires = $envois->whereNotNull('relance_id')->pluck('destinataire', 'relance_id')->all();

        $sortie = [];
        foreach ($entrees as $e) {
            $detail = (array) $e['detail'];
            $comm = isset($detail['communication_id']) ? (int) $detail['communication_id'] : null;
            if ($e['action'] === self::ENVOI_WHATSAPP && $comm !== null && isset($relanceDeLEnvoi[$comm], $relancesPresentes[$relanceDeLEnvoi[$comm]])) {
                continue;
            }
            if ($e['action'] === self::RELANCE && isset($detail['relance_id'], $destinataires[(int) $detail['relance_id']])) {
                $e['detail'] = $detail + ['destinataire' => $destinataires[(int) $detail['relance_id']]];
            }
            $sortie[] = $e;
        }

        return $sortie;
    }

    /**
     * L'historique d'une pièce d'achat. Quatre requêtes.
     *
     * @return list<array<string, mixed>>
     */
    public function historiqueAchat(DocumentAchat $document): array
    {
        $journal = $this->journal(EntreeJournal::ACHAT, $document->id);
        $couvert = $this->couverture($journal);
        $entrees = $journal->map(fn (EntreeJournal $e) => $this->presenterJournal($e))->all();

        $entrees = [...$entrees, ...$this->deduitsCommuns($document, $couvert)];

        $paiements = PaiementFournisseur::query()->where('document_achat_id', $document->id)->orderBy('id')->get();
        foreach ($paiements as $p) {
            if (! isset($couvert['paiement'][$p->id])) {
                $entrees[] = $this->deduit(self::PAIEMENT, $p->created_at, null, null, [
                    'paiement_id' => $p->id,
                    'montant' => number_format((float) $p->montant, 2, '.', ''),
                    'mode' => $p->mode,
                    'date_paiement' => $this->jour($p->date_paiement),
                ]);
            }
        }
        $entrees = [...$entrees, ...$this->paye($document->statut === DocumentAchat::STATUT_PAYE, $couvert, $paiements)];

        return $this->finaliser($entrees, (int) $document->tenant_id);
    }

    /** @return Collection<int, EntreeJournal> */
    private function journal(string $type, int $id): Collection
    {
        return EntreeJournal::query()
            ->where('document_type', $type)
            ->where('document_id', $id)
            ->orderByDesc('id')
            ->limit(self::LIMITE)
            ->get();
    }

    /**
     * Ce que le journal dit déjà, pour ne pas le déduire une seconde fois.
     *
     * @param  Collection<int, EntreeJournal>  $journal
     * @return array{actions: array<string, true>, paiement: array<int, true>, relance: array<int, true>, communication: array<int, true>, vers: array<int, true>}
     */
    private function couverture(Collection $journal): array
    {
        $c = ['actions' => [], 'paiement' => [], 'relance' => [], 'communication' => [], 'vers' => []];

        foreach ($journal as $e) {
            $c['actions'][$e->action] = true;
            $d = $e->detail ?? [];
            foreach (['paiement', 'relance', 'communication'] as $cle) {
                if (isset($d[$cle.'_id'])) {
                    $c[$cle][(int) $d[$cle.'_id']] = true;
                }
            }
            if ($e->action === self::CONVERTI && isset($d['vers']['id'])) {
                $c['vers'][(int) $d['vers']['id']] = true;
            }
        }

        return $c;
    }

    /**
     * Création, validation et pièces tirées de celle-ci : la même lecture
     * pour une vente et un achat.
     *
     * @return list<array<string, mixed>>
     */
    private function deduitsCommuns(DocumentVente|DocumentAchat $document, array $couvert): array
    {
        $entrees = [];

        if (! isset($couvert['actions'][self::CREE]) && $document->created_at !== null) {
            $entrees[] = $this->deduit(self::CREE, $document->created_at, null, null, ['code' => $document->code]);
        }

        if (! isset($couvert['actions'][self::VALIDE]) && $document->validated_at !== null) {
            $entrees[] = $this->deduit(self::VALIDE, $document->validated_at, null, null, ['code' => $document->code]);
        }

        $enfants = $document::query()
            ->where('source_document_id', $document->id)
            ->orderBy('id')
            ->get(['id', 'type', 'code', 'statut', 'created_at']);

        foreach ($enfants as $enfant) {
            if (! isset($couvert['vers'][$enfant->id])) {
                $entrees[] = $this->deduit(self::CONVERTI, $enfant->created_at, null, null, ['vers' => self::reference($enfant)]);
            }
        }

        return $entrees;
    }

    /**
     * « Payé » au moment du dernier règlement : c'est lui qui a soldé la pièce,
     * dans la même transaction.
     *
     * @return list<array<string, mixed>>
     */
    private function paye(bool $estPayee, array $couvert, Collection $paiements): array
    {
        if (! $estPayee || isset($couvert['actions'][self::PAYE]) || $paiements->isEmpty()) {
            return [];
        }

        return [$this->deduit(self::PAYE, $paiements->sortBy('id')->last()->created_at, null, null, [])];
    }

    /** @return array<string, mixed> */
    private function presenterJournal(EntreeJournal $e): array
    {
        return [
            'id' => $e->id,
            'action' => $e->action,
            'date' => $e->created_at?->toIso8601String(),
            'user_id' => $e->user_id,
            'auteur_nom' => $e->auteur_nom,
            'detail' => $e->detail ?? (object) [],
            'origine' => 'journal',
        ];
    }

    /** @return array<string, mixed> */
    private function deduit(string $action, mixed $date, ?int $userId, ?string $nom, array $detail): array
    {
        return [
            'id' => null,
            'action' => $action,
            'date' => $date?->toIso8601String(),
            'user_id' => $userId,
            'auteur_nom' => $nom,
            'detail' => $detail === [] ? (object) [] : $detail,
            'origine' => 'deduit',
        ];
    }

    /**
     * Tri du plus récent au plus ancien, et l'auteur présenté. Les noms des
     * membres sont lus en une requête, bornée à l'entreprise de la pièce.
     *
     * @param  list<array<string, mixed>>  $entrees
     * @return list<array<string, mixed>>
     */
    private function finaliser(array $entrees, int $tenantId): array
    {
        $ids = array_values(array_unique(array_filter(array_column($entrees, 'user_id'))));
        $noms = $ids === [] ? collect() : User::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('id', $ids)
            ->pluck('name', 'id');

        usort($entrees, fn (array $a, array $b) => [$b['date'] ?? '', $b['id'] ?? 0] <=> [$a['date'] ?? '', $a['id'] ?? 0]);

        return array_map(function (array $e) use ($noms) {
            $nom = $e['user_id'] !== null ? ($noms[$e['user_id']] ?? $e['auteur_nom']) : $e['auteur_nom'];
            $e['utilisateur'] = $nom === null && $e['user_id'] === null ? null : ['id' => $e['user_id'], 'name' => $nom];
            unset($e['user_id'], $e['auteur_nom']);

            return $e;
        }, array_slice($entrees, 0, self::LIMITE));
    }

    private function jour(mixed $date): ?string
    {
        return $date === null ? null : substr(is_string($date) ? $date : $date->format('Y-m-d'), 0, 10);
    }
}
