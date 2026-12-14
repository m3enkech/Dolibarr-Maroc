import { useId, type MouseEvent, type ReactNode } from 'react';
import { Link, resolvePath, useLocation, useNavigate, type To } from 'react-router-dom';
import MenuDeroulant from '@/components/MenuDeroulant';

/**
 * Une section d'une page : un LIEN quand elle a son adresse (`vers` :
 * `?type=facture`, `?section=balance`…), sinon un bouton qui change une vue
 * tenue dans l'état du composant (`onChoisir`).
 */
export interface OngletPage {
    cle: string;
    /** Déjà traduit par l'appelant (la compta, les achats, les effets restent en français). */
    libelle: string;
    vers?: To;
    /** Petit nombre à côté du libellé (« Factures 12 »). */
    compte?: ReactNode;
}

export interface FamilleOnglets {
    titre: string;
    onglets: OngletPage[];
}

/**
 * La barre de sections d'une page — Ventes (Devis / Commandes / … / Avoirs),
 * Achats, Stock, CRM, Comptabilité, Trésorerie, Réglages, fiche tiers, portail.
 *
 * Elle remplace des rangées `overflow-x-auto` qui, à 375 px, coupaient le
 * dernier libellé (« Factur… ») et traînaient une barre de défilement grise.
 *
 * CE N'EST PAS UN JEU D'ONGLETS ARIA. Le guide « tabs » le réserve aux
 * panneaux qui ne changent pas d'adresse, et l'interdit pour la navigation
 * entre pages ; le guide « navbar » veut, pour la navigation, de vrais liens
 * dans un <nav> nommé, `aria-current="page"` sur la page affichée, et un
 * repère qui ne soit pas la seule couleur. D'où :
 *
 * - AU BUREAU (≥ 40 rem), une rangée de pastilles qui SE REPLIE sur une
 *   deuxième ligne plutôt que de défiler. La page active porte un fond ET un
 *   trait sous le libellé, tracé par la BORDURE d'un pseudo-élément : en
 *   couleurs forcées, fonds et ombres disparaissent, la bordure reste.
 *   Avec `menusAuBureau` (la compta : quinze pages en trois familles), une
 *   seule ligne de trois menus « Saisie ▾ · États ▾ · Exercice ▾ » et le nom
 *   de la page en cours, au lieu de trois lignes de pastilles.
 *
 * - SUR TÉLÉPHONE (< 40 rem), une LISTE DÉROULANTE NATIVE étiquetée, en
 *   <optgroup> quand il y a des familles. Choisie plutôt qu'un bouton
 *   « Section ▾ » ouvrant un menu maison : le sélecteur du système s'ouvre en
 *   plein écran avec des lignes déjà à la taille du doigt, ne sort jamais de
 *   l'écran (rien à positionner, ni en arabe), se lit d'un trait par les
 *   lecteurs d'écran (« Section, Factures, liste déroulante »), et la
 *   comptabilité l'utilisait déjà. Ce qu'on y perd — « ouvrir dans un nouvel
 *   onglet » sur une section — ne se fait guère au pouce ; au bureau, les
 *   liens restent des liens.
 *
 * `garde` : une question posée AVANT de quitter la section (Ventes : un
 * message WhatsApp retouché serait perdu). Le lien garde son adresse — clic
 * du milieu et Ctrl+clic ouvrent un onglet sans rien demander, puisque rien
 * n'est quitté.
 *
 * `replier={false}` : deux ou trois choix courts (« Clients / Fournisseurs »)
 * qui tiennent sur un téléphone — une liste déroulante y cacherait l'autre
 * choix pour rien ; les pastilles se replient, voilà tout.
 */
/** Valeur de la liste déroulante quand l'adresse va plus loin que la section. */
const SOUS_PAGE = '__sous-page';

export default function OngletsPage({
    etiquette,
    onglets,
    familles,
    actif,
    onChoisir,
    garde,
    libelleListe,
    menusAuBureau = false,
    replier = true,
    className = '',
}: {
    /** Nom du <nav> (« Types de pièces de vente »). */
    etiquette: string;
    onglets?: OngletPage[];
    familles?: FamilleOnglets[];
    actif: string;
    onChoisir?: (cle: string) => void;
    garde?: () => boolean | Promise<boolean>;
    /** Étiquette visible de la liste déroulante (« Section », « Page »). */
    libelleListe: string;
    menusAuBureau?: boolean;
    replier?: boolean;
    className?: string;
}) {
    const id = useId();
    const navigate = useNavigate();
    const groupes: FamilleOnglets[] = familles ?? [{ titre: '', onglets: onglets ?? [] }];
    const tous = groupes.flatMap((g) => g.onglets);
    const courant = tous.find((o) => o.cle === actif);
    const location = useLocation();

    // La section est bien la bonne, mais l'adresse va plus loin : une pièce
    // ouverte du portail (`/portail/g/commandes/12`), une opération ouverte de
    // la trésorerie (`?vue=…&operation=…`). Choisir la section ramène alors à
    // sa liste — au bureau la pastille est un lien qui le fait déjà ; sur
    // téléphone, la liste déroulante doit pouvoir le faire aussi.
    // « Plus loin » seulement : le chemin de la section en est le début, ses
    // paramètres y sont tous, et il y a quelque chose en plus. Une adresse
    // simplement implicite (`/ventes` pour `?type=devis`) n'en est pas une.
    const ailleurs = (() => {
        if (courant?.vers === undefined) return false;
        const cible = resolvePath(courant.vers, location.pathname);
        const chemin = (c: string) => c.replace(/\/+$/, '');
        const ici = chemin(location.pathname);
        const la = chemin(cible.pathname);
        if (ici !== la && !ici.startsWith(`${la}/`)) return false;
        const voulus = new URLSearchParams(cible.search);
        const presents = new URLSearchParams(location.search);
        for (const [cle, valeur] of voulus) if (presents.get(cle) !== valeur) return false;

        return ici !== la || [...presents.keys()].some((cle) => !voulus.has(cle));
    })();

    const aller = async (onglet: OngletPage) => {
        if (onglet.cle === actif && !ailleurs) return;
        if (garde && !(await garde())) return;
        if (onglet.vers !== undefined) navigate(onglet.vers);
        else onChoisir?.(onglet.cle);
    };

    // Clic simple sur un lien gardé : la question d'abord, la navigation
    // ensuite. Les clics « nouvel onglet » passent sans question.
    const surClicLien = (e: MouseEvent<HTMLAnchorElement>, onglet: OngletPage) => {
        if (!garde || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
        e.preventDefault();
        void aller(onglet);
    };

    const option = (o: OngletPage) => (
        <option key={o.cle} value={o.cle}>
            {typeof o.compte === 'number' || typeof o.compte === 'string' ? `${o.libelle} (${o.compte})` : o.libelle}
        </option>
    );

    const pastille = (onglet: OngletPage) => {
        const on = onglet.cle === actif;
        const classe = `relative inline-flex min-h-9 items-center gap-1.5 whitespace-nowrap rounded-md px-3 text-sm font-medium transition pointer-coarse:min-h-11 focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-emerald-500 ${
            on
                ? 'bg-emerald-50 text-emerald-900 after:absolute after:inset-x-2 after:bottom-0.5 after:border-b-[3px] after:border-emerald-600 forced-colors:after:border-[CanvasText]'
                : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900'
        }`;
        const contenu = (
            <>
                {onglet.libelle}
                {onglet.compte !== undefined && (
                    <span className={`tabular-nums ${on ? 'text-emerald-700' : 'text-slate-400'}`}>{onglet.compte}</span>
                )}
            </>
        );

        return onglet.vers !== undefined ? (
            <Link
                to={onglet.vers}
                aria-current={on ? (ailleurs ? 'true' : 'page') : undefined}
                onClick={(e) => surClicLien(e, onglet)}
                className={classe}
            >
                {contenu}
            </Link>
        ) : (
            <button type="button" aria-current={on ? 'true' : undefined} onClick={() => void aller(onglet)} className={classe}>
                {contenu}
            </button>
        );
    };

    const rangee = (liste: OngletPage[], idTitre?: string) => (
        <ul
            aria-labelledby={idTitre}
            className="flex w-fit max-w-full flex-wrap gap-1 rounded-lg border border-slate-200 bg-white p-1"
        >
            {liste.map((o) => (
                <li key={o.cle} className="min-w-0">
                    {pastille(o)}
                </li>
            ))}
        </ul>
    );

    const bureau = menusAuBureau ? (
        // Une ligne : les familles en menus, puis la page affichée en clair.
        <div className="flex flex-wrap items-center gap-x-1 gap-y-2 rounded-lg border border-slate-200 bg-white p-1">
            {groupes.map((g, i) => {
                const contient = g.onglets.some((o) => o.cle === actif);

                return (
                    <div key={g.titre} className="flex items-center gap-1">
                        {i > 0 && (
                            <span aria-hidden className="px-0.5 text-slate-300">
                                ·
                            </span>
                        )}
                        <MenuDeroulant
                            libelle={g.titre}
                            classeBouton={`relative min-h-9 rounded-md px-3 text-sm font-medium transition pointer-coarse:min-h-11 ${
                                contient
                                    ? 'bg-emerald-50 text-emerald-900 after:absolute after:inset-x-2 after:bottom-0.5 after:border-b-[3px] after:border-emerald-600 forced-colors:after:border-[CanvasText]'
                                    : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900'
                            }`}
                            elements={g.onglets.map((o) =>
                                o.vers !== undefined
                                    ? { genre: 'lien' as const, cle: o.cle, libelle: o.libelle, vers: o.vers, actuel: o.cle === actif }
                                    : { genre: 'action' as const, cle: o.cle, libelle: o.libelle, onChoisir: () => void aller(o) },
                            )}
                        />
                    </div>
                );
            })}
            {courant && (
                <p className="ms-auto min-w-0 px-3 text-sm text-slate-500">
                    {libelleListe} : <span className="font-semibold text-slate-900">{courant.libelle}</span>
                </p>
            )}
        </div>
    ) : groupes.length === 1 ? (
        rangee(groupes[0].onglets)
    ) : (
        <div className="flex flex-wrap gap-x-6 gap-y-2">
            {groupes.map((g, i) => (
                <div key={g.titre} className="min-w-0">
                    <p id={`${id}-famille-${i}`} className="px-2 pb-0.5 text-xs font-semibold text-slate-500">
                        {g.titre}
                    </p>
                    {rangee(g.onglets, `${id}-famille-${i}`)}
                </div>
            ))}
        </div>
    );

    return (
        <nav aria-label={etiquette} className={`min-w-0 ${className}`}>
            {replier && (
                <div className="sm:hidden">
                    <label htmlFor={`${id}-liste`} className="mb-1 block text-xs font-medium text-slate-600">
                        {libelleListe}
                    </label>
                    {/* Contrôlée : si la garde refuse, React y remet la section affichée.
                        Sur une sous-page (`ailleurs`), la valeur est une entrée cachée
                        au même libellé : choisir la section en cours devient alors un
                        vrai changement, qui ramène à sa liste. */}
                    <select
                        id={`${id}-liste`}
                        value={ailleurs ? SOUS_PAGE : actif}
                        onChange={(e) => {
                            const choisi = tous.find((o) => o.cle === e.target.value);
                            if (choisi) void aller(choisi);
                        }}
                        className="min-h-11 w-full rounded-md border border-slate-300 bg-white px-3 text-sm font-medium text-slate-900 focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500"
                    >
                        {ailleurs && courant && (
                            <option value={SOUS_PAGE} disabled hidden>
                                {courant.libelle}
                            </option>
                        )}
                        {familles
                            ? groupes.map((g) => (
                                  <optgroup key={g.titre} label={g.titre}>
                                      {g.onglets.map(option)}
                                  </optgroup>
                              ))
                            : tous.map(option)}
                    </select>
                </div>
            )}

            <div className={replier ? 'max-sm:hidden' : ''}>{bureau}</div>
        </nav>
    );
}
