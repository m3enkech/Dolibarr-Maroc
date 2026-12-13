import { Fragment, useId, useState } from 'react';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { api } from '@/lib/api';
import { useLangue } from '@/lib/langue';
import {
    BoutonsExport,
    couleurEcart,
    dateCourte,
    ecart,
    EN_FRANCAIS,
    EnTeteEtat,
    EtatChargement,
    EtatErreur,
    montant,
    nombre,
    pourcentage,
    RegionTableau,
    TD_NUM,
    TH_COL,
    type PeriodeApi,
    type SensEcart,
    type Triplet,
} from '@/pages/compta/rapports/commun';
import type { Periode } from '@/pages/compta/rapports/periode';

interface CompteEtat extends Triplet {
    compte_id: number | null;
    code: string | null;
    label: string;
    nature: 'brut' | 'amortissement' | 'calcule';
}

interface Rubrique extends Triplet {
    code: string;
    libelle: string;
    brut?: string;
    amortissements?: string;
    comptes: CompteEtat[];
}

interface Masse extends Triplet {
    cle: string;
    numero?: string | null;
    libelle: string;
    sens?: string | null;
    rubriques: Rubrique[];
}

type LigneCpc =
    | ({ type: 'masse' } & Masse)
    | ({
          type: 'resultat';
          cle: string;
          numero: string;
          libelle: string;
      } & Triplet);

interface ReponseCpc {
    periode: PeriodeApi;
    reference: PeriodeApi | null;
    etat: LigneCpc[];
    resultat_net: Triplet;
}

interface ReponseBilan {
    periode: PeriodeApi;
    reference: PeriodeApi | null;
    au: string;
    reference_au: string | null;
    actif: Masse[];
    passif: Masse[];
    totaux: { actif: Triplet; passif: Triplet };
    resultat_exercice: Triplet;
    exercice_du_resultat: number;
    equilibre: boolean;
    ecart: string;
    avertissements: string[];
}

/**
 * CPC et bilan CGNC détaillés : masses → rubriques → comptes, chaque niveau
 * REPLIABLE (bouton aria-expanded dans l'en-tête de ligne), avec la période,
 * la référence et l'écart en colonnes quand une comparaison est demandée.
 *
 * Un seul tableau par état, aux lignes repliables, plutôt qu'un tableau par
 * masse : les colonnes restent alignées d'une masse à l'autre et les soldes
 * intermédiaires du CPC s'intercalent à leur place CGNC. Les résultats sont
 * mis en évidence par un fond, un trait et la graisse, et leur signe est
 * toujours écrit (pas seulement la couleur).
 */
export default function EtatsFinanciers({ periode }: { periode: Periode }) {
    return (
        <div className="space-y-8">
            <Cpc periode={periode} />
            <Bilan periode={periode} />
        </div>
    );
}

/** Ouverture des masses et rubriques : masses ouvertes, rubriques fermées par défaut. */
function useDepliage() {
    const [fermees, setFermees] = useState<Set<string>>(new Set());
    const [ouvertes, setOuvertes] = useState<Set<string>>(new Set());
    const basculer = (ensemble: Set<string>, cle: string) => {
        const suivant = new Set(ensemble);
        if (suivant.has(cle)) suivant.delete(cle);
        else suivant.add(cle);

        return suivant;
    };

    return {
        masseOuverte: (cle: string) => !fermees.has(cle),
        rubriqueOuverte: (cle: string) => ouvertes.has(cle),
        basculerMasse: (cle: string) => setFermees((f) => basculer(f, cle)),
        basculerRubrique: (cle: string) => setOuvertes((o) => basculer(o, cle)),
        toutDeplier: (rubriques: string[]) => {
            setFermees(new Set());
            setOuvertes(new Set(rubriques));
        },
        toutReplier: (masses: string[]) => {
            setFermees(new Set(masses));
            setOuvertes(new Set());
        },
    };
}

type Depliage = ReturnType<typeof useDepliage>;

export function Chevron({ ouvert }: { ouvert: boolean }) {
    // Fermé, il montre la suite de la ligne (la gauche en arabe) ; ouvert, le bas.
    const { dir } = useLangue();

    return (
        <span
            aria-hidden
            className={`inline-block w-3 shrink-0 text-slate-400 transition-transform motion-reduce:transition-none ${
                ouvert ? 'rotate-90' : dir === 'rtl' ? 'rotate-180' : ''
            }`}
        >
            ▸
        </span>
    );
}

/** Hausse favorable pour un produit ou un résultat, baisse pour une charge ; neutre au bilan. */
const sensMasse = (m: Masse, prefixe: string): SensEcart => (prefixe !== 'cpc' ? 'neutre' : m.sens === 'charge' ? 'baisse' : 'hausse');

/**
 * Les cellules chiffrées d'une ligne : période, puis référence, écart et % si
 * comparé. La couleur de l'écart suit `favorable` ; sous 28rem de région,
 * l'écart en valeur s'efface (l'écart % suffit).
 */
function Cellules({ t, compare, classe = '', favorable = 'hausse' }: { t: Triplet; compare: boolean; classe?: string; favorable?: SensEcart }) {
    // Les cellules d'écart prennent la graisse de la ligne, pas sa couleur de
    // texte : deux classes text-* se disputeraient, et l'écart doit garder la sienne.
    const couleur = couleurEcart(t.ecart, favorable);
    const sansCouleur = classe
        .split(' ')
        .filter((c) => !/^text-(?!xs|sm|base|lg|xl)/.test(c))
        .join(' ');

    return (
        <>
            <td className={`${TD_NUM} ${classe}`}>{montant(t.montant, true)}</td>
            {compare && (
                <>
                    <td className={`${TD_NUM} text-slate-500 ${classe}`}>{montant(t.reference, true)}</td>
                    <td className={`${TD_NUM} @max-md:hidden ${sansCouleur} ${couleur}`}>{ecart(t.ecart)}</td>
                    <td className={`${TD_NUM} ${sansCouleur} ${couleur}`}>{pourcentage(t.ecart_pct)}</td>
                </>
            )}
        </>
    );
}

function EnTetesColonnes({
    compare,
    premiere,
    libellePeriode,
    libelleReference,
}: {
    compare: boolean;
    premiere: string;
    libellePeriode: string;
    libelleReference?: string;
}) {
    return (
        <thead>
            <tr>
                {/* Sur un téléphone, la colonne collée ne prend plus les deux tiers de la largeur. */}
                <th scope="col" className={`${TH_COL} start-0 z-20 min-w-56 text-start @max-md:min-w-36`}>
                    {premiere}
                </th>
                <th scope="col" className={`${TH_COL} min-w-28 text-end`}>
                    {libellePeriode}
                </th>
                {compare && (
                    <>
                        <th scope="col" className={`${TH_COL} min-w-28 text-end`}>
                            {libelleReference ?? 'Référence'}
                        </th>
                        <th scope="col" className={`${TH_COL} min-w-28 text-end @max-md:hidden`}>
                            Écart
                        </th>
                        <th scope="col" className={`${TH_COL} min-w-20 text-end`}>
                            Écart %
                        </th>
                    </>
                )}
            </tr>
        </thead>
    );
}

/** Une masse, ses rubriques et ses comptes : un <tbody> dont la première ligne replie le reste. */
function LignesMasse({ masse, prefixe, compare, d }: { masse: Masse; prefixe: string; compare: boolean; d: Depliage }) {
    const cleMasse = `${prefixe}-${masse.cle}`;
    const ouverte = d.masseOuverte(cleMasse);
    const colonnes = compare ? 5 : 2;
    const favorable = sensMasse(masse, prefixe);

    return (
        <tbody>
            <tr className="bg-slate-50 *:border-t *:border-slate-200">
                <th scope="row" className="sticky start-0 z-[1] bg-slate-50 px-1 py-1 text-start font-semibold text-slate-900">
                    <button
                        type="button"
                        aria-expanded={ouverte}
                        onClick={() => d.basculerMasse(cleMasse)}
                        className="flex w-full items-center gap-2 rounded px-2 py-1 text-start hover:bg-slate-100"
                    >
                        <Chevron ouvert={ouverte} />
                        <span>
                            {masse.numero && <span className="me-1.5 text-slate-500">{masse.numero}.</span>}
                            {masse.libelle}
                        </span>
                    </button>
                </th>
                <Cellules t={masse} compare={compare} classe="font-semibold text-slate-900" favorable={favorable} />
            </tr>
            {ouverte && masse.rubriques.length === 0 && (
                <tr>
                    <td colSpan={colonnes} className="px-10 py-1.5 text-sm text-slate-400">
                        Aucun montant.
                    </td>
                </tr>
            )}
            {ouverte &&
                masse.rubriques.map((r) => {
                    const cleRubrique = `${cleMasse}-${r.code}`;
                    const rubriqueOuverte = d.rubriqueOuverte(cleRubrique);
                    // Les lignes calculées (résultat de l'exercice) ne sont pas des comptes.
                    const nbComptes = r.comptes.filter((c) => c.nature !== 'calcule').length;

                    return (
                        <Fragment key={r.code}>
                            <tr className="*:border-t *:border-slate-100">
                                <th scope="row" className="sticky start-0 z-[1] bg-white py-0.5 ps-5 pe-1 text-start font-normal text-slate-800">
                                    <button
                                        type="button"
                                        aria-expanded={rubriqueOuverte}
                                        onClick={() => d.basculerRubrique(cleRubrique)}
                                        className="flex w-full items-start gap-2 rounded px-2 py-1 text-start hover:bg-slate-50"
                                    >
                                        <Chevron ouvert={rubriqueOuverte} />
                                        <span className="min-w-0">
                                            {r.libelle}
                                            {nbComptes > 0 && (
                                                <span className="text-xs text-slate-500">
                                                    {' '}
                                                    · {nbComptes} compte
                                                    {nbComptes > 1 ? 's' : ''}
                                                </span>
                                            )}
                                            {r.brut !== undefined && (
                                                <span className="block text-xs text-slate-500">
                                                    Brut {montant(r.brut)} − amortissements et provisions {montant(r.amortissements)}
                                                </span>
                                            )}
                                        </span>
                                    </button>
                                </th>
                                <Cellules t={r} compare={compare} classe="text-slate-800" favorable={favorable} />
                            </tr>
                            {rubriqueOuverte &&
                                r.comptes.map((c, i) => (
                                    <tr key={c.code ?? `calcule-${i}`} className="text-sm *:border-t *:border-slate-50">
                                        <th
                                            scope="row"
                                            className="sticky start-0 z-[1] bg-white py-1 ps-14 pe-3 text-start font-normal text-slate-600"
                                        >
                                            {c.code && <span className="me-2 font-mono text-xs text-slate-500">{c.code}</span>}
                                            {c.label}
                                            {c.nature === 'amortissement' && (
                                                <span className="text-xs text-slate-500"> (amortissement, en déduction)</span>
                                            )}
                                            {c.nature === 'calcule' && <span className="text-xs text-slate-500"> (calculé)</span>}
                                        </th>
                                        <Cellules t={c} compare={compare} classe="text-slate-600" favorable={favorable} />
                                    </tr>
                                ))}
                        </Fragment>
                    );
                })}
        </tbody>
    );
}

function BoutonsDepliage({ masses, prefixe, d }: { masses: Masse[]; prefixe: string; d: Depliage }) {
    const bouton = 'rounded px-2 py-1 text-sm font-medium text-emerald-700 hover:bg-emerald-50';

    return (
        <div className="flex flex-wrap gap-1">
            <button
                type="button"
                className={bouton}
                onClick={() => d.toutDeplier(masses.flatMap((m) => m.rubriques.map((r) => `${prefixe}-${m.cle}-${r.code}`)))}
            >
                Tout déplier
            </button>
            <button type="button" className={bouton} onClick={() => d.toutReplier(masses.map((m) => `${prefixe}-${m.cle}`))}>
                Tout replier
            </button>
        </div>
    );
}

function Cpc({ periode }: { periode: Periode }) {
    const ids = useId();
    const d = useDepliage();
    const requete = useQuery({
        queryKey: ['compta-rapports', 'cpc', periode.params],
        queryFn: async () =>
            (
                await api.get<ReponseCpc>('/compta/rapports/cpc', {
                    ...EN_FRANCAIS,
                    params: periode.params,
                })
            ).data,
        placeholderData: keepPreviousData,
    });
    const r = requete.data;
    const compare = Boolean(r?.reference);
    const masses = (r?.etat.filter((l) => l.type === 'masse') ?? []) as Masse[];
    const net = r ? nombre(r.resultat_net.montant) : 0;

    return (
        <section aria-labelledby={`${ids}-titre`} className="min-w-0 space-y-3">
            <EnTeteEtat
                id={`${ids}-titre`}
                titre="Compte de produits et charges (CPC)"
                periode={r?.periode}
                reference={r?.reference}
                exports={<BoutonsExport chemin="/compta/rapports/cpc/export" params={periode.params} nom="CPC" />}
            />

            {requete.isError ? (
                <EtatErreur erreur={requete.error} onReessayer={() => requete.refetch()} />
            ) : !r ? (
                <EtatChargement />
            ) : (
                <>
                    {/* Le résultat net, dit en tête : c'est la ligne que l'on vient chercher. */}
                    <div className={`rounded-xl border-s-4 px-4 py-3 ${net >= 0 ? 'border-emerald-600 bg-emerald-50' : 'border-red-600 bg-red-50'}`}>
                        <p className="text-sm text-slate-700">Résultat net {net >= 0 ? '(bénéfice)' : '(perte)'}</p>
                        <p className={`text-2xl font-bold tabular-nums ${net >= 0 ? 'text-emerald-800' : 'text-red-700'}`}>
                            {montant(r.resultat_net.montant)} <span className="text-base font-medium">MAD</span>
                        </p>
                        {compare && (
                            <p className="text-sm text-slate-600">
                                <bdi>
                                    Référence : <span className="tabular-nums">{montant(r.resultat_net.reference)}</span> · écart{' '}
                                    <span className={`tabular-nums ${couleurEcart(r.resultat_net.ecart)}`}>
                                        {ecart(r.resultat_net.ecart)} ({pourcentage(r.resultat_net.ecart_pct)})
                                    </span>
                                </bdi>
                            </p>
                        )}
                    </div>

                    <BoutonsDepliage masses={masses} prefixe="cpc" d={d} />

                    <RegionTableau legendeId={`${ids}-legende`} occupe={requete.isFetching}>
                        <table className="w-full border-separate border-spacing-0 text-sm">
                            <caption id={`${ids}-legende`} className="sr-only">
                                CPC, {r.periode.libelle}, en MAD : masses, rubriques et comptes
                                {compare ? `, comparés à ${r.reference?.libelle}` : ''}
                            </caption>
                            <EnTetesColonnes
                                compare={compare}
                                premiere="Rubrique"
                                libellePeriode={r.periode.libelle}
                                libelleReference={r.reference?.libelle}
                            />
                            {r.etat.map((ligne) =>
                                ligne.type === 'masse' ? (
                                    <LignesMasse key={ligne.cle} masse={ligne} prefixe="cpc" compare={compare} d={d} />
                                ) : (
                                    <tbody key={ligne.cle}>
                                        <tr
                                            className={`*:border-t-2 ${
                                                ligne.cle === 'resultat_net'
                                                    ? 'bg-emerald-100 *:border-emerald-600'
                                                    : 'bg-emerald-50 *:border-emerald-300'
                                            }`}
                                        >
                                            <th
                                                scope="row"
                                                className={`sticky start-0 z-[1] px-3 py-2 text-start font-bold text-slate-900 ${
                                                    ligne.cle === 'resultat_net' ? 'bg-emerald-100' : 'bg-emerald-50'
                                                }`}
                                            >
                                                <span className="me-1.5 text-slate-500">{ligne.numero}.</span>
                                                {ligne.libelle}
                                            </th>
                                            <Cellules
                                                t={ligne}
                                                compare={compare}
                                                classe={`font-bold ${nombre(ligne.montant) < 0 ? 'text-red-700' : 'text-slate-900'}`}
                                            />
                                        </tr>
                                    </tbody>
                                ),
                            )}
                        </table>
                    </RegionTableau>
                    <p className="text-xs text-slate-500">
                        Mouvements des classes 6 et 7 de la période, hors à-nouveaux et hors écriture de détermination du résultat. Montants en MAD ;
                        « — » : aucun montant.
                    </p>
                </>
            )}
        </section>
    );
}

function TableBilan({
    titre,
    masses,
    total,
    prefixe,
    compare,
    au,
    referenceAu,
}: {
    titre: string;
    masses: Masse[];
    total: Triplet;
    prefixe: string;
    compare: boolean;
    au: string;
    referenceAu: string | null;
}) {
    const ids = useId();
    // Un état de dépliage PAR tableau : « Tout replier » de l'actif ne touche pas au passif.
    const d = useDepliage();

    return (
        <div className="min-w-0 space-y-2">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h3 className="font-semibold text-slate-800">{titre}</h3>
                <BoutonsDepliage masses={masses} prefixe={prefixe} d={d} />
            </div>
            <RegionTableau legendeId={`${ids}-legende`}>
                <table className="w-full border-separate border-spacing-0 text-sm">
                    <caption id={`${ids}-legende`} className="sr-only">
                        Bilan, {titre.toLowerCase()} au {dateCourte(au)}, en MAD (montants nets)
                    </caption>
                    <EnTetesColonnes
                        compare={compare}
                        premiere={titre}
                        libellePeriode={`Net au ${dateCourte(au)}`}
                        libelleReference={referenceAu ? `Net au ${dateCourte(referenceAu)}` : undefined}
                    />
                    {masses.map((m) => (
                        <LignesMasse key={m.cle} masse={m} prefixe={prefixe} compare={compare} d={d} />
                    ))}
                    <tfoot>
                        <tr className="bg-slate-100 *:border-t-2 *:border-slate-400">
                            <th scope="row" className="sticky start-0 z-[1] bg-slate-100 px-3 py-2 text-start font-bold text-slate-900">
                                Total {titre.toLowerCase()}
                            </th>
                            <Cellules t={total} compare={compare} classe="font-bold text-slate-900" favorable="neutre" />
                        </tr>
                    </tfoot>
                </table>
            </RegionTableau>
        </div>
    );
}

function Bilan({ periode }: { periode: Periode }) {
    const ids = useId();
    const requete = useQuery({
        queryKey: ['compta-rapports', 'bilan', periode.params],
        queryFn: async () =>
            (
                await api.get<ReponseBilan>('/compta/rapports/bilan', {
                    ...EN_FRANCAIS,
                    params: periode.params,
                })
            ).data,
        placeholderData: keepPreviousData,
    });
    const r = requete.data;
    const compare = Boolean(r?.reference);
    const resultat = r ? nombre(r.resultat_exercice.montant) : 0;

    return (
        <section aria-labelledby={`${ids}-titre`} className="min-w-0 space-y-3">
            <EnTeteEtat
                id={`${ids}-titre`}
                titre={r ? `Bilan au ${dateCourte(r.au)}` : 'Bilan'}
                complement={
                    r && (
                        <p className="text-sm text-slate-500">
                            Cumul de toutes les écritures jusqu'à cette date.
                            {r.reference_au && ` Comparé au ${dateCourte(r.reference_au)}.`}
                        </p>
                    )
                }
                exports={<BoutonsExport chemin="/compta/rapports/bilan/export" params={periode.params} nom="Bilan" />}
            />

            {requete.isError ? (
                <EtatErreur erreur={requete.error} onReessayer={() => requete.refetch()} />
            ) : !r ? (
                <EtatChargement />
            ) : (
                <>
                    <div className="grid gap-3 sm:grid-cols-2">
                        <div
                            className={`rounded-xl border-s-4 px-4 py-3 ${r.equilibre ? 'border-emerald-600 bg-emerald-50 text-emerald-900' : 'border-red-600 bg-red-50 text-red-800'}`}
                        >
                            <p className="font-semibold">
                                <span aria-hidden>{r.equilibre ? '✓ ' : '⚠ '}</span>
                                {r.equilibre ? 'Bilan équilibré' : 'Bilan déséquilibré'}
                            </p>
                            <p className="text-sm">
                                <bdi>
                                    Actif <span className="tabular-nums">{montant(r.totaux.actif.montant)}</span>
                                    {r.equilibre ? ' = ' : ' ≠ '}
                                    passif <span className="tabular-nums">{montant(r.totaux.passif.montant)}</span>
                                    {!r.equilibre && (
                                        <>
                                            {' '}
                                            — écart <span className="tabular-nums">{montant(r.ecart)}</span>
                                        </>
                                    )}
                                </bdi>
                            </p>
                        </div>
                        <div
                            className={`rounded-xl border-s-4 px-4 py-3 ${resultat >= 0 ? 'border-emerald-600 bg-white' : 'border-red-600 bg-white'} shadow-sm`}
                        >
                            <p className="text-sm text-slate-600">
                                Résultat de l'exercice {r.exercice_du_resultat} {resultat >= 0 ? '(bénéfice)' : '(perte)'}
                            </p>
                            <p className={`text-xl font-bold tabular-nums ${resultat >= 0 ? 'text-emerald-800' : 'text-red-700'}`}>
                                {montant(r.resultat_exercice.montant)} <span className="text-sm font-medium">MAD</span>
                            </p>
                        </div>
                    </div>

                    {r.avertissements.length > 0 && (
                        <ul className="space-y-1 rounded-md bg-amber-50 px-4 py-2 text-sm text-amber-900">
                            {r.avertissements.map((a) => (
                                <li key={a}>
                                    <span aria-hidden>⚠ </span>
                                    {a}
                                </li>
                            ))}
                        </ul>
                    )}

                    <div className="grid gap-6 2xl:grid-cols-2">
                        <TableBilan
                            titre="Actif"
                            masses={r.actif}
                            total={r.totaux.actif}
                            prefixe="actif"
                            compare={compare}
                            au={r.au}
                            referenceAu={r.reference_au}
                        />
                        <TableBilan
                            titre="Passif"
                            masses={r.passif}
                            total={r.totaux.passif}
                            prefixe="passif"
                            compare={compare}
                            au={r.au}
                            referenceAu={r.reference_au}
                        />
                    </div>
                </>
            )}
        </section>
    );
}
