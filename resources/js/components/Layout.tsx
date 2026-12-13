import { Fragment, useCallback, useEffect, useId, useRef, useState, type MouseEvent, type ReactNode } from 'react';
import { Link, Outlet, useLocation, useNavigate } from 'react-router-dom';
import { useAuth } from '@/lib/auth';
import { useLangue, useT } from '@/lib/langue';
import FilAriane, { useMaillons } from '@/components/FilAriane';
import Icone from '@/components/Icones';
import MenuDeroulant, { type ElementMenu } from '@/components/MenuDeroulant';
import RechercheGlobale from '@/components/RechercheGlobale';
import SelecteurLangue from '@/components/SelecteurLangue';
import Surcouche, { dialogueOuvert } from '@/components/Surcouche';
import { MEDIA_LG, useMediaQuery } from '@/lib/useMediaQuery';
import { NOM_APPLICATION } from '@/lib/marque';
import { PARAMETRES_PERIODE } from '@/pages/compta/rapports/periode';
import {
    filtrerGroupes,
    GROUPES,
    PIED,
    positionCourante,
    TOUS_LES_GROUPES,
    useVisibilite,
    type EntreeMenu,
    type GroupeMenu,
    type NoeudMenu,
    type Position,
} from '@/lib/navigation';

/*
 * LES COULEURS DE LA BARRE, celles de la maquette validée. Écrites en entier
 * dans chaque classe (Tailwind ne voit que les classes littérales) ; rappel
 * des contrastes sur le fond #0E1A26 : texte #C6D0DB ≈ 11:1, titres de
 * groupe #7F93A8 ≈ 6:1, filet #10B981 ≈ 7:1 (au-delà des 3:1 d'un repère
 * non textuel).
 */
// `pointer-coarse:min-h-11!` (44 px au doigt) est marqué important : le plancher
// tactile de app.css (40 px sur tout <button>) est hors couche, et l'emporte
// sinon sur n'importe quelle classe utilitaire.
const ENTREE =
    'relative flex min-h-10 w-full items-center gap-3 rounded-md px-3 py-2 text-start text-sm transition-colors pointer-coarse:min-h-11! focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-[#10B981]';
const ENTREE_REPOS = 'text-[#C6D0DB] hover:bg-[#18293A] hover:text-white';
/**
 * L'entrée courante : fond, texte blanc ET un filet de 3 px sur le bord de
 * DÉBUT (à droite en arabe, par `start-0`) — la couleur seule ne suffit pas à
 * la désigner (WCAG 1.4.1). En couleurs forcées, le fond disparaît : le filet
 * est alors redessiné dans la couleur du texte du système.
 */
const ENTREE_COURANTE =
    'bg-[#0B3D33] font-medium text-white before:absolute before:inset-y-1.5 before:start-0 before:w-0.75 before:rounded-full before:bg-[#10B981] before:forced-color-adjust-none forced-colors:before:bg-[CanvasText]';

/**
 * Le raccourci de la recherche, celui de LA plateforme : ⌘ K sur Mac, Ctrl K
 * ailleurs — jamais les deux. Sur Mac, Ctrl K est un raccourci d'édition des
 * champs texte (effacer jusqu'à la fin de la ligne) : l'intercepter casserait
 * la saisie partout. Ailleurs, Meta est la touche Windows, laissée au système.
 */
const MAC = typeof navigator !== 'undefined' && /Mac|iPhone|iPad/.test(navigator.platform);
const RACCOURCI = MAC ? '⌘ K' : 'Ctrl K';
const RACCOURCI_ARIA = MAC ? 'Meta+K' : 'Control+K';

/** Initiales d'une personne, pour la pastille de la barre du haut. */
function initiales(nom: string | undefined): string {
    const mots = (nom ?? '').trim().split(/\s+/).filter(Boolean);

    return (
        mots
            .slice(0, 2)
            .map((m) => m.charAt(0).toUpperCase())
            .join('') || '?'
    );
}

/**
 * aria-current d'une entrée feuille du menu, selon la position courante.
 * Comparée par son ADRESSE, pas par identité d'objet : le menu affiché est une
 * copie filtrée par les droits (filtrerGroupes), la position est lue sur
 * l'original.
 */
function marque(position: Position | null, entree: EntreeMenu): 'page' | 'true' | undefined {
    if (position?.entree?.to !== entree.to) return undefined;

    return position.nature === 'page' ? 'page' : 'true';
}

/**
 * Le menu, identique dans la barre latérale (bureau) et dans le tiroir
 * (téléphone) : mêmes groupes, mêmes droits, même entrée courante.
 *
 * Navigation de site (guide « navbar ») : des LIENS dans l'ordre de
 * tabulation, pas un menu ARIA à flèches. Les sous-menus sont des
 * « disclosures » : un vrai <button type="button"> avec aria-expanded et
 * aria-controls, suivi de sa liste — ouverts d'office quand une de leurs
 * pages est affichée, et que l'utilisateur peut refermer.
 */
/**
 * Les enfants d'un sous-menu, regroupés par FAMILLE consécutive
 * (« Saisie », « États », « Exercice » sous Comptabilité). Sans famille, un
 * seul groupe sans titre : les autres sous-menus restent une liste simple.
 */
function familles(enfants: EntreeMenu[]): { famille: string | null; enfants: EntreeMenu[] }[] {
    const groupes: { famille: string | null; enfants: EntreeMenu[] }[] = [];
    for (const e of enfants) {
        const famille = e.famille ?? null;
        const dernier = groupes[groupes.length - 1];
        if (dernier && dernier.famille === famille) dernier.enfants.push(e);
        else groupes.push({ famille, enfants: [e] });
    }

    return groupes;
}

function MenuPrincipal({
    groupes,
    pied,
    position,
    ouverts,
    basculer,
    onClick,
}: {
    groupes: GroupeMenu[];
    pied: GroupeMenu[];
    position: Position | null;
    ouverts: Record<string, boolean>;
    basculer: (cle: string, ouvert: boolean) => void;
    onClick?: (e: MouseEvent<HTMLElement>) => void;
}) {
    const t = useT();
    const { dir } = useLangue();
    const base = useId();
    const location = useLocation();

    /**
     * D'un état comptable à l'autre, la période choisie suit (du, au,
     * comparaison), comme par la barre de pages de /compta : deux chemins
     * vers la même page donnent le même résultat.
     */
    const adresse = (to: string) => {
        if (location.pathname !== '/compta' || !to.startsWith('/compta?')) return to;
        const courant = new URLSearchParams(location.search);
        const cible = new URLSearchParams(to.slice('/compta?'.length));
        for (const nom of PARAMETRES_PERIODE) {
            const v = courant.get(nom);
            if (v) cible.set(nom, v);
        }

        return `/compta?${cible.toString()}`;
    };

    const feuille = (m: EntreeMenu, enfant = false) => {
        if (m.soon) {
            // Non cliquable : ce n'est pas un lien, juste une annonce.
            return (
                <li key={m.label}>
                    <span className={`${ENTREE} cursor-default text-[#7F93A8]`}>
                        {m.icone && <Icone nom={m.icone} />}
                        <span className="min-w-0 flex-1 truncate">{t(m.label)}</span>
                        <span className="rounded bg-white/10 px-1.5 py-0.5 text-[0.6875rem] text-[#9FB0C2]">{t('bientôt')}</span>
                    </span>
                </li>
            );
        }
        const courant = marque(position, m);

        return (
            <li key={m.to}>
                <Link
                    to={adresse(m.to)}
                    aria-current={courant}
                    className={`${ENTREE} ${enfant ? 'min-h-9 py-1.5' : ''} ${courant ? ENTREE_COURANTE : ENTREE_REPOS}`}
                >
                    {m.icone && <Icone nom={m.icone} />}
                    <span className="min-w-0 flex-1 truncate">{t(m.label)}</span>
                </Link>
            </li>
        );
    };

    const noeud = (item: NoeudMenu) => {
        if (!item.children) return feuille(item as EntreeMenu);

        // Par le libellé, pour la même raison que marque().
        const contientCourant = position?.parent?.label === item.label;
        const ouvert = ouverts[item.label] ?? contientCourant;
        // Quand aucune entrée visible ne porte la page — sous-menu replié, ou
        // page sans entrée à elle (une fiche de vente : l'adresse ne dit pas
        // si c'est un devis ou une facture) —, c'est le bouton du sous-menu
        // qui porte la marque entière, filet compris : sans quoi seul le
        // blanc du texte (≈ 1.6:1 avec le reste du menu) dirait où l'on est.
        const marqueParent = contientCourant && (!ouvert || !position?.entree);
        const idListe = `${base}-${item.label}`;

        return (
            <li key={item.label}>
                <button
                    type="button"
                    aria-expanded={ouvert}
                    aria-controls={idListe}
                    aria-current={marqueParent ? 'true' : undefined}
                    onClick={() => basculer(item.label, !ouvert)}
                    className={`${ENTREE} ${
                        marqueParent ? ENTREE_COURANTE : contientCourant ? 'text-white hover:bg-[#18293A]' : ENTREE_REPOS
                    }`}
                >
                    {item.icone && <Icone nom={item.icone} />}
                    <span className="min-w-0 flex-1 truncate">{t(item.label)}</span>
                    {/* Fermé, le chevron montre la suite de la ligne (la gauche en
                        arabe : l'icône se retourne d'elle-même) ; ouvert, il
                        pointe vers le bas — un quart de tour dans le sens qui y
                        mène, donc l'inverse en arabe. */}
                    <Icone
                        nom="chevron-fin"
                        className={`size-4 text-[#7F93A8] transition-transform motion-reduce:transition-none ${
                            ouvert ? (dir === 'rtl' ? '-rotate-90' : 'rotate-90') : ''
                        }`}
                    />
                </button>
                <ul id={idListe} hidden={!ouvert} className="ms-5 mt-0.5 space-y-0.5 border-s border-white/10 ps-2">
                    {familles(item.children).map(({ famille, enfants }, i) =>
                        famille === null ? (
                            <Fragment key={`sans-famille-${i}`}>{enfants.map((c) => feuille(c, true))}</Fragment>
                        ) : (
                            // Une famille titrée (« Saisie », « États ») : sa liste porte son nom.
                            <li key={famille} className={i > 0 ? 'pt-2' : ''}>
                                <p id={`${idListe}-${i}`} className="px-3 pb-0.5 text-[0.6875rem] font-semibold text-[#7F93A8]">
                                    {t(famille)}
                                </p>
                                <ul aria-labelledby={`${idListe}-${i}`} className="space-y-0.5">
                                    {enfants.map((c) => feuille(c, true))}
                                </ul>
                            </li>
                        ),
                    )}
                </ul>
            </li>
        );
    };

    const groupe = (g: GroupeMenu, i: number) => {
        const idTitre = `${base}-groupe-${i}`;

        return (
            <div key={g.titre ?? `groupe-${i}`} className={g.titre ? 'pt-4' : ''}>
                {g.titre && (
                    <p
                        id={idTitre}
                        // Majuscules espacées en français ; l'arabe n'a pas de
                        // capitales, et l'espacement y briserait la liaison des lettres.
                        className={`px-3 pb-1.5 text-[0.71875rem] font-semibold text-[#7F93A8] ${
                            dir === 'rtl' ? '' : 'uppercase tracking-[0.08em]'
                        }`}
                    >
                        {t(g.titre)}
                    </p>
                )}
                <ul aria-labelledby={g.titre ? idTitre : undefined} className="space-y-0.5">
                    {g.items.map(noeud)}
                </ul>
            </div>
        );
    };

    return (
        <nav aria-label={t('Menu principal')} onClick={onClick} className="flex min-h-0 flex-1 flex-col">
            <div className="min-h-0 flex-1 overflow-y-auto px-3 pb-4">{groupes.map(groupe)}</div>
            {pied.length > 0 && <div className="border-t border-white/10 px-3 py-2">{pied.map(groupe)}</div>}
        </nav>
    );
}

export default function Layout() {
    const { user, tenant, logout, can } = useAuth();
    const t = useT();
    const navigate = useNavigate();
    const location = useLocation();
    const visible = useVisibilite();
    const maillons = useMaillons();
    const [ouverts, setOuverts] = useState<Record<string, boolean>>({});
    const [menuMobile, setMenuMobile] = useState(false);
    const [recherche, setRecherche] = useState(false);
    // Logo qui n'a pas chargé (lien signé périmé, fichier absent) : retenu par
    // adresse, la pastille reprend sa place jusqu'au prochain lien.
    const [logoEnEchec, setLogoEnEchec] = useState<string | null>(null);
    const logo = tenant?.logo_url && tenant.logo_url !== logoEnEchec ? tenant.logo_url : null;
    const large = useMediaQuery(MEDIA_LG);
    const base = useId();
    const idTiroir = `${base}-tiroir`;
    const idNomTiroir = `${base}-tiroir-nom`;
    const idLangue = `${base}-langue`;
    const boutonMenu = useRef<HTMLButtonElement>(null);
    const boutonRecherche = useRef<HTMLButtonElement>(null);

    const groupes = filtrerGroupes(GROUPES, visible);
    const pied = filtrerGroupes([PIED], visible);
    const position = positionCourante(TOUS_LES_GROUPES, location.pathname, location.search);
    // Sur téléphone, le titre de l'en-tête. Sur une fiche, une création, une
    // modification, le dernier maillon seul (« Fiche ») ne dit pas de quoi :
    // il est précédé de son entrée (« Tiers · Fiche », « Ventes · Création »).
    const dernier = maillons[maillons.length - 1];
    const avantDernier = maillons[maillons.length - 2];
    const titrePage = !dernier
        ? NOM_APPLICATION
        : position?.nature === 'section' && avantDernier
          ? `${t(avantDernier.label)} · ${t(dernier.label)}`
          : t(dernier.label);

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

    // Le titre de l'onglet suit la page (une application d'une seule page ne
    // change pas de document : sans ceci, dix onglets ouverts portaient le
    // même nom, et un lecteur d'écran n'annonçait rien en changeant d'écran).
    // Rendu à la sortie de l'application (déconnexion, caisse plein écran).
    useEffect(() => {
        const avant = document.title;

        return () => {
            document.title = avant;
        };
    }, []);
    // Les deux derniers maillons, du plus précis au plus large : « Fiche ·
    // Tiers », « Équipe · Réglages » — « Fiche » seul ne dirait pas de quoi.
    // Hors des fiches, seulement des pages (pas « Balance · Comptabilité »,
    // un sous-menu) ; sur une fiche, le maillon d'avant même s'il n'est pas
    // une page : « Fiche · Ventes », Ventes étant le sous-menu des pièces.
    const titreDocument = (position?.nature === 'section' ? maillons : maillons.filter((m) => m.to))
        .slice(-2)
        .reverse()
        .map((m) => t(m.label))
        .join(' · ');
    useEffect(() => {
        document.title = titreDocument ? `${titreDocument} — ${NOM_APPLICATION}` : NOM_APPLICATION;
    }, [titreDocument]);

    // Ctrl K (⌘ K sur Mac, et seulement lui : voir MAC) ouvre la recherche, d'où qu'on soit dans l'ERP.
    // Écouté sur `window` : ignoré quand une autre fenêtre est ouverte (les
    // touches frappées dedans remontent jusqu'ici). La caisse est hors de
    // cette coquille : sa douchette et ses champs ne le voient jamais.
    // `code` en plus de `key` : sur un clavier arabe, la touche K donne « ن ».
    useEffect(() => {
        const surTouche = (e: KeyboardEvent) => {
            const k = e.key.toLowerCase() === 'k' || e.code === 'KeyK';
            const modificateur = MAC ? e.metaKey && !e.ctrlKey : e.ctrlKey && !e.metaKey;
            if (!k || !modificateur || e.altKey || e.shiftKey || e.isComposing) return;
            if (e.defaultPrevented || dialogueOuvert()) return;
            // Sans quoi le navigateur place le curseur dans sa propre barre de recherche.
            e.preventDefault();
            setRecherche(true);
        };
        window.addEventListener('keydown', surTouche);

        return () => window.removeEventListener('keydown', surTouche);
    }, []);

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

    const handleLogout = async () => {
        await logout();
        navigate('/login');
    };

    // Ouverte depuis le tiroir, la recherche le remplace : deux fenêtres
    // modales empilées sur un téléphone, c'est une de trop. Le tiroir se
    // ferme (focus rendu au ☰) PUIS la recherche s'ouvre dans le même rendu —
    // c'est donc au ☰ qu'elle rendra le focus.
    const ouvrirRecherche = () => {
        setMenuMobile(false);
        setRecherche(true);
    };

    // Le bouton « Créer » : seulement ce que les droits permettent, vers les
    // écrans de création existants. La dépense s'ouvre sur la trésorerie, qui
    // lit `?nouvelle=depense` et ouvre son propre panneau de saisie.
    const creations: ElementMenu[] = [
        ...(can('ventes', 'write')
            ? [
                  { genre: 'lien', cle: 'facture', libelle: t('Nouvelle facture'), vers: '/ventes/nouveau?type=facture' } as const,
                  { genre: 'lien', cle: 'devis', libelle: t('Nouveau devis'), vers: '/ventes/nouveau?type=devis' } as const,
              ]
            : []),
        ...(can('compta', 'write')
            ? [{ genre: 'lien', cle: 'depense', libelle: t('Nouvelle dépense'), vers: '/tresorerie?nouvelle=depense' } as const]
            : []),
        { genre: 'separateur', cle: 'sep' },
        ...(can('tiers', 'write') ? [{ genre: 'lien', cle: 'tiers', libelle: t('Nouveau tiers'), vers: '/tiers/nouveau' } as const] : []),
        ...(can('catalogue', 'write')
            ? [{ genre: 'lien', cle: 'produit', libelle: t('Nouveau produit'), vers: '/catalogue/nouveau' } as const]
            : []),
    ];

    const boutonRechercher = (
        <button
            ref={boutonRecherche}
            type="button"
            onClick={ouvrirRecherche}
            aria-keyshortcuts={RACCOURCI_ARIA}
            className="flex min-h-10 w-full items-center gap-2.5 rounded-md border border-white/10 bg-white/5 px-3 text-start text-sm text-[#9FB0C2] transition-colors hover:bg-[#18293A] hover:text-white focus-visible:outline-2 focus-visible:outline-[#10B981] pointer-coarse:min-h-11!"
        >
            <Icone nom="recherche" />
            <span className="min-w-0 flex-1 truncate">{t('Rechercher, aller à…')}</span>
            {/* Sans clavier physique (téléphone, tablette), le raccourci ne dit rien. */}
            <kbd aria-hidden="true" className="rounded border border-white/15 px-1.5 py-0.5 font-sans text-[0.6875rem] text-[#7F93A8] pointer-coarse:hidden">
                {RACCOURCI}
            </kbd>
        </button>
    );

    // La tête de la barre : logo de l'entreprise (à défaut la pastille), nom
    // de l'application, société. Le logo est décoratif (alt vide) : le nom de
    // la société est écrit juste à côté. Posé sur un fond blanc, car un logo
    // à l'encre sombre disparaîtrait sur la barre.
    const tete = (fermer?: ReactNode) => (
        <div className="flex items-center gap-3 px-4 pb-3 pt-4">
            {logo ? (
                <span className="flex h-8 max-w-24 shrink-0 items-center rounded-lg bg-white px-1.5 py-1">
                    <img src={logo} alt="" width={80} height={24} decoding="async" onError={() => setLogoEnEchec(logo)} className="h-full w-auto max-w-full object-contain" />
                </span>
            ) : (
                <span aria-hidden="true" className="grid size-8 shrink-0 place-items-center rounded-lg bg-[#059669] text-sm font-bold text-white">
                    {NOM_APPLICATION.charAt(0).toUpperCase()}
                </span>
            )}
            <div className="min-w-0 flex-1">
                <p className="truncate text-[0.9375rem] font-semibold text-white">{NOM_APPLICATION}</p>
                <p className="truncate text-xs text-[#9FB0C2]">{tenant?.name}</p>
            </div>
            {fermer}
        </div>
    );

    const barre = (fermer?: ReactNode, onClick?: (e: MouseEvent<HTMLElement>) => void) => (
        <>
            {tete(fermer)}
            <div className="px-3 pb-2">{boutonRechercher}</div>
            <MenuPrincipal
                groupes={groupes}
                pied={pied}
                position={position}
                ouverts={ouverts}
                basculer={(cle, ouvert) => setOuverts((s) => ({ ...s, [cle]: ouvert }))}
                onClick={onClick}
            />
            <div className="flex items-center justify-between gap-2 border-t border-white/10 px-4 py-3 text-xs text-[#7F93A8]">
                <span id={idLangue}>{t('Langue')}</span>
                <SelecteurLangue sombre complet etiquettePar={idLangue} />
            </div>
        </>
    );

    return (
        <div className="flex min-h-screen bg-slate-100">
            {/* Lien d'évitement : au clavier, sauter la trentaine d'entrées du menu. */}
            <a
                href="#contenu"
                onClick={(e) => {
                    e.preventDefault();
                    document.getElementById('contenu')?.focus();
                }}
                className="sr-only rounded-md bg-white px-3 py-2 text-sm font-medium text-emerald-800 shadow focus:not-sr-only focus:fixed focus:start-2 focus:top-2 focus:z-50"
            >
                {t('Aller au contenu')}
            </a>

            {large ? (
                /*
                 * Au bureau, collante et haute d'un écran, son menu défilant en
                 * dedans : dans le flux sans hauteur, elle s'allongeait avec le
                 * menu et imposait cette hauteur à TOUTE page — sur un portable
                 * de 800 px, l'espace tiers, taillé pour tenir dans l'écran avec
                 * ses deux colonnes défilantes, glissait alors d'un bloc sous
                 * l'en-tête. `shrink-0` la protège de l'écrasement : en flex, la
                 * largeur seule se laisse comprimer.
                 */
                <aside className="sticky inset-y-0 start-0 z-40 flex h-dvh w-66 shrink-0 flex-col bg-[#0E1A26] text-[#C6D0DB] scheme-dark">
                    {barre()}
                </aside>
            ) : (
                /*
                 * Sous 1024 px, une colonne de 264 px laisserait 110 px à la page
                 * sur un téléphone : le menu devient un TIROIR, un <dialog>
                 * modal (guide « navigation-drawer ») — page inerte, Échap, voile
                 * et geste retour qui ferment, focus rendu au bouton ☰. Pas le
                 * thème `sombre` de la Surcouche : son voile presque opaque est
                 * celui de la caisse ; ici la page doit rester visible derrière,
                 * c'est ce qui dit qu'un toucher à côté la retrouve. Le fond
                 * sombre est donc posé sur le contenu, qui remplit le tiroir.
                 */
                menuMobile && (
                    <Surcouche forme="tiroir" largeur="max-w-72" onFermer={() => setMenuMobile(false)} etiquettePar={idNomTiroir}>
                        <div ref={glisser} id={idTiroir} className="flex h-full flex-col bg-[#0E1A26] text-[#C6D0DB] scheme-dark">
                            {/* Le nom du tiroir pour les lecteurs d'écran : un
                                élément `hidden` désigné par aria-labelledby est
                                lu quand même, sans ajouter de titre à la page. */}
                            <span id={idNomTiroir} hidden>
                                {t('Menu')}
                            </span>
                            {barre(
                                <button
                                    type="button"
                                    data-autofocus
                                    onClick={() => setMenuMobile(false)}
                                    className="-me-2 grid size-10 shrink-0 place-items-center rounded-md text-[#9FB0C2] hover:bg-[#18293A] hover:text-white focus-visible:outline-2 focus-visible:outline-[#10B981] pointer-coarse:size-11"
                                    aria-label={t('Fermer')}
                                >
                                    <Icone nom="fermer" className="size-5" />
                                </button>,
                                fermerSurLien,
                            )}
                        </div>
                    </Surcouche>
                )
            )}

            {recherche && (
                <RechercheGlobale
                    onFermer={() => setRecherche(false)}
                    // Ouverte au clavier, le focus revient où l'on était ; sinon
                    // (bouton du tiroir, disparu entre-temps), au bouton qui
                    // représente la recherche à cette taille d'écran.
                    retourFocus={() => (large ? boutonRecherche.current : boutonMenu.current)}
                />
            )}

            {/* `min-w-0` : sans lui, un tableau large pousse cette colonne
                au-delà de l'écran et c'est la PAGE entière qui défile. */}
            <div className="flex min-w-0 flex-1 flex-col">
                <header className="flex min-h-14 items-center gap-2 border-b border-slate-200 bg-white px-3 py-2 sm:gap-3 sm:px-6">
                    {large ? (
                        <div className="min-w-0 flex-1">
                            <FilAriane maillons={maillons} />
                        </div>
                    ) : (
                        <>
                            <button
                                ref={boutonMenu}
                                type="button"
                                onClick={() => setMenuMobile(true)}
                                className="-ms-1 grid size-10 shrink-0 place-items-center rounded-md text-slate-700 transition hover:bg-slate-100 pointer-coarse:size-11"
                                aria-label={t('Ouvrir le menu')}
                                aria-expanded={menuMobile}
                                aria-controls={idTiroir}
                            >
                                <Icone nom="menu" className="size-5" />
                            </button>
                            {/* Le titre de la page, pas un <h1> : la page a le sien. */}
                            <p className="min-w-0 flex-1 truncate text-base font-semibold text-slate-900">{titrePage}</p>
                        </>
                    )}

                    <MenuDeroulant
                        libelle={
                            <>
                                <Icone nom="plus" />
                                <span className="hidden sm:inline">{t('Créer')}</span>
                            </>
                        }
                        etiquette={t('Créer')}
                        elements={creations}
                        // emerald-700 et non 600 : blanc sur emerald-600 n'atteint que 3.7:1,
                        // sous les 4.5:1 d'un libellé de 14 px ; sur 700, ≈ 5.5:1.
                        classeBouton="rounded-md bg-emerald-700 px-2.5 py-2 text-sm font-medium text-white transition hover:bg-emerald-800 pointer-coarse:min-h-11! pointer-coarse:min-w-11 justify-center sm:px-3"
                    />

                    <Link
                        to="/profil"
                        aria-current={location.pathname === '/profil' ? 'page' : undefined}
                        className="flex min-h-10 shrink-0 items-center justify-center gap-2 rounded-md px-1 text-sm text-slate-700 transition hover:bg-slate-100 pointer-coarse:min-h-11! pointer-coarse:min-w-11 md:pe-2"
                    >
                        <span aria-hidden="true" className="grid size-8 place-items-center rounded-full bg-emerald-100 text-xs font-semibold text-emerald-800">
                            {initiales(user?.name)}
                        </span>
                        {/* Sur téléphone, le nom n'a pas la place : il reste le nom
                            accessible du lien, lu mais non affiché. */}
                        <span className="sr-only md:not-sr-only md:flex md:max-w-44 md:flex-col md:leading-tight">
                            <span className="truncate font-medium text-slate-800">{user?.name}</span>
                            {user?.role && <span className="truncate text-xs text-slate-500">{t(user.role)}</span>}
                        </span>
                    </Link>

                    <button
                        type="button"
                        onClick={handleLogout}
                        className="flex min-h-10 shrink-0 items-center gap-2 rounded-md border border-slate-300 px-2.5 text-sm text-slate-600 transition hover:bg-slate-50 pointer-coarse:min-h-11! pointer-coarse:min-w-11 justify-center sm:px-3"
                    >
                        <Icone nom="deconnexion" />
                        <span className="sr-only lg:not-sr-only">{t('Se déconnecter')}</span>
                    </button>
                </header>
                <main id="contenu" tabIndex={-1} className="min-w-0 flex-1 p-4 focus:outline-none sm:p-6">
                    <Outlet />
                </main>
            </div>
        </div>
    );
}
