import { useId, type ReactNode } from 'react';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import GraphiqueBarres from '@/components/GraphiqueBarres';
import { api } from '@/lib/api';
import {
    BoutonsExport,
    couleurEcart,
    dateCourte,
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
} from '@/pages/compta/rapports/commun';
import type { Periode } from '@/pages/compta/rapports/periode';

type StatutMarge = 'complete' | 'partielle' | 'non_calculable';

interface Indicateurs {
    ca_ht: string;
    cout: string | null;
    marge: string | null;
    taux_marge: number | null;
    marge_statut: StatutMarge;
    ca_couvert_par_cout: string;
    reference_ca_ht: string | null;
    reference_marge: string | null;
    evolution_pct: number | null;
}

interface ReponseAnalyse {
    periode: PeriodeApi;
    reference: PeriodeApi | null;
    totaux: Indicateurs & {
        factures_ht: string;
        avoirs_ht: string;
        nb_factures: number;
        nb_avoirs: number;
        nb_clients: number;
    };
    par_mois: (Indicateurs & {
        mois: string;
        libelle: string;
        mois_reference: string;
        /** en_cours : comparé au même mois N-1 jusqu'au même jour (reference_jusquau) ; a_venir : pas d'évolution. */
        statut_mois: 'clos' | 'en_cours' | 'a_venir';
        reference_jusquau: string | null;
    })[];
    par_client: {
        top: {
            tiers_id: number;
            nom: string;
            ca_ht: string;
            part_pct: number | null;
            nb_factures: number;
            nb_avoirs: number;
            reference_ca_ht: string | null;
            evolution_pct: number | null;
        }[];
        reste: { nb_clients: number; ca_ht: string; part_pct: number | null };
        nb_clients: number;
    };
    par_produit: {
        top: (Indicateurs & {
            produit_id: number | null;
            code: string | null;
            nom: string;
            categorie: string | null;
            quantite: number;
            part_pct: number | null;
        })[];
        reste: Indicateurs & {
            nb_articles: number;
            quantite: number;
            part_pct: number | null;
        };
        nb_articles: number;
    };
    par_categorie: (Indicateurs & {
        categorie_id: number | null;
        nom: string;
        quantite: number;
        part_pct: number | null;
    })[];
    methode_marge: string;
}

/** La marge telle qu'elle est : chiffrée, « partielle » (dite), ou « non calculable » — jamais inventée. */
function Marge({ i }: { i: Indicateurs }) {
    if (i.marge === null) return <span className="text-xs text-slate-500">non calculable</span>;

    return (
        <>
            <span className={nombre(i.marge) < 0 ? 'text-red-700' : ''}>{montant(i.marge)}</span>
            {i.marge_statut === 'partielle' && <span className="block text-xs text-amber-700">partielle</span>}
        </>
    );
}

const quantite = (q: number) => q.toLocaleString('fr-MA', { maximumFractionDigits: 3 });

/**
 * Analyse des ventes HT (factures moins avoirs) sur la période : indicateurs,
 * CA mensuel comparé au même mois N-1 (graphique en barres + tableau), top
 * clients, top articles et catégories avec leur marge.
 *
 * LA MARGE N'EST JAMAIS INVENTÉE : sans prix d'achat elle est « non
 * calculable », avec un coût sur une partie seulement des lignes elle est
 * « partielle » et le dit. La méthode est rappelée sous les tableaux.
 */
export default function AnalyseVentes({ periode }: { periode: Periode }) {
    const ids = useId();
    const requete = useQuery({
        queryKey: ['ventes-analyse', periode.params],
        queryFn: async () =>
            (
                await api.get<ReponseAnalyse>('/ventes/analyse', {
                    ...EN_FRANCAIS,
                    params: periode.params,
                })
            ).data,
        placeholderData: keepPreviousData,
    });
    const r = requete.data;
    const compare = Boolean(r?.reference);
    const premierMois = r?.par_mois[0];
    const dernierMois = r?.par_mois[r.par_mois.length - 1];
    const serieMois = premierMois && dernierMois ? `de ${premierMois.libelle} à ${dernierMois.libelle}` : '';
    // La série couvre plus que la période (12 mois glissants) quand elle commence avant elle.
    const serieDeborde = Boolean(r && premierMois && `${premierMois.mois}-01` < r.periode.du.slice(0, 8) + '01');

    return (
        <section aria-labelledby={`${ids}-titre`} className="min-w-0 space-y-4">
            <EnTeteEtat
                id={`${ids}-titre`}
                titre="Analyse des ventes"
                periode={r?.periode}
                reference={r?.reference}
                exports={<BoutonsExport chemin="/ventes/analyse/export" params={periode.params} nom="Analyse des ventes" />}
            />

            {requete.isError ? (
                <EtatErreur erreur={requete.error} onReessayer={() => requete.refetch()} />
            ) : !r ? (
                <EtatChargement />
            ) : (
                <>
                    <dl className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                        <Kpi titre="Chiffre d'affaires HT" valeur={`${montant(r.totaux.ca_ht)} MAD`}>
                            {compare && (
                                <>
                                    Référence {montant(r.totaux.reference_ca_ht)}
                                    {r.totaux.evolution_pct !== null && (
                                        <>
                                            {' · '}
                                            <span className={couleurEcart(r.totaux.evolution_pct)}>{pourcentage(r.totaux.evolution_pct)}</span>
                                        </>
                                    )}
                                </>
                            )}
                        </Kpi>
                        <Kpi titre="Marge brute" valeur={r.totaux.marge === null ? 'non calculable' : `${montant(r.totaux.marge)} MAD`}>
                            {r.totaux.marge_statut === 'partielle' && `partielle : couvre ${montant(r.totaux.ca_couvert_par_cout)} de CA`}
                            {r.totaux.taux_marge !== null &&
                                r.totaux.marge_statut === 'complete' &&
                                `taux ${pourcentage(r.totaux.taux_marge, false)}`}
                        </Kpi>
                        <Kpi titre="Taux de marge" valeur={pourcentage(r.totaux.taux_marge, false)}>
                            {r.totaux.marge_statut === 'partielle' && 'sur les lignes au coût connu'}
                        </Kpi>
                        <Kpi titre="Factures / avoirs" valeur={`${r.totaux.nb_factures} / ${r.totaux.nb_avoirs}`}>
                            {r.totaux.nb_clients} client
                            {r.totaux.nb_clients > 1 ? 's' : ''} · avoirs {montant(r.totaux.avoirs_ht)}
                        </Kpi>
                    </dl>

                    <section aria-labelledby={`${ids}-mois`} className="min-w-0 rounded-xl bg-white p-4 shadow-sm">
                        <h3 id={`${ids}-mois`} className="font-semibold text-slate-800">
                            CA HT par mois
                        </h3>
                        {/* La série dit SES bornes : plus courte qu'un an, la période est montrée sur 12 mois glissants. */}
                        <p className="mb-2 text-sm text-slate-500">
                            <bdi>
                                {serieMois}
                                {serieDeborde && ' (12 derniers mois)'}
                            </bdi>
                        </p>
                        {/* Rogné : le tableau masqué (sr-only) du graphique garde la largeur de ses
                            colonnes et, positionné, élargissait la page sur un téléphone. */}
                        <div className="relative overflow-hidden">
                            <GraphiqueBarres
                                points={r.par_mois.map((m) => ({
                                    mois: m.mois,
                                    valeur: nombre(m.ca_ht),
                                    secondaire: nombre(m.reference_ca_ht),
                                }))}
                                titre={`CA HT par mois, ${serieMois}, comparé au même mois de l'année précédente`}
                                description={`Barres : CA HT du mois. Courbe : même mois un an plus tôt. Total ${montant(r.totaux.ca_ht)} MAD.`}
                                libelleValeur="CA HT du mois"
                                libelleSecondaire="Même mois N-1"
                                hauteur={200}
                            />
                        </div>
                        <details className="mt-3">
                            <summary className="cursor-pointer text-sm font-medium text-emerald-700">Voir les données du graphique</summary>
                            <div className="mt-2">
                                <RegionTableau legendeId={`${ids}-mois-legende`} hauteurMax={false}>
                                    <table className="w-full border-separate border-spacing-0 text-sm">
                                        <caption id={`${ids}-mois-legende`} className="sr-only">
                                            CA HT et marge par mois, comparés au même mois N-1, en MAD
                                        </caption>
                                        <thead>
                                            <tr>
                                                <th scope="col" className={`${TH_COL} text-start`}>
                                                    Mois
                                                </th>
                                                <th scope="col" className={`${TH_COL} text-end`}>
                                                    CA HT
                                                </th>
                                                <th scope="col" className={`${TH_COL} text-end`}>
                                                    Même mois N-1
                                                </th>
                                                <th scope="col" className={`${TH_COL} text-end`}>
                                                    Évolution
                                                </th>
                                                <th scope="col" className={`${TH_COL} text-end`}>
                                                    Marge
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {r.par_mois.map((m) => (
                                                <tr key={m.mois} className="*:border-t *:border-slate-100">
                                                    <th scope="row" className="whitespace-nowrap px-3 py-1.5 text-start font-normal">
                                                        {m.libelle}
                                                        {m.statut_mois === 'en_cours' && m.reference_jusquau && (
                                                            <span className="block text-xs text-slate-500">
                                                                en cours, N-1 au {dateCourte(m.reference_jusquau)}
                                                            </span>
                                                        )}
                                                        {m.statut_mois === 'a_venir' && <span className="block text-xs text-slate-500">à venir</span>}
                                                    </th>
                                                    <td className={TD_NUM}>{montant(m.ca_ht, true)}</td>
                                                    <td className={`${TD_NUM} text-slate-500`}>{montant(m.reference_ca_ht, true)}</td>
                                                    <td className={`${TD_NUM} ${couleurEcart(m.evolution_pct)}`}>{pourcentage(m.evolution_pct)}</td>
                                                    <td className={TD_NUM}>
                                                        <Marge i={m} />
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </RegionTableau>
                            </div>
                        </details>
                    </section>

                    <div className="grid gap-4 2xl:grid-cols-2">
                        <section aria-labelledby={`${ids}-clients`} className="min-w-0 space-y-2">
                            <h3 id={`${ids}-clients`} className="font-semibold text-slate-800">
                                Meilleurs clients <span className="text-sm font-normal text-slate-500">({r.par_client.nb_clients} au total)</span>
                            </h3>
                            <RegionTableau legendeId={`${ids}-clients-legende`} hauteurMax={false}>
                                <table className="w-full border-separate border-spacing-0 text-sm">
                                    <caption id={`${ids}-clients-legende`} className="sr-only">
                                        Meilleurs clients par CA HT, en MAD
                                    </caption>
                                    <thead>
                                        <tr>
                                            <th scope="col" className={`${TH_COL} start-0 z-20 min-w-44 text-start`}>
                                                Client
                                            </th>
                                            <th scope="col" className={`${TH_COL} text-end`}>
                                                CA HT
                                            </th>
                                            <th scope="col" className={`${TH_COL} text-end`}>
                                                Part
                                            </th>
                                            <th scope="col" className={`${TH_COL} text-end`}>
                                                Factures
                                            </th>
                                            {compare && (
                                                <th scope="col" className={`${TH_COL} text-end`}>
                                                    Évolution
                                                </th>
                                            )}
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {r.par_client.top.length === 0 && <Vide colonnes={compare ? 5 : 4} />}
                                        {r.par_client.top.map((c) => (
                                            <tr key={c.tiers_id} className="*:border-t *:border-slate-100">
                                                <th
                                                    scope="row"
                                                    className="sticky start-0 z-[1] max-w-56 truncate bg-white px-3 py-1.5 text-start font-normal"
                                                    title={c.nom}
                                                >
                                                    {c.nom}
                                                </th>
                                                <td className={TD_NUM}>{montant(c.ca_ht)}</td>
                                                <td className={`${TD_NUM} text-slate-500`}>{pourcentage(c.part_pct, false)}</td>
                                                <td className={`${TD_NUM} text-slate-500`}>
                                                    {c.nb_factures}
                                                    {c.nb_avoirs > 0 && ` (−${c.nb_avoirs} av.)`}
                                                </td>
                                                {compare && (
                                                    <td className={`${TD_NUM} ${couleurEcart(c.evolution_pct)}`}>{pourcentage(c.evolution_pct)}</td>
                                                )}
                                            </tr>
                                        ))}
                                        {r.par_client.reste.nb_clients > 0 && (
                                            <tr className="bg-slate-50 text-slate-600 *:border-t *:border-slate-200">
                                                <th scope="row" className="sticky start-0 z-[1] bg-slate-50 px-3 py-1.5 text-start font-normal">
                                                    Autres clients ({r.par_client.reste.nb_clients})
                                                </th>
                                                <td className={TD_NUM}>{montant(r.par_client.reste.ca_ht)}</td>
                                                <td className={TD_NUM}>{pourcentage(r.par_client.reste.part_pct, false)}</td>
                                                <td colSpan={compare ? 2 : 1} />
                                            </tr>
                                        )}
                                    </tbody>
                                </table>
                            </RegionTableau>
                        </section>

                        <section aria-labelledby={`${ids}-categories`} className="min-w-0 space-y-2">
                            <h3 id={`${ids}-categories`} className="font-semibold text-slate-800">
                                Par catégorie
                            </h3>
                            <TableIndicateurs
                                legende="Ventes par catégorie d'articles, avec marge, en MAD"
                                premiere="Catégorie"
                                compare={compare}
                                lignes={r.par_categorie.map((c) => ({
                                    cle: String(c.categorie_id ?? 'sans'),
                                    nom: c.nom,
                                    quantite: c.quantite,
                                    part: c.part_pct,
                                    i: c,
                                }))}
                            />
                        </section>
                    </div>

                    <section aria-labelledby={`${ids}-articles`} className="min-w-0 space-y-2">
                        <h3 id={`${ids}-articles`} className="font-semibold text-slate-800">
                            Meilleurs articles <span className="text-sm font-normal text-slate-500">({r.par_produit.nb_articles} au total)</span>
                        </h3>
                        <TableIndicateurs
                            legende="Meilleurs articles par CA HT, avec quantité et marge, en MAD"
                            premiere="Article"
                            compare={compare}
                            lignes={r.par_produit.top.map((p) => ({
                                cle: String(p.produit_id ?? 'libre'),
                                nom: p.nom,
                                detail: [p.code, p.categorie].filter(Boolean).join(' · '),
                                quantite: p.quantite,
                                part: p.part_pct,
                                i: p,
                            }))}
                            reste={
                                r.par_produit.reste.nb_articles > 0
                                    ? {
                                          nom: `Autres articles (${r.par_produit.reste.nb_articles})`,
                                          quantite: r.par_produit.reste.quantite,
                                          part: r.par_produit.reste.part_pct,
                                          i: r.par_produit.reste,
                                      }
                                    : undefined
                            }
                        />
                    </section>

                    <p className="text-xs text-slate-500">{r.methode_marge}</p>
                </>
            )}
        </section>
    );
}

function Kpi({ titre, valeur, children }: { titre: string; valeur: string; children?: ReactNode }) {
    return (
        <div className="min-w-0 rounded-xl bg-white px-3 py-2 shadow-sm">
            <dt className="text-xs text-slate-500">{titre}</dt>
            <dd className="truncate text-lg font-semibold tabular-nums text-slate-900">{valeur}</dd>
            {children && <dd className="text-xs tabular-nums text-slate-500">{children}</dd>}
        </div>
    );
}

function Vide({ colonnes }: { colonnes: number }) {
    return (
        <tr>
            <td colSpan={colonnes} className="px-4 py-6 text-center text-slate-500">
                Aucune vente sur la période.
            </td>
        </tr>
    );
}

function TableIndicateurs({
    legende,
    premiere,
    compare,
    lignes,
    reste,
}: {
    legende: string;
    premiere: string;
    compare: boolean;
    lignes: {
        cle: string;
        nom: string;
        detail?: string;
        quantite: number;
        part: number | null;
        i: Indicateurs;
    }[];
    reste?: {
        nom: string;
        quantite: number;
        part: number | null;
        i: Indicateurs;
    };
}) {
    const ids = useId();
    const colonnes = compare ? 7 : 6;

    return (
        <RegionTableau legendeId={`${ids}-legende`} hauteurMax={false}>
            <table className="w-full border-separate border-spacing-0 text-sm">
                <caption id={`${ids}-legende`} className="sr-only">
                    {legende}
                </caption>
                <thead>
                    <tr>
                        <th scope="col" className={`${TH_COL} start-0 z-20 min-w-44 text-start`}>
                            {premiere}
                        </th>
                        <th scope="col" className={`${TH_COL} text-end`}>
                            Qté
                        </th>
                        <th scope="col" className={`${TH_COL} text-end`}>
                            CA HT
                        </th>
                        <th scope="col" className={`${TH_COL} text-end`}>
                            Part
                        </th>
                        <th scope="col" className={`${TH_COL} text-end`}>
                            Marge
                        </th>
                        <th scope="col" className={`${TH_COL} text-end`}>
                            Taux
                        </th>
                        {compare && (
                            <th scope="col" className={`${TH_COL} text-end`}>
                                Évolution
                            </th>
                        )}
                    </tr>
                </thead>
                <tbody>
                    {lignes.length === 0 && <Vide colonnes={colonnes} />}
                    {lignes.map((l) => (
                        <tr key={l.cle} className="*:border-t *:border-slate-100">
                            <th scope="row" className="sticky start-0 z-[1] max-w-64 bg-white px-3 py-1.5 text-start font-normal">
                                <span className="block truncate" title={l.nom}>
                                    {l.nom}
                                </span>
                                {l.detail && <span className="block truncate text-xs text-slate-500">{l.detail}</span>}
                            </th>
                            <td className={`${TD_NUM} text-slate-600`}>{quantite(l.quantite)}</td>
                            <td className={TD_NUM}>{montant(l.i.ca_ht)}</td>
                            <td className={`${TD_NUM} text-slate-500`}>{pourcentage(l.part, false)}</td>
                            <td className={TD_NUM}>
                                <Marge i={l.i} />
                            </td>
                            <td className={`${TD_NUM} text-slate-600`}>{pourcentage(l.i.taux_marge, false)}</td>
                            {compare && <td className={`${TD_NUM} ${couleurEcart(l.i.evolution_pct)}`}>{pourcentage(l.i.evolution_pct)}</td>}
                        </tr>
                    ))}
                    {reste && (
                        <tr className="bg-slate-50 text-slate-600 *:border-t *:border-slate-200">
                            <th scope="row" className="sticky start-0 z-[1] bg-slate-50 px-3 py-1.5 text-start font-normal">
                                {reste.nom}
                            </th>
                            <td className={TD_NUM}>{quantite(reste.quantite)}</td>
                            <td className={TD_NUM}>{montant(reste.i.ca_ht)}</td>
                            <td className={TD_NUM}>{pourcentage(reste.part, false)}</td>
                            <td className={TD_NUM}>
                                <Marge i={reste.i} />
                            </td>
                            <td className={TD_NUM}>{pourcentage(reste.i.taux_marge, false)}</td>
                            {compare && <td />}
                        </tr>
                    )}
                </tbody>
            </table>
        </RegionTableau>
    );
}
