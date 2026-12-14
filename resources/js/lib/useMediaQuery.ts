import { useCallback, useSyncExternalStore } from 'react';

/** Le palier `lg` de Tailwind (64 rem, 1024 px) : au-delà, la colonne ; en deçà, la feuille. */
export const MEDIA_LG = '(min-width: 64rem)';

/**
 * Le palier `sm` (40 rem, 640 px) : en deçà, un TÉLÉPHONE. Les listes
 * principales y passent en cartes empilées (components/CarteLigne), au lieu
 * d'un tableau qu'il faudrait faire défiler de côté.
 */
export const MEDIA_SM = '(min-width: 40rem)';

// Une liste par requête, partagée par tous les composants qui la suivent.
const listes = new Map<string, MediaQueryList>();

function liste(requete: string): MediaQueryList {
    let l = listes.get(requete);
    if (!l) {
        l = window.matchMedia(requete);
        listes.set(requete, l);
    }

    return l;
}

/**
 * Vrai tant que la requête média correspond, et le composant se redessine
 * quand elle bascule (fenêtre redimensionnée, tablette tournée).
 *
 * Fait pour le motif « feuille sous lg, colonne au-dessus » (menu de Layout,
 * DetailDepots, ApercuVente) : sous `lg`, le contenu est rendu dans une
 * Surcouche (<dialog> modal : voile, page inerte, Échap, focus rendu) ; à
 * partir de `lg`, dans un <aside> collant, en ligne dans la page, que rien ne
 * recouvre et qui ne bloque rien.
 *
 *     const large = useMediaQuery(MEDIA_LG);
 *     return large ? <aside className="sticky top-4 …">{contenu}</aside>
 *                  : <Surcouche onFermer={onFermer} etiquettePar={titre}>{contenu}</Surcouche>;
 *
 * POURQUOI DEUX RENDUS PLUTÔT QU'UN SEUL ÉLÉMENT QUI CHANGE DE RÔLE : le guide
 * « navigation-drawer » propose, pour un tiroir qui devient barre latérale, un
 * élément `popover="manual"` dont on bascule `role="dialog"`. Mais un popover
 * n'est pas modal : il faudrait alors refaire à la main ce que showModal()
 * donne — `inert` sur le reste de la page, `aria-modal`, Échap, le focus rendu
 * à l'ouvreur — exactement ce que les règles du projet interdisent de recoder.
 * Deux branches gardent la modalité NATIVE, au prix d'un détail : franchir le
 * palier avec la feuille ouverte la démonte et monte la colonne (l'état
 * interne du contenu repart à zéro s'il n'est pas tenu par le parent).
 *
 * Lecture synchrone de `matchMedia` (useSyncExternalStore) : le premier rendu
 * est déjà le bon, sans éclair de la mauvaise variante. L'application n'est
 * rendue que dans le navigateur ; pas de version serveur.
 */
export function useMediaQuery(requete: string): boolean {
    const abonner = useCallback(
        (rappel: () => void) => {
            const l = liste(requete);
            l.addEventListener('change', rappel);

            return () => l.removeEventListener('change', rappel);
        },
        [requete],
    );

    return useSyncExternalStore(abonner, () => liste(requete).matches);
}
