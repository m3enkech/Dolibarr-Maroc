import { useLayoutEffect, useRef, type ReactNode } from 'react';
import { createPortal } from 'react-dom';

/**
 * `closedby` (clic hors du panneau) : Chrome et Firefox le connaissent, pas
 * encore Safari. Là, le clic dehors est rattrapé à la main (plus bas) ; Échap
 * et le geste retour, eux, ferment partout sans aide.
 */
const FERMETURE_AU_CLIC_NATIVE = typeof HTMLDialogElement !== 'undefined' && 'closedBy' in HTMLDialogElement.prototype;

/**
 * Un panneau posé PAR-DESSUS l'écran, avec son voile : un <dialog> natif ouvert
 * par showModal().
 *
 * Feuille remontée du bas sur téléphone, panneau latéral au bureau : la fiche
 * tiers occupe déjà la colonne de droite à côté de la liste, une troisième
 * colonne n'y laisserait plus rien de lisible.
 *
 * CE QUE LE NAVIGATEUR FAIT, ET QU'ON NE REFAIT PLUS À LA MAIN (guide
 * « dialog » de modern-web-guidance) : le reste de la page devient inerte ; Tab
 * tourne dans le panneau ; Échap et le geste retour d'Android demandent la
 * fermeture ; à la fermeture, le focus revient à ce qui l'a ouverte. Plus de
 * role="dialog", d'aria-modal, de piège de focus ni de blocage du défilement
 * de <body> : le défilement est contenu par `overscroll-behavior`.
 *
 * LE PARENT RESTE MAÎTRE DE LA FERMETURE. Monter le composant ouvre le
 * panneau, le démonter le ferme. Échap, le voile, le geste retour ne ferment
 * donc rien par eux-mêmes : ils appellent `onFermer`, et le parent décide —
 * un message WhatsApp retouché demande confirmation avant de disparaître. S'il
 * refuse, le panneau reste ouvert.
 *
 * FOCUS À L'OUVERTURE : l'élément marqué `data-autofocus` (le premier champ
 * d'un formulaire), sinon le panneau lui-même, dont le titre est alors lu.
 *
 * FOCUS À LA FERMETURE : le navigateur le rend à l'ouvreur. Si l'ouvreur a
 * disparu entre-temps (le bouton « Annuler » d'une ligne que le panneau vient
 * d'annuler), il n'a nulle part où aller et tomberait sur <body> : on le
 * pose alors sur `retourFocus()`, un repère stable que désigne le parent.
 * (`autoFocus` de React ne pose pas l'attribut natif et agit avant l'ouverture :
 * il est sans effet ici.)
 *
 * Rendue dans <body> par un portail : la couche supérieure du navigateur
 * suffirait à l'affichage, mais un <form> du panneau ne doit pas se retrouver
 * imbriqué dans un formulaire de la page qui l'ouvre.
 */
export default function Surcouche({
    onFermer,
    etiquettePar,
    retourFocus,
    children,
}: {
    onFermer: () => void;
    /** Identifiant du titre du panneau, lu par les lecteurs d'écran. */
    etiquettePar: string;
    /** Où rendre le focus si l'élément qui a ouvert le panneau n'est plus dans la page. */
    retourFocus?: () => HTMLElement | null;
    children: ReactNode;
}) {
    const dialogue = useRef<HTMLDialogElement>(null);

    // La dernière version du rappel, sans réabonner les écouteurs à chaque
    // rendu du parent.
    const fermer = useRef(onFermer);
    fermer.current = onFermer;
    const repli = useRef(retourFocus);
    repli.current = retourFocus;

    // Effet de MISE EN PAGE : son nettoyage passe avant que React retire le
    // <dialog> du document. close() y rend le focus à l'ouvreur ; retiré
    // encore ouvert, le panneau laisserait le focus tomber sur <body>.
    useLayoutEffect(() => {
        const d = dialogue.current;
        if (!d) return;
        let demonte = false;
        // Retenu AVANT showModal(), comme le fait le navigateur.
        const ouvreur = document.activeElement instanceof HTMLElement && document.activeElement !== document.body ? document.activeElement : null;

        d.showModal();
        (d.querySelector<HTMLElement>('[data-autofocus]') ?? d).focus();

        // Échap, geste retour, clic sur le voile : on retient la fermeture et
        // on la demande au parent.
        const surDemande = (e: Event) => {
            e.preventDefault();
            fermer.current();
        };

        // Fermé par le navigateur malgré tout : après deux Échap sans autre
        // geste, il ne laisse plus retenir la fermeture. Si le parent a refusé
        // (le composant est toujours monté), on rouvre.
        const surFermeture = () => {
            if (!demonte && !d.open) {
                d.showModal();
                d.focus();
            }
        };

        // Clic dehors là où `closedby` manque : la pression ET le relâchement
        // hors du panneau, pour qu'une sélection de texte qui déborde sur le
        // voile ne ferme rien. La POSITION fait foi, pas la cible : le
        // <dialog> est aussi la cible des clics sur ses propres marges.
        let presseDehors = false;
        const dehors = (e: PointerEvent) => {
            const r = d.getBoundingClientRect();

            return e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom;
        };
        const surPression = (e: PointerEvent) => {
            presseDehors = dehors(e);
        };
        const surRelachement = (e: PointerEvent) => {
            if (presseDehors && dehors(e)) fermer.current();
            presseDehors = false;
        };

        d.addEventListener('cancel', surDemande);
        d.addEventListener('close', surFermeture);
        if (!FERMETURE_AU_CLIC_NATIVE) {
            d.addEventListener('pointerdown', surPression);
            d.addEventListener('pointerup', surRelachement);
        }

        return () => {
            demonte = true;
            d.removeEventListener('cancel', surDemande);
            d.removeEventListener('close', surFermeture);
            d.removeEventListener('pointerdown', surPression);
            d.removeEventListener('pointerup', surRelachement);
            if (d.open) d.close();
            // Panneau fermé, la page n'est plus inerte : le repli peut prendre le focus.
            if (ouvreur && !ouvreur.isConnected) repli.current?.()?.focus();
        };
    }, []);

    return createPortal(
        <dialog
            ref={dialogue}
            aria-labelledby={etiquettePar}
            closedby="any"
            tabIndex={-1}
            // Pas de classe d'affichage (flex, block…) : elle l'emporterait sur
            // l'état fermé du <dialog>.
            className="inset-x-0 top-auto bottom-0 m-0 max-h-[85vh] w-full max-w-none overflow-y-auto overscroll-contain rounded-t-2xl border-0 bg-white p-5 text-inherit shadow-2xl focus:outline-none backdrop:overflow-hidden backdrop:overscroll-contain backdrop:bg-slate-900/40 sm:inset-y-0 sm:start-auto sm:end-0 sm:h-full sm:max-h-none sm:w-[28rem] sm:max-w-[90vw] sm:rounded-none sm:rounded-s-2xl"
        >
            {children}
        </dialog>,
        document.body,
    );
}
