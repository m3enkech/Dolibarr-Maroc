import type { QueryClient } from '@tanstack/react-query';

/**
 * Écran resté en FRANÇAIS, comme la comptabilité dont il lit le grand livre :
 * ses requêtes demandent leurs messages en français, sans quoi un refus de
 * validation arriverait en arabe au milieu d'une page qui ne l'est pas.
 */
export const EN_FRANCAIS = { headers: { 'Accept-Language': 'fr' } } as const;

/** Libellés des deux natures de compte. */
export const TYPES_TRESORERIE = { banque: 'Banque', caisse: 'Caisse' } as const;

/**
 * Tout ce qu'une banque ou une caisse créée, modifiée ou supprimée rend
 * périmé ailleurs : la position et ses séries, la liste proposée aux
 * règlements, le plan comptable (sous-compte 514101…), les mappings (le
 * compte par défaut EST le mapping banque ou caisse), les comptes
 * rapprochables et le KPI du tableau de bord.
 */
export function invaliderTresorerie(queryClient: QueryClient) {
    for (const cle of ['tresorerie', 'tresorerie-choix', 'compta-comptes', 'compta-mappings', 'rapprochement-index', 'dashboard']) {
        queryClient.invalidateQueries({ queryKey: [cle] });
    }
}

const jourMois = new Intl.DateTimeFormat('fr-MA', { day: '2-digit', month: '2-digit', timeZone: 'UTC' });
const dateComplete = new Intl.DateTimeFormat('fr-MA', { day: '2-digit', month: '2-digit', year: 'numeric', timeZone: 'UTC' });
const moisCourt = new Intl.DateTimeFormat('fr', { month: 'short', timeZone: 'UTC' });
const moisLong = new Intl.DateTimeFormat('fr', { month: 'long', year: 'numeric', timeZone: 'UTC' });
const compacts = new Map<number, Intl.NumberFormat>();

/**
 * Les dates du serveur ('2026-11-22', '2026-11') sont lues en UTC : un
 * `new Date('2026-11-22')` local glisse à la veille sur un poste réglé à
 * l'ouest de Greenwich.
 */
const utc = (iso: string) => Date.UTC(Number(iso.slice(0, 4)), Number(iso.slice(5, 7)) - 1, Number(iso.slice(8, 10)) || 1);

/** « 22/11/2026 » ; « — » pour une date absente. */
export const dateFr = (iso: string | null | undefined): string => (iso ? dateComplete.format(utc(iso)) : '—');
/** « 22/11 » : l'axe d'un graphique sur 90 jours. */
export const jourMoisFr = (iso: string): string => jourMois.format(utc(iso));
/** « nov. » pour '2026-11'. */
export const moisCourtFr = (cle: string): string => moisCourt.format(utc(cle));
/** « novembre 2026 » pour '2026-11'. */
export const moisLongFr = (cle: string): string => moisLong.format(utc(cle));
/**
 * « 3,9 M » : les graduations d'un axe, où le montant exact n'a pas la place.
 *
 * Autant de chiffres qu'il en faut pour que les graduations DIFFÈRENT : un
 * solde de 3,87 M qui varie de 40 000 donnait « 3,9 M · 3,9 M · 3,8 M ». On
 * ajoute un chiffre significatif jusqu'à ce que chaque graduation se lise.
 */
export function graduationsCompactes(valeurs: number[]): string[] {
    for (let chiffres = 2; chiffres <= 7; chiffres++) {
        const format =
            compacts.get(chiffres) ?? new Intl.NumberFormat('fr-MA', { notation: 'compact', maximumSignificantDigits: chiffres });
        compacts.set(chiffres, format);
        const libelles = valeurs.map((v) => format.format(v));
        if (new Set(libelles).size === new Set(valeurs).size) return libelles;
    }

    return valeurs.map((v) => compacts.get(7)!.format(v));
}

/** Montant signé pour une variation : « +1 200,00 MAD », jamais « +-… ». */
export const signe = (valeur: number): string => (valeur > 0.004 ? '+' : '');
