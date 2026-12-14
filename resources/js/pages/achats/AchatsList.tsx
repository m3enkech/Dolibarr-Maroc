import { useEffect, useState } from 'react';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { Link, useSearchParams } from 'react-router-dom';
import { api } from '@/lib/api';
import { formatDate, formatMAD } from '@/lib/format';
import { MEDIA_SM, useMediaQuery } from '@/lib/useMediaQuery';
import CarteLigne, { CartesVides, ListeCartes } from '@/components/CarteLigne';
import OngletsPage from '@/components/OngletsPage';
import {
    ACHAT_TYPE_LABELS,
    ACHAT_TYPE_LABELS_PLURAL,
    achatStatutClasses,
    achatStatutLabel,
} from '@/pages/achats/common';
import type { AchatType, DocumentAchat, Paginated } from '@/types';

const TABS: AchatType[] = ['commande', 'reception', 'facture'];

export default function AchatsList() {
    const [searchParams] = useSearchParams();
    const large = useMediaQuery(MEDIA_SM);
    const type = (TABS.includes(searchParams.get('type') as AchatType)
        ? searchParams.get('type')
        : 'commande') as AchatType;
    const [search, setSearch] = useState('');
    const [page, setPage] = useState(1);

    const { data, isLoading } = useQuery({
        queryKey: ['achats', { type, search, page }],
        queryFn: async () => {
            const { data } = await api.get<Paginated<DocumentAchat>>('/achats/documents', {
                params: { type, search: search || undefined, page },
            });
            return data;
        },
        placeholderData: keepPreviousData,
    });

    // Les onglets sont des liens (`?type=…`) : un autre type, par l'onglet
    // comme par Précédent, repart de la page 1.
    useEffect(() => {
        setPage(1);
    }, [type]);

    return (
        <div className="space-y-4">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div className="min-w-0">
                    <h1 className="text-xl font-semibold text-slate-900">Achats</h1>
                    <p className="mt-1 text-sm text-slate-500">
                        Commandes fournisseurs, réceptions et factures
                    </p>
                </div>
                <Link
                    to={`/achats/nouveau?type=${type}`}
                    className="rounded-md bg-emerald-600 px-4 py-2 text-sm font-medium text-white transition hover:bg-emerald-700"
                >
                    + {ACHAT_TYPE_LABELS[type]}
                </Link>
            </div>

            <div className="flex flex-wrap items-center gap-3">
                {/* Écran resté en français : libellés passés tels quels. */}
                <OngletsPage
                    etiquette="Types de pièces d'achat"
                    libelleListe="Section"
                    className="w-full sm:w-auto"
                    actif={type}
                    onglets={TABS.map((tab) => ({ cle: tab, libelle: ACHAT_TYPE_LABELS_PLURAL[tab], vers: `?type=${tab}` }))}
                />
                <input
                    value={search}
                    onChange={(e) => {
                        setSearch(e.target.value);
                        setPage(1);
                    }}
                    placeholder="Code, réf. fournisseur ou nom…"
                    className="w-full min-w-0 sm:w-64 rounded-md border border-slate-300 bg-white px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500"
                />
            </div>

            {!large && (
                <div className="space-y-3">
                    {isLoading && <CartesVides>Chargement…</CartesVides>}
                    {!isLoading && data?.data.length === 0 && <CartesVides>Aucun document. Créez le premier !</CartesVides>}
                    {data && data.data.length > 0 && (
                        <ListeCartes etiquette={ACHAT_TYPE_LABELS_PLURAL[type]}>
                            {data.data.map((doc) => (
                                <CarteLigne
                                    key={doc.id}
                                    code={doc.code}
                                    etat={
                                        <span className={`rounded px-1.5 py-0.5 text-xs ${achatStatutClasses(doc.statut)}`}>
                                            {achatStatutLabel(doc)}
                                        </span>
                                    }
                                    titre={doc.tiers?.name ?? '—'}
                                    details={
                                        <>
                                            <span className="tabular-nums">{formatDate(doc.date_document)}</span>
                                            {type === 'reception' && doc.entrepot?.name && <span className="block">{doc.entrepot.name}</span>}
                                            {type === 'facture' && doc.ref_fournisseur && (
                                                <span className="block">Réf. {doc.ref_fournisseur}</span>
                                            )}
                                        </>
                                    }
                                    montant={formatMAD(doc.total_ttc)}
                                    vers={`/achats/${doc.id}`}
                                />
                            ))}
                        </ListeCartes>
                    )}
                </div>
            )}

            <div
                role={large ? 'region' : undefined}
                aria-label={large ? ACHAT_TYPE_LABELS_PLURAL[type] : undefined}
                tabIndex={large ? 0 : undefined}
                className={`overflow-x-auto rounded-xl bg-white shadow-sm focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-500 ${large ? '' : 'empty:hidden'}`}
            >
                {large && (
                <table className="w-full text-left text-sm">
                    <thead className="border-b border-slate-200 bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                        <tr>
                            <th className="px-4 py-3">Code</th>
                            <th className="px-4 py-3">Date</th>
                            <th className="px-4 py-3">Fournisseur</th>
                            {type === 'reception' && <th className="px-4 py-3">Entrepôt</th>}
                            {type === 'facture' && <th className="px-4 py-3">Réf. fournisseur</th>}
                            <th className="px-4 py-3 text-right">Total TTC</th>
                            <th className="px-4 py-3">Statut</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100">
                        {isLoading && (
                            <tr><td colSpan={6} className="px-4 py-8 text-center text-slate-400">Chargement…</td></tr>
                        )}
                        {!isLoading && data?.data.length === 0 && (
                            <tr>
                                <td colSpan={6} className="px-4 py-8 text-center text-slate-400">
                                    Aucun document. Créez le premier !
                                </td>
                            </tr>
                        )}
                        {data?.data.map((doc) => (
                            <tr key={doc.id} className="hover:bg-slate-50">
                                <td className="px-4 py-3">
                                    <Link
                                        to={`/achats/${doc.id}`}
                                        className="font-mono text-xs font-medium text-emerald-700 hover:underline"
                                    >
                                        {doc.code}
                                    </Link>
                                </td>
                                <td className="px-4 py-3 text-slate-600">{formatDate(doc.date_document)}</td>
                                <td className="px-4 py-3 font-medium text-slate-900">{doc.tiers?.name}</td>
                                {type === 'reception' && (
                                    <td className="px-4 py-3 text-slate-600">{doc.entrepot?.name ?? '—'}</td>
                                )}
                                {type === 'facture' && (
                                    <td className="px-4 py-3 text-slate-600">{doc.ref_fournisseur ?? '—'}</td>
                                )}
                                <td className="px-4 py-3 text-right tabular-nums text-slate-900">
                                    {formatMAD(doc.total_ttc)}
                                </td>
                                <td className="px-4 py-3">
                                    <span className={`rounded px-1.5 py-0.5 text-xs ${achatStatutClasses(doc.statut)}`}>
                                        {achatStatutLabel(doc)}
                                    </span>
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
                )}

                {data && data.meta.last_page > 1 && (
                    <div className="flex items-center justify-between border-t border-slate-200 px-4 py-3 text-sm">
                        <span className="text-slate-500">
                            Page {data.meta.current_page} / {data.meta.last_page} — {data.meta.total} documents
                        </span>
                        <div className="space-x-2">
                            <button disabled={page <= 1} onClick={() => setPage((p) => p - 1)} className="rounded-md border border-slate-300 px-3 py-1 disabled:opacity-40">
                                Précédent
                            </button>
                            <button disabled={page >= data.meta.last_page} onClick={() => setPage((p) => p + 1)} className="rounded-md border border-slate-300 px-3 py-1 disabled:opacity-40">
                                Suivant
                            </button>
                        </div>
                    </div>
                )}
            </div>
        </div>
    );
}
