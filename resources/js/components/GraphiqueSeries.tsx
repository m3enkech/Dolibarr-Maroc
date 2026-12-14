import { useId, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { useLangue } from '@/lib/langue';

/**
 * Une série du graphique : des BARRES (groupées par abscisse) ou une LIGNE.
 *
 * Couleurs validées (skill dataviz, `validate_palette.js`, fond blanc) :
 * vert #059669, orange #c2410c et bleu #2563eb (ΔE ≥ 9,4 au pire des
 * daltonismes, contraste ≥ 3:1). La
 * période N-1 reprend la teinte de sa série, éclaircie et cernée de la
 * teinte pleine (barres) ou en
 * pointillés (lignes) : elle se distingue sans couleur de plus, et la forme
 * (barre / ligne / tiret) double toujours la couleur.
 */
export type SerieGraphique = {
    cle: string;
    /** Déjà traduit par l'appelant (la facturation reste en français). */
    libelle: string;
    genre: 'barre' | 'ligne';
    couleur: string;
    pointille?: boolean;
    /**
     * Contour d'une barre de teinte claire (N-1) : la teinte seule n'offre
     * que 1,3:1 sur fond blanc, le contour plein atteint le 3:1 exigé d'un
     * élément graphique (WCAG 1.4.11).
     */
    contour?: string;
};

/** Une abscisse : un mois, une semaine… `null` : valeur inconnue, rien n'est tracé. */
export type PointGraphique = {
    cle: string;
    /** Sous l'axe : « oct. ». */
    court: string;
    /** Dans l'info-bulle et le tableau : « octobre 2026 ». */
    long: string;
    valeurs: Record<string, number | null>;
};

export const COULEURS = {
    principale: '#059669',
    principaleN1: '#a7f3d0',
    secondaire: '#2563eb',
    /** Orange 700 : une troisième grandeur (décaissements). Palette vert / orange / bleu validée. */
    tertiaire: '#c2410c',
    alerte: '#dc2626',
} as const;

/**
 * Graphique mensuel ou hebdomadaire, sans bibliothèque : barres groupées et
 * lignes sur UN SEUL axe (jamais deux échelles : les séries mélangées ici
 * sont toutes des montants, ou toutes des quantités).
 *
 * - Dessiné AU PIXEL dans la largeur mesurée : le texte garde sa taille, et
 *   quand les abscisses se serrent (téléphone), une sur deux est nommée — la
 *   dernière toujours.
 * - En arabe, le temps va de droite à gauche ; seules les abscisses sont
 *   retournées, pas le texte.
 * - Accessible sans la souris : l'image a un nom et une description, chaque
 *   colonne une info-bulle (cible de toute la hauteur, plus large que la
 *   barre), et toutes les valeurs sont dans un tableau lu par les lecteurs
 *   d'écran.
 * - `repere` : une ligne horizontale nommée (le seuil d'alerte de trésorerie) ;
 *   les points d'une ligne passés sous ce repère sont marqués en rouge, avec
 *   un symbole différent (losange) pour ne pas dépendre de la couleur.
 */
export default function GraphiqueSeries({
    points,
    series,
    titre,
    description,
    format,
    libelleAbscisse,
    hauteur = 200,
    repere,
}: {
    points: PointGraphique[];
    series: SerieGraphique[];
    titre: string;
    description?: string;
    /** Valeur lisible (montant, quantité) pour les info-bulles et le tableau. */
    format: (valeur: number) => string;
    /** En-tête de la première colonne du tableau masqué (« Mois », « Semaine »). */
    libelleAbscisse: string;
    hauteur?: number;
    repere?: { valeur: number; libelle: string };
}) {
    const { dir, langue } = useLangue();
    const ids = useId();
    const conteneur = useRef<HTMLDivElement>(null);
    const [W, setW] = useState(0);

    useLayoutEffect(() => {
        const element = conteneur.current;
        if (!element) return;
        setW(element.clientWidth);
        const observateur = new ResizeObserver(([entree]) => setW(Math.floor(entree.contentRect.width)));
        observateur.observe(element);

        return () => observateur.disconnect();
    }, []);

    const compact = useMemo(
        () => new Intl.NumberFormat(langue === 'ar' ? 'ar-MA' : 'fr', { notation: 'compact', maximumFractionDigits: 1 }),
        [langue],
    );

    const H = hauteur;
    const padAxe = 40;
    const padB = 22;
    const padT = 10;
    const n = points.length || 1;
    const rtl = dir === 'rtl';
    const zoneL = W - padAxe - 4;
    const slot = zoneL / n;
    const barres = series.filter((s) => s.genre === 'barre');
    const lignes = series.filter((s) => s.genre === 'ligne');
    // Des barres fines (au plus 24 px chacune), même sur un grand écran.
    const largeurGroupe = Math.min(slot * (barres.length > 1 ? 0.72 : 0.55), barres.length * 24 + 2 * (barres.length - 1));
    const bw = barres.length > 0 ? Math.max(2, (largeurGroupe - 2 * (barres.length - 1)) / barres.length) : 0;

    const toutes = points.flatMap((p) => series.map((s) => p.valeurs[s.cle])).filter((v): v is number => v !== null && v !== undefined);
    if (repere) toutes.push(repere.valeur);
    const max = Math.max(1, ...toutes);
    const min = Math.min(0, ...toutes);
    const y = (v: number) => padT + (H - padT - padB) * ((max - v) / (max - min || 1));

    // Abscisses depuis le bord de début, retournées en arabe ; l'axe des
    // valeurs est du côté du début de lecture.
    const debutZone = rtl ? 4 : padAxe;
    const xSlot = (i: number) => (rtl ? debutZone + zoneL - slot * (i + 1) : debutZone + slot * i);
    const centre = (i: number) => xSlot(i) + slot / 2;
    const pas = slot < 38 ? 2 : 1;
    const nomme = (i: number) => (points.length - 1 - i) % pas === 0;

    // Le zéro toujours nommé ; le maximum ; le minimum s'il est négatif, sinon
    // le milieu.
    const graduations = min < 0 ? [min, 0, max] : [0, max / 2, max];
    const xAxeTexte = rtl ? W - padAxe + 6 : padAxe - 6;

    const ligneSegments = (cle: string) => {
        // Une valeur inconnue coupe la ligne au lieu de la faire tomber à zéro.
        const segments: string[][] = [[]];
        points.forEach((p, i) => {
            const v = p.valeurs[cle];
            if (v === null || v === undefined) {
                if (segments[segments.length - 1].length > 0) segments.push([]);
            } else {
                segments[segments.length - 1].push(`${centre(i)},${y(v)}`);
            }
        });

        return segments.filter((s) => s.length > 0);
    };

    const sousRepere = (v: number | null | undefined) => repere !== undefined && v !== null && v !== undefined && v < repere.valeur;
    const valeurLue = (v: number | null | undefined) => (v === null || v === undefined ? '—' : format(v));

    return (
        <figure className="relative">
            <div ref={conteneur} className="min-w-0">
                {W > 0 ? (
                    <svg
                        viewBox={`0 0 ${W} ${H}`}
                        width={W}
                        height={H}
                        className="block"
                        role="img"
                        aria-label={titre}
                        aria-describedby={description ? `${ids}-desc` : undefined}
                    >
                        {description && <desc id={`${ids}-desc`}>{description}</desc>}
                        {graduations.map((g) => (
                            <g key={g}>
                                <line
                                    x1={debutZone}
                                    x2={debutZone + zoneL}
                                    y1={y(g)}
                                    y2={y(g)}
                                    stroke={g === 0 ? '#cbd5e1' : '#f1f5f9'}
                                    strokeWidth={1}
                                />
                                <text
                                    x={xAxeTexte}
                                    y={y(g) + 3}
                                    textAnchor={rtl ? 'start' : 'end'}
                                    className="fill-slate-400"
                                    fontSize={10}
                                >
                                    {compact.format(g)}
                                </text>
                            </g>
                        ))}

                        {repere && (
                            <g>
                                <line
                                    x1={debutZone}
                                    x2={debutZone + zoneL}
                                    y1={y(repere.valeur)}
                                    y2={y(repere.valeur)}
                                    stroke={COULEURS.alerte}
                                    strokeWidth={1.5}
                                    strokeDasharray="6 4"
                                />
                                <text
                                    x={rtl ? debutZone + 2 : debutZone + zoneL - 2}
                                    y={y(repere.valeur) - 4}
                                    textAnchor={rtl ? 'start' : 'end'}
                                    fontSize={10}
                                    className="fill-red-700"
                                >
                                    {repere.libelle}
                                </text>
                            </g>
                        )}

                        {points.map((p, i) => {
                            const debutGroupe = xSlot(i) + (slot - largeurGroupe) / 2;
                            const infobulle = [p.long, ...series.map((s) => `${s.libelle} : ${valeurLue(p.valeurs[s.cle])}`)].join('\n');

                            return (
                                <g key={p.cle}>
                                    {barres.map((s, j) => {
                                        const v = p.valeurs[s.cle];
                                        if (v === null || v === undefined) return null;
                                        const rang = rtl ? barres.length - 1 - j : j;
                                        const haut = y(Math.max(v, 0));
                                        const bas = y(Math.min(v, 0));

                                        return (
                                            <rect
                                                key={s.cle}
                                                x={debutGroupe + rang * (bw + 2)}
                                                y={haut}
                                                width={bw}
                                                height={Math.max(v === 0 ? 0 : 1, bas - haut)}
                                                rx={Math.min(3, bw / 2)}
                                                fill={v < 0 ? COULEURS.alerte : s.couleur}
                                                stroke={v < 0 ? undefined : s.contour}
                                                strokeWidth={s.contour ? 1 : undefined}
                                            />
                                        );
                                    })}
                                    {nomme(i) && (
                                        <text x={centre(i)} y={H - 6} textAnchor="middle" className="fill-slate-500" fontSize={11}>
                                            {p.court}
                                        </text>
                                    )}
                                    {/* Cible de survol de toute la colonne, transparente. */}
                                    <rect x={xSlot(i)} y={padT} width={slot} height={H - padT - padB} fill="transparent">
                                        <title>{infobulle}</title>
                                    </rect>
                                </g>
                            );
                        })}

                        {lignes.map((s) => (
                            <g key={s.cle} pointerEvents="none">
                                {ligneSegments(s.cle).map((seg, k) => (
                                    <polyline
                                        key={k}
                                        points={seg.join(' ')}
                                        fill="none"
                                        stroke={s.couleur}
                                        strokeWidth={2}
                                        strokeDasharray={s.pointille ? '5 4' : undefined}
                                        strokeLinejoin="round"
                                    />
                                ))}
                                {points.map((p, i) => {
                                    const v = p.valeurs[s.cle];
                                    if (v === null || v === undefined) return null;
                                    if (sousRepere(v)) {
                                        const cx = centre(i);
                                        const cy = y(v);

                                        return (
                                            <path
                                                key={p.cle}
                                                d={`M${cx},${cy - 5} L${cx + 5},${cy} L${cx},${cy + 5} L${cx - 5},${cy} Z`}
                                                fill={COULEURS.alerte}
                                                stroke="#fff"
                                                strokeWidth={1.5}
                                            />
                                        );
                                    }

                                    return s.pointille ? null : (
                                        <circle key={p.cle} cx={centre(i)} cy={y(v)} r={3.5} fill={s.couleur} stroke="#fff" strokeWidth={1.5} />
                                    );
                                })}
                            </g>
                        ))}
                    </svg>
                ) : (
                    <div style={{ height: H }} aria-hidden />
                )}

                {/* Légende : couleur ET forme (pavé, trait plein, tirets). */}
                <ul className="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-xs text-slate-600" aria-hidden>
                    {series.map((s) => (
                        <li key={s.cle} className="flex items-center gap-1.5">
                            {s.genre === 'barre' ? (
                                <span
                                    className="inline-block size-2.5 rounded-sm"
                                    style={{ background: s.couleur, border: s.contour ? `1px solid ${s.contour}` : undefined }}
                                />
                            ) : (
                                <span
                                    className="inline-block w-4 border-t-2"
                                    style={{ borderColor: s.couleur, borderStyle: s.pointille ? 'dashed' : 'solid' }}
                                />
                            )}
                            {s.libelle}
                        </li>
                    ))}
                    {repere && (
                        <li className="flex items-center gap-1.5">
                            <span className="inline-block w-4 border-t-2 border-dashed border-red-600" />
                            {repere.libelle}
                        </li>
                    )}
                </ul>
            </div>

            {/* Le tableau DANS un bloc sr-only, pas sr-only lui-même : un
                tableau ignore « width: 1px » et s'étalait hors de l'écran,
                élargissant la page d'un téléphone. */}
            <div className="sr-only">
            <table>
                <caption>{titre}</caption>
                <thead>
                    <tr>
                        <th scope="col">{libelleAbscisse}</th>
                        {series.map((s) => (
                            <th key={s.cle} scope="col">
                                {s.libelle}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody>
                    {points.map((p) => (
                        <tr key={p.cle}>
                            <th scope="row">{p.long}</th>
                            {series.map((s) => (
                                <td key={s.cle}>{valeurLue(p.valeurs[s.cle])}</td>
                            ))}
                        </tr>
                    ))}
                </tbody>
            </table>
            </div>
        </figure>
    );
}
