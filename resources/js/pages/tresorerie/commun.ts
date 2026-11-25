import type { QueryClient } from '@tanstack/react-query';
import type { ChequeRecu, NatureVirement, OperationTresorerie, TypeOperation, TypeTresorerie } from '@/types';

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

/* ------------------------------------------------------------------ */
/* Opérations (dépenses, recettes, virements, remises, ouvertures)     */
/* ------------------------------------------------------------------ */

/** Le nom d'une opération, en tête de phrase. */
export const TYPES_OPERATION: Record<TypeOperation, string> = {
    depense: 'Dépense',
    recette: 'Recette',
    virement: 'Virement',
    remise: 'Remise de chèques',
    ouverture: "Solde d'ouverture",
};

/** Le même, en cours de phrase (« · dépense » à côté d'un numéro de pièce). */
export const NATURES_OPERATION: Record<TypeOperation, string> = {
    depense: 'dépense',
    recette: 'recette',
    virement: 'virement',
    remise: 'remise de chèques',
    ouverture: "solde d'ouverture",
};

/**
 * Le libellé proposé pour un virement selon les deux comptes. « Virement
 * interne » plutôt que « Virement » : entre deux banques de l'entreprise, le
 * mot seul se lirait comme un virement reçu d'un client.
 */
export const NATURES_VIREMENT: Record<NatureVirement, string> = {
    virement: 'Virement interne',
    retrait: "Retrait d'espèces",
    versement: "Versement d'espèces",
    transfert: 'Transfert de fonds',
};

/** La règle du serveur (VirementsService::nature) : de la nature des deux comptes. */
export function natureVirement(source: TypeTresorerie, destination: TypeTresorerie): NatureVirement {
    if (source === 'banque' && destination === 'caisse') return 'retrait';
    if (source === 'caisse' && destination === 'banque') return 'versement';
    if (source === 'caisse' && destination === 'caisse') return 'transfert';

    return 'virement';
}

/**
 * Modes d'une dépense ou d'une recette : ceux des règlements, plus le
 * prélèvement (frais, échéance d'emprunt, abonnement débités par la banque).
 * Espèces ↔ caisse ; tous les autres ↔ banque, chèque émis compris.
 */
export const MODES_OPERATION: Record<string, string> = {
    especes: 'Espèces',
    cheque: 'Chèque',
    virement: 'Virement',
    carte: 'Carte',
    prelevement: 'Prélèvement',
    autre: 'Autre',
};

/** Taux de TVA admis (CGI marocain) ; « aucun » = pas de TVA. */
export const TAUX_TVA = [7, 10, 14, 20] as const;

/** Aujourd'hui en date LOCALE (« 2026-11-24 ») : `toISOString()` donnerait la veille après minuit à l'est de Greenwich. */
export function aujourdHui(): string {
    const d = new Date();

    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

/**
 * Un montant TAPÉ en centimes entiers : « 1 250,50 », « 1250.5 » et
 * « 1 250 » se lisent ; null pour un texte qui n'est pas un montant, et
 * 'decimales' au-delà du centime (le serveur le refuserait). Espaces (dont
 * l'espace fine des montants copiés d'un relevé) et virgule décimale admis.
 */
export function lireCentimes(saisie: string): number | null | 'decimales' {
    const net = saisie.replace(/[\s  ]/g, '').replace(',', '.');
    if (!/^\d+(\.\d*)?$/.test(net)) return null;
    const [entier, decimales = ''] = net.split('.');
    if (decimales.length > 2) return 'decimales';

    return Number(entier) * 100 + Number(decimales.padEnd(2, '0'));
}

/** Le contrôle du champ montant, avec le message que l'écran affiche. */
export function erreurMontant(saisie: string): string | null {
    const centimes = lireCentimes(saisie);
    if (saisie.trim() === '') return 'Saisissez le montant.';
    if (centimes === 'decimales') return 'Le montant se saisit au centime près : deux décimales au plus.';
    if (centimes === null) return 'Saisissez un nombre, par exemple 1 250,00.';
    if (centimes <= 0) return 'Le montant doit être supérieur à zéro.';
    if (centimes > 999_999_999_999) return "Ce montant dépasse ce qu'une écriture peut porter.";

    return null;
}

/** Centimes → « 1234.56 », la forme que le serveur attend (jamais un flottant arrondi en route). */
export const centimesVersMontant = (centimes: number): string =>
    `${Math.trunc(centimes / 100)}.${String(centimes % 100).padStart(2, '0')}`;

/**
 * TTC → HT et TVA, en centimes, AVEC L'ARRONDI DU SERVEUR
 * (OperationsDiversesService::ventiler) : HT = arrondi(TTC / (1 + taux)), et
 * la TVA est le RESTE — jamais un second arrondi, pour que HT + TVA retombe
 * exactement sur le TTC payé. L'écran montre donc au centime près ce que
 * l'écriture portera.
 */
export function ventiler(ttcCentimes: number, taux: number | null): { ht: number; tva: number } {
    if (taux === null || taux <= 0) return { ht: ttcCentimes, tva: 0 };
    const ht = Math.round((ttcCentimes * 100) / (100 + taux));

    return { ht, tva: ttcCentimes - ht };
}

/**
 * Ce qu'une opération rend périmé : tout ce que lit la trésorerie (position,
 * soldes, mouvements, journal des opérations, chèques à remettre — préfixe
 * `tresorerie`), le grand livre et ce qui en découle (écritures, balance,
 * TVA, états, lettrage), le rapprochement, le KPI du tableau de bord, et le
 * détail d'une facture (un chèque remis porte son bordereau).
 */
export function invaliderOperations(queryClient: QueryClient) {
    for (const cle of ['tresorerie', 'rapprochement', 'rapprochement-index', 'dashboard', 'vente-detail']) {
        queryClient.invalidateQueries({ queryKey: [cle] });
    }
    queryClient.invalidateQueries({ predicate: (q) => typeof q.queryKey[0] === 'string' && q.queryKey[0].startsWith('compta-') });
}

/**
 * La clé d'un chèque reçu dans une liste : un règlement client et une
 * recette hors facture n'ont pas la même série d'identifiants.
 */
export const cleCheque = (c: Pick<ChequeRecu, 'paiement_id' | 'recette_id'>): string =>
    c.paiement_id !== null ? `p${c.paiement_id}` : `r${c.recette_id}`;

/**
 * Recette reçue par chèque : sans compte de trésorerie, elle attend en 5111
 * « Chèques à encaisser » jusqu'à son bordereau de remise.
 */
export const estChequeEnTransit = (op: Pick<OperationTresorerie, 'type' | 'mode' | 'compte_tresorerie'>): boolean =>
    op.type === 'recette' && op.mode === 'cheque' && op.compte_tresorerie === null;
