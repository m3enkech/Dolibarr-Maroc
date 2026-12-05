import { useLayoutEffect, useRef, type ReactNode } from 'react';
import { createPortal } from 'react-dom';

/**
 * `closedby` (clic hors du panneau) : Chrome et Firefox le connaissent, pas
 * encore Safari. Là, le clic dehors est rattrapé à la main (plus bas) ; Échap
 * et le geste retour, eux, ferment partout sans aide.
 */
const FERMETURE_AU_CLIC_NATIVE = typeof HTMLDialogElement !== 'undefined' && 'closedBy' in HTMLDialogElement.prototype;

/**
 * La silhouette de la boîte.
 *
 * - `panneau` (défaut) : feuille remontée du bas sur téléphone, panneau latéral
 *   côté fin au-delà de `sm`. Pour un détail ou un formulaire qu'on consulte à
 *   côté de la page.
 * - `centre` : fenêtre centrée, à toutes les tailles. Pour une confirmation ou
 *   un petit formulaire (deux ou trois champs). Largeur maximale : `largeur`.
 * - `plein` : le <dialog> couvre tout l'écran, TRANSPARENT ; l'enfant est la
 *   boîte visible (sa carte, ses couleurs, son animation), centrée, et le voile
 *   l'entoure. Pour la caisse, dont les écrans dessinent leur propre carte.
 *   Un seul enfant : c'est lui qu'on centre.
 * - `tiroir` : pleine hauteur, collé au bord de DÉBUT (gauche en français,
 *   droite en arabe), sans marge intérieure : le contenu (un menu) pose la
 *   sienne. Largeur maximale : `largeur`.
 */
export type FormeSurcouche = 'panneau' | 'centre' | 'plein' | 'tiroir';

/**
 * Ce qui, en dehors des boutons du contenu, DEMANDE la fermeture (le parent
 * décide toujours, voir plus bas).
 *
 * - `libre` (défaut) : Échap, geste retour ET clic sur le voile
 *   (`closedby="any"`, repli à la main sous Safari).
 * - `echap` : Échap et geste retour seulement (`closedby="closerequest"`) — un
 *   formulaire long qu'un clic à côté ne doit pas faire perdre.
 * - `bloquee` : rien (`closedby="none"`) ; un écran qu'on ne quitte que par
 *   ses boutons, comme l'ouverture de caisse. Là où `closedby` manque, Échap
 *   déclenche quand même `cancel` : il est retenu, sans rien demander.
 */
export type FermetureSurcouche = 'libre' | 'echap' | 'bloquee';

const CLOSEDBY = { libre: 'any', echap: 'closerequest', bloquee: 'none' } as const;

// Rang d'ouverture de chaque boîte : la couche supérieure n'offre aucun moyen
// de savoir laquelle est au-dessus, l'ordre des showModal() le dit.
const rangs = new WeakMap<HTMLDialogElement, number>();
let ouvertures = 0;

function ouvrirModale(d: HTMLDialogElement): void {
    d.showModal();
    rangs.set(d, ++ouvertures);
}

/** Une boîte ouverte APRÈS `d` et toujours ouverte : celle qui la recouvre. */
function boiteAuDessus(d: HTMLDialogElement): HTMLDialogElement | undefined {
    const rang = rangs.get(d) ?? 0;

    return [...document.querySelectorAll<HTMLDialogElement>('dialog:modal')].find((x) => x !== d && (rangs.get(x) ?? Infinity) > rang);
}

// Classes en toutes lettres : Tailwind ne voit que celles qui figurent telles
// quelles dans le source. Aucune classe d'affichage (flex, block…) hors
// `open:` : elle l'emporterait sur l'état fermé du <dialog>.
const FORMES: Record<FormeSurcouche, string> = {
    panneau:
        'inset-x-0 top-auto bottom-0 m-0 max-h-[85vh] w-full max-w-none rounded-t-2xl p-5 shadow-2xl sm:inset-y-0 sm:start-auto sm:end-0 sm:h-full sm:max-h-none sm:w-[28rem] sm:max-w-[90vw] sm:rounded-none sm:rounded-s-2xl',
    // Centrée par les marges automatiques que le navigateur donne au dialogue
    // modal ; la largeur laisse 1 rem de chaque côté sur un téléphone.
    centre: 'm-auto max-h-[calc(100dvh-2rem)] w-[calc(100%-2rem)] rounded-2xl p-5 shadow-2xl',
    // Défile en entier quand la carte dépasse l'écran : `my-auto` la centre
    // tant qu'elle tient et la cale en haut sinon (rien d'inatteignable).
    plein: 'inset-0 m-0 h-full max-h-none w-full max-w-none p-4 open:flex open:flex-col open:items-center *:my-auto',
    tiroir: 'inset-y-0 start-0 end-auto m-0 h-full max-h-none w-[85vw] p-0 shadow-2xl',
};

const LARGEURS = { centre: 'max-w-md', tiroir: 'max-w-xs' } as const;

/**
 * Un panneau posé PAR-DESSUS l'écran, avec son voile : un <dialog> natif ouvert
 * par showModal().
 *
 * Par défaut, feuille remontée du bas sur téléphone, panneau latéral au
 * bureau : la fiche tiers occupe déjà la colonne de droite à côté de la liste,
 * une troisième colonne n'y laisserait plus rien de lisible. Les autres
 * silhouettes (`forme`) et le thème sombre de la caisse (`sombre`) ne changent
 * rien à ce qui suit.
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
 * refuse, le panneau reste ouvert. (`fermeture` règle QUI peut demander.)
 *
 * UN CHOIX FAIT PAR UN <form method="dialog"> est la seule fermeture que le
 * navigateur fait seul : le bouton porte sa `value`, que `onChoix` reçoit (la
 * `returnValue` est lue à la fermeture puis remise à '' : un Échap suivant ne
 * doit pas relire un choix périmé). Le dialogue reste alors fermé ; le parent
 * le démonte. Sans `onChoix`, une telle fermeture est traitée comme les autres.
 *
 * FERMÉ MALGRÉ UN REFUS : après deux Échap sans autre geste, le navigateur ne
 * laisse plus retenir `cancel` et ferme. Tant que le parent n'a pas démonté le
 * composant, on rouvre — focus rendu au dernier élément qui l'avait dans la
 * boîte (le champ en cours de saisie), sinon au `data-autofocus`. Si le parent
 * a posé une question par-dessus pendant ce `cancel`, on attend qu'elle se
 * ferme : rouvert plus tôt, le panneau la recouvrirait.
 *
 * FOCUS À L'OUVERTURE : l'élément marqué `data-autofocus` (le premier champ
 * d'un formulaire, le bouton sûr d'une confirmation destructrice), sinon le
 * panneau lui-même, dont le titre est alors lu.
 *
 * FOCUS À LA FERMETURE : le navigateur le rend à l'ouvreur — y compris DANS un
 * panneau d'en dessous quand deux fenêtres s'empilent (une confirmation
 * demandée depuis un panneau ouvert). Quand le focus se retrouve sans place
 * au démontage (sur <body>, ou resté dans une boîte déjà fermée), on le rend
 * nous-mêmes à l'ouvreur : c'est le cas d'un panneau fermé de force pendant
 * sa propre question, dont le navigateur n'a pas pu rendre le focus sous la
 * question. Et si l'ouvreur ne peut plus le prendre (le bouton « Annuler »
 * d'une ligne que le panneau vient d'annuler, retiré ou désactivé — y compris
 * par le rendu même qui ferme le panneau), on le pose sur `retourFocus()`, un
 * repère stable que désigne le parent.
 * (`autoFocus` de React ne pose pas l'attribut natif et agit avant l'ouverture :
 * il est sans effet ici.)
 *
 * CLAVIER ET DOUCHETTE : tant que la boîte est ouverte, la page est inerte —
 * rien n'y prend le focus ni la saisie — et un appui à côté du contenu (voile,
 * fond de la boîte) ne retire pas le focus du champ en cours. Mais un
 * écouteur `keydown` posé sur
 * `window` reçoit toujours les touches frappées DANS la boîte (elles
 * remontent) : un tel raccourci global doit s'ignorer quand `dialogueOuvert()`
 * est vrai.
 *
 * Rendue dans <body> par un portail : la couche supérieure du navigateur
 * suffirait à l'affichage, mais un <form> du panneau ne doit pas se retrouver
 * imbriqué dans un formulaire de la page qui l'ouvre.
 */
export default function Surcouche({
    onFermer,
    etiquettePar,
    decritPar,
    retourFocus,
    onChoix,
    forme = 'panneau',
    fermeture = 'libre',
    largeur,
    sombre = false,
    children,
}: {
    /** Identifiant du titre du panneau, lu par les lecteurs d'écran. */
    etiquettePar: string;
    /** Identifiant d'un texte qui décrit la boîte (la question d'une confirmation), lu avec le titre. */
    decritPar?: string;
    /** Où rendre le focus si l'élément qui a ouvert le panneau ne peut plus le prendre (retiré de la page, désactivé). */
    retourFocus?: () => HTMLElement | null;
    /** Fermée par un bouton de <form method="dialog"> : sa `value`. Le parent démonte ensuite. */
    onChoix?: (valeur: string) => void;
    forme?: FormeSurcouche;
    /**
     * Classe de largeur MAXIMALE, écrite en entier (`max-w-lg`) : formes
     * `centre` (défaut `max-w-md`) et `tiroir` (défaut `max-w-xs`). Ignorée
     * ailleurs.
     */
    largeur?: string;
    /** Habillage sombre (caisse) : voile foncé et flouté, boîte ardoise, contrôles natifs sombres. */
    sombre?: boolean;
    children: ReactNode;
} & (
    | {
          fermeture?: 'libre' | 'echap';
          /** Échap, geste retour (et voile en `libre`) DEMANDENT la fermeture : au parent de démonter, ou non. */
          onFermer: () => void;
      }
    | {
          /** Rien ne demande la fermeture : seuls les boutons du contenu font sortir. */
          fermeture: 'bloquee';
          onFermer?: undefined;
      }
)) {
    const dialogue = useRef<HTMLDialogElement>(null);

    // La dernière version des rappels et réglages, sans réabonner les
    // écouteurs à chaque rendu du parent.
    const fermer = useRef(onFermer);
    fermer.current = onFermer;
    const repli = useRef(retourFocus);
    repli.current = retourFocus;
    const choix = useRef(onChoix);
    choix.current = onChoix;
    const reglages = useRef({ forme, fermeture });
    reglages.current = { forme, fermeture };

    // Effet de MISE EN PAGE : son nettoyage passe avant que React retire le
    // <dialog> du document. close() y rend le focus à l'ouvreur ; retiré
    // encore ouvert, le panneau laisserait le focus tomber sur <body>.
    useLayoutEffect(() => {
        const d = dialogue.current;
        if (!d) return;
        let demonte = false;
        // Retenu AVANT showModal(), comme le fait le navigateur.
        const ouvreur = document.activeElement instanceof HTMLElement && document.activeElement !== document.body ? document.activeElement : null;
        const premier = () => d.querySelector<HTMLElement>('[data-autofocus]') ?? d;

        d.returnValue = '';
        ouvrirModale(d);
        premier().focus();

        // Le dernier élément qui a eu le focus DANS la boîte : celui qu'on
        // retrouve si le navigateur la ferme malgré nous.
        let dernierFocus: HTMLElement | null = null;
        const surFocus = (e: FocusEvent) => {
            if (e.target instanceof HTMLElement) dernierFocus = e.target;
        };

        const demander = () => {
            if (reglages.current.fermeture !== 'bloquee') fermer.current?.();
        };

        // Échap, geste retour, clic sur le voile : on retient la fermeture et
        // on la demande au parent (jamais en `bloquee`).
        const surDemande = (e: Event) => {
            e.preventDefault();
            demander();
        };

        // Rouvre après une fermeture forcée, si le parent ne l'a pas voulue
        // (le composant est toujours monté).
        //  - Une boîte s'est ouverte PAR-DESSUS entre-temps : la question que
        //    `onFermer` vient de poser pendant le `cancel` (« abandonner le
        //    message retouché ? »). Rouvrir tout de suite poserait le panneau
        //    au-dessus d'elle et la rendrait inerte sous son voile : on attend
        //    sa fermeture. Si la réponse fait démonter le panneau, `demonte`
        //    l'emporte et rien ne rouvre.
        //  - Le champ à retrouver est lu AVANT showModal(), qui donne
        //    lui-même le focus au premier élément focalisable (un titre en
        //    tabIndex -1) et l'écraserait via `focusin`.
        const rouvrir = () => {
            if (demonte || d.open) return;
            const dessus = boiteAuDessus(d);
            if (dessus) {
                dessus.addEventListener('close', rouvrir, { once: true });

                return;
            }
            const cible = dernierFocus?.isConnected && d.contains(dernierFocus) ? dernierFocus : null;
            ouvrirModale(d);
            (cible ?? premier()).focus();
        };

        // Fermé par le navigateur : un choix de <form method="dialog">, ou
        // une fermeture forcée (deux Échap sans autre geste), qu'on défait.
        const surFermeture = () => {
            const valeur = d.returnValue;
            d.returnValue = '';
            if (demonte || d.open) return;
            if (valeur !== '' && choix.current) {
                choix.current(valeur);

                return;
            }
            rouvrir();
        };

        // Clic dehors : la pression ET le relâchement, pour qu'une sélection
        // de texte qui déborde sur le voile ne ferme rien.
        //  - forme `plein` : le <dialog> couvre l'écran, le navigateur n'y voit
        //    jamais de « dehors » ; c'est son propre fond, autour de l'enfant,
        //    hors barre de défilement ;
        //  - ailleurs, seulement là où `closedby` manque. La POSITION fait foi,
        //    pas la cible : le <dialog> est aussi la cible des clics sur ses
        //    propres marges.
        const dehors = (e: PointerEvent) => {
            const r = d.getBoundingClientRect();
            if (reglages.current.forme === 'plein') {
                if (e.target !== d) return false;
                const x = e.clientX - r.left - d.clientLeft;
                const y = e.clientY - r.top - d.clientTop;

                return x >= 0 && x < d.clientWidth && y >= 0 && y < d.clientHeight;
            }
            if (FERMETURE_AU_CLIC_NATIVE) return false;

            return e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom;
        };
        let presseDehors = false;
        const surPression = (e: PointerEvent) => {
            presseDehors = reglages.current.fermeture === 'libre' && dehors(e);
        };
        const surRelachement = (e: PointerEvent) => {
            if (presseDehors && dehors(e)) demander();
            presseDehors = false;
        };

        // Un appui sur le voile ou sur le fond de la boîte (cible : le
        // <dialog> lui-même) ne prend pas le focus. Sans ceci, le dialogue
        // (tabIndex -1) le prenait, et le champ en cours de saisie — celui de
        // la douchette, à la caisse — le perdait sur un geste à côté. Le
        // contenu n'est pas concerné : la sélection de texte y reste possible.
        const surAppui = (e: MouseEvent) => {
            if (e.target === d) e.preventDefault();
        };

        d.addEventListener('focusin', surFocus);
        d.addEventListener('mousedown', surAppui);
        d.addEventListener('cancel', surDemande);
        d.addEventListener('close', surFermeture);
        d.addEventListener('pointerdown', surPression);
        d.addEventListener('pointerup', surRelachement);

        return () => {
            demonte = true;
            d.removeEventListener('focusin', surFocus);
            d.removeEventListener('mousedown', surAppui);
            d.removeEventListener('cancel', surDemande);
            d.removeEventListener('close', surFermeture);
            d.removeEventListener('pointerdown', surPression);
            d.removeEventListener('pointerup', surRelachement);
            if (d.open) d.close();
            // Panneau fermé, la page n'est plus inerte. Le focus est-il resté
            // sans place ? <body>, ou un élément d'une boîte fermée (que le
            // navigateur ne déplace qu'au prochain rendu) : l'ouvreur, sinon
            // le repli du parent.
            const actif = document.activeElement;
            if (actif && actif !== document.body && actif.closest('dialog:not([open])') === null) {
                // L'ouvreur a repris le focus, mais le même rendu peut encore
                // le retirer : la ligne relue qui perd son bouton est traitée
                // APRÈS ce démontage (React passe d'abord les composants
                // retirés). Vérifié une fois le rendu fini.
                queueMicrotask(() => {
                    const apres = document.activeElement;
                    if ((apres === null || apres === document.body) && !dialogueOuvert()) repli.current?.()?.focus();
                });

                return;
            }
            if (ouvreur?.isConnected) ouvreur.focus();
            if (document.activeElement !== ouvreur) repli.current?.()?.focus();
        };
    }, []);

    // En `plein`, le <dialog> reste transparent : c'est l'enfant qui dessine la boîte.
    const couleurs =
        forme === 'plein'
            ? sombre
                ? 'bg-transparent text-slate-100 scheme-dark'
                : 'bg-transparent text-inherit'
            : sombre
              ? 'bg-slate-900 text-slate-100 scheme-dark'
              : 'bg-white text-inherit';
    const voile = sombre ? 'backdrop:bg-slate-950/90 backdrop:backdrop-blur' : 'backdrop:bg-slate-900/40';
    const borne = forme === 'centre' || forme === 'tiroir' ? (largeur ?? LARGEURS[forme]) : '';

    return createPortal(
        <dialog
            ref={dialogue}
            aria-labelledby={etiquettePar}
            aria-describedby={decritPar}
            closedby={CLOSEDBY[fermeture]}
            tabIndex={-1}
            className={`${FORMES[forme]} ${borne} ${couleurs} ${voile} overflow-y-auto overscroll-contain border-0 focus:outline-none backdrop:overflow-hidden backdrop:overscroll-contain`}
        >
            {children}
        </dialog>,
        document.body,
    );
}

/**
 * Vrai si une boîte modale est ouverte quelque part dans la page. Pour les
 * raccourcis posés sur `window` (F9 de la caisse, la douchette) : les touches
 * frappées dans la boîte y remontent quand même.
 */
export function dialogueOuvert(): boolean {
    return document.querySelector('dialog:modal') !== null;
}
