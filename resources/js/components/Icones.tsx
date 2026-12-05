import type { ReactNode } from 'react';
import { useLangue } from '@/lib/langue';

/*
 * Les icônes de la coquille (menu, barre du haut, recherche), au TRAIT : un
 * seul jeu, dessiné ici, à la place des émojis — qui changeaient de dessin et
 * de couleur d'un système à l'autre (Windows, Android, macOS), ne suivaient
 * pas la couleur du texte (survol, entrée courante) et se lisaient mal sur le
 * fond sombre de la barre.
 *
 * SVG EN LIGNE plutôt que le « moteur d'icônes CSS » du guide « icons » :
 * celui-ci sert à faire CHOISIR l'icône par la feuille de style (états,
 * thèmes). Ici, c'est la donnée du menu qui la choisit, élément par élément,
 * et le rendu se fait en React : un composant qui pose le bon tracé est plus
 * direct qu'un jeu de propriétés personnalisées. Le trait suit `currentColor`
 * (survol, entrée courante, couleurs forcées), le dessin est décoratif
 * (`aria-hidden`) : chaque contrôle porte son propre nom accessible, le texte
 * à côté de l'icône.
 *
 * Grille de 24, trait de 1,75, extrémités arrondies : une même graisse pour
 * tout le jeu, lisible à 18 px.
 */
const TRACES = {
    tableau: (
        <>
            <rect x="3" y="3" width="7" height="9" rx="1.5" />
            <rect x="14" y="3" width="7" height="5" rx="1.5" />
            <rect x="14" y="12" width="7" height="9" rx="1.5" />
            <rect x="3" y="16" width="7" height="5" rx="1.5" />
        </>
    ),
    suivi: (
        <>
            <circle cx="12" cy="12" r="9" />
            <circle cx="12" cy="12" r="5" />
            <circle cx="12" cy="12" r="1" />
        </>
    ),
    ventes: (
        <>
            <path d="M5 3h14v18l-3-2-2 2-2-2-2 2-2-2-3 2z" />
            <path d="M9 8h6M9 12h6M9 16h3" />
        </>
    ),
    caisse: (
        <>
            <rect x="2" y="5" width="20" height="14" rx="2" />
            <path d="M2 10h20M6 15h4" />
        </>
    ),
    relances: (
        <>
            <rect x="3" y="5" width="18" height="14" rx="2" />
            <path d="m3 7 9 6 9-6" />
        </>
    ),
    tiers: (
        <>
            <circle cx="9" cy="8" r="3.5" />
            <path d="M2.5 20a6.5 6.5 0 0 1 13 0" />
            <path d="M16 4.5a3.5 3.5 0 0 1 0 7M18 14.5a6.5 6.5 0 0 1 3.5 5.5" />
        </>
    ),
    crm: (
        <>
            <path d="m3 17 6-6 4 4 8-8" />
            <path d="M15 7h6v6" />
        </>
    ),
    portail: (
        <>
            <path d="M3 9 4.5 4h15L21 9" />
            <path d="M3 9a3 3 0 0 0 6 0 3 3 0 0 0 6 0 3 3 0 0 0 6 0" />
            <path d="M5 11.5V20h14v-8.5M10 20v-5h4v5" />
        </>
    ),
    achats: (
        <>
            <circle cx="9" cy="20" r="1.5" />
            <circle cx="18" cy="20" r="1.5" />
            <path d="M2 3h3l2.5 12h12l2-8H6.2" />
        </>
    ),
    catalogue: (
        <>
            <path d="m21 8-9-5-9 5v8l9 5 9-5z" />
            <path d="m3 8 9 5 9-5M12 13v8" />
        </>
    ),
    stock: (
        <>
            <path d="M3 21V9l9-5 9 5v12" />
            <path d="M7 21v-8h10v8M7 17h10" />
        </>
    ),
    tresorerie: (
        <>
            <path d="m3 10 9-6 9 6" />
            <path d="M5 10v8M9.5 10v8M14.5 10v8M19 10v8M3 21h18" />
        </>
    ),
    effets: (
        <>
            <path d="M14 3H6a1 1 0 0 0-1 1v16a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1V8z" />
            <path d="M14 3v5h5M9 13h6M9 17h6" />
        </>
    ),
    compta: (
        <>
            <path d="M12 3v18M7 21h10M5 7h14" />
            <path d="m5 7-3 7a3 3 0 0 0 6 0zM19 7l-3 7a3 3 0 0 0 6 0z" />
        </>
    ),
    rh: (
        <>
            <rect x="3" y="7" width="18" height="13" rx="2" />
            <path d="M8 7V5a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2M3 13h18" />
        </>
    ),
    reglages: (
        <>
            <path d="M4 6h10M18 6h2M4 12h4M12 12h8M4 18h12" />
            <circle cx="16" cy="6" r="2" />
            <circle cx="10" cy="12" r="2" />
            <circle cx="18" cy="18" r="2" />
        </>
    ),
    plateforme: <path d="M12 3 20 6v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6z" />,
    recherche: (
        <>
            <circle cx="11" cy="11" r="7" />
            <path d="m20 20-4-4" />
        </>
    ),
    plus: <path d="M12 5v14M5 12h14" />,
    menu: <path d="M4 6h16M4 12h16M4 18h16" />,
    fermer: <path d="M6 6l12 12M18 6 6 18" />,
    page: (
        <>
            <path d="M14 3H6a1 1 0 0 0-1 1v16a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1V8z" />
            <path d="M14 3v5h5" />
        </>
    ),
    // Orientées : elles pointent vers la FIN de la ligne (voir MIROIR).
    'chevron-fin': <path d="m9 6 6 6-6 6" />,
    deconnexion: (
        <>
            <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4" />
            <path d="m16 17 5-5-5-5M21 12H9" />
        </>
    ),
} satisfies Record<string, ReactNode>;

export type NomIcone = keyof typeof TRACES;

/**
 * Les icônes qui MONTRENT UN SENS (« vers la suite », « sortir ») : en arabe,
 * la ligne se lit de droite à gauche, elles se retournent donc. Par une
 * transformation SVG choisie selon la langue, et non par une classe `rtl:` —
 * en Tailwind 4, ces variantes ne s'appliquent pas aux transformations
 * (`translate`, `scale`) : la flèche serait restée tournée vers la droite.
 */
const MIROIR = new Set<NomIcone>(['chevron-fin', 'deconnexion']);

export default function Icone({ nom, className = 'size-4.5' }: { nom: NomIcone; className?: string }) {
    const { dir } = useLangue();
    const trace = TRACES[nom];

    return (
        <svg
            aria-hidden="true"
            focusable="false"
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            strokeWidth={1.75}
            strokeLinecap="round"
            strokeLinejoin="round"
            // Jamais écrasée par un parent en flex : une icône garde sa taille.
            className={`shrink-0 ${className}`}
        >
            {MIROIR.has(nom) && dir === 'rtl' ? <g transform="matrix(-1 0 0 1 24 0)">{trace}</g> : trace}
        </svg>
    );
}
