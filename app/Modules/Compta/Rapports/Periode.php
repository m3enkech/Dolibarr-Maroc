<?php

namespace App\Modules\Compta\Rapports;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Période commune à tous les états (CPC, bilan, balance, grand livre,
 * journaux, analyse des ventes, flux de trésorerie).
 *
 * Paramètres acceptés, du plus précis au plus large :
 *   - du / au (AAAA-MM-JJ) — l'un sans l'autre se complète par l'année ;
 *   - mois=AAAA-MM ;
 *   - trimestre=AAAA-Tn (ou trimestre=n avec exercice=AAAA) ;
 *   - exercice=AAAA (année civile : les exercices de l'application en sont).
 * Rien : l'exercice en cours (année civile courante).
 *
 * Bornes : 1990 ≤ année ≤ année courante + 5, du ≤ au, dix ans au plus.
 *
 * Les dates d'écriture sont comparées en intervalle DEMI-OUVERT
 * [du ; au + 1 jour[ : SQLite range un `date` casté en « AAAA-MM-JJ 00:00:00 »,
 * et `<= 'AAAA-MM-JJ'` y écarterait le dernier jour.
 */
final class Periode
{
    public const COMPARAISONS = ['n-1', 'precedente', 'aucune'];

    private const MOIS = [
        1 => 'janvier', 2 => 'février', 3 => 'mars', 4 => 'avril', 5 => 'mai', 6 => 'juin',
        7 => 'juillet', 8 => 'août', 9 => 'septembre', 10 => 'octobre', 11 => 'novembre', 12 => 'décembre',
    ];

    private const ANNEE_MIN = 1990;

    private const DUREE_MAX_ANNEES = 10;

    public function __construct(
        public readonly CarbonImmutable $du,
        public readonly CarbonImmutable $au,
        public readonly string $type = 'libre',
    ) {}

    public static function exercice(int $annee): self
    {
        return new self(CarbonImmutable::create($annee, 1, 1), CarbonImmutable::create($annee, 12, 31), 'exercice');
    }

    public static function exerciceEnCours(): self
    {
        return self::exercice((int) now()->year);
    }

    /** Lit et valide la période d'une requête (422 sinon). */
    public static function depuisRequete(Request $request): self
    {
        $donnees = Validator::make($request->query(), [
            'du' => ['nullable', 'date_format:Y-m-d'],
            'au' => ['nullable', 'date_format:Y-m-d'],
            'exercice' => ['nullable', 'integer', 'min:'.self::ANNEE_MIN, 'max:'.(now()->year + 5)],
            'trimestre' => ['nullable', 'regex:/^(\d{4}-)?T?[1-4]$/i'],
            'mois' => ['nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'comparaison' => ['nullable', 'in:'.implode(',', self::COMPARAISONS)],
        ], [
            'trimestre.regex' => 'Le trimestre s\'écrit AAAA-T1 à AAAA-T4.',
            'mois.regex' => 'Le mois s\'écrit AAAA-MM.',
        ])->validate();

        $du = $donnees['du'] ?? null;
        $au = $donnees['au'] ?? null;

        if ($du !== null || $au !== null) {
            $debut = $du !== null ? CarbonImmutable::parse($du) : CarbonImmutable::parse($au)->startOfYear();
            $fin = $au !== null ? CarbonImmutable::parse($au) : CarbonImmutable::parse($du)->endOfYear()->startOfDay();
            $periode = new self($debut->startOfDay(), $fin->startOfDay(), 'libre');
        } elseif (! empty($donnees['mois'])) {
            $debut = CarbonImmutable::createFromFormat('!Y-m', $donnees['mois']);
            $periode = new self($debut, $debut->endOfMonth()->startOfDay(), 'mois');
        } elseif (! empty($donnees['trimestre'])) {
            preg_match('/^(?:(\d{4})-)?T?([1-4])$/i', $donnees['trimestre'], $m);
            $annee = $m[1] !== '' ? (int) $m[1] : (int) ($donnees['exercice'] ?? now()->year);
            $debut = CarbonImmutable::create($annee, ((int) $m[2] - 1) * 3 + 1, 1);
            $periode = new self($debut, $debut->addMonths(2)->endOfMonth()->startOfDay(), 'trimestre');
        } elseif (! empty($donnees['exercice'])) {
            $periode = self::exercice((int) $donnees['exercice']);
        } else {
            $periode = self::exerciceEnCours();
        }

        $periode->verifierBornes();

        return $periode;
    }

    /** Mode de comparaison demandé (défaut : même période de l'année précédente). */
    public static function comparaisonDepuisRequete(Request $request): string
    {
        $mode = $request->query('comparaison');

        return is_string($mode) && in_array($mode, self::COMPARAISONS, true) ? $mode : 'n-1';
    }

    private function verifierBornes(): void
    {
        $erreurs = [];
        if ($this->du->greaterThan($this->au)) {
            $erreurs['au'] = 'La date de fin doit suivre la date de début.';
        }
        if ($this->du->year < self::ANNEE_MIN || $this->au->year > now()->year + 5) {
            $erreurs['du'] = sprintf('La période doit tenir entre %d et %d.', self::ANNEE_MIN, now()->year + 5);
        }
        if ($this->du->addYears(self::DUREE_MAX_ANNEES)->lessThanOrEqualTo($this->au)) {
            $erreurs['au'] = sprintf('La période ne peut dépasser %d ans.', self::DUREE_MAX_ANNEES);
        }
        if ($erreurs !== []) {
            throw ValidationException::withMessages($erreurs);
        }
    }

    /**
     * Période de référence :
     *   - « n-1 » : mêmes dates un an plus tôt (fin de mois gardée en fin de mois) ;
     *   - « precedente » : même durée juste avant (en mois entiers quand la
     *     période en est faite, sinon en jours) ;
     *   - « aucune » : null.
     *
     * Période EN COURS (elle contient aujourd'hui et finit plus tard : exercice,
     * trimestre ou mois en cours) : comparer ses flux à une référence entière
     * biaiserait l'écart (300 000 au 15/03 contre 1 200 000 sur toute l'année
     * N-1). La référence s'arrête donc au même point : aujourd'hui moins un an
     * pour « n-1 », le même nombre de jours écoulés pour « precedente ». Son
     * libellé donne alors ses dates. $bornerAujourdhui = false pour un état
     * à une date (bilan), qui se compare à la clôture précédente entière.
     */
    public function reference(string $mode, bool $bornerAujourdhui = true): ?self
    {
        $reference = $this->referenceEntiere($mode);
        if ($reference === null || ! $bornerAujourdhui || ! $this->estEnCours()) {
            return $reference;
        }

        $aujourdhui = CarbonImmutable::today();
        $fin = $mode === 'n-1'
            ? $aujourdhui->subYearNoOverflow()
            : $reference->du->addDays((int) $this->du->diffInDays($aujourdhui));

        return new self($reference->du, $fin->lessThan($reference->au) ? $fin : $reference->au, 'libre');
    }

    /** La période contient-elle aujourd'hui sans être finie ? */
    public function estEnCours(): bool
    {
        $aujourdhui = CarbonImmutable::today();

        return $this->du->lessThanOrEqualTo($aujourdhui) && $this->au->greaterThan($aujourdhui);
    }

    private function referenceEntiere(string $mode): ?self
    {
        return match ($mode) {
            'n-1' => new self(
                $this->du->subYearNoOverflow(),
                $this->estFinDeMois($this->au) ? $this->au->subYearNoOverflow()->endOfMonth()->startOfDay() : $this->au->subYearNoOverflow(),
                $this->type,
            ),
            'precedente' => $this->precedente(),
            default => null,
        };
    }

    private function precedente(): self
    {
        if ($this->du->day === 1 && $this->estFinDeMois($this->au)) {
            $nbMois = ($this->au->year - $this->du->year) * 12 + $this->au->month - $this->du->month + 1;
            $debut = $this->du->subMonthsNoOverflow($nbMois);

            return new self($debut, $this->du->subDay(), $this->type);
        }

        $jours = (int) $this->du->diffInDays($this->au) + 1;
        $fin = $this->du->subDay();

        return new self($fin->subDays($jours - 1), $fin, $this->type);
    }

    private function estFinDeMois(CarbonImmutable $date): bool
    {
        return $date->day === $date->daysInMonth;
    }

    public function debut(): string
    {
        return $this->du->format('Y-m-d');
    }

    public function fin(): string
    {
        return $this->au->format('Y-m-d');
    }

    /** Borne EXCLUE de fin : le lendemain de `au`. */
    public function finExclue(): string
    {
        return $this->au->addDay()->format('Y-m-d');
    }

    /** Début de l'exercice (année civile) qui contient la date de fin. */
    public function debutExerciceDeFin(): CarbonImmutable
    {
        return $this->au->startOfYear();
    }

    /** La période commence-t-elle au premier jour de l'exercice de sa fin ? */
    public function commenceAvecExercice(): bool
    {
        return $this->du->equalTo($this->debutExerciceDeFin());
    }

    /** @return list<string> mois AAAA-MM couverts, dans l'ordre */
    public function mois(): array
    {
        $mois = [];
        for ($m = $this->du->startOfMonth(); $m->lessThanOrEqualTo($this->au); $m = $m->addMonth()) {
            $mois[] = $m->format('Y-m');
        }

        return $mois;
    }

    public function libelle(): string
    {
        return match ($this->type) {
            'exercice' => 'Exercice '.$this->du->year,
            'mois' => ucfirst(self::MOIS[$this->du->month]).' '.$this->du->year,
            'trimestre' => 'T'.(intdiv($this->du->month - 1, 3) + 1).' '.$this->du->year,
            default => 'Du '.$this->du->format('d/m/Y').' au '.$this->au->format('d/m/Y'),
        };
    }

    /** @return array{du: string, au: string, type: string, libelle: string} */
    public function toArray(): array
    {
        return [
            'du' => $this->debut(),
            'au' => $this->fin(),
            'type' => $this->type,
            'libelle' => $this->libelle(),
        ];
    }

    public static function nomDuMois(string $mois): string
    {
        [$annee, $numero] = explode('-', $mois);

        return ucfirst(self::MOIS[(int) $numero]).' '.$annee;
    }
}
