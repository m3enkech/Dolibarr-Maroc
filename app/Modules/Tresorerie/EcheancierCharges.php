<?php

namespace App\Modules\Tresorerie;

use App\Modules\Tresorerie\Models\ChargeRecurrente;
use Illuminate\Support\Carbon;

/**
 * Le calendrier d'une charge récurrente : ses échéances (période, date),
 * CALCULÉES à la demande, jamais stockées. La production ne fait tourner
 * aucun planificateur ; une échéance pré-générée serait de toute façon
 * fausse dès que l'on change le jour ou la date de fin.
 *
 * LES DATES. Mensuelle, trimestrielle, semestrielle, annuelle : le mois de la
 * date de début fixe le cycle (une prime annuelle commencée en mars tombe
 * chaque mars, un trimestre commencé en février tombe en février, mai, août,
 * novembre), le jour d'échéance fixe le jour. Un jour qui n'existe pas dans
 * le mois est ramené au dernier jour de CE mois — le 31 janvier donne le 28
 * (ou 29) février, puis le 31 mars : chaque mois se calcule depuis le jour
 * choisi, jamais depuis l'échéance précédente, pour ne pas dériver au 28 pour
 * toujours. Hebdomadaire : le jour est celui de la semaine (1 = lundi … 7 =
 * dimanche). Aucune échéance avant la date de début ni après la date de fin.
 *
 * LA PÉRIODE nomme l'échéance (« 2026-12 », « 2026-T4 », « 2026-S2 »,
 * « 2026 », « 2026-W48 » en semaine ISO) : c'est elle que porte le paiement
 * (operations_tresorerie.periode). Une charge à pas de 3, 6 ou 12 mois n'a
 * qu'une échéance par trimestre, semestre ou année CIVILS, quel que soit son
 * mois d'ancrage ; changer le jour d'échéance garde donc les périodes, et
 * les paiements déjà faits restent sur la bonne échéance.
 *
 * LA SUSPENSION : une échéance datée dans un intervalle [du, au[ de
 * `suspensions` n'est pas due. Elle est rendue marquée `suspendue` — un
 * paiement ou une ignorance posés avant la suspension doivent rester
 * visibles — et les appelants l'écartent sinon.
 */
final class EcheancierCharges
{
    public const HEBDOMADAIRE = 'hebdomadaire';

    public const MENSUELLE = 'mensuelle';

    public const TRIMESTRIELLE = 'trimestrielle';

    public const SEMESTRIELLE = 'semestrielle';

    public const ANNUELLE = 'annuelle';

    public const PERIODICITES = [self::HEBDOMADAIRE, self::MENSUELLE, self::TRIMESTRIELLE, self::SEMESTRIELLE, self::ANNUELLE];

    /** Forme d'une période, toutes périodicités confondues (contrainte de route). */
    public const MOTIF_PERIODE = '\d{4}(-(0[1-9]|1[0-2]|T[1-4]|S[12]|W(0[1-9]|[1-4][0-9]|5[0-3])))?';

    /** Mois entre deux échéances. */
    private const PAS_MOIS = [self::MENSUELLE => 1, self::TRIMESTRIELLE => 3, self::SEMESTRIELLE => 6, self::ANNUELLE => 12];

    private const MOIS = [
        1 => 'janvier', 'février', 'mars', 'avril', 'mai', 'juin',
        'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre',
    ];

    /** Jour d'échéance le plus grand admis par la périodicité. */
    public static function jourMaximal(string $periodicite): int
    {
        return $periodicite === self::HEBDOMADAIRE ? 7 : 31;
    }

    /**
     * Les échéances datées dans [du, au], dans l'ordre.
     *
     * @return list<array{periode: string, date: string, suspendue: bool}>
     */
    public static function echeances(ChargeRecurrente $charge, string $du, string $au): array
    {
        $debut = $charge->date_debut->format('Y-m-d');
        $fin = $charge->date_fin?->format('Y-m-d');
        $bas = max($du, $debut);
        $haut = $fin !== null ? min($au, $fin) : $au;

        if ($bas > $haut) {
            return [];
        }

        $dates = $charge->periodicite === self::HEBDOMADAIRE
            ? self::datesHebdomadaires((int) $charge->jour_echeance, $bas, $haut)
            : self::datesMensuelles($charge, $debut, $bas, $haut);
        $suspensions = $charge->suspensions ?? [];

        return array_map(fn (string $date) => [
            'periode' => self::periode($charge->periodicite, $date),
            'date' => $date,
            'suspendue' => self::estSuspendue($suspensions, $date),
        ], $dates);
    }

    /**
     * L'échéance d'une période donnée, ou null si la charge n'en a pas
     * (période mal formée, hors des dates de la charge). Calculée par le même
     * chemin que la liste : une échéance payable est toujours une échéance
     * listée.
     *
     * @return array{periode: string, date: string, suspendue: bool}|null
     */
    public static function echeance(ChargeRecurrente $charge, string $periode): ?array
    {
        $bornes = self::bornes($charge->periodicite, $periode);

        if ($bornes === null) {
            return null;
        }

        foreach (self::echeances($charge, $bornes[0], $bornes[1]) as $echeance) {
            if ($echeance['periode'] === $periode) {
                return $echeance;
            }
        }

        return null;
    }

    /** Clé de la période qui contient la date, pour cette périodicité. */
    public static function periode(string $periodicite, string $date): string
    {
        $annee = substr($date, 0, 4);
        $mois = (int) substr($date, 5, 2);

        return match ($periodicite) {
            self::MENSUELLE => substr($date, 0, 7),
            self::TRIMESTRIELLE => $annee.'-T'.intdiv($mois + 2, 3),
            self::SEMESTRIELLE => $annee.'-S'.($mois <= 6 ? 1 : 2),
            self::ANNUELLE => $annee,
            self::HEBDOMADAIRE => Carbon::parse($date)->format('o-\WW'),
        };
    }

    /** « décembre 2026 », « 4e trimestre 2026 », « semaine 48 de 2026 »… */
    public static function libelle(string $periodicite, string $periode): string
    {
        $annee = substr($periode, 0, 4);
        $rang = (int) substr($periode, 6);
        $ordinal = fn (int $n) => $n === 1 ? '1er' : "{$n}e";

        return match ($periodicite) {
            self::MENSUELLE => self::MOIS[(int) substr($periode, 5, 2)].' '.$annee,
            self::TRIMESTRIELLE => $ordinal($rang).' trimestre '.$annee,
            self::SEMESTRIELLE => $ordinal($rang).' semestre '.$annee,
            self::ANNUELLE => 'année '.$annee,
            self::HEBDOMADAIRE => "semaine {$rang} de {$annee}",
        };
    }

    /** @param  list<array{du: string, au: ?string}>  $suspensions */
    public static function estSuspendue(array $suspensions, string $date): bool
    {
        foreach ($suspensions as $s) {
            if ($s['du'] <= $date && ($s['au'] === null || $date < $s['au'])) {
                return true;
            }
        }

        return false;
    }

    /* ------------------------------------------------------------------ */

    /** @return list<string> */
    private static function datesMensuelles(ChargeRecurrente $charge, string $debut, string $du, string $au): array
    {
        $pas = self::PAS_MOIS[$charge->periodicite];
        $ancre = self::indexMois($debut);
        // Premier rang dont le mois n'est pas avant celui de `du` : on ne
        // déroule pas des années d'échéances pour en garder trois.
        $rang = max(0, intdiv(self::indexMois($du) - $ancre, $pas));
        $dates = [];

        while (true) {
            $index = $ancre + $rang * $pas;
            $date = self::jourDuMois(intdiv($index, 12), $index % 12 + 1, (int) $charge->jour_echeance);

            if ($date > $au) {
                return $dates;
            }

            if ($date >= $du) {
                $dates[] = $date;
            }

            $rang++;
        }
    }

    /** @return list<string> */
    private static function datesHebdomadaires(int $jour, string $du, string $au): array
    {
        $date = Carbon::parse($du);
        $date->addDays(($jour - $date->dayOfWeekIso + 7) % 7);
        $dates = [];

        while (($courant = $date->toDateString()) <= $au) {
            $dates[] = $courant;
            $date->addWeek();
        }

        return $dates;
    }

    /** Premier et dernier jour d'une période, ou null si elle est mal formée pour cette périodicité. */
    private static function bornes(string $periodicite, string $periode): ?array
    {
        $motifs = [
            self::MENSUELLE => '/^(\d{4})-(0[1-9]|1[0-2])$/',
            self::TRIMESTRIELLE => '/^(\d{4})-T([1-4])$/',
            self::SEMESTRIELLE => '/^(\d{4})-S([12])$/',
            self::ANNUELLE => '/^(\d{4})$/',
            self::HEBDOMADAIRE => '/^(\d{4})-W(0[1-9]|[1-4][0-9]|5[0-3])$/',
        ];

        if (! isset($motifs[$periodicite]) || preg_match($motifs[$periodicite], $periode, $m) !== 1) {
            return null;
        }

        $annee = (int) $m[1];
        [$premierMois, $nombre] = match ($periodicite) {
            self::MENSUELLE => [(int) $m[2], 1],
            self::TRIMESTRIELLE => [3 * (int) $m[2] - 2, 3],
            self::SEMESTRIELLE => [6 * (int) $m[2] - 5, 6],
            self::ANNUELLE => [1, 12],
            self::HEBDOMADAIRE => [null, null],
        };

        if ($periodicite === self::HEBDOMADAIRE) {
            // Une semaine 53 qui n'existe pas cette année-là déborde sur la
            // suivante : la période recalculée ne correspondra pas, et
            // echeance() rendra null.
            $lundi = Carbon::now()->setISODate($annee, (int) $m[2], 1)->startOfDay();

            return [$lundi->toDateString(), $lundi->copy()->addDays(6)->toDateString()];
        }

        $debut = Carbon::create($annee, $premierMois, 1);

        return [$debut->toDateString(), $debut->copy()->addMonthsNoOverflow($nombre - 1)->endOfMonth()->toDateString()];
    }

    private static function indexMois(string $date): int
    {
        return (int) substr($date, 0, 4) * 12 + (int) substr($date, 5, 2) - 1;
    }

    private static function jourDuMois(int $annee, int $mois, int $jour): string
    {
        $dernier = Carbon::create($annee, $mois, 1)->daysInMonth;

        return sprintf('%04d-%02d-%02d', $annee, $mois, min($jour, $dernier));
    }
}
