import { useId, type ReactNode } from 'react';
import { Link, type To } from 'react-router-dom';

/**
 * Une ligne de liste en CARTE, pour les téléphones (< 40 rem).
 *
 * Guide « responsive-table » : sous une certaine largeur, un tableau de six
 * colonnes ne se lit plus — on le fait défiler de côté (et l'on perd l'en-tête
 * de vue) ou on l'écrase. Les listes PRINCIPALES (ventes, achats, produits,
 * effets, relances) passent donc en cartes empilées, une par ligne, avec
 * l'essentiel seulement :
 *
 *     CODE ··························· [statut]
 *     Client / fournisseur / nom
 *     date · détail                     MONTANT
 *     [actions]
 *
 * Deux rendus (tableau au bureau, cartes au téléphone, choisis par
 * useMediaQuery(MEDIA_SM)) plutôt qu'un tableau restylé en blocs par CSS : les
 * cartes ne montrent pas les mêmes choses (pas de colonne TVA, le montant mis
 * en avant), et un <table> passé en `display: block` perd sa sémantique dans
 * certains lecteurs d'écran.
 *
 * TOUTE LA CARTE SE TOUCHE quand elle mène quelque part (`vers`) ou ouvre un
 * aperçu (`onOuvrir`) : le titre est le seul lien ou bouton, étiré sur la
 * carte par un pseudo-élément (`after:inset-0`) — une seule cible, un seul nom
 * accessible, et pas de lien imbriqué dans un autre. Ce nom est « CODE titre »
 * (aria-labelledby) : cinq factures d'un même client ne donnent pas, dans la
 * liste des liens d'un lecteur d'écran, cinq « Société X » indiscernables. Les `actions`, posées
 * au-dessus (`relative z-10`), restent des cibles distinctes.
 */
export default function CarteLigne({
    code,
    etat,
    titre,
    details,
    montant,
    actions,
    vers,
    onOuvrir,
    choisie = false,
}: {
    code: ReactNode;
    etat?: ReactNode;
    titre: ReactNode;
    details?: ReactNode;
    montant?: ReactNode;
    actions?: ReactNode;
    vers?: To;
    onOuvrir?: () => void;
    choisie?: boolean;
}) {
    const id = useId();
    const idCode = `${id}-code`;
    const idTitre = `${id}-titre`;
    const nom = `${idCode} ${idTitre}`;
    const etire =
        'text-start after:absolute after:inset-0 after:rounded-xl focus-visible:outline-none focus-visible:after:outline-2 focus-visible:after:outline-emerald-500';

    const titreInteractif =
        vers !== undefined ? (
            <Link to={vers} id={idTitre} aria-labelledby={nom} className={etire}>
                {titre}
            </Link>
        ) : onOuvrir ? (
            <button
                type="button"
                id={idTitre}
                aria-labelledby={nom}
                onClick={onOuvrir}
                aria-current={choisie || undefined}
                className={etire}
            >
                {titre}
            </button>
        ) : (
            titre
        );

    return (
        <li
            className={`relative rounded-xl p-3 shadow-sm ring-1 transition ${
                choisie ? 'bg-emerald-50 ring-emerald-300' : 'bg-white ring-slate-200/70'
            }`}
        >
            <div className="flex items-start justify-between gap-2">
                <span id={idCode} className="min-w-0 break-all font-mono text-xs font-medium text-emerald-700">
                    {code}
                </span>
                {etat && <span className="shrink-0">{etat}</span>}
            </div>
            <p className="mt-1 min-w-0 break-words font-medium text-slate-900">{titreInteractif}</p>
            {(details || montant) && (
                <div className="mt-1 flex flex-wrap items-end justify-between gap-x-3 gap-y-1">
                    <div className="min-w-0 text-sm text-slate-500">{details}</div>
                    {montant && <div className="ms-auto text-base font-semibold tabular-nums text-slate-900">{montant}</div>}
                </div>
            )}
            {actions && <div className="relative z-10 mt-2 flex flex-wrap items-center gap-2">{actions}</div>}
        </li>
    );
}

/** La pile de cartes, nommée comme le tableau qu'elle remplace. */
export function ListeCartes({ etiquette, children }: { etiquette: string; children: ReactNode }) {
    return (
        <ul aria-label={etiquette} className="space-y-2">
            {children}
        </ul>
    );
}

/** Message (chargement, liste vide) à la place des cartes. */
export function CartesVides({ children }: { children: ReactNode }) {
    return <p className="rounded-xl bg-white px-4 py-8 text-center text-sm text-slate-400 shadow-sm">{children}</p>;
}
