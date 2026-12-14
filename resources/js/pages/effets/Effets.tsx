import { useRef, useState } from 'react';
import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { ChampCompteReglement, LibelleCompteReglement, useCompteReglement } from '@/components/CompteReglement';
import { useConfirmer } from '@/components/Confirmation';
import Surcouche from '@/components/Surcouche';
import CarteLigne, { CartesVides, ListeCartes } from '@/components/CarteLigne';
import { MEDIA_SM, useMediaQuery } from '@/lib/useMediaQuery';
import { api } from '@/lib/api';
import { formatMAD } from '@/lib/format';
import type { Effet, EffetStatut, EffetType, Paginated } from '@/types';

const STATUTS: Record<EffetStatut, { label: string; classes: string }> = {
    portefeuille: { label: 'En portefeuille', classes: 'bg-sky-100 text-sky-700' },
    encaisse: { label: 'Encaissé', classes: 'bg-emerald-100 text-emerald-700' },
    paye: { label: 'Payé', classes: 'bg-emerald-100 text-emerald-700' },
    impaye: { label: 'Impayé', classes: 'bg-red-100 text-red-700' },
};

export default function Effets() {
    const queryClient = useQueryClient();
    const confirmer = useConfirmer();
    const large = useMediaQuery(MEDIA_SM);
    const [type, setType] = useState<EffetType>('recevoir');
    const [error, setError] = useState<string | null>(null);

    const { data, isLoading } = useQuery({
        queryKey: ['effets', { type }],
        queryFn: async () => {
            const { data } = await api.get<Paginated<Effet>>('/effets', { params: { type } });
            return data.data;
        },
        placeholderData: keepPreviousData,
    });

    // Banque du mouvement à l'échéance : une traite est domiciliée, seule une
    // banque convient. Avec une seule banque, rien ne change : le bouton
    // règle tout de suite, sur elle. Avec plusieurs, il ouvre une confirmation
    // où la choisir (la banque par défaut présélectionnée).
    const compteReglement = useCompteReglement(type === 'recevoir' ? 'encaissement' : 'decaissement', 'effet');
    const [aRegler, setARegler] = useState<Effet | null>(null);

    const action = useMutation({
        mutationFn: ({ id, verb, body }: { id: number; verb: string; body?: Record<string, unknown> }) =>
            api.post(`/effets/${id}/${verb}`, body ?? {}),
        onSuccess: () => {
            setError(null);
            setARegler(null);
            queryClient.invalidateQueries({ queryKey: ['effets'] });
            queryClient.invalidateQueries({ queryKey: ['tresorerie'] });
            queryClient.invalidateQueries({ queryKey: ['compta-balance-agee'] });
            queryClient.invalidateQueries({ queryKey: ['relances-a-relancer'] });
        },
        onError: (err: any) => {
            const messages = err?.response?.data?.errors;
            setError(messages ? (Object.values(messages).flat() as string[]).join(' ') : 'Action impossible.');
        },
    });

    // Marqué impayé, l'effet perd ses boutons : le focus, revenu sur « Impayé »
    // après la confirmation, irait sur <body>. Le tableau, lui, reste.
    const tableau = useRef<HTMLTableElement>(null);
    const cartes = useRef<HTMLDivElement>(null);

    // L'écriture d'impayé (client au débit, 3425 au crédit) ne se défait pas
    // d'ici : traité comme une destruction. Écran resté en français.
    const demanderImpaye = async (effet: Effet) => {
        const oui = await confirmer({
            titre: `Marquer l'effet ${effet.code} impayé ?`,
            message: (
                <p>
                    Les <strong className="tabular-nums">{formatMAD(effet.montant)}</strong> repassent au débit du client
                    {effet.tiers ? ` ${effet.tiers}` : ''} (effets à recevoir 3425 soldés), et l'effet sort du portefeuille. Ce
                    marquage ne se défait pas.
                </p>
            ),
            action: 'Marquer impayé',
            danger: true,
            traduire: false,
        });
        if (oui) action.mutate({ id: effet.id, verb: 'impaye' }, { onSuccess: () => (tableau.current ?? cartes.current)?.focus() });
    };

    const isRecevoir = type === 'recevoir';
    const regler = (effet: Effet) =>
        compteReglement.visible
            ? setARegler(effet)
            : action.mutate({ id: effet.id, verb: isRecevoir ? 'encaisser' : 'payer' });
    // La colonne « Banque » n'apparaît qu'une fois un effet réglé sur une
    // banque CHOISIE : avec une seule banque, l'écran reste celui d'avant.
    const avecBanque = (data ?? []).some((e) => e.compte_tresorerie);
    const totalPortefeuille = (data ?? [])
        .filter((e) => e.statut === 'portefeuille')
        .reduce((sum, e) => sum + parseFloat(e.montant), 0);

    return (
        <div className="space-y-4">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div className="min-w-0">
                    <h1 className="text-xl font-semibold text-slate-900">Effets & traites (LCN)</h1>
                    <p className="mt-1 text-sm text-slate-500">
                        Portefeuille d'effets à recevoir et à payer — tirez un effet depuis une facture, puis
                        réglez-le à l'échéance
                    </p>
                </div>
                {totalPortefeuille > 0 && (
                    <div className="text-right">
                        <div className="text-xs uppercase tracking-wide text-slate-400">
                            En portefeuille
                        </div>
                        <div className="text-xl font-bold tabular-nums text-slate-900">
                            {formatMAD(totalPortefeuille)}
                        </div>
                    </div>
                )}
            </div>

            <div role="group" aria-label="Sens des effets" className="flex w-fit max-w-full flex-wrap gap-1 rounded-lg border border-slate-200 bg-white p-1">
                {(['recevoir', 'payer'] as EffetType[]).map((t) => (
                    <button
                        key={t}
                        onClick={() => setType(t)}
                        aria-pressed={type === t}
                        className={`shrink-0 whitespace-nowrap rounded-md px-4 py-1.5 text-sm font-medium transition ${
                            type === t ? 'bg-emerald-600 text-white' : 'text-slate-600 hover:bg-slate-100'
                        }`}
                    >
                        {t === 'recevoir' ? 'À recevoir (clients)' : 'À payer (fournisseurs)'}
                    </button>
                ))}
            </div>

            {/* Région toujours là, seul son texte change : une région qui naît
                avec son message n'est pas lue partout (VoiceOver). Après une
                confirmation, le focus est loin d'ici. Vide, `empty:m-0` lui ôte
                l'écart de space-y. */}
            <div role="alert" className="empty:m-0">
                {error && <p className="rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">{error}</p>}
            </div>

            {!large ? (
                <div ref={cartes} tabIndex={-1} className="focus:outline-none">
                    {isLoading && <CartesVides>Chargement…</CartesVides>}
                    {!isLoading && data?.length === 0 && (
                        <CartesVides>
                            Aucun effet {isRecevoir ? 'à recevoir' : 'à payer'}. Tirez-en un depuis une facture (
                            {isRecevoir ? 'Ventes' : 'Achats'}).
                        </CartesVides>
                    )}
                    {data && data.length > 0 && (
                        <ListeCartes etiquette="Effets">
                            {data.map((effet) => (
                                <CarteLigne
                                    key={effet.id}
                                    code={effet.code}
                                    etat={
                                        <span className={`rounded px-1.5 py-0.5 text-xs ${STATUTS[effet.statut].classes}`}>
                                            {STATUTS[effet.statut].label}
                                        </span>
                                    }
                                    titre={effet.tiers ?? '—'}
                                    details={
                                        <>
                                            <span className="block">
                                                Échéance <span className="tabular-nums">{effet.date_echeance}</span>
                                                {effet.en_retard && (
                                                    <span className="ms-2 rounded bg-red-100 px-1.5 py-0.5 text-xs text-red-700">échu</span>
                                                )}
                                            </span>
                                            {effet.facture && <span className="block font-mono text-xs">{effet.facture}</span>}
                                            {(effet.statut === 'encaisse' || effet.statut === 'paye') && effet.compte_tresorerie && (
                                                <span className="block">
                                                    <LibelleCompteReglement compte={effet.compte_tresorerie} />
                                                </span>
                                            )}
                                        </>
                                    }
                                    montant={formatMAD(effet.montant)}
                                    actions={
                                        effet.statut === 'portefeuille' ? (
                                            <>
                                                <button
                                                    onClick={() => regler(effet)}
                                                    disabled={action.isPending}
                                                    className="rounded-md bg-emerald-600 px-3 py-1.5 text-sm font-medium text-white transition hover:bg-emerald-700 disabled:opacity-60"
                                                >
                                                    {isRecevoir ? '✓ Encaisser' : '✓ Payer'}
                                                </button>
                                                {isRecevoir && (
                                                    <button
                                                        type="button"
                                                        onClick={() => demanderImpaye(effet)}
                                                        className="rounded-md border border-red-200 px-3 py-1.5 text-sm font-medium text-red-600 transition hover:bg-red-50"
                                                    >
                                                        Impayé
                                                    </button>
                                                )}
                                            </>
                                        ) : undefined
                                    }
                                />
                            ))}
                        </ListeCartes>
                    )}
                </div>
            ) : (
            <div
                role="region"
                aria-label="Effets"
                tabIndex={0}
                className="overflow-x-auto rounded-xl bg-white shadow-sm focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-500"
            >
                <table ref={tableau} tabIndex={-1} aria-label="Effets" className="w-full text-left text-sm focus:outline-none">
                    <thead className="border-b border-slate-200 bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                        <tr>
                            <th className="px-4 py-3">Effet</th>
                            <th className="px-4 py-3">{isRecevoir ? 'Client' : 'Fournisseur'}</th>
                            <th className="px-4 py-3">Facture</th>
                            <th className="px-4 py-3">Échéance</th>
                            <th className="px-4 py-3 text-right">Montant</th>
                            <th className="px-4 py-3">Statut</th>
                            {avecBanque && <th className="px-4 py-3 text-start">Banque</th>}
                            <th className="px-4 py-3 text-right">Action</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100">
                        {isLoading && (
                            <tr><td colSpan={avecBanque ? 8 : 7} className="px-4 py-8 text-center text-slate-400">Chargement…</td></tr>
                        )}
                        {!isLoading && data?.length === 0 && (
                            <tr>
                                <td colSpan={avecBanque ? 8 : 7} className="px-4 py-10 text-center text-slate-400">
                                    Aucun effet {isRecevoir ? 'à recevoir' : 'à payer'}. Tirez-en un depuis une
                                    facture ({isRecevoir ? 'Ventes' : 'Achats'}).
                                </td>
                            </tr>
                        )}
                        {data?.map((effet) => (
                            <tr key={effet.id} className="hover:bg-slate-50">
                                <td className="px-4 py-2.5 font-mono text-xs text-slate-600">{effet.code}</td>
                                <td className="px-4 py-2.5 font-medium text-slate-900">{effet.tiers ?? '—'}</td>
                                <td className="px-4 py-2.5 font-mono text-xs text-slate-500">{effet.facture ?? '—'}</td>
                                <td className="px-4 py-2.5 text-slate-600">
                                    {effet.date_echeance}
                                    {effet.en_retard && (
                                        <span className="ml-2 rounded bg-red-100 px-1.5 py-0.5 text-xs text-red-700">
                                            échu
                                        </span>
                                    )}
                                </td>
                                <td className="px-4 py-2.5 text-right font-semibold tabular-nums text-slate-900">
                                    {formatMAD(effet.montant)}
                                </td>
                                <td className="px-4 py-2.5">
                                    <span className={`rounded px-1.5 py-0.5 text-xs ${STATUTS[effet.statut].classes}`}>
                                        {STATUTS[effet.statut].label}
                                    </span>
                                </td>
                                {avecBanque && (
                                    <td className="px-4 py-2.5 text-slate-600">
                                        {/* Seul un effet encaissé ou payé a touché une banque ;
                                            un impayé est une OD client/effets, sans banque. */}
                                        {effet.statut === 'encaisse' || effet.statut === 'paye' ? (
                                            <LibelleCompteReglement compte={effet.compte_tresorerie} />
                                        ) : (
                                            <span className="text-slate-300">—</span>
                                        )}
                                    </td>
                                )}
                                <td className="px-4 py-2.5 text-right">
                                    {effet.statut === 'portefeuille' ? (
                                        <div className="flex items-center justify-end gap-2">
                                            <button
                                                onClick={() => regler(effet)}
                                                disabled={action.isPending}
                                                className="rounded-md bg-emerald-600 px-2.5 py-1 text-xs font-medium text-white transition hover:bg-emerald-700 disabled:opacity-60"
                                            >
                                                {isRecevoir ? '✓ Encaisser' : '✓ Payer'}
                                            </button>
                                            {isRecevoir && (
                                                <button
                                                    type="button"
                                                    onClick={() => demanderImpaye(effet)}
                                                    className="rounded-md border border-red-200 px-2.5 py-1 text-xs font-medium text-red-600 transition hover:bg-red-50"
                                                >
                                                    Impayé
                                                </button>
                                            )}
                                        </div>
                                    ) : (
                                        <span className="text-xs text-slate-400">réglé</span>
                                    )}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
            )}

            {aRegler && (
                <Surcouche onFermer={() => setARegler(null)} etiquettePar="effet-regler-titre">
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            action.mutate({
                                id: aRegler.id,
                                verb: isRecevoir ? 'encaisser' : 'payer',
                                body: compteReglement.corps,
                            });
                        }}
                        className="space-y-4"
                    >
                        <div>
                            <h2 id="effet-regler-titre" className="text-lg font-semibold text-slate-900">
                                {isRecevoir ? 'Encaisser' : 'Payer'} l'effet {aRegler.code}
                            </h2>
                            <p className="mt-1 text-sm text-slate-500">
                                {aRegler.tiers ?? '—'} · échéance {aRegler.date_echeance} ·{' '}
                                <span className="font-medium tabular-nums text-slate-900">{formatMAD(aRegler.montant)}</span>
                            </p>
                        </div>
                        <ChampCompteReglement
                            etat={compteReglement}
                            id="effet-regler-compte"
                            focusALOuverture
                            libelle={isRecevoir ? 'Banque créditée' : 'Banque débitée'}
                        />
                        {error && (
                            <p role="alert" className="rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">
                                {error}
                            </p>
                        )}
                        <div className="flex flex-wrap gap-2">
                            <button
                                type="submit"
                                disabled={action.isPending}
                                className="rounded-md bg-emerald-600 px-4 py-2 text-sm font-medium text-white transition hover:bg-emerald-700 disabled:opacity-60"
                            >
                                {action.isPending ? 'Enregistrement…' : isRecevoir ? 'Encaisser' : 'Payer'}
                            </button>
                            <button
                                type="button"
                                onClick={() => setARegler(null)}
                                className="rounded-md border border-slate-300 px-4 py-2 text-sm text-slate-600 transition hover:bg-slate-50"
                            >
                                Annuler
                            </button>
                        </div>
                    </form>
                </Surcouche>
            )}
        </div>
    );
}
