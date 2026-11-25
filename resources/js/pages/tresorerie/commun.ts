import type { QueryClient } from '@tanstack/react-query';
import { isAxiosError } from 'axios';
import type {
    ChequeRecu,
    NatureVirement,
    OperationTresorerie,
    PeriodiciteCharge,
    SensPrevisionnel,
    TypeOperation,
    TypeTresorerie,
} from '@/types';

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

/* ------------------------------------------------------------------ */
/* Prévisionnel et charges récurrentes (lot 3)                         */
/* ------------------------------------------------------------------ */

/**
 * Ce que change une charge récurrente, une échéance ignorée ou rétablie, ou
 * un réglage du prévisionnel : rien au grand livre, mais le prévisionnel, les
 * échéances, les charges (préfixe `tresorerie`) et l'alerte de découvert du
 * tableau de bord. Un PAIEMENT, lui, passe une écriture : invaliderOperations.
 */
export function invaliderPrevisionnel(queryClient: QueryClient) {
    for (const cle of ['tresorerie', 'dashboard']) {
        queryClient.invalidateQueries({ queryKey: [cle] });
    }
}

/**
 * Un geste refusé par le serveur (422) sur une charge ou une échéance l'a
 * presque toujours été parce qu'elle a changé ailleurs — un autre onglet, un
 * collègue : déjà payée, déjà suspendue, payée entre-temps. Rien ne se relit
 * de lui-même (pas de relecture au retour sur la fenêtre, app.tsx) : le refus
 * s'affiche, et les listes se relisent derrière lui pour dire le vrai état.
 */
export function relireApresRefus(queryClient: QueryClient, err: unknown) {
    if (isAxiosError(err) && err.response?.status === 422) invaliderPrevisionnel(queryClient);
}

/** Le message d'un refus du serveur : le premier qui vise un champ, sinon le message général, sinon le repli de l'écran. */
export function messageDeRefus(err: unknown, repli: string): string {
    const reponse = isAxiosError(err) ? err.response : undefined;
    const donnees = reponse?.data as { message?: string; errors?: Record<string, string[]> } | undefined;
    const lisible = reponse && [403, 422].includes(reponse.status);

    return (lisible && (Object.values(donnees?.errors ?? {})[0]?.[0] ?? donnees?.message)) || repli;
}

/** Les rubriques du prévisionnel, dans l'ordre des lignes du tableau, avec leur nom et ce qu'elles comptent. */
export const RUBRIQUES_PREVISIONNEL = {
    encaissements: [
        [
            'clients',
            'Clients',
            "Le reste à encaisser des factures clients validées — TTC moins les règlements, la part tirée en effet et les avoirs — à leur échéance (sinon la date de facture plus le délai de paiement du client). Plus le solde d'ouverture d'un client repris sans facture, pour ce qu'il en reste dû : échu depuis sa date.",
        ],
        ['effets', 'Effets à recevoir', 'Les effets (LCN) à recevoir encore en portefeuille, à leur échéance.'],
        [
            'cheques',
            'Chèques à remettre',
            "Les chèques reçus qui attendent leur remise en banque (compte 5111) : en semaine 1, ils sont déjà dans la main ; un chèque post-daté, à sa date. Un chèque remis par un bordereau daté d'avance compte à la date de la remise, dans « Déjà comptabilisé ».",
        ],
        ['recurrentes', 'Recettes récurrentes', 'Les échéances des recettes récurrentes, ni encaissées ni ignorées.'],
        ['comptabilise', 'Déjà comptabilisé', "Les écritures déjà passées sur une banque ou une caisse, mais datées après aujourd'hui."],
    ],
    decaissements: [
        [
            'fournisseurs',
            'Fournisseurs',
            "Le reste à payer des factures fournisseurs validées, à leur échéance (sinon la date de facture plus le délai de paiement du fournisseur). Plus le solde d'ouverture d'un fournisseur repris sans facture, pour ce qu'il en reste dû : échu, en semaine 1.",
        ],
        ['effets', 'Effets à payer', 'Les effets (LCN) à payer encore en portefeuille, à leur échéance.'],
        [
            'cheques',
            'Chèques émis non débités',
            'Les chèques émis encore au compte 5111, que la banque peut débiter à tout moment : en semaine 1.',
        ],
        ['charges', 'Charges récurrentes', 'Les échéances des charges récurrentes, ni payées ni ignorées.'],
        [
            'tva',
            'TVA (estimation)',
            'La TVA à payer estimée de chaque période — collectée moins déductible, lues au grand livre — à son échéance de déclaration.',
        ],
        ['comptabilise', 'Déjà comptabilisé', "Les écritures déjà passées sur une banque ou une caisse, mais datées après aujourd'hui."],
    ],
} as const satisfies Record<SensPrevisionnel, readonly (readonly [string, string, string])[]>;

/** Le nom et l'aide d'une rubrique (« encaissements.clients »). */
export function nomRubrique(rubrique: string): { sens: SensPrevisionnel; nom: string; aide: string } | null {
    const [sens, cle] = rubrique.split('.') as [SensPrevisionnel, string];
    const trouvee = (RUBRIQUES_PREVISIONNEL[sens] as readonly (readonly [string, string, string])[] | undefined)?.find(([c]) => c === cle);

    return trouvee ? { sens, nom: trouvee[1], aide: trouvee[2] } : null;
}

const montantSeul = new Intl.NumberFormat('fr-MA', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

/**
 * « 21.780,00 » sans la devise, « −1.234,00 » avec un vrai signe moins : la
 * grille du prévisionnel dit une fois que tout est en MAD ; chaque case porte
 * le montant au centime — le détail d'une case retombe exactement dessus.
 */
export function montantGrille(valeur: string | number): string {
    const n = typeof valeur === 'string' ? parseFloat(valeur) : valeur;

    return `${n < 0 ? '−' : ''}${montantSeul.format(Math.abs(n))}`;
}

/**
 * « 23–29 nov. », « 30 nov.–6 déc. », « 28 déc.–3 janv. » : une semaine du
 * prévisionnel, assez courte pour un en-tête de colonne. Sans l'année : les
 * 13 semaines se suivent, et leurs bornes datées sont dites au-dessus.
 */
export function plageSemaine(debut: string, fin: string): string {
    const jour = (iso: string) => Number(iso.slice(8, 10));
    const mois = (iso: string) => moisCourtFr(iso.slice(0, 7));
    if (debut.slice(0, 7) !== fin.slice(0, 7)) return `${jour(debut)} ${mois(debut)}–${jour(fin)} ${mois(fin)}`;

    return `${jour(debut)}–${jour(fin)} ${mois(fin)}`;
}

/**
 * « novembre 2026 », « 4e trimestre 2026 », « 1er semestre 2027 », « année
 * 2027 », « semaine 48 de 2026 » : le nom d'une période d'échéance, comme le
 * serveur le forme (EcheancierCharges::libelle) — lu de sa seule forme.
 */
export function libellePeriode(periode: string): string {
    const annee = periode.slice(0, 4);
    const rang = Number(periode.slice(6));
    const ordinal = rang === 1 ? '1er' : `${rang}e`;
    if (/^\d{4}-\d{2}$/.test(periode)) return moisLongFr(periode);
    if (periode[5] === 'T') return `${ordinal} trimestre ${annee}`;
    if (periode[5] === 'S') return `${ordinal} semestre ${annee}`;
    if (periode[5] === 'W') return `semaine ${rang} de ${annee}`;

    return `année ${annee}`;
}

/** Jours écoulés depuis une échéance (0 si elle n'est pas passée). */
export function joursDeRetard(echeance: string, aujourdhui: string): number {
    return Math.max(0, Math.round((utc(aujourdhui) - utc(echeance)) / 86_400_000));
}

export const PERIODICITES: Record<PeriodiciteCharge, string> = {
    hebdomadaire: 'Chaque semaine',
    mensuelle: 'Chaque mois',
    trimestrielle: 'Chaque trimestre',
    semestrielle: 'Chaque semestre',
    annuelle: 'Chaque année',
};

/** 1 = lundi … 7 = dimanche, comme le serveur (ISO). */
export const JOURS_SEMAINE = ['lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi', 'dimanche'] as const;

/** Mois entre deux échéances, pour les périodicités au mois. */
const PAS_MOIS: Partial<Record<PeriodiciteCharge, number>> = { mensuelle: 1, trimestrielle: 3, semestrielle: 6, annuelle: 12 };
const moisSeul = new Intl.DateTimeFormat('fr', { month: 'long', timeZone: 'UTC' });

/**
 * « le 5 de chaque mois », « chaque lundi », « le 1er de chaque trimestre
 * (janv., avr., juil., oct.) », « le 15 mars de chaque année ». Le mois de la
 * date de début fixe le cycle (EcheancierCharges) : un trimestre commencé en
 * février tombe en février, mai, août et novembre.
 */
export function periodiciteLisible(c: { periodicite: PeriodiciteCharge; jour_echeance: number; date_debut: string }): string {
    if (c.periodicite === 'hebdomadaire') return `chaque ${JOURS_SEMAINE[c.jour_echeance - 1] ?? '?'}`;

    const jour = c.jour_echeance === 1 ? '1er' : String(c.jour_echeance);
    // Un 29, 30 ou 31 n'existe pas tous les mois : ramené au dernier jour.
    const repli = c.jour_echeance > 28 ? ' (ou le dernier jour du mois)' : '';
    const ancre = Number(c.date_debut.slice(5, 7)) - 1;
    const pas = PAS_MOIS[c.periodicite] ?? 1;
    const mois = Array.from({ length: 12 / pas }, (_, k) => (ancre + k * pas) % 12)
        .sort((a, b) => a - b)
        .map((m) => moisCourt.format(Date.UTC(2026, m, 1)));

    switch (c.periodicite) {
        case 'mensuelle':
            return `le ${jour} de chaque mois${repli}`;
        case 'trimestrielle':
            return `le ${jour} de chaque trimestre (${mois.join(', ')})${repli}`;
        case 'semestrielle':
            return `le ${jour} de chaque semestre (${mois.join(', ')})${repli}`;
        default:
            return `le ${jour} ${moisSeul.format(Date.UTC(2026, ancre, 1))} de chaque année${repli}`;
    }
}

/**
 * Les premières échéances qu'une charge AURAIT — un aperçu pendant la saisie,
 * avec la règle du serveur (EcheancierCharges) : chaque date se calcule depuis
 * le jour choisi, ramené au dernier jour d'un mois trop court (31/01, 28/02,
 * 31/03…), jamais avant la date de début ni après la date de fin. Le serveur
 * reste seul juge : c'est lui qui calcule l'échéancier enregistré.
 */
export function apercuEcheances(
    c: { periodicite: PeriodiciteCharge; jour_echeance: number; date_debut: string; date_fin: string | null },
    aPartirDu: string,
    nombre = 3,
): string[] {
    const plusTot = c.date_debut > aPartirDu ? c.date_debut : aPartirDu;
    const iso = (t: number) => new Date(t).toISOString().slice(0, 10);
    const dates: string[] = [];

    if (c.periodicite === 'hebdomadaire') {
        // getUTCDay : 0 = dimanche ; le serveur : 1 = lundi … 7 = dimanche.
        let t = utc(plusTot);
        t += ((c.jour_echeance - (((new Date(t).getUTCDay() + 6) % 7) + 1) + 7) % 7) * 86_400_000;
        while (dates.length < nombre && (c.date_fin === null || iso(t) <= c.date_fin)) {
            dates.push(iso(t));
            t += 7 * 86_400_000;
        }

        return dates;
    }

    const pas = PAS_MOIS[c.periodicite] ?? 1;
    const annee = Number(c.date_debut.slice(0, 4));
    const ancre = Number(c.date_debut.slice(5, 7)) - 1;
    for (let k = 0; dates.length < nombre && k < 1200; k++) {
        const mois = ancre + k * pas;
        const dernierJour = new Date(Date.UTC(annee, mois + 1, 0)).getUTCDate();
        const date = iso(Date.UTC(annee, mois, Math.min(c.jour_echeance, dernierJour)));
        if (c.date_fin !== null && date > c.date_fin) break;
        if (date >= plusTot) dates.push(date);
    }

    return dates;
}
