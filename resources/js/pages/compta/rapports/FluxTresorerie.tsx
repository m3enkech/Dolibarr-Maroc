import { useId } from 'react';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { api } from '@/lib/api';
import {
    BoutonsExport,
    EN_FRANCAIS,
    EnTeteEtat,
    EtatChargement,
    EtatErreur,
    montant,
    nombre,
    RegionTableau,
    TD_NUM,
    TH_COL,
    type PeriodeApi,
} from '@/pages/compta/rapports/commun';
import type { Periode } from '@/pages/compta/rapports/periode';

interface Colonne {
    solde_debut: string;
    encaissements: Record<string, string>;
    decaissements: Record<string, string>;
    total_encaissements: string;
    total_decaissements: string;
    flux_net: string;
    virements_internes: string;
    solde_fin: string;
}

interface MoisFlux extends Colonne {
    mois: string;
    libelle: string;
}

interface ReponseFlux {
    periode: PeriodeApi;
    comptes: {
        id: number;
        type: string;
        libelle: string;
        compte: { code: string | null; label: string | null };
    }[];
    categories: { cle: string; libelle: string }[];
    mois: MoisFlux[];
    totaux: Colonne;
    detail_charges: {
        code: string;
        label: string;
        total: string;
        mois: Record<string, string>;
    }[];
    controle: { solde_fin_position: string; coherent: boolean };
}

const MOIS_COURTS = ['janv.', 'févr.', 'mars', 'avr.', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'];
const moisCourt = (m: string) => `${MOIS_COURTS[Number(m.slice(5, 7)) - 1]} ${m.slice(0, 4)}`;

/**
 * Flux de trésorerie RÉELS, mois par mois : solde de début, encaissements et
 * décaissements ventilés par contrepartie, flux net, solde de fin. Même
 * lecture que le prévisionnel : rubriques en lignes, mois en colonnes, dans
 * une région défilante dont la première colonne reste collée.
 *
 * Une catégorie nulle sur toute la période n'a pas de ligne ; le contrôle
 * de cohérence avec la position de trésorerie est dit sous le tableau.
 */
export default function FluxTresorerie({ periode }: { periode: Periode }) {
    const ids = useId();
    const requete = useQuery({
        queryKey: ['compta-rapports', 'flux', periode.params],
        queryFn: async () =>
            (
                await api.get<ReponseFlux>('/compta/rapports/flux-tresorerie', {
                    ...EN_FRANCAIS,
                    params: periode.params,
                })
            ).data,
        placeholderData: keepPreviousData,
    });
    const r = requete.data;

    const LIGNE = 'sticky start-0 z-[1] min-w-44 px-3 py-1.5 text-start font-normal sm:min-w-56';

    const groupe = (sens: 'encaissements' | 'decaissements', titre: string, total: 'total_encaissements' | 'total_decaissements') => {
        if (!r) return null;
        const lignes = r.categories.filter((c) => nombre(r.totaux[sens][c.cle]) !== 0);

        return (
            <tbody>
                <tr className="bg-slate-50 *:border-t *:border-slate-200">
                    <th
                        scope="rowgroup"
                        colSpan={r.mois.length + 2}
                        className="px-0 py-1.5 text-start text-xs font-semibold uppercase tracking-wide text-slate-600"
                    >
                        <span className="sticky start-0 inline-block px-3">{titre}</span>
                    </th>
                </tr>
                {lignes.length === 0 && (
                    <tr>
                        <th scope="row" className={`${LIGNE} bg-white text-slate-400`}>
                            Aucun
                        </th>
                        <td colSpan={r.mois.length + 1} />
                    </tr>
                )}
                {lignes.map((c) => (
                    <tr key={c.cle} className="*:border-t *:border-slate-100">
                        <th scope="row" className={`${LIGNE} bg-white text-slate-700`}>
                            {c.libelle}
                        </th>
                        {r.mois.map((m) => (
                            <td key={m.mois} className={`${TD_NUM} text-slate-700`}>
                                {montant(m[sens][c.cle], true)}
                            </td>
                        ))}
                        <td className={`${TD_NUM} border-s border-slate-200 font-medium text-slate-900`}>{montant(r.totaux[sens][c.cle], true)}</td>
                    </tr>
                ))}
                <tr className="bg-slate-50 *:border-t *:border-slate-200">
                    <th scope="row" className={`${LIGNE} bg-slate-50 font-medium text-slate-900`}>
                        {sens === 'encaissements' ? 'Total des encaissements' : 'Total des décaissements'}
                    </th>
                    {r.mois.map((m) => (
                        <td key={m.mois} className={`${TD_NUM} font-medium text-slate-900`}>
                            {montant(m[total], true)}
                        </td>
                    ))}
                    <td className={`${TD_NUM} border-s border-slate-200 font-semibold text-slate-900`}>{montant(r.totaux[total])}</td>
                </tr>
            </tbody>
        );
    };

    const ligneSolde = (cle: 'solde_debut' | 'solde_fin' | 'flux_net' | 'virements_internes', libelle: string, fort: boolean) =>
        r && (
            <tr className={`${fort ? 'bg-slate-100 *:border-slate-300' : 'bg-white *:border-slate-200'} *:border-t`}>
                <th scope="row" className={`${LIGNE} ${fort ? 'bg-slate-100 font-semibold text-slate-900' : 'bg-white text-slate-700'}`}>
                    {libelle}
                </th>
                {r.mois.map((m) => (
                    <td key={m.mois} className={`${TD_NUM} ${fort ? 'font-semibold' : ''} ${nombre(m[cle]) < 0 ? 'text-red-700' : 'text-slate-900'}`}>
                        {montant(m[cle], cle === 'virements_internes')}
                    </td>
                ))}
                <td
                    className={`${TD_NUM} border-s border-slate-200 ${fort ? 'font-semibold' : ''} ${nombre(r.totaux[cle]) < 0 ? 'text-red-700' : 'text-slate-900'}`}
                >
                    {montant(r.totaux[cle], cle === 'virements_internes')}
                </td>
            </tr>
        );

    return (
        <section aria-labelledby={`${ids}-titre`} className="min-w-0 space-y-3">
            <EnTeteEtat
                id={`${ids}-titre`}
                titre="Flux de trésorerie"
                periode={r?.periode}
                complement={
                    r && (
                        <p className="text-sm text-slate-500">
                            {r.comptes.length === 0
                                ? 'Aucun compte de trésorerie.'
                                : `Banques et caisses : ${r.comptes.map((c) => c.libelle).join(', ')}.`}
                        </p>
                    )
                }
                exports={<BoutonsExport chemin="/compta/rapports/flux-tresorerie/export" params={periode.params} nom="Flux de trésorerie" />}
            />

            {requete.isError ? (
                <EtatErreur erreur={requete.error} onReessayer={() => requete.refetch()} />
            ) : !r ? (
                <EtatChargement />
            ) : (
                <>
                    <dl className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                        {[
                            ['Solde de début', r.totaux.solde_debut],
                            ['Encaissements', r.totaux.total_encaissements],
                            ['Décaissements', r.totaux.total_decaissements],
                            ['Solde de fin', r.totaux.solde_fin],
                        ].map(([t, v]) => (
                            <div key={t} className="min-w-0 rounded-xl bg-white px-3 py-2 shadow-sm">
                                <dt className="text-xs text-slate-500">{t}</dt>
                                <dd className={`truncate font-semibold tabular-nums ${nombre(v) < 0 ? 'text-red-700' : 'text-slate-900'}`}>
                                    {montant(v)}
                                </dd>
                            </div>
                        ))}
                    </dl>

                    <RegionTableau legendeId={`${ids}-legende`} hauteurMax={false} occupe={requete.isFetching}>
                        <table className="w-full border-separate border-spacing-0 text-sm">
                            <caption id={`${ids}-legende`} className="sr-only">
                                Flux de trésorerie par mois, {r.periode.libelle}, en MAD : solde de début, encaissements et décaissements par
                                catégorie, flux net, solde de fin
                            </caption>
                            <thead>
                                <tr>
                                    <th scope="col" className={`${TH_COL} start-0 z-20 text-start`}>
                                        Mois
                                    </th>
                                    {r.mois.map((m) => (
                                        <th key={m.mois} scope="col" className={`${TH_COL} min-w-28 whitespace-nowrap text-end`}>
                                            <abbr title={m.libelle} className="no-underline">
                                                {moisCourt(m.mois)}
                                            </abbr>
                                        </th>
                                    ))}
                                    <th scope="col" className={`${TH_COL} min-w-28 border-s text-end`}>
                                        Période
                                    </th>
                                </tr>
                            </thead>
                            <tbody>{ligneSolde('solde_debut', 'Solde de début', true)}</tbody>
                            {groupe('encaissements', 'Encaissements', 'total_encaissements')}
                            {groupe('decaissements', 'Décaissements', 'total_decaissements')}
                            <tbody>
                                {ligneSolde('flux_net', 'Flux net', false)}
                                {nombre(r.totaux.virements_internes) !== 0 && ligneSolde('virements_internes', 'Virements internes (neutres)', false)}
                                {ligneSolde('solde_fin', 'Solde de fin', true)}
                            </tbody>
                        </table>
                    </RegionTableau>

                    <p
                        className={`rounded-md px-4 py-2 text-sm ${r.controle.coherent ? 'bg-emerald-50 text-emerald-800' : 'bg-amber-50 text-amber-900'}`}
                    >
                        <span aria-hidden>{r.controle.coherent ? '✓ ' : '⚠ '}</span>
                        {r.controle.coherent
                            ? `Concorde avec la position de trésorerie au ${r.periode.au.split('-').reverse().join('/')} (${montant(r.controle.solde_fin_position)}).`
                            : `Écart avec la position de trésorerie (${montant(r.controle.solde_fin_position)}) : des écritures de trésorerie sortent du périmètre des fiches banques et caisses.`}
                    </p>

                    {r.detail_charges.length > 0 && (
                        <details className="rounded-xl bg-white shadow-sm">
                            <summary className="cursor-pointer px-4 py-3 font-medium text-slate-800">
                                Détail des charges payées par compte ({r.detail_charges.length})
                            </summary>
                            <div className="px-0 pb-3">
                                <RegionTableau legendeId={`${ids}-charges`} hauteurMax={false}>
                                    <table className="w-full border-separate border-spacing-0 text-sm">
                                        <caption id={`${ids}-charges`} className="sr-only">
                                            Charges payées par compte et par mois, en MAD
                                        </caption>
                                        <thead>
                                            <tr>
                                                <th scope="col" className={`${TH_COL} start-0 z-20 text-start`}>
                                                    Compte
                                                </th>
                                                {r.mois.map((m) => (
                                                    <th key={m.mois} scope="col" className={`${TH_COL} min-w-28 whitespace-nowrap text-end`}>
                                                        {moisCourt(m.mois)}
                                                    </th>
                                                ))}
                                                <th scope="col" className={`${TH_COL} min-w-28 border-s text-end`}>
                                                    Total
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {r.detail_charges.map((c) => (
                                                <tr key={c.code} className="*:border-t *:border-slate-100">
                                                    <th scope="row" className={`${LIGNE} bg-white text-slate-700`}>
                                                        <span className="me-2 font-mono text-xs">{c.code}</span>
                                                        {c.label}
                                                    </th>
                                                    {r.mois.map((m) => (
                                                        <td key={m.mois} className={`${TD_NUM} text-slate-700`}>
                                                            {montant(c.mois[m.mois], true)}
                                                        </td>
                                                    ))}
                                                    <td className={`${TD_NUM} border-s border-slate-200 font-medium`}>{montant(c.total)}</td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </RegionTableau>
                            </div>
                        </details>
                    )}
                    <p className="text-xs text-slate-500">
                        Mouvements réels des comptes de banque et de caisse, ventilés selon la contrepartie de l'écriture ; à-nouveaux exclus ;
                        virements entre banques et caisses neutres. Montants en MAD.
                    </p>
                </>
            )}
        </section>
    );
}
