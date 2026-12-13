<?php

namespace App\Modules\Integrations\Console;

use App\Core\Tenancy\TenantContext;
use App\Models\User;
use App\Modules\Compta\Models\Compte;
use App\Modules\Integrations\Zoho\CorrespondanceComptesZoho;
use App\Modules\Integrations\Zoho\ZohoBooksClient;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Throwable;

/**
 * Affiche et ajuste la correspondance comptes Zoho Books → comptes CGNC.
 *
 *   php artisan zoho:comptes client@exemple.ma
 *   php artisan zoho:comptes client@exemple.ma --associer="Lodging=6131" --associer="Other Expenses=6126"
 *   php artisan zoho:comptes client@exemple.ma --associer="Uncategorized="      (aucune : refuser ces pièces)
 *   php artisan zoho:comptes client@exemple.ma --retirer="Lodging"              (revenir à la proposition)
 *   php artisan zoho:comptes client@exemple.ma --tva="TVA GASOIL=non-deductible" (TVA laissée dans la charge)
 *   php artisan zoho:comptes client@exemple.ma --associer="Petty Cash=4463"     (payé par un associé, de sa poche)
 *
 * Un compte de PAIEMENT de Books ne répond qu'à une trésorerie (classe 5) ou
 * au compte courant d'un associé (4463 et sous-comptes) ; aucun autre compte
 * de classe 4 n'est accepté.
 *
 * Le tableau part du plan des comptes de Books quand il est joignable, sinon
 * de la proposition versionnée (config/zoho.php) et des décisions déjà prises.
 * Les décisions sont propres à l'entreprise de l'utilisateur donné.
 */
class CorrespondanceComptesZohoCommand extends Command
{
    protected $signature = 'zoho:comptes
        {email : un utilisateur de l\'entreprise concernée}
        {--associer=* : « Nom du compte Zoho=CODE » ; CODE vide = aucune correspondance}
        {--retirer=* : nom d\'un compte Zoho dont la décision est retirée}
        {--tva=* : « Nom de la taxe Zoho=deductible|non-deductible » ; vide = revenir à la proposition}
        {--hors-ligne : ne pas lire le plan des comptes de Books}';

    protected $description = 'Affiche et ajuste la correspondance comptes Zoho Books → plan comptable CGNC';

    /** Les types de comptes de Books que la reprise des achats peut rencontrer. */
    private const TYPES_UTILES = [
        'expense', 'other_expense', 'cost_of_goods_sold', 'fixed_asset', 'stock',
        'other_current_asset', 'bank', 'cash', 'payment_clearing', 'credit_card',
    ];

    public function handle(TenantContext $contexte, ZohoBooksClient $zoho, CorrespondanceComptesZoho $correspondance): int
    {
        $user = User::withoutGlobalScopes()->where('email', $this->argument('email'))->first();

        if ($user === null || $user->tenant === null) {
            $this->error("Utilisateur ou entreprise introuvable pour : {$this->argument('email')}");

            return self::FAILURE;
        }

        $contexte->set($user->tenant);
        $this->line("Correspondance des comptes pour « {$user->tenant->name} ».");

        $erreurs = 0;

        // Lu AVANT les décisions : le type d'un compte de Books (bank, cash…)
        // dit s'il est un compte de paiement, et donc ce qui peut lui répondre
        // (une trésorerie ou le compte courant d'un associé, 4463).
        $comptesZoho = $this->comptesZoho($zoho);
        $types = [];

        foreach ($comptesZoho as $compte) {
            $types[CorrespondanceComptesZoho::cle($compte['account_name'])] = $compte['account_type'];
        }

        foreach ((array) $this->option('associer') as $consigne) {
            if (! str_contains((string) $consigne, '=')) {
                $this->error("« {$consigne} » : attendu « Nom du compte=CODE ».");
                $erreurs++;

                continue;
            }

            [$nom, $code] = array_map('trim', explode('=', (string) $consigne, 2));

            try {
                $type = $types[CorrespondanceComptesZoho::cle($nom)] ?? null;
                $correspondance->associer($nom, $code === '' ? null : $code, $type);
                $this->info(match (true) {
                    $code === '' => "« {$nom} » : aucune correspondance (pièces refusées).",
                    Compte::estCompteCourantAssocie($code) => "« {$nom} » → {$code} : ce qu'il paie est passé au compte courant "
                        .'d\'associé (OD, aucune trésorerie ne bouge).',
                    default => "« {$nom} » → {$code}.",
                });
            } catch (InvalidArgumentException $e) {
                $this->error("« {$nom} » : {$e->getMessage()}");
                $erreurs++;
            }
        }

        foreach ((array) $this->option('retirer') as $nom) {
            $this->line($correspondance->retirer((string) $nom)
                ? "« {$nom} » : décision retirée, la proposition par défaut s'applique."
                : "« {$nom} » : aucune décision à retirer.");
        }

        foreach ((array) $this->option('tva') as $consigne) {
            if (! str_contains((string) $consigne, '=')) {
                $this->error("« {$consigne} » : attendu « Nom de la taxe=deductible|non-deductible ».");
                $erreurs++;

                continue;
            }

            [$nom, $choix] = array_map('trim', explode('=', (string) $consigne, 2));
            $traitement = match (strtolower(str_replace('-', '_', $choix))) {
                '' => null,
                'deductible' => CorrespondanceComptesZoho::DEDUCTIBLE,
                'non_deductible' => CorrespondanceComptesZoho::NON_DEDUCTIBLE,
                default => false,
            };

            if ($traitement === false) {
                $this->error("« {$nom} » : « {$choix} » inconnu, attendu deductible ou non-deductible.");
                $erreurs++;

                continue;
            }

            try {
                $correspondance->deciderTva($nom, $traitement);
                $this->info(match ($traitement) {
                    null => "Taxe « {$nom} » : décision retirée, la proposition par défaut s'applique.",
                    CorrespondanceComptesZoho::DEDUCTIBLE => "Taxe « {$nom} » : TVA déductible.",
                    default => "Taxe « {$nom} » : TVA NON déductible, laissée dans la charge.",
                });
            } catch (InvalidArgumentException $e) {
                $this->error("« {$nom} » : {$e->getMessage()}");
                $erreurs++;
            }
        }

        $this->newLine();
        $this->table(
            ['Compte Zoho', 'Type', 'CGNC', 'Libellé CGNC', 'Origine'],
            array_map(fn ($l) => array_values($l), $correspondance->tableau($comptesZoho)),
        );
        $this->line('Origine : « entreprise » = décision prise ici ; « proposition » = config/zoho.php ; '
            .'« aucune » = pièces refusées tant que rien n\'est décidé.');

        $this->newLine();
        $this->line('Droit à déduction de la TVA (une taxe absente du tableau est déductible) :');
        $this->table(['Taxe Zoho', 'TVA', 'Origine'], array_map(fn ($l) => array_values($l), $correspondance->tableauTva()));

        return $erreurs === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** @return list<array{account_name: string, account_type: string}> */
    private function comptesZoho(ZohoBooksClient $zoho): array
    {
        if (! $this->option('hors-ligne') && $zoho->estConfigure()) {
            try {
                $comptes = [];

                foreach ($zoho->planComptable() as $compte) {
                    if (in_array((string) ($compte['account_type'] ?? ''), self::TYPES_UTILES, true)) {
                        $comptes[] = [
                            'account_name' => (string) ($compte['account_name'] ?? ''),
                            'account_type' => (string) $compte['account_type'],
                        ];
                    }
                }

                return $comptes;
            } catch (Throwable $e) {
                $this->warn('Plan des comptes de Books illisible ('.$e->getMessage().') : tableau tiré de la proposition par défaut.');
            }
        }

        $comptes = [];

        foreach (['comptes' => 'expense', 'tresorerie' => 'cash'] as $famille => $type) {
            foreach (array_keys((array) config("zoho.{$famille}", [])) as $nom) {
                $comptes[] = ['account_name' => (string) $nom, 'account_type' => $type];
            }
        }

        return $comptes;
    }
}
