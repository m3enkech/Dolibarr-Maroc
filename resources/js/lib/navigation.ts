import { useAuth } from '@/lib/auth';
import { useFeatures } from '@/lib/features';
import type { NomIcone } from '@/components/Icones';

/*
 * LA CARTE DE L'APPLICATION, en un seul endroit.
 *
 * Le menu latéral, le tiroir du téléphone, le fil d'Ariane, le titre de
 * l'en-tête mobile et la recherche Ctrl K la lisent tous ici. Une page
 * ajoutée au menu apparaît donc d'elle-même dans le fil d'Ariane et dans la
 * recherche, avec les MÊMES droits : impossible qu'une page masquée du menu
 * ressorte par la recherche, ou que le fil d'Ariane nomme autrement une
 * entrée que le menu.
 *
 * Les libellés sont en FRANÇAIS : ce sont les clés de traduction (t() au
 * rendu). Ils ne passent pas par un appel de t() à texte littéral, que le script
 * i18n-manquantes ne voit donc pas : ils sont rangés dans ar.json à la main.
 */

export interface EntreeMenu {
    to: string;
    label: string;
    icone?: NomIcone;
    /** Domaine de permission requis (lecture). Absent = visible par tous. */
    domain?: string;
    /** Écriture requise sur le domaine (ex. gestion d'équipe, paramètres). */
    write?: boolean;
    /** Feature flag requis (module activable). */
    feature?: 'crm' | 'relances' | 'effets';
    /** Module non encore livré : affiché grisé, non cliquable. */
    soon?: boolean;
    /** Réservé au superadmin plateforme. */
    superadmin?: boolean;
    /** Enfant par défaut : actif quand aucun paramètre de requête n'est présent. */
    def?: boolean;
    /**
     * Famille d'un enfant de sous-menu (« Saisie », « États »…) : le menu
     * titre chaque famille. Les enfants d'une même famille se suivent.
     */
    famille?: string;
}

export interface NoeudMenu extends Omit<EntreeMenu, 'to'> {
    to?: string;
    /** Sous-entrées (sous-menu dépliable). */
    children?: EntreeMenu[];
}

export interface GroupeMenu {
    /** Titre de section ; `null` : groupe sans titre (tête et pied du menu). */
    titre: string | null;
    items: NoeudMenu[];
}

/**
 * Le menu, rangé par MÉTIER (vendre, acheter, compter) plutôt que par module
 * technique : on cherche « où je fais une facture », pas « dans quel module
 * vit la facture ».
 */
export const GROUPES: GroupeMenu[] = [
    {
        titre: null,
        items: [
            { to: '/dashboard', label: 'Tableau de bord', icone: 'tableau' },
            // Le domaine est `stock` : les deux requêtes structurantes de
            // l'écran (produits, dépôts) en sont. Tous les rôles ont au moins
            // `stock: read`, l'entrée est donc visible de tous — mais la garde
            // reste explicite, pour qu'un futur rôle sans stock ne voie ni
            // l'entrée ni un 403.
            { to: '/pilotage', label: 'Suivi des stocks', icone: 'suivi', domain: 'stock' },
        ],
    },
    {
        titre: 'Vendre',
        items: [
            {
                label: 'Ventes',
                icone: 'ventes',
                domain: 'ventes',
                children: [
                    { to: '/ventes?type=devis', label: 'Devis', domain: 'ventes', def: true },
                    { to: '/ventes?type=commande', label: 'Commandes', domain: 'ventes' },
                    { to: '/ventes?type=bon_livraison', label: 'Bons de livraison', domain: 'ventes' },
                    { to: '/ventes?type=facture', label: 'Factures', domain: 'ventes' },
                    { to: '/ventes?type=avoir', label: 'Avoirs', domain: 'ventes' },
                ],
            },
            { to: '/caisse', label: 'Caisse', icone: 'caisse', domain: 'pos' },
            { to: '/relances', label: 'Relances', icone: 'relances', domain: 'relances', feature: 'relances' },
        ],
    },
    {
        titre: 'Clients & fournisseurs',
        items: [
            { to: '/tiers', label: 'Tiers', icone: 'tiers', domain: 'tiers' },
            { to: '/crm', label: 'Opportunités (CRM)', icone: 'crm', domain: 'crm', feature: 'crm' },
            { to: '/adhesions', label: 'Portail acheteurs', icone: 'portail', domain: 'tiers' },
        ],
    },
    {
        titre: 'Acheter & stocker',
        items: [
            { to: '/achats', label: 'Achats', icone: 'achats', domain: 'achats' },
            {
                label: 'Catalogue',
                icone: 'catalogue',
                domain: 'catalogue',
                children: [
                    { to: '/catalogue', label: 'Produits & services', domain: 'catalogue' },
                    { to: '/catalogue/categories', label: 'Catégories', domain: 'catalogue' },
                    { to: '/catalogue/tarifs', label: 'Tarifs & prix gros', domain: 'catalogue' },
                ],
            },
            { to: '/stock', label: 'Stock & dépôts', icone: 'stock', domain: 'stock' },
        ],
    },
    {
        titre: 'Finance',
        items: [
            // Banques et caisses : une lecture du grand livre, sous le domaine
            // compta (pas de domaine propre), comme le serveur.
            { to: '/tresorerie', label: 'Trésorerie', icone: 'tresorerie', domain: 'compta' },
            { to: '/effets', label: 'Effets (LCN)', icone: 'effets', domain: 'effets', feature: 'effets' },
            {
                label: 'Comptabilité',
                icone: 'compta',
                domain: 'compta',
                children: [
                    // Mêmes familles et mêmes pages que la barre de ComptaPage.
                    { to: '/compta?section=ecritures', label: 'Écritures', domain: 'compta', def: true, famille: 'Saisie' },
                    { to: '/compta?section=lettrage', label: 'Lettrage', domain: 'compta', famille: 'Saisie' },
                    { to: '/compta?section=rapprochement', label: 'Rapprochement bancaire', domain: 'compta', famille: 'Saisie' },
                    { to: '/compta?section=balance', label: 'Balance', domain: 'compta', famille: 'États' },
                    { to: '/compta?section=grand-livre', label: 'Grand livre', domain: 'compta', famille: 'États' },
                    { to: '/compta?section=journaux', label: 'Journaux', domain: 'compta', famille: 'États' },
                    { to: '/compta?section=balance-agee', label: 'Balance âgée', domain: 'compta', famille: 'États' },
                    { to: '/compta?section=etats', label: 'Bilan / CPC', domain: 'compta', famille: 'États' },
                    { to: '/compta?section=flux-tresorerie', label: 'Flux de trésorerie', domain: 'compta', famille: 'États' },
                    // Lue sous le droit « ventes » (celui de sa route).
                    { to: '/compta?section=analyse-ventes', label: 'Analyse des ventes', domain: 'ventes', famille: 'États' },
                    { to: '/compta?section=tva', label: 'État TVA', domain: 'compta', famille: 'États' },
                    { to: '/compta?section=ouverture', label: 'Balance d\'ouverture', domain: 'compta', famille: 'Exercice' },
                    { to: '/compta?section=immobilisations', label: 'Immobilisations', domain: 'compta', famille: 'Exercice' },
                    { to: '/compta?section=cloture', label: 'Clôture', domain: 'compta', famille: 'Exercice' },
                    { to: '/compta?section=plan', label: 'Plan comptable', domain: 'compta', famille: 'Exercice' },
                ],
            },
        ],
    },
    {
        titre: 'Équipe',
        items: [{ to: '/rh', label: 'RH & Paie', icone: 'rh', soon: true }],
    },
];

/**
 * Le pied du menu : ce qu'on règle, pas ce qu'on fait. Toujours visible en
 * bas de la barre, hors de la zone qui défile.
 */
export const PIED: GroupeMenu = {
    titre: null,
    items: [
        // Visible de tous : l'onglet « Mon abonnement » n'exige aucun droit.
        { to: '/reglages', label: 'Réglages', icone: 'reglages' },
        { to: '/superadmin', label: 'Plateforme', icone: 'plateforme', superadmin: true },
    ],
};

/** Tout le menu, pied compris : ce que parcourent le fil d'Ariane et la recherche. */
export const TOUS_LES_GROUPES: GroupeMenu[] = [...GROUPES, PIED];

/** Les onglets de Réglages, dans l'ordre affiché ; chacun garde le droit de son ancienne entrée de menu. */
export const ONGLETS_REGLAGES = [
    { cle: 'parametres', label: 'Paramètres', domain: 'parametres', write: true },
    { cle: 'equipe', label: 'Équipe', domain: 'equipe', write: true },
    { cle: 'abonnement', label: 'Mon abonnement' },
] as const satisfies readonly (Omit<EntreeMenu, 'to'> & { cle: string })[];

export type CleOnglet = (typeof ONGLETS_REGLAGES)[number]['cle'];

/** Pages atteignables hors du menu, nommées pour le fil d'Ariane. */
const HORS_MENU: Record<string, string> = {
    // Le nom que la page se donne (son <h1>).
    '/profil': 'Mon compte',
};

export type Visibilite = (m: Omit<EntreeMenu, 'to'>) => boolean;

/** Le prédicat « cet utilisateur voit-il cette entrée ? », selon ses droits et les modules activés. */
export function useVisibilite(): Visibilite {
    const { user, can } = useAuth();
    const { features } = useFeatures();

    return (m) => {
        if (m.superadmin) return Boolean(user?.is_superadmin);
        if (m.soon) return true; // affiché grisé
        if (m.feature && !features[m.feature]) return false;
        if (m.domain && !can(m.domain, m.write ? 'write' : 'read')) return false;

        return true;
    };
}

/** Les groupes réduits à ce que l'utilisateur voit ; un sous-menu sans enfant visible disparaît. */
export function filtrerGroupes(groupes: GroupeMenu[], visible: Visibilite): GroupeMenu[] {
    return groupes
        .map((g) => ({
            ...g,
            items: g.items
                .map((item) => (item.children ? { ...item, children: item.children.filter(visible) } : item))
                .filter((item) => (item.children ? item.children.length > 0 && visible(item) : visible(item))),
        }))
        .filter((g) => g.items.length > 0);
}

/**
 * Où en est-on par rapport à une entrée ?
 * - `page` : c'est la page même (aria-current="page") ;
 * - `section` : une page EN DESSOUS (fiche, création, modification), que le
 *   menu ne liste pas : l'entrée reste marquée, avec aria-current="true".
 *
 * Une entrée à paramètre (`/ventes?type=facture`) ne vaut que pour la LISTE
 * dont le paramètre correspond — ou pour la liste sans paramètre, si c'est
 * l'enfant par défaut. Elle ne revendique jamais une fiche (`/ventes/12`) :
 * rien n'y dit si c'est un devis ou une facture, et marquer « Devis » sur une
 * facture tromperait.
 */
function correspondance(e: EntreeMenu, pathname: string, search: string): 'page' | 'section' | null {
    const [chemin, requete] = e.to.split('?');
    if (requete) {
        if (pathname !== chemin) return null;
        const [cle, valeur] = requete.split('=');
        const courant = new URLSearchParams(search).get(cle);

        return (courant === null ? e.def : courant === valeur) ? 'page' : null;
    }
    if (pathname === chemin) return 'page';

    return pathname.startsWith(`${chemin}/`) ? 'section' : null;
}

export interface Position {
    groupe: GroupeMenu;
    /** L'entrée à sous-menu qui contient la page, le cas échéant. */
    parent: NoeudMenu | null;
    /** L'entrée de la page (ou de sa section) ; `null` quand seul le parent est connu (`/ventes/12`). */
    entree: EntreeMenu | null;
    nature: 'page' | 'section';
}

/** Une entrée feuille avec son groupe et son parent : la forme commune des parcours. */
interface Feuille {
    groupe: GroupeMenu;
    parent: NoeudMenu | null;
    entree: EntreeMenu;
}

function feuilles(groupes: GroupeMenu[]): Feuille[] {
    return groupes.flatMap((groupe) =>
        groupe.items.flatMap((item): Feuille[] =>
            item.children
                ? item.children.map((entree) => ({ groupe, parent: item, entree }))
                : item.to
                  ? [{ groupe, parent: null, entree: item as EntreeMenu }]
                  : [],
        ),
    );
}

/**
 * La position de l'adresse courante dans le menu. UNE seule entrée est
 * retenue pour toute l'application : la page exacte d'abord, sinon la section
 * au chemin le plus long — `/catalogue/categories` est une page à part
 * entière, pas une fiche sous « Produits & services » (`/catalogue`).
 */
export function positionCourante(groupes: GroupeMenu[], pathname: string, search: string): Position | null {
    let meilleure: (Feuille & { nature: 'page' | 'section' }) | null = null;

    for (const f of feuilles(groupes)) {
        const nature = correspondance(f.entree, pathname, search);
        if (nature === null) continue;
        if (nature === 'page') return { ...f, nature };
        if (meilleure === null || f.entree.to.length > meilleure.entree.to.length) meilleure = { ...f, nature };
    }
    if (meilleure) return meilleure;

    // Sous la liste d'un sous-menu à paramètre (`/ventes/12`, `/compta?section=inconnue`) :
    // on connaît le parent, pas l'enfant.
    for (const groupe of groupes) {
        for (const item of groupe.items) {
            const sous = item.children?.some((c) => {
                const chemin = c.to.split('?')[0];

                return pathname === chemin || pathname.startsWith(`${chemin}/`);
            });
            if (sous) return { groupe, parent: item, entree: null, nature: 'section' };
        }
    }

    return null;
}

/** Le nom d'une page hors menu (`/profil`), pour le fil d'Ariane. */
export function pageHorsMenu(pathname: string): string | null {
    return HORS_MENU[pathname] ?? null;
}

/**
 * Le dernier maillon d'une SECTION : ce qu'on fait sous l'entrée du menu,
 * lu dans la fin de l'adresse (`/tiers/nouveau`, `/achats/4/modifier`).
 */
export function maillonSection(pathname: string): string {
    const dernier = pathname.split('/').filter(Boolean).pop();
    if (dernier === 'nouveau') return 'Création';
    if (dernier === 'modifier') return 'Modification';

    return 'Fiche';
}

/** Les onglets de Réglages que l'utilisateur voit, et celui de l'adresse (le premier visible par défaut). */
export function ongletsReglages(visible: Visibilite, search: string) {
    const onglets = ONGLETS_REGLAGES.filter(visible);
    const demande = new URLSearchParams(search).get('onglet');
    const courant = onglets.find((o) => o.cle === demande) ?? onglets[0];

    return { onglets, courant };
}

export interface PageRecherche {
    to: string;
    label: string;
    icone: NomIcone;
    /** Le parent ou la section, affiché à côté (« Ventes », « Finance ») : deux « Balance » se distinguent. */
    contexte: string | null;
}

/** Les pages du menu que l'utilisateur peut ouvrir, à plat, pour la recherche Ctrl K. */
export function pagesAccessibles(groupes: GroupeMenu[]): PageRecherche[] {
    return feuilles(groupes)
        .filter(({ entree }) => !entree.soon)
        .map(({ groupe, parent, entree }) => ({
            to: entree.to,
            label: entree.label,
            icone: entree.icone ?? parent?.icone ?? 'page',
            contexte: parent?.label ?? groupe.titre,
        }));
}
