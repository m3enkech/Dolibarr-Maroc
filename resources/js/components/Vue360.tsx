import type { ReactNode } from 'react';
import { Link, type To } from 'react-router-dom';

/*
 * Les briques communes des quatre vues « 360 » (tiers, pièce de vente,
 * produit, tableau de bord). AUCUN texte en dur : les libellés arrivent
 * traduits — ou non, la facturation restant en français — de l'appelant.
 */

export const CARTE = 'rounded-xl bg-white p-4 shadow-sm sm:p-5';

/** « 12.500 » → « 12,5 » ; null → « — ». Les quantités arrivent en « 0.000 ». */
export function quantite(valeur: string | number | null | undefined): string {
    if (valeur === null || valeur === undefined || valeur === '') return '—';
    const n = typeof valeur === 'string' ? parseFloat(valeur) : valeur;

    return Number.isNaN(n) ? '—' : new Intl.NumberFormat('fr-FR', { maximumFractionDigits: 3 }).format(n);
}

/** Un horodatage ISO, à l'heure du poste : « 14/12/2026 09:05 ». */
export function horodatage(iso: string | null | undefined): string {
    if (!iso) return '—';
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return iso;
    const z = (n: number) => String(n).padStart(2, '0');

    return `${z(d.getDate())}/${z(d.getMonth() + 1)}/${d.getFullYear()} ${z(d.getHours())}:${z(d.getMinutes())}`;
}

/** Pourcentage signé, une décimale : « +12,5 % ». */
export function pourcentage(v: number | null | undefined, signe = false): string {
    if (v === null || v === undefined) return '—';
    const texte = new Intl.NumberFormat('fr-FR', { maximumFractionDigits: 1 }).format(Math.abs(v));

    return `${signe ? (v > 0 ? '+' : v < 0 ? '−' : '') : v < 0 ? '−' : ''}${texte} %`;
}

type Ton = 'neutre' | 'bon' | 'alerte' | 'attention';

const TONS: Record<Ton, string> = {
    neutre: 'text-slate-900',
    bon: 'text-emerald-700',
    alerte: 'text-red-700',
    attention: 'text-amber-700',
};

/**
 * Un indicateur : libellé, valeur, une ligne de détail. En alerte, la carte
 * porte un liseré ET un symbole (⚠) : jamais la couleur seule.
 */
export function Indicateur({
    libelle,
    valeur,
    detail,
    ton = 'neutre',
    vers,
}: {
    libelle: string;
    valeur: ReactNode;
    detail?: ReactNode;
    ton?: Ton;
    vers?: To;
}) {
    const contenu = (
        <>
            <dt className="flex items-center justify-between gap-2 text-xs font-medium uppercase tracking-wide text-slate-500">
                <span>
                    {ton === 'alerte' && <span aria-hidden="true">⚠ </span>}
                    {libelle}
                </span>
                {vers && (
                    <span aria-hidden className="text-slate-400 transition group-hover:text-emerald-600 rtl:rotate-180">
                        →
                    </span>
                )}
            </dt>
            <dd className={`mt-1 text-xl font-semibold tabular-nums break-words ${TONS[ton]}`}>{valeur}</dd>
            {detail && <dd className="mt-1 text-xs text-slate-500">{detail}</dd>}
        </>
    );
    const cadre = `min-w-0 rounded-xl bg-white p-4 shadow-sm ${ton === 'alerte' ? 'border-s-4 border-red-600' : ''}`;

    // Chaque indicateur est sa propre liste de définition : un <dl> par carte,
    // ce que lit un lecteur d'écran comme « terme, valeur ».
    return vers ? (
        <Link
            to={vers}
            className={`group block ${cadre} ring-emerald-500 transition hover:ring-1 focus-visible:outline-none focus-visible:ring-2`}
        >
            <dl>{contenu}</dl>
        </Link>
    ) : (
        <dl className={cadre}>{contenu}</dl>
    );
}

/**
 * Une carte titrée : un <section> ouvert par son <h2>. Pas d'aria-labelledby :
 * nommée, chaque carte deviendrait un repère « region » et une page de dix
 * cartes noierait les vrais repères (guide accessibility, « Don't overuse
 * landmarks ») ; les titres suffisent à la parcourir.
 */
export function Carte({
    titre,
    action,
    children,
    className = '',
    sansMarge = false,
}: {
    titre: ReactNode;
    action?: ReactNode;
    children: ReactNode;
    className?: string;
    /** Le contenu va jusqu'aux bords (tableaux) : pas de marge intérieure. */
    sansMarge?: boolean;
}) {
    return (
        <section className={`min-w-0 rounded-xl bg-white shadow-sm ${sansMarge ? '' : 'p-4 sm:p-5'} ${className}`}>
            <div className={`flex flex-wrap items-center justify-between gap-2 ${sansMarge ? 'px-4 pt-4 sm:px-5' : ''}`}>
                <h2 className="font-medium text-slate-900">
                    {titre}
                </h2>
                {action}
            </div>
            <div className="mt-3">{children}</div>
        </section>
    );
}

/** Chargement : une région polie, des blocs gris à la place des cartes. */
export function Chargement({ libelle, blocs = 3 }: { libelle: string; blocs?: number }) {
    return (
        <div role="status" aria-live="polite" className="space-y-4">
            <span className="sr-only">{libelle}</span>
            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3" aria-hidden>
                {Array.from({ length: blocs }, (_, i) => (
                    <div key={i} className="h-24 animate-pulse rounded-xl bg-slate-200/70 motion-reduce:animate-none" />
                ))}
            </div>
        </div>
    );
}

/** Échec d'un appel : le dire, et proposer de réessayer. */
export function Erreur({ message, libelleReessayer, onReessayer }: { message: string; libelleReessayer: string; onReessayer: () => void }) {
    return (
        <p role="alert" className="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800">
            {message}
            <button type="button" onClick={onReessayer} className="ms-2 font-medium text-amber-900 underline">
                {libelleReessayer}
            </button>
        </p>
    );
}

/** Une liste vide se dit, en gris, sans cadre de plus. */
export function Vide({ children }: { children: ReactNode }) {
    return <p className="py-4 text-center text-sm text-slate-400">{children}</p>;
}
