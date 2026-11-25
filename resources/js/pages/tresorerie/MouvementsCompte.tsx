import { useId } from 'react';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { Link } from 'react-router-dom';
import Pagination from '@/components/Pagination';
import { api } from '@/lib/api';
import { useAuth } from '@/lib/auth';
import { useFeatures } from '@/lib/features';
import { formatMAD } from '@/lib/format';
import { dateFr, EN_FRANCAIS, NATURES_OPERATION } from '@/pages/tresorerie/commun';
import type { MouvementTresorerie, MouvementsTresorerie } from '@/types';

const PAR_PAGE = 50;

/** Ce que dit la nature d'une pièce, à côté de son numéro. */
const NATURES: Record<string, string> = {
    facture: 'facture',
    avoir: 'avoir',
    recevoir: 'effet à recevoir',
    payer: 'effet à payer',
};

/**
 * Mouvements d'une banque ou d'une caisse, du plus récent au plus ancien, avec
 * le solde APRÈS chaque ligne. Le serveur le calcule juste d'une page à
 * l'autre et quelle que soit la période : l'écran l'affiche tel quel, il ne le
 * recompose jamais (une page seule ne connaît pas ce qui la précède).
 *
 * La période (du / au) et la page vivent dans l'URL, comme le compte choisi :
 * un lien copié rouvre le même relevé.
 *
 * Une opération de trésorerie (dépense, virement, remise…) ouvre son détail
 * sur la page même — depuis son écriture d'origine comme depuis sa
 * contre-passation, toutes deux marquées « annulée » une fois l'opération
 * annulée.
 */
export default function MouvementsCompte({
    compteId,
    du,
    au,
    page,
    onPage,
    onPeriode,
    lienOperation,
}: {
    compteId: number;
    du: string;
    au: string;
    page: number;
    onPage: (page: number) => void;
    onPeriode: (du: string, au: string) => void;
    /** Le lien qui ouvre le détail d'une opération de trésorerie, sur cette page. */
    lienOperation: (id: number) => string;
}) {
    const { can } = useAuth();
    const { features } = useFeatures();
    const ids = useId();

    // Une période à l'envers est refusée par le serveur (422) : on ne la
    // demande pas, on la signale.
    const periodeInversee = du !== '' && au !== '' && au < du;

    const { data, isLoading, isError, isFetching, refetch } = useQuery({
        queryKey: ['tresorerie', 'mouvements', compteId, { du, au, page }],
        queryFn: async () =>
            (
                await api.get<MouvementsTresorerie>(`/tresorerie/comptes/${compteId}/mouvements`, {
                    ...EN_FRANCAIS,
                    params: { page, per_page: PAR_PAGE, du: du || undefined, au: au || undefined },
                })
            ).data,
        // La page précédente reste affichée pendant le chargement de la
        // suivante : le tableau ne s'effondre pas à chaque clic.
        placeholderData: keepPreviousData,
        enabled: !periodeInversee,
    });

    const lienPiece = (m: MouvementTresorerie) => {
        const piece = m.piece;
        if (!piece) return null;

        if (piece.type === 'operation') {
            return (
                <Link to={lienOperation(piece.id)} replace className="text-emerald-700 hover:underline">
                    <span className="font-mono text-xs">{piece.code}</span>
                    <span className="text-xs text-slate-400"> · {NATURES_OPERATION[piece.nature]}</span>
                    {piece.annulee && (
                        <>
                            {' '}
                            <span className="ms-0.5 rounded bg-red-50 px-1 text-xs font-medium text-red-700">annulée</span>
                        </>
                    )}
                </Link>
            );
        }

        const texte = (
            <>
                <span className="font-mono text-xs">{piece.code}</span>
                {NATURES[piece.nature] && <span className="text-xs text-slate-400"> · {NATURES[piece.nature]}</span>}
            </>
        );

        // Un lien seulement vers un écran que l'utilisateur peut ouvrir : un
        // comptable sans droit sur les ventes verrait sinon un refus.
        const cible =
            piece.type === 'vente' && can('ventes')
                ? `/ventes/${piece.id}`
                : piece.type === 'achat' && can('achats')
                  ? `/achats/${piece.id}`
                  : piece.type === 'effet' && features.effets && can('effets')
                    ? '/effets'
                    : null;

        return cible ? (
            <Link to={cible} className="text-emerald-700 hover:underline">
                {texte}
            </Link>
        ) : (
            texte
        );
    };

    return (
        <div className="space-y-3">
            {/* Période : deux dates, appliquées dès qu'elles changent. */}
            <div className="flex flex-wrap items-end gap-3 px-4 pt-4 sm:px-5">
                <div>
                    <label htmlFor={`${ids}-du`} className="mb-1 block text-xs font-medium text-slate-600">
                        Du
                    </label>
                    <input
                        id={`${ids}-du`}
                        type="date"
                        value={du}
                        max={au || undefined}
                        onChange={(e) => onPeriode(e.target.value, au)}
                        className="rounded-md border border-slate-300 px-3 py-1.5 text-sm focus:border-emerald-500 focus:outline-none"
                    />
                </div>
                <div>
                    <label htmlFor={`${ids}-au`} className="mb-1 block text-xs font-medium text-slate-600">
                        Au
                    </label>
                    <input
                        id={`${ids}-au`}
                        type="date"
                        value={au}
                        min={du || undefined}
                        onChange={(e) => onPeriode(du, e.target.value)}
                        className="rounded-md border border-slate-300 px-3 py-1.5 text-sm focus:border-emerald-500 focus:outline-none"
                    />
                </div>
                {(du || au) && (
                    <button
                        type="button"
                        onClick={() => onPeriode('', '')}
                        className="rounded-md px-2 py-1.5 text-sm text-slate-500 hover:bg-slate-100 hover:text-slate-800"
                    >
                        Toute la période
                    </button>
                )}
                {data && !periodeInversee && (
                    <p className="ms-auto text-sm text-slate-600">
                        {du && (
                            <>
                                Solde au {dateFr(du)} (début) :{' '}
                                <span className="font-medium tabular-nums">{formatMAD(data.meta.solde_debut)}</span>
                                {' · '}
                            </>
                        )}
                        Solde {au ? `au ${dateFr(au)}` : 'actuel'} :{' '}
                        <span
                            className={`font-semibold tabular-nums ${parseFloat(data.meta.solde_fin) < 0 ? 'text-red-600' : 'text-slate-900'}`}
                        >
                            {formatMAD(data.meta.solde_fin)}
                        </span>
                    </p>
                )}
            </div>

            {periodeInversee ? (
                <p className="px-4 pb-4 text-sm text-amber-700 sm:px-5">La date de fin précède la date de début.</p>
            ) : isError ? (
                <div className="mx-4 mb-4 flex items-center gap-3 rounded-md bg-red-50 px-3 py-2 text-sm text-red-700 sm:mx-5">
                    Les mouvements n'ont pas pu être chargés.
                    <button type="button" onClick={() => refetch()} className="font-medium underline">
                        Réessayer
                    </button>
                </div>
            ) : isLoading || !data ? (
                <p className="px-4 pb-6 text-sm text-slate-400 sm:px-5">Chargement des mouvements…</p>
            ) : data.data.length === 0 ? (
                <p className="px-4 pb-6 text-sm text-slate-500 sm:px-5">
                    {du || au ? 'Aucun mouvement sur cette période.' : 'Aucun mouvement sur ce compte pour le moment.'}
                </p>
            ) : (
                <>
                    {/* Défilant AU CLAVIER aussi (tabindex) : sur un téléphone, les
                        huit colonnes dépassent l'écran. La région porte le nom du
                        tableau pour qu'on sache ce qu'on fait défiler. */}
                    <div
                        tabIndex={0}
                        role="region"
                        aria-labelledby={`${ids}-titre`}
                        aria-busy={isFetching}
                        className={`overflow-x-auto focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-emerald-500 ${isFetching ? 'opacity-60' : ''}`}
                    >
                        <table className="w-full text-sm">
                            <caption id={`${ids}-titre`} className="sr-only">
                                Mouvements du compte, du plus récent au plus ancien, avec le solde après chaque ligne
                            </caption>
                            <thead className="border-y border-slate-200 bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                                <tr>
                                    <th scope="col" className="px-4 py-2 text-start">Date</th>
                                    <th scope="col" className="px-3 py-2 text-start">Journal</th>
                                    <th scope="col" className="px-3 py-2 text-start">Libellé</th>
                                    <th scope="col" className="px-3 py-2 text-start">Tiers</th>
                                    <th scope="col" className="px-3 py-2 text-start">Pièce</th>
                                    <th scope="col" className="px-3 py-2 text-end">Débit</th>
                                    <th scope="col" className="px-3 py-2 text-end">Crédit</th>
                                    <th scope="col" className="px-4 py-2 text-end">Solde</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100">
                                {data.data.map((m) => {
                                    const debit = parseFloat(m.debit);
                                    const credit = parseFloat(m.credit);
                                    const solde = parseFloat(m.solde);

                                    return (
                                        <tr key={m.id} className="align-top hover:bg-slate-50">
                                            <td className="whitespace-nowrap px-4 py-2 tabular-nums text-slate-600">
                                                {dateFr(m.date)}
                                                {m.pointee && (
                                                    <span className="ms-1.5 text-xs text-emerald-600" title="Pointée sur un relevé bancaire">
                                                        ✓<span className="sr-only"> pointée</span>
                                                    </span>
                                                )}
                                            </td>
                                            <td className="whitespace-nowrap px-3 py-2 text-slate-600">
                                                <span className="font-mono text-xs">{m.journal}</span>
                                                {m.numero && <div className="font-mono text-[0.6875rem] text-slate-400">{m.numero}</div>}
                                            </td>
                                            <td className="min-w-48 max-w-80 px-3 py-2 text-slate-800">{m.libelle ?? '—'}</td>
                                            <td className="min-w-32 px-3 py-2 text-slate-600">
                                                {m.tiers ? (
                                                    can('tiers') ? (
                                                        <Link to={`/tiers/${m.tiers.id}`} className="hover:text-emerald-700 hover:underline">
                                                            {m.tiers.name}
                                                        </Link>
                                                    ) : (
                                                        m.tiers.name
                                                    )
                                                ) : (
                                                    <span className="text-slate-300">—</span>
                                                )}
                                            </td>
                                            <td className="whitespace-nowrap px-3 py-2">
                                                {lienPiece(m) ?? <span className="text-slate-300">—</span>}
                                            </td>
                                            <td className="whitespace-nowrap px-3 py-2 text-end tabular-nums text-emerald-700">
                                                {debit !== 0 ? formatMAD(debit) : ''}
                                            </td>
                                            <td className="whitespace-nowrap px-3 py-2 text-end tabular-nums text-slate-700">
                                                {credit !== 0 ? formatMAD(credit) : ''}
                                            </td>
                                            <td
                                                className={`whitespace-nowrap px-4 py-2 text-end font-medium tabular-nums ${solde < 0 ? 'text-red-600' : 'text-slate-900'}`}
                                            >
                                                {formatMAD(solde)}
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                    <Pagination meta={data.meta} onPage={onPage} />
                </>
            )}
        </div>
    );
}
