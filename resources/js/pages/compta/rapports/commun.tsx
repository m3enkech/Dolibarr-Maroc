import { useState, type ReactNode } from 'react';
import { isAxiosError } from 'axios';
import { api } from '@/lib/api';
import { montantGrille } from '@/pages/tresorerie/commun';

/*
 * Pièces communes aux états comptables : types de réponse, en-tête d'état
 * (titre, période, exports), cellules de montant et région défilante des
 * tableaux (guide « responsive-table »).
 *
 * Les états restent en FRANÇAIS (décision : la comptabilité n'est pas
 * traduite) ; la mise en page, elle, se retourne en arabe grâce aux classes
 * logiques (start/end, ps/pe).
 */

/** Écran en français : les messages du serveur aussi. */
export const EN_FRANCAIS = { headers: { 'Accept-Language': 'fr' } } as const;

export interface PeriodeApi {
    du: string;
    au: string;
    type: string;
    libelle: string;
}

/** Un montant comparé : la période, la référence, l'écart (null sans comparaison). */
export interface Triplet {
    montant: string;
    reference: string | null;
    ecart: string | null;
    ecart_pct: number | null;
}

export interface Meta {
    current_page: number;
    per_page: number;
    total: number;
    last_page: number;
}

/**
 * Isole un nombre de gauche à droite (LRI … PDI) : dans une page retournée
 * (arabe), « +12,5 % » se lirait sinon « % 12,5+ ». Invisible, et sans effet
 * sur l'alignement de la cellule.
 */
export const ltr = (texte: string) => `\u2066${texte}\u2069`;

export const nombre = (v: string | number | null | undefined) => (v === null || v === undefined ? 0 : typeof v === 'string' ? parseFloat(v) : v);

/** « 1.234,56 » sans la devise, « − » vrai signe moins ; « — » pour zéro quand `tiretSiNul`. */
export function montant(v: string | number | null | undefined, tiretSiNul = false): string {
    if (v === null || v === undefined) return '—';
    const n = nombre(v);
    if (tiretSiNul && Math.abs(n) < 0.005) return '—';

    return ltr(montantGrille(n));
}

/** « +12,5 % », « −3 % » ; « — » quand la référence est nulle. */
export function pourcentage(v: number | null | undefined, signe = true): string {
    if (v === null || v === undefined) return '—';
    const texte = Math.abs(v).toLocaleString('fr-MA', {
        maximumFractionDigits: 1,
    });

    return ltr(`${v < 0 ? '−' : signe && v > 0 ? '+' : ''}${texte} %`);
}

/**
 * Lecture d'un écart : « hausse » quand monter est favorable (produits,
 * résultats), « baisse » quand c'est descendre (charges), « neutre » quand
 * le sens ne dit rien seul (postes du bilan : plus de dettes, plus de stock…).
 */
export type SensEcart = 'hausse' | 'baisse' | 'neutre';

/** Couleur d'un écart selon ce qui est favorable ; le signe, lui, est toujours écrit. */
export const couleurEcart = (v: string | number | null | undefined, favorable: SensEcart = 'hausse') => {
    const n = nombre(v);
    if (favorable === 'neutre' || Math.abs(n) < 0.005) return 'text-slate-500';
    const bon = favorable === 'hausse' ? n > 0 : n < 0;

    return bon ? 'text-emerald-700' : 'text-red-700';
};

/** Écart signé « +1.200,00 » ; « — » sans comparaison ou sans écart. */
export function ecart(v: string | null): string {
    if (v === null) return '—';
    const n = nombre(v);
    if (Math.abs(n) < 0.005) return '—';

    return ltr(`${n > 0.004 ? '+' : ''}${montantGrille(n)}`);
}

/** « 31/12/2026 ». */
export const dateCourte = (iso: string | null | undefined) => {
    if (!iso) return '—';
    const [a, m, j] = iso.slice(0, 10).split('-');

    return `${j}/${m}/${a}`;
};

/* ------------------------------------------------------------------ */
/* Export PDF / Excel                                                  */
/* ------------------------------------------------------------------ */

/** Le nom de fichier proposé par le serveur (Content-Disposition), sinon un nom de repli. */
function nomFichier(entete: string | undefined, repli: string): string {
    if (!entete) return repli;
    const etoile = /filename\*=UTF-8''([^;]+)/i.exec(entete);
    if (etoile) return decodeURIComponent(etoile[1]);
    const simple = /filename="?([^";]+)"?/i.exec(entete);

    return simple ? simple[1] : repli;
}

/** Le message d'un refus d'export (422 : période trop large) ; la réponse est un Blob. */
async function messageErreur(erreur: unknown): Promise<string> {
    if (isAxiosError(erreur) && erreur.response?.data instanceof Blob) {
        try {
            const json = JSON.parse(await erreur.response.data.text()) as {
                message?: string;
                errors?: Record<string, string[]>;
            };
            const premier = json.errors ? Object.values(json.errors)[0]?.[0] : undefined;

            return premier ?? json.message ?? "L'export a échoué.";
        } catch {
            return "L'export a échoué.";
        }
    }

    return "L'export a échoué. Vérifiez la connexion et réessayez.";
}

/**
 * Les deux boutons d'export d'un état. Le fichier est demandé avec le jeton
 * (un simple lien n'en porterait pas), puis proposé au téléchargement.
 */
export function BoutonsExport({ chemin, params, nom }: { chemin: string; params: Record<string, string | number | undefined>; nom: string }) {
    const [enCours, setEnCours] = useState<'pdf' | 'xlsx' | null>(null);
    const [erreur, setErreur] = useState<string | null>(null);

    const exporter = async (format: 'pdf' | 'xlsx') => {
        setEnCours(format);
        setErreur(null);
        try {
            const reponse = await api.get<Blob>(chemin, {
                ...EN_FRANCAIS,
                params: { ...params, format },
                responseType: 'blob',
            });
            const url = URL.createObjectURL(reponse.data);
            const lien = document.createElement('a');
            lien.href = url;
            lien.download = nomFichier(reponse.headers['content-disposition'] as string | undefined, `${nom}.${format}`);
            lien.click();
            URL.revokeObjectURL(url);
        } catch (e) {
            setErreur(await messageErreur(e));
        } finally {
            setEnCours(null);
        }
    };

    const bouton =
        'inline-flex min-h-9 items-center gap-1.5 rounded-md border border-slate-300 bg-white px-3 text-sm font-medium text-slate-700 transition hover:bg-slate-50 disabled:opacity-60';

    return (
        <div className="flex flex-col items-end gap-1">
            <div className="flex flex-wrap gap-2">
                <button type="button" onClick={() => exporter('pdf')} disabled={enCours !== null} className={bouton}>
                    <span aria-hidden>⬇</span>
                    {enCours === 'pdf' ? 'Génération…' : 'Export PDF'}
                </button>
                <button type="button" onClick={() => exporter('xlsx')} disabled={enCours !== null} className={bouton}>
                    <span aria-hidden>⬇</span>
                    {enCours === 'xlsx' ? 'Génération…' : 'Export Excel'}
                </button>
            </div>
            <div role="alert">{erreur && <p className="max-w-xs text-end text-sm text-red-700">{erreur}</p>}</div>
        </div>
    );
}

/**
 * L'en-tête d'un état : son titre (h2, cible du focus), la période calculée
 * PAR LE SERVEUR (son libellé fait foi), la référence comparée, les exports.
 */
export function EnTeteEtat({
    id,
    titre,
    periode,
    reference,
    complement,
    exports,
}: {
    id: string;
    titre: string;
    periode?: PeriodeApi | null;
    reference?: PeriodeApi | null;
    complement?: ReactNode;
    exports?: ReactNode;
}) {
    return (
        <div className="flex flex-wrap items-start justify-between gap-3">
            <div className="min-w-0">
                <h2 id={id} className="text-lg font-semibold text-slate-900">
                    {titre}
                </h2>
                {periode && (
                    // <bdi> : une phrase française garde son ordre de lecture dans une page
                    // retournée (arabe), sans quitter le bord de début.
                    <p className="mt-0.5 text-sm text-slate-600">
                        <bdi>
                            <span className="font-medium text-slate-800">{periode.libelle}</span>
                            {/* Une période libre se nomme déjà par ses dates. */}
                            {periode.type !== 'libre' && (
                                <span className="text-slate-500">
                                    {' '}
                                    — du <span className="tabular-nums">{dateCourte(periode.du)}</span> au{' '}
                                    <span className="tabular-nums">{dateCourte(periode.au)}</span>
                                </span>
                            )}
                        </bdi>
                        {reference && (
                            <span className="block text-slate-500">
                                <bdi>
                                    Comparé à : {reference.libelle}
                                    {/* Une référence libre (arrêtée au même jour) se nomme déjà par ses dates. */}
                                    {reference.type !== 'libre' && (
                                        <>
                                            {' '}
                                            (<span className="tabular-nums">{dateCourte(reference.du)}</span> –{' '}
                                            <span className="tabular-nums">{dateCourte(reference.au)}</span>)
                                        </>
                                    )}
                                </bdi>
                            </span>
                        )}
                    </p>
                )}
                {complement}
            </div>
            {exports}
        </div>
    );
}

/**
 * Région défilante d'un tableau (guide « responsive-table ») : focalisable au
 * clavier, nommée par la légende du tableau, en-têtes collés en haut quand
 * `hauteurMax` borne la hauteur.
 */
export function RegionTableau({
    legendeId,
    children,
    hauteurMax = true,
    occupe = false,
}: {
    legendeId: string;
    children: ReactNode;
    hauteurMax?: boolean;
    occupe?: boolean;
}) {
    return (
        <div
            tabIndex={0}
            role="region"
            aria-labelledby={legendeId}
            aria-busy={occupe || undefined}
            // @container : les tableaux s'adaptent à la largeur de LEUR région
            // (guide « responsive-table »). Focus : un vrai contour, qui reste
            // en couleurs forcées (un anneau en box-shadow y disparaît).
            className={`@container overflow-auto rounded-xl bg-white shadow-sm focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-emerald-600 ${
                hauteurMax ? 'max-h-[75vh]' : ''
            } ${occupe ? 'opacity-60 transition-opacity' : ''}`}
        >
            {children}
        </div>
    );
}

/** Classes partagées : en-tête collant, cellule chiffrée. */
export const TH_COL = 'sticky top-0 z-10 bg-slate-50 px-3 py-2 text-xs font-semibold text-slate-600 border-b border-slate-200';
export const TD_NUM = 'whitespace-nowrap px-3 py-1.5 text-end tabular-nums';

export function EtatChargement({ texte = 'Calcul en cours…' }: { texte?: string }) {
    return (
        <div aria-busy="true" className="space-y-3">
            <p className="sr-only">{texte}</p>
            <div className="h-64 animate-pulse rounded-xl bg-white shadow-sm" aria-hidden />
        </div>
    );
}

export function EtatErreur({ erreur, onReessayer }: { erreur: unknown; onReessayer: () => void }) {
    // Un refus (période invalide, droit manquant) ne se règle pas en réessayant.
    const statut = isAxiosError(erreur) ? erreur.response?.status : undefined;
    const message =
        isAxiosError(erreur) && erreur.response?.status === 422
            ? ((erreur.response.data as { message?: string })?.message ?? 'Période invalide.')
            : isAxiosError(erreur) && erreur.response?.status === 403
              ? "Vous n'avez pas accès à cet état."
              : "L'état n'a pas pu être calculé.";

    return (
        <div role="alert" className="flex flex-wrap items-center gap-3 rounded-md bg-red-50 px-4 py-3 text-sm text-red-700">
            {message}
            {statut !== 422 && statut !== 403 && (
                <button type="button" onClick={onReessayer} className="font-medium underline">
                    Réessayer
                </button>
            )}
        </div>
    );
}
