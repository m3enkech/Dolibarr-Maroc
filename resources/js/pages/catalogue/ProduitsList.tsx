import { useRef, useState } from 'react';
import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Link } from 'react-router-dom';
import { api } from '@/lib/api';
import { formatMAD, formatTva } from '@/lib/format';
import type { Paginated, Produit } from '@/types';
import { useT } from '@/lib/langue';
import { useConfirmer } from '@/components/Confirmation';
import MiniatureProduit from '@/components/MiniatureProduit';
import CarteLigne, { CartesVides, ListeCartes } from '@/components/CarteLigne';
import { MEDIA_SM, useMediaQuery } from '@/lib/useMediaQuery';

export default function ProduitsList() {
    const t = useT();
    const confirmer = useConfirmer();
    const [search, setSearch] = useState('');
    const [type, setType] = useState('');
    const [page, setPage] = useState(1);
    const queryClient = useQueryClient();
    const large = useMediaQuery(MEDIA_SM);

    const { data, isLoading } = useQuery({
        queryKey: ['produits', { search, type, page }],
        queryFn: async () => {
            const { data } = await api.get<Paginated<Produit>>('/produits', {
                params: { search: search || undefined, type: type || undefined, page },
            });
            return data;
        },
        placeholderData: keepPreviousData,
    });

    // La fenêtre de confirmation rend le focus au bouton « Supprimer » de la
    // ligne ; la ligne partie, il tomberait sur <body>. Le tableau, lui, reste.
    const tableau = useRef<HTMLTableElement>(null);
    const cartes = useRef<HTMLDivElement>(null);

    const deleteMutation = useMutation({
        mutationFn: (id: number) => api.delete(`/produits/${id}`),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['produits'] });
            queryClient.invalidateQueries({ queryKey: ['produits-count'] });
            (tableau.current ?? cartes.current)?.focus();
        },
    });

    // Le produit est archivé, pas effacé (suppression douce côté serveur) :
    // les pièces qui le citent gardent leurs lignes.
    const handleDelete = async (produit: Produit) => {
        const oui = await confirmer({
            titre: t('Supprimer « {nom} » ({code}) ?', { nom: produit.name, code: produit.code }),
            message: t('Il ne sera plus proposé au catalogue ni dans les nouvelles pièces ; les pièces déjà établies gardent leurs lignes.'),
            action: t('Supprimer'),
            danger: true,
        });
        if (oui) deleteMutation.mutate(produit.id);
    };

    return (
        <div className="space-y-4">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div className="min-w-0">
                    <h1 className="text-xl font-semibold text-slate-900">{t('Catalogue')}</h1>
                    <p className="mt-1 text-sm text-slate-500">{t('Produits et services')}</p>
                </div>
                <div className="flex flex-wrap gap-2">
                    <Link
                        to="/catalogue/categories"
                        className="rounded-md border border-slate-300 px-4 py-2 text-sm font-medium text-slate-600 transition hover:bg-slate-50"
                    >
                        {t('Catégories comptables')}
                    </Link>
                    <Link
                        to="/catalogue/nouveau"
                        className="rounded-md bg-emerald-600 px-4 py-2 text-sm font-medium text-white transition hover:bg-emerald-700"
                    >
                        {t('+ Nouveau produit')}
                    </Link>
                </div>
            </div>

            <div className="flex flex-wrap gap-3">
                <input
                    value={search}
                    onChange={(e) => {
                        setSearch(e.target.value);
                        setPage(1);
                    }}
                    placeholder={t('Rechercher par nom, code ou code-barres…')}
                    className="w-full min-w-0 flex-1 rounded-md border border-slate-300 bg-white px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500 sm:w-72 sm:flex-none"
                />
                <select
                    value={type}
                    onChange={(e) => {
                        setType(e.target.value);
                        setPage(1);
                    }}
                    className="rounded-md border border-slate-300 bg-white px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none"
                >
                    <option value="">{t('Tous')}</option>
                    <option value="product">{t('Produits')}</option>
                    <option value="service">{t('Services')}</option>
                    <option value="kit">{t('Kits')}</option>
                </select>
            </div>

            {!large && (
                <div ref={cartes} tabIndex={-1} className="space-y-3 focus:outline-none">
                    {isLoading && <CartesVides>{t('Chargement…')}</CartesVides>}
                    {!isLoading && data?.data.length === 0 && <CartesVides>{t('Aucun produit. Créez le premier !')}</CartesVides>}
                    {data && data.data.length > 0 && (
                        <ListeCartes etiquette={t('Produits et services')}>
                            {data.data.map((produit) => (
                                <CarteLigne
                                    key={produit.id}
                                    code={produit.code}
                                    etat={<BadgeType type={produit.type} />}
                                    titre={
                                        <span className="flex items-center gap-3">
                                            <MiniatureProduit url={produit.image_mini_url} nom={produit.name} decorative />
                                            <span className="min-w-0">
                                                {produit.name}
                                                {produit.unit && <span className="ms-1 text-xs font-normal text-slate-400">/ {produit.unit}</span>}
                                            </span>
                                        </span>
                                    }
                                    details={
                                        <>
                                            {t('HT')} <span className="tabular-nums">{formatMAD(produit.sell_price)}</span> · {t('TVA')}{' '}
                                            {formatTva(produit.tva_rate)}
                                            {!produit.is_active && (
                                                <span className="ms-2 rounded bg-slate-200 px-1.5 py-0.5 text-xs text-slate-600">
                                                    {t('inactif')}
                                                </span>
                                            )}
                                        </>
                                    }
                                    montant={<>{formatMAD(produit.sell_price_ttc)} <span className="text-xs font-normal text-slate-500">{t('TTC')}</span></>}
                                    vers={`/catalogue/${produit.id}`}
                                    actions={
                                        <button
                                            type="button"
                                            onClick={() => handleDelete(produit)}
                                            className="rounded-md border border-red-200 px-3 py-1.5 text-sm text-red-600 transition hover:bg-red-50"
                                        >
                                            {t('Supprimer')}
                                        </button>
                                    }
                                />
                            ))}
                        </ListeCartes>
                    )}
                </div>
            )}

            <div
                role={large ? 'region' : undefined}
                aria-label={large ? t('Produits et services') : undefined}
                tabIndex={large ? 0 : undefined}
                className="overflow-x-auto rounded-xl bg-white shadow-sm empty:hidden focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-500"
            >
                {large && (
                <table
                    ref={tableau}
                    tabIndex={-1}
                    aria-label={t('Produits et services')}
                    className="w-full text-left text-sm focus:outline-none"
                >
                    <thead className="border-b border-slate-200 bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                        <tr>
                            <th className="px-4 py-3">{t('Code')}</th>
                            <th className="px-4 py-3">{t('Nom')}</th>
                            <th className="px-4 py-3">{t('Type')}</th>
                            <th className="px-4 py-3 text-right">{t('Prix HT')}</th>
                            <th className="px-4 py-3 text-right">{t('TVA')}</th>
                            <th className="px-4 py-3 text-right">{t('Prix TTC')}</th>
                            <th className="px-4 py-3 text-right">{t('Actions')}</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100">
                        {isLoading && (
                            <tr>
                                <td colSpan={7} className="px-4 py-8 text-center text-slate-400">
                                    {t('Chargement…')}
                                </td>
                            </tr>
                        )}
                        {!isLoading && data?.data.length === 0 && (
                            <tr>
                                <td colSpan={7} className="px-4 py-8 text-center text-slate-400">
                                    {t('Aucun produit. Créez le premier !')}
                                </td>
                            </tr>
                        )}
                        {data?.data.map((produit) => (
                            <tr key={produit.id} className="hover:bg-slate-50">
                                <td className="px-4 py-3 font-mono text-xs text-slate-600">{produit.code}</td>
                                <td className="px-4 py-3 font-medium text-slate-900">
                                    {/* Le nom est écrit à côté : la miniature est décorative. */}
                                    <div className="flex items-center gap-3">
                                        <MiniatureProduit url={produit.image_mini_url} nom={produit.name} decorative />
                                        <div className="min-w-0">
                                            {produit.name}
                                            {produit.unit && (
                                                <span className="ms-1 text-xs text-slate-400">/ {produit.unit}</span>
                                            )}
                                            {!produit.is_active && (
                                                <span className="ms-2 rounded bg-slate-200 px-1.5 py-0.5 text-xs text-slate-600">
                                                    {t('inactif')}
                                                </span>
                                            )}
                                        </div>
                                    </div>
                                </td>
                                <td className="px-4 py-3">
                                    {produit.type === 'product' ? (
                                        <span className="rounded bg-amber-100 px-1.5 py-0.5 text-xs text-amber-700">
                                            {t('Produit')}
                                        </span>
                                    ) : produit.type === 'kit' ? (
                                        <span className="rounded bg-indigo-100 px-1.5 py-0.5 text-xs text-indigo-700">
                                            {t('Kit')}
                                        </span>
                                    ) : (
                                        <span className="rounded bg-violet-100 px-1.5 py-0.5 text-xs text-violet-700">
                                            {t('Service')}
                                        </span>
                                    )}
                                </td>
                                <td className="px-4 py-3 text-right tabular-nums text-slate-700">
                                    {formatMAD(produit.sell_price)}
                                </td>
                                <td className="px-4 py-3 text-right tabular-nums text-slate-500">
                                    {formatTva(produit.tva_rate)}
                                </td>
                                <td className="px-4 py-3 text-right font-medium tabular-nums text-slate-900">
                                    {formatMAD(produit.sell_price_ttc)}
                                </td>
                                <td className="px-4 py-3 text-right">
                                    <Link
                                        to={`/catalogue/${produit.id}`}
                                        className="mr-3 text-emerald-600 hover:underline"
                                    >
                                        {t('Modifier')}
                                    </Link>
                                    <button
                                        type="button"
                                        onClick={() => handleDelete(produit)}
                                        className="text-red-500 hover:underline"
                                    >
                                        {t('Supprimer')}
                                    </button>
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
                )}

                {data && data.meta.last_page > 1 && (
                    <div className="flex flex-wrap items-center justify-between gap-2 border-t border-slate-200 px-4 py-3 text-sm">
                        <span className="text-slate-500">
                            Page {data.meta.current_page} / {data.meta.last_page} — {data.meta.total} produits
                        </span>
                        <div className="space-x-2">
                            <button
                                disabled={page <= 1}
                                onClick={() => setPage((p) => p - 1)}
                                className="rounded-md border border-slate-300 px-3 py-1 disabled:opacity-40"
                            >
                                {t('Précédent')}
                            </button>
                            <button
                                disabled={page >= data.meta.last_page}
                                onClick={() => setPage((p) => p + 1)}
                                className="rounded-md border border-slate-300 px-3 py-1 disabled:opacity-40"
                            >
                                {t('Suivant')}
                            </button>
                        </div>
                    </div>
                )}
            </div>
        </div>
    );
}

/** Le genre d'article, en pastille (tableau et cartes). */
function BadgeType({ type }: { type: Produit['type'] }) {
    const t = useT();

    if (type === 'product') return <span className="rounded bg-amber-100 px-1.5 py-0.5 text-xs text-amber-700">{t('Produit')}</span>;
    if (type === 'kit') return <span className="rounded bg-indigo-100 px-1.5 py-0.5 text-xs text-indigo-700">{t('Kit')}</span>;

    return <span className="rounded bg-violet-100 px-1.5 py-0.5 text-xs text-violet-700">{t('Service')}</span>;
}
