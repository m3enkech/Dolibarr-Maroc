import { useEffect, useId, useRef, useState } from 'react';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { useSearchParams } from 'react-router-dom';
import Pagination from '@/components/Pagination';
import { api } from '@/lib/api';
import {
    BoutonsExport,
    dateCourte,
    EN_FRANCAIS,
    EnTeteEtat,
    EtatChargement,
    EtatErreur,
    montant,
    RegionTableau,
    TD_NUM,
    TH_COL,
    type Meta,
    type PeriodeApi,
} from '@/pages/compta/rapports/commun';
import { Chevron } from '@/pages/compta/rapports/EtatsFinanciers';
import type { Periode } from '@/pages/compta/rapports/periode';

interface RecapJournal {
    code: string;
    libelle: string;
    nb_ecritures: number;
    total_debit: string;
    total_credit: string;
    equilibre: boolean;
}

interface LigneJournal {
    id: number;
    compte: { id: number; code: string; label: string } | null;
    tiers: { id: number; nom: string } | null;
    libelle: string | null;
    debit: string;
    credit: string;
    lettrage: string | null;
}

interface EcritureJournal {
    id: number;
    journal: string;
    numero: string;
    date: string;
    libelle: string | null;
    reference: string | null;
    total_debit: string;
    total_credit: string;
    equilibree: boolean;
    lignes: LigneJournal[];
}

interface ReponseJournaux {
    periode: PeriodeApi;
    journal: string | null;
    journaux: RecapJournal[];
    data: EcritureJournal[];
    totaux: { debit: string; credit: string; equilibre: boolean };
    /** ecriture_trouvee : null sans écriture visée ; sinon, si elle est dans la période et le journal choisis. */
    meta: Meta & { ecriture_trouvee: boolean | null };
}

/**
 * Journaux : le récapitulatif par journal (nombre d'écritures, totaux,
 * équilibre), puis les écritures de la période, chacune DÉPLIABLE sur ses
 * lignes. Les à-nouveaux de clôture paraissent dans le journal AN.
 *
 * Venue du grand livre (`?ecriture=…`), l'écriture visée est dépliée et
 * amenée à l'écran. Le SERVEUR choisit la page qui la contient (un jour
 * chargé dépasse vite une page) ; s'il ne la trouve pas, on le dit.
 */
export default function Journaux({ periode }: { periode: Periode }) {
    const ids = useId();
    const [searchParams, setSearchParams] = useSearchParams();
    const journal = /^[A-Z]{2,5}$/.test(searchParams.get('journal') ?? '') ? (searchParams.get('journal') as string) : '';
    const page = Math.max(1, Number(searchParams.get('page')) || 1);
    const parPage = [15, 25, 50, 100].includes(Number(searchParams.get('par_page'))) ? Number(searchParams.get('par_page')) : 50;
    const visee = Number(searchParams.get('ecriture')) || null;
    const [ouvertes, setOuvertes] = useState<Set<number>>(() => new Set(visee ? [visee] : []));
    // Une nouvelle écriture visée (lien du grand livre) s'ouvre aussi.
    useEffect(() => {
        if (visee) setOuvertes((o) => new Set(o).add(visee));
    }, [visee]);
    const cible = useRef<HTMLTableSectionElement>(null);

    const modifier = (valeurs: Record<string, string>) =>
        setSearchParams(
            (p) => {
                const s = new URLSearchParams(p);
                for (const [cle, v] of Object.entries(valeurs)) {
                    if (v) s.set(cle, v);
                    else s.delete(cle);
                }

                return s;
            },
            { replace: true },
        );

    const filtres = { ...periode.params, ...(journal ? { journal } : {}) };
    const requete = useQuery({
        queryKey: ['compta-rapports', 'journaux', filtres, page, parPage, visee],
        queryFn: async () =>
            (
                await api.get<ReponseJournaux>('/compta/rapports/journaux', {
                    ...EN_FRANCAIS,
                    params: { ...filtres, page, par_page: parPage, ...(visee ? { ecriture: visee } : {}) },
                })
            ).data,
        placeholderData: keepPreviousData,
    });
    const r = requete.data;

    // L'écriture visée, amenée à l'écran une fois chargée.
    const chargee = Boolean(r?.data.some((e) => e.id === visee));
    useEffect(() => {
        if (chargee) cible.current?.scrollIntoView({ block: 'center' });
    }, [chargee]);

    const basculer = (id: number) =>
        setOuvertes((o) => {
            const suivant = new Set(o);
            if (suivant.has(id)) suivant.delete(id);
            else suivant.add(id);

            return suivant;
        });

    const champ =
        'rounded-md border border-slate-300 bg-white px-2.5 py-1.5 text-sm focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500';

    return (
        <section aria-labelledby={`${ids}-titre`} className="min-w-0 space-y-3">
            <EnTeteEtat
                id={`${ids}-titre`}
                titre={journal ? `Journal ${journal}` : 'Journaux'}
                periode={r?.periode}
                exports={<BoutonsExport chemin="/compta/rapports/journaux/export" params={filtres} nom="Journaux" />}
            />

            <div className="flex flex-col">
                <label htmlFor={`${ids}-journal`} className="text-xs font-medium text-slate-600">
                    Journal
                </label>
                <select
                    id={`${ids}-journal`}
                    value={journal}
                    onChange={(e) =>
                        modifier({
                            journal: e.target.value,
                            page: '',
                            ecriture: '',
                        })
                    }
                    className={`${champ} w-fit max-w-full pe-8`}
                >
                    <option value="">Tous les journaux</option>
                    {(r?.journaux ?? []).map((j) => (
                        <option key={j.code} value={j.code}>
                            {j.code} — {j.libelle} ({j.nb_ecritures})
                        </option>
                    ))}
                </select>
            </div>

            {requete.isError ? (
                <EtatErreur erreur={requete.error} onReessayer={() => requete.refetch()} />
            ) : !r ? (
                <EtatChargement />
            ) : (
                <>
                    <RegionTableau legendeId={`${ids}-recap`} hauteurMax={false}>
                        <table className="w-full border-separate border-spacing-0 text-sm">
                            <caption id={`${ids}-recap`} className="px-3 pt-3 text-start font-semibold text-slate-800">
                                Récapitulatif par journal
                            </caption>
                            <thead>
                                <tr>
                                    <th scope="col" className={`${TH_COL} text-start`}>
                                        Journal
                                    </th>
                                    <th scope="col" className={`${TH_COL} text-end`}>
                                        Écritures
                                    </th>
                                    <th scope="col" className={`${TH_COL} min-w-28 text-end`}>
                                        Débit
                                    </th>
                                    <th scope="col" className={`${TH_COL} min-w-28 text-end`}>
                                        Crédit
                                    </th>
                                    <th scope="col" className={`${TH_COL} text-start`}>
                                        Contrôle
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {r.journaux.map((j) => (
                                    <tr key={j.code} className={`*:border-t *:border-slate-100 ${j.code === journal ? 'bg-emerald-50' : ''}`}>
                                        <th scope="row" className="px-3 py-1.5 text-start font-normal">
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    modifier({
                                                        journal: j.code === journal ? '' : j.code,
                                                        page: '',
                                                        ecriture: '',
                                                    })
                                                }
                                                aria-pressed={j.code === journal}
                                                className="text-start text-emerald-700 underline decoration-dotted underline-offset-4 hover:text-emerald-900"
                                            >
                                                <span className="font-mono">{j.code}</span> — {j.libelle}
                                            </button>
                                        </th>
                                        <td className={`${TD_NUM}`}>{j.nb_ecritures}</td>
                                        <td className={TD_NUM}>{montant(j.total_debit, true)}</td>
                                        <td className={TD_NUM}>{montant(j.total_credit, true)}</td>
                                        <td className={`px-3 py-1.5 ${j.equilibre ? 'text-emerald-700' : 'text-red-700'}`}>
                                            {j.nb_ecritures === 0 ? (
                                                <span className="text-slate-400">—</span>
                                            ) : j.equilibre ? (
                                                '✓ équilibré'
                                            ) : (
                                                '⚠ déséquilibré'
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                            <tfoot>
                                <tr className="bg-slate-100 font-semibold *:border-t-2 *:border-slate-300">
                                    <th scope="row" className="px-3 py-2 text-start">
                                        Total
                                        {journal ? ` du journal ${journal}` : ''}
                                    </th>
                                    <td className={TD_NUM}>{r.meta.total}</td>
                                    <td className={TD_NUM}>{montant(r.totaux.debit)}</td>
                                    <td className={TD_NUM}>{montant(r.totaux.credit)}</td>
                                    <td className={`px-3 py-2 ${r.totaux.equilibre ? 'text-emerald-700' : 'text-red-700'}`}>
                                        {r.totaux.equilibre ? '✓ équilibré' : '⚠ déséquilibré'}
                                    </td>
                                </tr>
                            </tfoot>
                        </table>
                    </RegionTableau>

                    <div role="status">
                        {visee && r.meta.ecriture_trouvee === false && (
                            <p className="rounded-md bg-amber-50 px-4 py-2 text-sm text-amber-900">
                                <span aria-hidden>⚠ </span>
                                L'écriture demandée n'est pas dans {journal ? `le journal ${journal}` : 'les journaux'} sur cette période.
                            </p>
                        )}
                    </div>

                    <RegionTableau legendeId={`${ids}-legende`} occupe={requete.isFetching}>
                        <table className="w-full border-separate border-spacing-0 text-sm">
                            <caption id={`${ids}-legende`} className="sr-only">
                                Écritures {journal ? `du journal ${journal}` : 'de tous les journaux'}, {r.periode.libelle}, page{' '}
                                {r.meta.current_page} sur {r.meta.last_page} ; chaque écriture se déplie sur ses lignes
                            </caption>
                            <thead>
                                <tr>
                                    <th scope="col" className={`${TH_COL} min-w-64 text-start`}>
                                        Écriture
                                    </th>
                                    <th scope="col" className={`${TH_COL} text-start`}>
                                        Compte / tiers
                                    </th>
                                    <th scope="col" className={`${TH_COL} min-w-28 text-end`}>
                                        Débit
                                    </th>
                                    <th scope="col" className={`${TH_COL} min-w-28 text-end`}>
                                        Crédit
                                    </th>
                                </tr>
                            </thead>
                            {r.data.length === 0 && (
                                <tbody>
                                    <tr>
                                        <td colSpan={4} className="px-4 py-8 text-center text-slate-500">
                                            Aucune écriture sur la période.
                                        </td>
                                    </tr>
                                </tbody>
                            )}
                            {r.data.map((e) => {
                                const ouverte = ouvertes.has(e.id);

                                return (
                                    <tbody
                                        key={e.id}
                                        ref={e.id === visee ? cible : undefined}
                                        className={e.id === visee ? 'outline-2 -outline-offset-2 outline-emerald-500' : ''}
                                    >
                                        <tr className={`*:border-t *:border-slate-200 ${ouverte ? 'bg-slate-50' : 'hover:bg-slate-50'}`}>
                                            <th scope="row" className="px-1 py-1 text-start font-normal">
                                                <button
                                                    type="button"
                                                    aria-expanded={ouverte}
                                                    onClick={() => basculer(e.id)}
                                                    className="flex w-full items-start gap-2 rounded px-2 py-1 text-start hover:bg-slate-100"
                                                >
                                                    <Chevron ouvert={ouverte} />
                                                    <span className="min-w-0">
                                                        <span className="block text-slate-900">
                                                            <bdi className="tabular-nums text-slate-600">{dateCourte(e.date)}</bdi>
                                                            <span className="mx-2 rounded bg-slate-200 px-1.5 font-mono text-xs text-slate-700">
                                                                {e.journal}
                                                            </span>
                                                            <span className="font-mono text-xs text-slate-600">{e.numero}</span>
                                                        </span>
                                                        <span className="block text-slate-800">
                                                            {e.libelle}
                                                            {e.reference && <span className="text-xs text-slate-500"> · {e.reference}</span>}
                                                        </span>
                                                    </span>
                                                </button>
                                            </th>
                                            <td className="px-3 py-1.5 text-xs text-slate-500">
                                                {e.lignes.length} ligne
                                                {e.lignes.length > 1 ? 's' : ''}
                                                {!e.equilibree && <span className="ms-2 font-medium text-red-700">⚠ déséquilibrée</span>}
                                            </td>
                                            <td className={`${TD_NUM} font-medium`}>{montant(e.total_debit)}</td>
                                            <td className={`${TD_NUM} font-medium`}>{montant(e.total_credit)}</td>
                                        </tr>
                                        {ouverte &&
                                            e.lignes.map((l) => (
                                                <tr key={l.id} className="text-slate-700 *:border-t *:border-slate-100">
                                                    <td className="py-1 ps-10 pe-3 text-sm">{l.libelle ?? ''}</td>
                                                    <td className="px-3 py-1">
                                                        {l.compte && (
                                                            <>
                                                                <span className="me-2 font-mono text-xs">{l.compte.code}</span>
                                                                {l.compte.label}
                                                            </>
                                                        )}
                                                        {l.tiers && <span className="block text-xs text-slate-500">{l.tiers.nom}</span>}
                                                        {l.lettrage && (
                                                            <span className="block font-mono text-xs text-slate-500">lettrage {l.lettrage}</span>
                                                        )}
                                                    </td>
                                                    <td className={TD_NUM}>{montant(l.debit, true)}</td>
                                                    <td className={TD_NUM}>{montant(l.credit, true)}</td>
                                                </tr>
                                            ))}
                                    </tbody>
                                );
                            })}
                        </table>
                    </RegionTableau>
                    <div className="rounded-xl bg-white shadow-sm empty:hidden">
                        <Pagination
                            meta={r.meta}
                            onPage={(p) =>
                                modifier({
                                    page: p > 1 ? String(p) : '',
                                    ecriture: '',
                                })
                            }
                            onPerPage={(n) => modifier({ par_page: String(n), page: '' })}
                        />
                    </div>
                </>
            )}
        </section>
    );
}
