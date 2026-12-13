import { useSearchParams } from 'react-router-dom';

/**
 * LA PÉRIODE COMMUNE DES ÉTATS, tenue dans l'adresse.
 *
 * `?du=AAAA-MM-JJ&au=AAAA-MM-JJ&comparaison=n-1|precedente|aucune` : une
 * adresse copiée rouvre le même état sur la même période, et passer de la
 * balance au grand livre garde la période choisie (la barre d'onglets
 * recopie ces trois paramètres). Sans paramètre, le serveur prend l'exercice
 * en cours (01/01 → 31/12) : c'est aussi le raccourci « Exercice en cours ».
 */

export type Comparaison = 'n-1' | 'precedente' | 'aucune';

export const COMPARAISONS: { cle: Comparaison; libelle: string }[] = [
    { cle: 'aucune', libelle: 'Aucune' },
    { cle: 'precedente', libelle: 'Période précédente' },
    { cle: 'n-1', libelle: 'Même période N-1' },
];

/** Les paramètres de période qui suivent l'utilisateur d'un état à l'autre. */
export const PARAMETRES_PERIODE = ['du', 'au', 'comparaison'] as const;

const DATE = /^\d{4}-\d{2}-\d{2}$/;

const iso = (annee: number, mois: number, jour: number) => `${annee}-${String(mois).padStart(2, '0')}-${String(jour).padStart(2, '0')}`;
/** Dernier jour du mois (mois de 1 à 12). */
const finDeMois = (annee: number, mois: number) => new Date(Date.UTC(annee, mois, 0)).getUTCDate();

export interface Raccourci {
    cle: string;
    libelle: string;
    du: string;
    au: string;
}

/** Les raccourcis, calculés sur la date LOCALE du poste (celle que l'utilisateur a sous les yeux). */
export function raccourcis(aujourdhui = new Date()): Raccourci[] {
    const a = aujourdhui.getFullYear();
    const m = aujourdhui.getMonth() + 1;
    const t = Math.floor((m - 1) / 3);
    const mp = m === 1 ? 12 : m - 1;
    const ap = m === 1 ? a - 1 : a;

    return [
        {
            cle: 'exercice',
            libelle: 'Exercice en cours',
            du: iso(a, 1, 1),
            au: iso(a, 12, 31),
        },
        {
            cle: 'exercice-precedent',
            libelle: 'Exercice précédent',
            du: iso(a - 1, 1, 1),
            au: iso(a - 1, 12, 31),
        },
        {
            cle: 'trimestre',
            libelle: 'Ce trimestre',
            du: iso(a, t * 3 + 1, 1),
            au: iso(a, t * 3 + 3, finDeMois(a, t * 3 + 3)),
        },
        {
            cle: 'mois',
            libelle: 'Ce mois',
            du: iso(a, m, 1),
            au: iso(a, m, finDeMois(a, m)),
        },
        {
            cle: 'mois-precedent',
            libelle: 'Mois précédent',
            du: iso(ap, mp, 1),
            au: iso(ap, mp, finDeMois(ap, mp)),
        },
    ];
}

export interface Periode {
    /** Bornes lues dans l'adresse ; vides = défaut du serveur (exercice en cours). */
    du: string;
    au: string;
    comparaison: Comparaison;
    /** Les paramètres à passer à l'API (seulement ce qui est posé). */
    params: Record<string, string>;
    changer: (valeurs: Partial<{ du: string; au: string; comparaison: Comparaison }>) => void;
}

/** La période de l'adresse, et de quoi la changer sans toucher aux autres paramètres (section, filtres). */
export function usePeriode(): Periode {
    const [searchParams, setSearchParams] = useSearchParams();
    const lu = (cle: string) => {
        const v = searchParams.get(cle) ?? '';

        return DATE.test(v) ? v : '';
    };
    const du = lu('du');
    const au = lu('au');
    const brut = searchParams.get('comparaison');
    const comparaison: Comparaison = brut === 'aucune' || brut === 'precedente' ? brut : 'n-1';

    const params: Record<string, string> = {};
    if (du) params.du = du;
    if (au) params.au = au;
    if (brut === 'aucune' || brut === 'precedente' || brut === 'n-1') params.comparaison = brut;

    const changer: Periode['changer'] = (valeurs) => {
        setSearchParams(
            (precedents) => {
                const suivants = new URLSearchParams(precedents);
                for (const [cle, valeur] of Object.entries(valeurs)) {
                    if (valeur) suivants.set(cle, valeur);
                    else suivants.delete(cle);
                }
                // Une nouvelle période repart de la première page.
                suivants.delete('page');
                suivants.delete('ecriture');

                return suivants;
            },
            { replace: true },
        );
    };

    return { du, au, comparaison, params, changer };
}
