import { useCallback, useEffect, useId, useState, type MouseEvent } from 'react';
import { Link, NavLink, Outlet, useLocation, useNavigate } from 'react-router-dom';
import { useAuth } from '@/lib/auth';
import { useFeatures } from '@/lib/features';
import { useT } from '@/lib/langue';
import SelecteurLangue from '@/components/SelecteurLangue';
import Surcouche from '@/components/Surcouche';
import { MEDIA_LG, useMediaQuery } from '@/lib/useMediaQuery';
import { NOM_APPLICATION } from '@/lib/marque';

interface MenuLeaf {
    to: string;
    label: string;
    icon?: string;
    /** Domaine de permission requis (lecture). Absent = visible par tous. */
    domain?: string;
    /** Écriture requise sur le domaine (ex. gestion d'équipe, paramètres). */
    write?: boolean;
    /** Feature flag requis (module activable). */
    feature?: 'crm' | 'relances' | 'effets';
    /** Module non encore livré. */
    soon?: boolean;
    /** Réservé au superadmin plateforme. */
    superadmin?: boolean;
    /** Enfant par défaut : actif quand aucun paramètre de requête n'est présent. */
    def?: boolean;
}

interface MenuNode extends Omit<MenuLeaf, 'to'> {
    to?: string;
    /** Sous-entrées (sous-menu dépliable). */
    children?: MenuLeaf[];
}

interface MenuGroup {
    title: string;
    items: MenuNode[];
}

const GROUPS: MenuGroup[] = [
    {
        title: 'Général',
        items: [
            { to: '/dashboard', label: 'Tableau de bord', icon: '▦' },
            // Le domaine est `stock` : les deux requêtes structurantes de
            // l'écran (produits, dépôts) en sont. Tous les rôles ont au moins
            // `stock: read`, l'entrée est donc visible de tous — mais la garde
            // reste explicite, pour qu'un futur rôle sans stock ne voie ni
            // l'entrée ni un 403.
            { to: '/pilotage', label: 'Suivi', icon: '🎯', domain: 'stock' },
        ],
    },
    {
        title: 'Commercial',
        items: [
            { to: '/tiers', label: 'Tiers', icon: '👥', domain: 'tiers' },
            { to: '/adhesions', label: 'Adhésions portail', icon: '🤝', domain: 'tiers' },
            {
                label: 'Catalogue',
                icon: '📦',
                domain: 'catalogue',
                children: [
                    { to: '/catalogue', label: 'Produits & services', domain: 'catalogue' },
                    { to: '/catalogue/categories', label: 'Catégories', domain: 'catalogue' },
                    { to: '/catalogue/tarifs', label: 'Tarifs & prix gros', domain: 'catalogue' },
                ],
            },
            {
                label: 'Ventes',
                icon: '🧾',
                domain: 'ventes',
                children: [
                    { to: '/ventes?type=devis', label: 'Devis', domain: 'ventes', def: true },
                    { to: '/ventes?type=commande', label: 'Commandes', domain: 'ventes' },
                    { to: '/ventes?type=bon_livraison', label: 'Bons de livraison', domain: 'ventes' },
                    { to: '/ventes?type=facture', label: 'Factures', domain: 'ventes' },
                    { to: '/ventes?type=avoir', label: 'Avoirs', domain: 'ventes' },
                ],
            },
            { to: '/caisse', label: 'Caisse (POS)', icon: '💳', domain: 'pos' },
            { to: '/crm', label: 'CRM', icon: '📈', domain: 'crm', feature: 'crm' },
            { to: '/relances', label: 'Relances', icon: '📨', domain: 'relances', feature: 'relances' },
        ],
    },
    {
        title: 'Achats & Stock',
        items: [
            { to: '/achats', label: 'Achats', icon: '🛒', domain: 'achats' },
            { to: '/stock', label: 'Stock', icon: '🏬', domain: 'stock' },
        ],
    },
    {
        title: 'Finance',
        items: [
            {
                label: 'Comptabilité',
                icon: '⚖',
                domain: 'compta',
                children: [
                    { to: '/compta?section=ecritures', label: 'Écritures', domain: 'compta', def: true },
                    { to: '/compta?section=balance', label: 'Balance', domain: 'compta' },
                    { to: '/compta?section=balance-agee', label: 'Balance âgée', domain: 'compta' },
                    { to: '/compta?section=rapprochement', label: 'Rapprochement bancaire', domain: 'compta' },
                    { to: '/compta?section=etats', label: 'Bilan / CPC', domain: 'compta' },
                    { to: '/compta?section=tva', label: 'État TVA', domain: 'compta' },
                    { to: '/compta?section=immobilisations', label: 'Immobilisations', domain: 'compta' },
                    { to: '/compta?section=cloture', label: 'Clôture', domain: 'compta' },
                    { to: '/compta?section=plan', label: 'Plan comptable', domain: 'compta' },
                ],
            },
            // Banques et caisses : une lecture du grand livre, sous le domaine
            // compta (pas de domaine propre), comme le serveur.
            { to: '/tresorerie', label: 'Trésorerie', icon: '🏦', domain: 'compta' },
            { to: '/effets', label: 'Effets (LCN)', icon: '📜', domain: 'effets', feature: 'effets' },
        ],
    },
    {
        title: 'Projets & RH',
        items: [{ to: '/rh', label: 'RH & Projets', icon: '🗂', soon: true }],
    },
    {
        title: 'Administration',
        items: [
            { to: '/equipe', label: 'Équipe', icon: '🧑‍🤝‍🧑', domain: 'equipe', write: true },
            { to: '/abonnement', label: 'Mon abonnement', icon: '💠' },
            { to: '/superadmin', label: 'Plateforme', icon: '🛡', superadmin: true },
            { to: '/parametres', label: 'Paramètres', icon: '⚙', domain: 'parametres', write: true },
        ],
    },
];

const LINK_BASE = 'flex items-center gap-3 rounded-md px-3 py-2 text-sm transition';

export default function Layout() {
    const { user, tenant, logout, can } = useAuth();
    const { features } = useFeatures();
    const t = useT();
    const navigate = useNavigate();
    const location = useLocation();
    const [openMenus, setOpenMenus] = useState<Record<string, boolean>>({});
    const [menuMobile, setMenuMobile] = useState(false);
    const large = useMediaQuery(MEDIA_LG);
    const base = useId();
    const idTiroir = `${base}-tiroir`;
    const idNomTiroir = `${base}-tiroir-nom`;

    // Passé au palier `lg` tiroir ouvert (tablette tournée, fenêtre élargie) :
    // la barre latérale prend le relais et le tiroir est démonté. Sans cette
    // remise à zéro, il ressurgirait tout seul au retour sous `lg`.
    if (large && menuMobile) setMenuMobile(false);

    // Sur téléphone, le menu recouvre l'écran : il doit se refermer dès qu'on
    // a navigué (retour arrière compris), sinon on reste devant le menu au
    // lieu de la page.
    useEffect(() => {
        setMenuMobile(false);
    }, [location.pathname, location.search]);

    // Un lien du tiroir le referme aussi — même celui de la page en cours, qui
    // ne change pas l'adresse et que l'effet ci-dessus ne verrait donc pas. Un
    // clic modifié (Ctrl, Maj : nouvel onglet) ne quitte pas la page : le
    // tiroir reste ouvert.
    const fermerSurLien = (e: MouseEvent<HTMLElement>) => {
        if (e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
        if (e.target instanceof Element && e.target.closest('a')) setMenuMobile(false);
    };

    // Le tiroir glisse depuis son bord (la droite en arabe), sauf pour qui a
    // demandé moins de mouvement. Animé sur le <dialog> de la Surcouche, dont
    // elle fixe seule les classes — et en Tailwind 4 les variantes rtl: ne
    // s'appliquent pas à translate : le sens se lit donc ici. Posé à
    // l'accrochage du contenu, avant que le tiroir ne soit peint : pas
    // d'éclair du tiroir déjà en place.
    const glisser = useCallback((contenu: HTMLDivElement | null) => {
        const tiroir = contenu?.closest('dialog');
        if (!tiroir || window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
        const depart = getComputedStyle(tiroir).direction === 'rtl' ? '100%' : '-100%';
        tiroir.animate([{ translate: `${depart} 0` }, { translate: '0 0' }], {
            duration: 200,
            easing: 'cubic-bezier(0.2, 0, 0, 1)',
        });
    }, []);

    // Un item/leaf est-il visible pour cet utilisateur ?
    const isVisible = (m: MenuLeaf | MenuNode): boolean => {
        if (m.superadmin) return Boolean(user?.is_superadmin);
        if (m.soon) return true; // affiché grisé
        if (m.feature && !features[m.feature]) return false;
        if (m.domain && !can(m.domain, m.write ? 'write' : 'read')) return false;
        return true;
    };

    // Un lien-enfant est actif si son chemin correspond, et — pour les liens à
    // paramètre (ex. /ventes?type=facture) — si le paramètre courant correspond
    // (ou s'il est absent et que l'enfant est le défaut).
    const leafActive = (leaf: MenuLeaf): boolean => {
        const [path, query] = leaf.to.split('?');
        if (!query) {
            return location.pathname === path; // exact, pour distinguer les enfants frères
        }
        if (location.pathname !== path) return false;
        const [key, val] = query.split('=');
        const current = new URLSearchParams(location.search).get(key);
        return current === null ? Boolean(leaf.def) : current === val;
    };

    // Parent ouvert si un enfant est actif, ou si on est sur une sous-route de l'un d'eux.
    const childActive = (children: MenuLeaf[]) =>
        children.some((c) => leafActive(c) || location.pathname.startsWith(c.to.split('?')[0] + '/'));

    const handleLogout = async () => {
        await logout();
        navigate('/login');
    };

    const renderLeaf = (m: MenuLeaf) =>
        m.soon ? (
            <div
                key={m.label}
                className={`${LINK_BASE} text-slate-500`}
                title={t('Module à venir')}
            >
                {m.icon && <span aria-hidden>{m.icon}</span>}
                {t(m.label)}
                <span className="ms-auto rounded bg-slate-800 px-1.5 py-0.5 text-[10px] uppercase tracking-wide">
                    {t('bientôt')}
                </span>
            </div>
        ) : (
            <NavLink
                key={m.to}
                to={m.to}
                end={m.to === '/dashboard' || m.to === '/catalogue'}
                className={({ isActive }) =>
                    `${LINK_BASE} ${
                        isActive ? 'bg-emerald-600 text-white' : 'text-slate-300 hover:bg-slate-800 hover:text-white'
                    }`
                }
            >
                {m.icon && <span aria-hidden>{m.icon}</span>}
                {t(m.label)}
            </NavLink>
        );

    // Le nom de l'application et de la société, en tête du menu.
    const marque = (
        <div className="min-w-0">
            <div className="text-lg font-semibold text-white">{NOM_APPLICATION}</div>
            <div className="mt-0.5 truncate text-xs text-slate-400">{tenant?.name}</div>
        </div>
    );

    // Le menu lui-même, identique dans la barre latérale et dans le tiroir.
    const menu = (
        <nav onClick={fermerSurLien} className="flex-1 space-y-4 overflow-y-auto px-3 py-4">
            {GROUPS.map((group) => {
                // Un item à sous-menu n'est gardé que s'il a des enfants visibles.
                const items = group.items
                    .map((item) => ({
                        item,
                        children: item.children?.filter(isVisible) ?? null,
                    }))
                    .filter(({ item, children }) =>
                        item.children ? (children?.length ?? 0) > 0 : isVisible(item),
                    );

                if (items.length === 0) return null;

                return (
                    <div key={group.title}>
                        <div className="px-3 pb-1 text-[10px] font-semibold uppercase tracking-wider text-slate-500">
                            {t(group.title)}
                        </div>
                        <div className="space-y-1">
                            {items.map(({ item, children }) => {
                                // Item simple (lien direct).
                                if (!item.children) {
                                    return renderLeaf(item as MenuLeaf);
                                }

                                // Item avec sous-menu dépliable.
                                const active = childActive(children!);
                                const open = openMenus[item.label] ?? active;

                                return (
                                    <div key={item.label}>
                                        <button
                                            onClick={() =>
                                                setOpenMenus((s) => ({ ...s, [item.label]: !open }))
                                            }
                                            className={`${LINK_BASE} w-full ${
                                                active
                                                    ? 'text-white'
                                                    : 'text-slate-300 hover:bg-slate-800 hover:text-white'
                                            }`}
                                        >
                                            {item.icon && <span aria-hidden>{item.icon}</span>}
                                            {t(item.label)}
                                            <span
                                                // Fermé, le chevron pointe vers l'intérieur du
                                                // texte : il se retourne donc en arabe.
                                                className={`ms-auto text-xs transition-transform ${
                                                    open ? 'rotate-90' : 'rtl:rotate-180'
                                                }`}
                                                aria-hidden
                                            >
                                                ›
                                            </span>
                                        </button>
                                        {open && (
                                            <div className="mt-1 space-y-1 border-s border-slate-800 ps-3">
                                                {children!.map((c) => (
                                                    <Link
                                                        key={c.to}
                                                        to={c.to}
                                                        className={`block rounded-md px-3 py-1.5 text-sm transition ${
                                                            leafActive(c)
                                                                ? 'bg-emerald-600 text-white'
                                                                : 'text-slate-400 hover:bg-slate-800 hover:text-white'
                                                        }`}
                                                    >
                                                        {t(c.label)}
                                                    </Link>
                                                ))}
                                            </div>
                                        )}
                                    </div>
                                );
                            })}
                        </div>
                    </div>
                );
            })}
        </nav>
    );

    const pied = (
        <div className="flex items-center justify-between gap-2 border-t border-slate-800 px-5 py-4 text-xs text-slate-400">
            <span>{t('ERP marocain multi-utilisateurs')}</span>
            <SelecteurLangue sombre />
        </div>
    );

    return (
        <div className="flex min-h-screen bg-slate-100">
            {large ? (
                /*
                 * Au bureau, collante et haute d'un écran, son menu défilant en
                 * dedans : dans le flux sans hauteur, elle s'allongeait avec le
                 * menu (près de 950 px) et imposait cette hauteur à TOUTE page —
                 * sur un portable de 800 px, l'espace tiers, taillé pour tenir
                 * dans l'écran avec ses deux colonnes défilantes, glissait alors
                 * d'un bloc sous l'en-tête. `shrink-0` la protège de
                 * l'écrasement : en flex, `w-64` seul se laisse comprimer.
                 */
                <aside className="sticky inset-y-0 start-0 z-40 flex h-screen w-64 shrink-0 flex-col bg-slate-900 text-slate-200">
                    <div className="flex items-center justify-between gap-2 border-b border-slate-800 px-5 py-4">{marque}</div>
                    {menu}
                    {pied}
                </aside>
            ) : (
                /*
                 * Sous 1024 px, une colonne de 256 px laisserait 130 px à la page
                 * sur un téléphone : le menu devient un TIROIR, un <dialog>
                 * modal (guide « navigation-drawer ») — page inerte, Échap, voile
                 * et geste retour qui ferment, focus rendu au bouton ☰. Pas le
                 * thème `sombre` de la Surcouche : son voile presque opaque est
                 * celui de la caisse ; ici la page doit rester visible derrière,
                 * c'est ce qui dit qu'un toucher à côté la retrouve. Le fond
                 * ardoise est donc posé sur le contenu, qui remplit le tiroir.
                 */
                menuMobile && (
                    <Surcouche
                        forme="tiroir"
                        largeur="max-w-64"
                        onFermer={() => setMenuMobile(false)}
                        etiquettePar={idNomTiroir}
                    >
                        <div
                            ref={glisser}
                            id={idTiroir}
                            className="flex h-full flex-col bg-slate-900 text-slate-200 scheme-dark"
                        >
                            {/* Le nom du tiroir pour les lecteurs d'écran : un
                                élément `hidden` désigné par aria-labelledby est
                                lu quand même, sans ajouter de titre à la page. */}
                            <span id={idNomTiroir} hidden>
                                {t('Menu')}
                            </span>
                            <div className="flex items-center justify-between gap-2 border-b border-slate-800 px-5 py-4">
                                {marque}
                                <button
                                    type="button"
                                    data-autofocus
                                    onClick={() => setMenuMobile(false)}
                                    className="-me-2 rounded-md p-2 text-slate-400 hover:text-white"
                                    aria-label={t('Fermer')}
                                >
                                    ✕
                                </button>
                            </div>
                            {menu}
                            {pied}
                        </div>
                    </Surcouche>
                )
            )}

            {/* `min-w-0` : sans lui, un tableau large pousse cette colonne
                au-delà de l'écran et c'est la PAGE entière qui défile. */}
            <div className="flex min-w-0 flex-1 flex-col">
                <header className="flex items-center justify-between gap-3 border-b border-slate-200 bg-white px-4 py-3 sm:px-6">
                    <button
                        type="button"
                        onClick={() => setMenuMobile(true)}
                        className="-ms-1 rounded-md p-2 text-slate-600 transition hover:bg-slate-100 lg:hidden"
                        aria-label={t('Ouvrir le menu')}
                        aria-expanded={menuMobile}
                        aria-controls={idTiroir}
                    >
                        <span className="block h-0.5 w-5 bg-current" />
                        <span className="mt-1 block h-0.5 w-5 bg-current" />
                        <span className="mt-1 block h-0.5 w-5 bg-current" />
                    </button>

                    <div className="min-w-0 flex-1 truncate text-sm text-slate-500">
                        {/* La formule complète ne tient pas sur un téléphone :
                            le nom seul suffit, il est cliquable de toute façon. */}
                        <span className="hidden sm:inline">{t('Connecté en tant que')} </span>
                        <NavLink to="/profil" className="font-medium text-slate-800 hover:text-emerald-600 hover:underline">
                            {user?.name}
                        </NavLink>
                        {user?.role && (
                            <span className="ms-2 hidden rounded bg-emerald-100 px-1.5 py-0.5 text-xs text-emerald-700 sm:inline">
                                {t(user.role)}
                            </span>
                        )}
                    </div>

                    <button
                        onClick={handleLogout}
                        className="shrink-0 rounded-md border border-slate-300 px-3 py-1.5 text-sm text-slate-600 transition hover:bg-slate-50"
                    >
                        <span className="hidden sm:inline">{t('Se déconnecter')}</span>
                        <span className="sm:hidden" aria-label={t('Se déconnecter')}>⏻</span>
                    </button>
                </header>
                <main className="min-w-0 flex-1 p-4 sm:p-6">
                    <Outlet />
                </main>
            </div>
        </div>
    );
}
