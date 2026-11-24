import { useId, useLayoutEffect, useRef, useState } from 'react';
import { formatMAD } from '@/lib/format';
import { useLangue } from '@/lib/langue';
import { dateFr, graduationsCompactes, jourMoisFr, moisCourtFr, moisLongFr } from '@/pages/tresorerie/commun';
import type { PointSerie } from '@/types';

/**
 * Courbe du solde d'une banque, d'une caisse ou de toute la trésorerie : un
 * point par jour (90) ou par mois (12), le solde en fin de période.
 *
 * UNE COURBE, PAS DES BARRES. Un solde est un niveau, pas un flux : la
 * question est « où en est-on, et où va-t-on », que des barres posées sur
 * zéro écrasent — 3,87 M MAD qui varient de 50 000 dessineraient douze
 * barres identiques. L'axe vertical part donc du plus bas au plus haut de la
 * période ; le zéro n'est tracé que quand la courbe le franchit, et ce qui
 * passe dessous (un découvert) est en rouge.
 *
 * Même mécanique que GraphiqueBarres au pixel : la boîte de dessin prend la
 * largeur MESURÉE de la carte, le texte garde sa taille sur un téléphone, et
 * seuls quelques repères de date sont nommés quand les points se serrent. En
 * arabe le temps va de droite à gauche, comme le reste de l'application ;
 * seules les abscisses (et l'ancrage du texte) sont retournées, à la main,
 * dans un dessin posé en `direction: ltr`.
 *
 * ACCESSIBLE SANS LA SOURIS : l'image a un nom et un résumé visible (solde
 * final, variation), et chaque période est dans un tableau que lisent les
 * lecteurs d'écran — sous un ancêtre positionné, sinon le tableau sr-only se
 * place par rapport à la page et l'allonge.
 */
export default function GraphiqueSolde({
    points,
    pas,
    titre,
    hauteur = 200,
}: {
    points: PointSerie[];
    pas: 'jour' | 'mois';
    /** Nom accessible du dessin, et légende du tableau des valeurs. */
    titre: string;
    hauteur?: number;
}) {
    const { dir } = useLangue();
    // L'identifiant sert dans url(#…) : on n'y garde que des caractères sûrs,
    // le format de useId (deux-points, guillemets) variant selon les versions.
    const ids = useId().replace(/[^a-zA-Z0-9_-]/g, '');
    const conteneur = useRef<HTMLDivElement>(null);
    const [W, setW] = useState(0);

    // Mesurée AVANT de peindre : une première image à zéro de large clignoterait.
    useLayoutEffect(() => {
        const element = conteneur.current;
        if (!element) return;

        setW(element.clientWidth);
        const observateur = new ResizeObserver(([entree]) => setW(Math.floor(entree.contentRect.width)));
        observateur.observe(element);

        return () => observateur.disconnect();
    }, []);

    const soldes = points.map((p) => parseFloat(p.solde));
    const n = soldes.length;
    const plusBas = Math.min(...soldes);
    const plusHaut = Math.max(...soldes);
    const franchitZero = plusBas < 0 && plusHaut > 0;

    // Marge de 8 % au-dessus et au-dessous : une courbe collée aux bords se
    // lit mal ; une courbe plate (aucun mouvement) se pose au milieu.
    const ecart = plusHaut - plusBas || Math.max(1, Math.abs(plusHaut));
    const min = plusBas - ecart * 0.08;
    const max = plusHaut + ecart * 0.08;

    const H = hauteur;
    const margeAxe = 52; // graduations du montant, côté début de ligne
    const padB = 22;
    const padT = 10;
    const padFin = 8;
    const largeurUtile = Math.max(0, W - margeAxe - padFin);
    const rtl = dir === 'rtl';

    const y = (v: number) => padT + (H - padT - padB) * ((max - v) / (max - min));
    const xGauche = (i: number) => margeAxe + (n > 1 ? (largeurUtile * i) / (n - 1) : largeurUtile / 2);
    const x = (i: number) => (rtl ? W - xGauche(i) : xGauche(i));

    // Un repère de date demande ~44 px : on en nomme un sur `pasLibelle`,
    // comptés depuis le dernier pour que la période en cours soit nommée.
    const espace = n > 1 ? largeurUtile / (n - 1) : largeurUtile;
    const pasLibelle = Math.max(1, Math.ceil(44 / Math.max(espace, 1)));
    const nomme = (i: number) => (n - 1 - i) % pasLibelle === 0;
    const libelleAxe = (p: PointSerie) => (pas === 'mois' ? moisCourtFr(p.periode) : jourMoisFr(p.fin));
    const libelleLong = (p: PointSerie) => (pas === 'mois' ? moisLongFr(p.periode) : dateFr(p.fin));

    const trace = soldes.map((s, i) => `${i === 0 ? 'M' : 'L'}${x(i).toFixed(1)},${y(s).toFixed(1)}`).join(' ');
    // Une seule graduation pour une courbe plate : trois fois le même montant
    // ne disent rien de plus.
    const graduations = plusHaut === plusBas ? [plusHaut] : [plusHaut, (plusHaut + plusBas) / 2, plusBas];
    const libellesGraduations = graduationsCompactes(graduations);
    const xAxe = rtl ? W - 4 : 4;

    // Ce qui passe sous zéro est repeint en rouge : la même courbe, découpée
    // par un rectangle qui ne laisse voir que la zone négative.
    const zeroY = y(0);

    const dernier = points[n - 1];
    const variation = n > 0 ? soldes[n - 1] - (soldes[0] - parseFloat(points[0].entrees) + parseFloat(points[0].sorties)) : 0;

    return (
        <figure className="relative">
            <div ref={conteneur} className="min-w-0">
                {W > 0 && n > 0 ? (
                    <svg
                        viewBox={`0 0 ${W} ${H}`}
                        width={W}
                        height={H}
                        className="block"
                        // Abscisses et ancres du texte sont retournées À LA MAIN
                        // pour l'arabe : le dessin se lit donc de gauche à droite.
                        // Hérité de <html dir="rtl">, `direction` retournait une
                        // seconde fois start/end — graduations hors du dessin,
                        // dernière date coupée.
                        style={{ direction: 'ltr' }}
                        role="img"
                        aria-label={titre}
                    >
                        <defs>
                            <clipPath id={`${ids}-negatif`}>
                                <rect x={0} y={zeroY} width={W} height={Math.max(0, H - zeroY)} />
                            </clipPath>
                        </defs>

                        {graduations.map((v, i) => (
                            <g key={i}>
                                <line
                                    x1={rtl ? padFin : margeAxe}
                                    x2={rtl ? W - margeAxe : W - padFin}
                                    y1={y(v)}
                                    y2={y(v)}
                                    stroke="#f1f5f9"
                                    strokeWidth={1}
                                />
                                <text
                                    x={xAxe}
                                    y={y(v) + 4}
                                    textAnchor={rtl ? 'end' : 'start'}
                                    className="fill-slate-400"
                                    fontSize={11}
                                >
                                    {libellesGraduations[i]}
                                </text>
                            </g>
                        ))}

                        {franchitZero && (
                            <line
                                x1={rtl ? padFin : margeAxe}
                                x2={rtl ? W - margeAxe : W - padFin}
                                y1={zeroY}
                                y2={zeroY}
                                stroke="#fda4af"
                                strokeDasharray="4 3"
                                strokeWidth={1}
                            />
                        )}

                        <path d={trace} fill="none" stroke="#059669" strokeWidth={2} strokeLinejoin="round" strokeLinecap="round" />
                        {plusBas < 0 && (
                            <path
                                d={trace}
                                fill="none"
                                stroke="#e11d48"
                                strokeWidth={2}
                                strokeLinejoin="round"
                                strokeLinecap="round"
                                clipPath={`url(#${ids}-negatif)`}
                            />
                        )}

                        {/* Le dernier point, le solde du jour : marqué. */}
                        <circle cx={x(n - 1)} cy={y(soldes[n - 1])} r={3.5} fill={soldes[n - 1] < 0 ? '#e11d48' : '#059669'} />

                        {points.map((p, i) =>
                            nomme(i) ? (
                                <text
                                    key={`l-${p.periode}`}
                                    x={x(i)}
                                    y={H - 6}
                                    // Les bords : ancré vers l'intérieur, sinon le
                                    // libellé du dernier point sort du dessin.
                                    textAnchor={i === n - 1 ? (rtl ? 'start' : 'end') : 'middle'}
                                    className="fill-slate-400"
                                    fontSize={11}
                                >
                                    {libelleAxe(p)}
                                </text>
                            ) : null,
                        )}

                        {/* Zones de survol, une par point : l'info-bulle dit la date et le solde. */}
                        {points.map((p, i) => {
                            const largeur = n > 1 ? largeurUtile / (n - 1) : largeurUtile;

                            return (
                                <rect
                                    key={`z-${p.periode}`}
                                    x={x(i) - largeur / 2}
                                    y={padT}
                                    width={largeur}
                                    height={H - padT - padB}
                                    fill="transparent"
                                >
                                    <title>{`${libelleLong(p)} : ${formatMAD(p.solde)}`}</title>
                                </rect>
                            );
                        })}
                    </svg>
                ) : (
                    // Avant la première mesure : la place, sans dessin.
                    <div style={{ height: H }} aria-hidden />
                )}
            </div>

            {dernier && (
                <figcaption className="mt-2 text-xs text-slate-500">
                    {titre} — solde au {dateFr(dernier.fin)} :{' '}
                    <span className={`font-medium tabular-nums ${soldes[n - 1] < 0 ? 'text-red-600' : 'text-slate-700'}`}>
                        {formatMAD(dernier.solde)}
                    </span>
                    {' · '}variation sur la période :{' '}
                    <span className="tabular-nums">
                        {variation > 0.004 ? '+' : ''}
                        {formatMAD(variation)}
                    </span>
                </figcaption>
            )}

            {/* Dans un BLOC sr-only, pas sur la table : une table ne descend pas
                sous la largeur de son contenu, et la sienne (quatre colonnes)
                débordait de 80 px sur un téléphone, faisant défiler la page. */}
            <div className="sr-only">
                <table>
                    <caption>{titre}</caption>
                    <thead>
                        <tr>
                            <th scope="col">{pas === 'mois' ? 'Mois' : 'Jour'}</th>
                            <th scope="col">Entrées</th>
                            <th scope="col">Sorties</th>
                            <th scope="col">Solde en fin de période</th>
                        </tr>
                    </thead>
                    <tbody>
                        {points.map((p) => (
                            <tr key={p.periode}>
                                <th scope="row">{libelleLong(p)}</th>
                                <td>{formatMAD(p.entrees)}</td>
                                <td>{formatMAD(p.sorties)}</td>
                                <td>{formatMAD(p.solde)}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </figure>
    );
}
