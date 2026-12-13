import { useRef, type KeyboardEvent, type ReactNode } from 'react';
import { useSearchParams } from 'react-router-dom';

/**
 * Onglets d'une fiche (« Détail » / « Aperçu PDF »), dont l'onglet choisi vit
 * dans l'ADRESSE (`?onglet=apercu`) : un rechargement, un lien copié ou le
 * bouton Précédent rouvrent le même onglet.
 *
 * Motif « tabs » de l'ARIA, d'après le guide Modern Web Guidance (Tabbed
 * interfaces) :
 * - de vrais <button type="button"> dans un `role="tablist"` nommé ;
 *   `aria-selected` sur l'onglet choisi, `role="tabpanel"` + `aria-labelledby`
 *   sur les panneaux (pas d'`aria-controls`, qu'aucun lecteur n'utilise) ;
 * - SÉLECTION PAR ACTIVATION, et non « la sélection suit le focus » : choisir
 *   un onglet change l'adresse et peut lancer le chargement du PDF — les
 *   flèches déplacent seulement le focus, Entrée ou Espace choisissent ;
 * - un seul arrêt de tabulation (tabindex mobile) sur l'onglet choisi, flèches
 *   gauche/droite (inversées en arabe), Début et Fin. `focusgroup` n'existe
 *   encore que dans Chrome et Edge : le clavier est donc écrit à la main ;
 * - l'onglet choisi se distingue par un TRAIT sous lui (pseudo-élément à
 *   bordure, qui survit au mode contraste élevé), pas par la seule couleur,
 *   et sans changer ses dimensions.
 */
export function useOngletUrl<T extends string>(valeurs: readonly T[], defaut: T, cle = 'onglet'): [T, (v: T) => void] {
    const [params, setParams] = useSearchParams();
    const lu = params.get(cle);
    const courant = (valeurs as readonly string[]).includes(lu ?? '') ? (lu as T) : defaut;

    const choisir = (valeur: T) => {
        setParams(
            (avant) => {
                const suivants = new URLSearchParams(avant);
                if (valeur === defaut) suivants.delete(cle);
                else suivants.set(cle, valeur);

                return suivants;
            },
            // L'onglet REMPLACE l'entrée d'historique : Précédent ramène à la
            // page d'avant, pas à l'onglet d'avant.
            { replace: true },
        );
    };

    return [courant, choisir];
}

export interface Onglet<T extends string> {
    valeur: T;
    libelle: ReactNode;
}

export default function OngletsFiche<T extends string>({
    onglets,
    courant,
    onChoisir,
    etiquette,
    idBase,
}: {
    onglets: Onglet<T>[];
    courant: T;
    onChoisir: (valeur: T) => void;
    /** Nom accessible de la liste d'onglets. */
    etiquette: string;
    /** Préfixe des identifiants : `${idBase}-onglet-${valeur}` (le panneau s'y réfère). */
    idBase: string;
}) {
    const liste = useRef<HTMLDivElement>(null);

    const auClavier = (e: KeyboardEvent<HTMLButtonElement>, index: number) => {
        const rtl = liste.current ? getComputedStyle(liste.current).direction === 'rtl' : false;
        const suivant = rtl ? 'ArrowLeft' : 'ArrowRight';
        const precedent = rtl ? 'ArrowRight' : 'ArrowLeft';
        let cible: number | null = null;

        if (e.key === suivant) cible = (index + 1) % onglets.length;
        else if (e.key === precedent) cible = (index - 1 + onglets.length) % onglets.length;
        else if (e.key === 'Home') cible = 0;
        else if (e.key === 'End') cible = onglets.length - 1;

        if (cible === null) return;
        e.preventDefault();
        liste.current?.querySelectorAll<HTMLButtonElement>('[role="tab"]')[cible]?.focus();
    };

    return (
        <div
            ref={liste}
            role="tablist"
            aria-label={etiquette}
            className="flex gap-1 overflow-x-auto border-b border-slate-200"
        >
            {onglets.map((onglet, index) => {
                const choisi = onglet.valeur === courant;

                return (
                    <button
                        key={onglet.valeur}
                        type="button"
                        role="tab"
                        id={idOnglet(idBase, onglet.valeur)}
                        aria-selected={choisi}
                        tabIndex={choisi ? 0 : -1}
                        onClick={() => onChoisir(onglet.valeur)}
                        onKeyDown={(e) => auClavier(e, index)}
                        className="relative flex-none px-4 py-2.5 text-sm font-medium text-slate-600 transition hover:text-slate-900 aria-selected:text-emerald-700 aria-selected:after:absolute aria-selected:after:inset-x-0 aria-selected:after:bottom-0 aria-selected:after:border-b-[3px] aria-selected:after:border-emerald-600 aria-selected:after:content-['']"
                    >
                        {onglet.libelle}
                    </button>
                );
            })}
        </div>
    );
}

export const idOnglet = (idBase: string, valeur: string) => `${idBase}-onglet-${valeur}`;

/** Le panneau d'un onglet : masqué (et hors de l'arbre d'accessibilité) quand il n'est pas choisi. */
export function PanneauOnglet({
    idBase,
    valeur,
    courant,
    children,
}: {
    idBase: string;
    valeur: string;
    courant: string;
    children: ReactNode;
}) {
    return (
        <div role="tabpanel" id={`${idBase}-panneau-${valeur}`} aria-labelledby={idOnglet(idBase, valeur)} hidden={valeur !== courant}>
            {children}
        </div>
    );
}
