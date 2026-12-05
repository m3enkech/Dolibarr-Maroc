import { Link, useLocation } from 'react-router-dom';
import Icone from '@/components/Icones';
import { useT } from '@/lib/langue';
import {
    maillonSection,
    ongletsReglages,
    pageHorsMenu,
    positionCourante,
    TOUS_LES_GROUPES,
    useVisibilite,
} from '@/lib/navigation';

export interface Maillon {
    /** Libellé FRANÇAIS (clé de traduction). */
    label: string;
    /** Absent : un titre de section ou un sous-menu, qui ne sont pas des pages. */
    to?: string;
}

/**
 * Le chemin de la page courante, DÉDUIT DU MENU (lib/navigation) : section ›
 * entrée › page. Rien à déclarer page par page — une entrée ajoutée au menu a
 * son fil d'Ariane, et ses noms sont ceux du menu.
 *
 * Le dernier maillon est la page courante. Vide si la page n'est ni au menu
 * ni connue (rien plutôt qu'un chemin faux).
 */
export function useMaillons(): Maillon[] {
    const { pathname, search } = useLocation();
    const visible = useVisibilite();
    const position = positionCourante(TOUS_LES_GROUPES, pathname, search);
    const maillons: Maillon[] = [];

    if (!position) {
        const hors = pageHorsMenu(pathname);

        return hors ? [{ label: hors, to: pathname }] : [];
    }

    const { groupe, parent, entree, nature } = position;
    if (groupe.titre) maillons.push({ label: groupe.titre });
    if (parent) maillons.push({ label: parent.label });
    if (entree) maillons.push({ label: entree.label, to: entree.to });
    if (nature === 'section') maillons.push({ label: maillonSection(pathname), to: pathname + search });

    // Réglages rassemble trois écrans : l'onglet ouvert est la vraie page.
    if (entree?.to === '/reglages' && nature === 'page') {
        const { courant } = ongletsReglages(visible, search);
        if (courant) maillons.push({ label: courant.label, to: `/reglages?onglet=${courant.cle}` });
    }

    return maillons;
}

/*
 * Les liens du fil, à hauteur de ligne au curseur ; au doigt (tablette posée
 * au palier lg, où le fil remplace le titre), 44 px de haut comme les autres
 * cibles de la coquille — sinon une vingtaine de pixels à viser.
 */
const LIEN = 'truncate rounded-sm pointer-coarse:py-3';

/**
 * Le fil d'Ariane de la barre du haut (guide « breadcrumbs ») : une liste
 * ORDONNÉE dans un <nav> nommé, le dernier maillon en lien marqué
 * aria-current="page" (la structure reste la même d'un maillon à l'autre).
 * Section et sous-menu ne sont pas des pages : ils restent du texte. Le
 * séparateur est un chevron décoratif, caché des lecteurs d'écran, qui se
 * retourne en arabe.
 */
export default function FilAriane({ maillons }: { maillons: Maillon[] }) {
    const t = useT();

    if (maillons.length === 0) return null;

    return (
        <nav aria-label={t("Fil d'Ariane")} className="min-w-0">
            <ol className="flex flex-wrap items-center gap-x-1.5 gap-y-1 text-sm">
                {maillons.map((m, i) => {
                    const dernier = i === maillons.length - 1;

                    return (
                        <li key={`${m.label}-${i}`} className="flex min-w-0 items-center gap-1.5">
                            {i > 0 && <Icone nom="chevron-fin" className="size-3.5 text-slate-400" />}
                            {dernier ? (
                                <Link
                                    to={m.to ?? '.'}
                                    aria-current="page"
                                    className={`${LIEN} font-semibold text-slate-900 hover:underline`}
                                >
                                    {t(m.label)}
                                </Link>
                            ) : m.to ? (
                                <Link to={m.to} className={`${LIEN} text-slate-500 underline-offset-2 hover:text-slate-800 hover:underline`}>
                                    {t(m.label)}
                                </Link>
                            ) : (
                                <span className="truncate text-slate-500">{t(m.label)}</span>
                            )}
                        </li>
                    );
                })}
            </ol>
        </nav>
    );
}
