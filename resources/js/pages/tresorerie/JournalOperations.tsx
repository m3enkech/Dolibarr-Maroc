import { useEffect, useId, useState } from 'react';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { Link } from 'react-router-dom';
import Pagination from '@/components/Pagination';
import { api } from '@/lib/api';
import { formatMAD } from '@/lib/format';
import { useDebounce } from '@/lib/useDebounce';
import { dateFr, EN_FRANCAIS, estChequeEnTransit, libellePeriode, TYPES_OPERATION } from '@/pages/tresorerie/commun';
import type { CompteTresorerie, ListeOperationsTresorerie, OperationTresorerie, TypeOperation } from '@/types';

const PAR_PAGE = 30;

/** Les filtres du journal, tels qu'ils vivent dans l'URL (`op_…`). */
export interface FiltresOperations {
    compte: number | null;
    /** '' (tous), un type, ou « depense,recette ». */
    type: string;
    statut: '' | 'valide' | 'annulee';
    du: string;
    au: string;
    q: string;
    page: number;
}

const CHOIX_TYPES: [string, string][] = [
    ['', 'Tous les types'],
    ['depense,recette', 'Dépenses et recettes'],
    ['depense', 'Dépenses'],
    ['recette', 'Recettes'],
    ['virement', 'Virements'],
    ['remise', 'Remises de chèques'],
    ['ouverture', "Soldes d'ouverture"],
];

/** Les totaux affichés, dans l'ordre de lecture. */
const ORDRE_TOTAUX: TypeOperation[] = ['depense', 'recette', 'virement', 'remise', 'ouverture'];
const TOTAUX_PLURIEL: Record<TypeOperation, string> = {
    depense: 'Dépenses',
    recette: 'Recettes',
    virement: 'Virements',
    remise: 'Remises',
    ouverture: "Soldes d'ouverture",
};

/**
 * Le montant VU DU COMPTE : une dépense sort (−), une recette et une remise
 * entrent (+). Un virement sort de sa source et entre dans sa destination —
 * signé seulement quand le journal est filtré sur l'un des deux comptes.
 * Le signe est écrit, pas seulement coloré.
 */
function sensDuMontant(op: OperationTresorerie, compte: number | null): -1 | 0 | 1 {
    switch (op.type) {
        case 'depense':
            return -1;
        case 'recette':
        case 'remise':
            return 1;
        case 'virement':
            return compte === null ? 0 : op.compte_tresorerie?.id === compte ? -1 : 1;
        case 'ouverture':
            return op.sens === 'crediteur' ? -1 : 1;
    }
}

/**
 * Journal des opérations de trésorerie : dépenses, recettes, virements,
 * remises de chèques, soldes d'ouverture — la PIÈCE de chacune, son statut,
 * et de quoi l'ouvrir ou l'annuler.
 *
 * LES FILTRES VIVENT DANS L'URL (`op_compte`, `op_type`, `op_statut`,
 * `op_du`, `op_au`, `op_q`, `op_page`), à côté de ceux des mouvements, sans
 * s'y mêler : un lien copié rouvre le même journal.
 *
 * LES TOTAUX portent sur TOUT le filtre, pas sur la page, et laissent de côté
 * les opérations annulées (leur effet est nul) — c'est le serveur qui les
 * calcule.
 */
export default function JournalOperations({
    filtres,
    comptes,
    gestion,
    onFiltres,
    lienOperation,
    lienCharge,
    onAnnuler,
}: {
    filtres: FiltresOperations;
    comptes: CompteTresorerie[];
    gestion: boolean;
    /** Change quelques filtres ; la page revient à 1 sauf si elle est donnée. */
    onFiltres: (changes: Partial<Record<keyof FiltresOperations, string | number | null>>) => void;
    lienOperation: (id: number) => string;
    /** La fiche de la charge récurrente dont une dépense a payé l'échéance. */
    lienCharge: (id: number) => string;
    onAnnuler: (id: number) => void;
}) {
    const ids = useId();

    // La recherche : le champ suit la frappe, l'URL (et la requête) un quart
    // de seconde plus tard.
    const [recherche, setRecherche] = useState(filtres.q);
    const rechercheRetardee = useDebounce(recherche, 300);
    useEffect(() => {
        if (rechercheRetardee !== filtres.q) onFiltres({ q: rechercheRetardee });
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [rechercheRetardee]);
    // Un retour arrière (ou « effacer ») change l'URL : le champ suit.
    useEffect(() => setRecherche(filtres.q), [filtres.q]);

    const periodeInversee = filtres.du !== '' && filtres.au !== '' && filtres.au < filtres.du;
    const filtre = filtres.compte !== null || filtres.type !== '' || filtres.statut !== '' || filtres.du !== '' || filtres.au !== '' || filtres.q !== '';

    const { data, isLoading, isError, isFetching, refetch } = useQuery({
        queryKey: ['tresorerie', 'operations', filtres],
        queryFn: async () =>
            (
                await api.get<ListeOperationsTresorerie>('/tresorerie/operations', {
                    ...EN_FRANCAIS,
                    params: {
                        compte_tresorerie_id: filtres.compte ?? undefined,
                        type: filtres.type || undefined,
                        statut: filtres.statut || undefined,
                        du: filtres.du || undefined,
                        au: filtres.au || undefined,
                        q: filtres.q || undefined,
                        page: filtres.page,
                        per_page: PAR_PAGE,
                    },
                })
            ).data,
        placeholderData: keepPreviousData,
        enabled: !periodeInversee,
    });

    const totaux = data ? ORDRE_TOTAUX.filter((t) => parseFloat(data.totaux[t]) !== 0) : [];
    const CHAMP_FILTRE = 'w-full min-w-0 rounded-md border border-slate-300 bg-white px-2.5 py-1.5 text-sm focus:border-emerald-500 focus:outline-none';
    const ETIQUETTE = 'mb-1 block text-xs font-medium text-slate-600';

    return (
        <div className="space-y-3">
            {/* Filtres : appliqués dès qu'ils changent, comme ceux des mouvements. */}
            <search className="grid grid-cols-2 gap-3 px-4 pt-4 sm:grid-cols-3 sm:px-5 lg:grid-cols-6">
                <div className="min-w-0">
                    <label htmlFor={`${ids}-type`} className={ETIQUETTE}>
                        Type
                    </label>
                    <select id={`${ids}-type`} value={filtres.type} onChange={(e) => onFiltres({ type: e.target.value })} className={CHAMP_FILTRE}>
                        {CHOIX_TYPES.map(([valeur, texte]) => (
                            <option key={valeur} value={valeur}>
                                {texte}
                            </option>
                        ))}
                    </select>
                </div>
                <div className="min-w-0">
                    <label htmlFor={`${ids}-compte`} className={ETIQUETTE}>
                        Compte
                    </label>
                    <select
                        id={`${ids}-compte`}
                        value={filtres.compte ?? ''}
                        onChange={(e) => onFiltres({ compte: e.target.value === '' ? null : Number(e.target.value) })}
                        className={CHAMP_FILTRE}
                    >
                        <option value="">Tous les comptes</option>
                        {comptes.map((c) => (
                            <option key={c.id} value={c.id}>
                                {c.libelle}
                            </option>
                        ))}
                    </select>
                </div>
                <div className="min-w-0">
                    <label htmlFor={`${ids}-statut`} className={ETIQUETTE}>
                        Statut
                    </label>
                    <select id={`${ids}-statut`} value={filtres.statut} onChange={(e) => onFiltres({ statut: e.target.value })} className={CHAMP_FILTRE}>
                        <option value="">Toutes</option>
                        <option value="valide">Valides</option>
                        <option value="annulee">Annulées</option>
                    </select>
                </div>
                <div className="min-w-0">
                    <label htmlFor={`${ids}-du`} className={ETIQUETTE}>
                        Du
                    </label>
                    <input
                        id={`${ids}-du`}
                        type="date"
                        value={filtres.du}
                        max={filtres.au || undefined}
                        onChange={(e) => onFiltres({ du: e.target.value })}
                        className={CHAMP_FILTRE}
                    />
                </div>
                <div className="min-w-0">
                    <label htmlFor={`${ids}-au`} className={ETIQUETTE}>
                        Au
                    </label>
                    <input
                        id={`${ids}-au`}
                        type="date"
                        value={filtres.au}
                        min={filtres.du || undefined}
                        onChange={(e) => onFiltres({ au: e.target.value })}
                        className={CHAMP_FILTRE}
                    />
                </div>
                <div className="min-w-0">
                    <label htmlFor={`${ids}-q`} className={ETIQUETTE}>
                        Rechercher
                    </label>
                    <input
                        id={`${ids}-q`}
                        type="search"
                        value={recherche}
                        onChange={(e) => setRecherche(e.target.value)}
                        placeholder="Code, libellé, référence"
                        autoComplete="off"
                        spellCheck={false}
                        className={CHAMP_FILTRE}
                    />
                </div>
            </search>

            <div className="flex flex-wrap items-center gap-x-4 gap-y-1 px-4 sm:px-5">
                {data && totaux.length > 0 && !periodeInversee && (
                    <dl className="flex flex-wrap gap-x-4 gap-y-1 text-sm text-slate-600">
                        {totaux.map((t) => (
                            <div key={t} className="flex gap-1.5">
                                <dt>{TOTAUX_PLURIEL[t]} :</dt>
                                <dd className="font-medium tabular-nums text-slate-900">{formatMAD(data.totaux[t])}</dd>
                            </div>
                        ))}
                        <div className="text-xs text-slate-400">(hors opérations annulées)</div>
                    </dl>
                )}
                {filtre && (
                    <button
                        type="button"
                        onClick={() => onFiltres({ compte: null, type: null, statut: null, du: null, au: null, q: null })}
                        className="ms-auto rounded-md px-2 py-1 text-sm text-slate-500 hover:bg-slate-100 hover:text-slate-800"
                    >
                        Effacer les filtres
                    </button>
                )}
            </div>

            {periodeInversee ? (
                <p className="px-4 pb-4 text-sm text-amber-700 sm:px-5">La date de fin précède la date de début.</p>
            ) : isError ? (
                <div className="mx-4 mb-4 flex items-center gap-3 rounded-md bg-red-50 px-3 py-2 text-sm text-red-700 sm:mx-5">
                    Le journal n'a pas pu être chargé.
                    <button type="button" onClick={() => refetch()} className="font-medium underline">
                        Réessayer
                    </button>
                </div>
            ) : isLoading || !data ? (
                <p className="px-4 pb-6 text-sm text-slate-400 sm:px-5">Chargement des opérations…</p>
            ) : data.data.length === 0 ? (
                <p className="px-4 pb-6 text-sm text-slate-500 sm:px-5">
                    {filtre
                        ? 'Aucune opération ne correspond à ces filtres.'
                        : gestion
                          ? 'Aucune opération pour le moment : « Dépense », « Recette », « Virement » et « Remise de chèques » en ajoutent.'
                          : 'Aucune opération pour le moment.'}
                </p>
            ) : (
                <>
                    {/* Défilant au clavier aussi : sur un téléphone, les colonnes
                        dépassent l'écran. La région porte le nom du tableau. */}
                    <div
                        tabIndex={0}
                        role="region"
                        aria-labelledby={`${ids}-titre`}
                        aria-busy={isFetching}
                        className={`overflow-x-auto focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-emerald-500 ${isFetching ? 'opacity-60' : ''}`}
                    >
                        <table className="w-full text-sm">
                            <caption id={`${ids}-titre`} className="sr-only">
                                Opérations de trésorerie, de la plus récente à la plus ancienne
                            </caption>
                            <thead className="border-y border-slate-200 bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                                <tr>
                                    <th scope="col" className="px-4 py-2 text-start">Date</th>
                                    <th scope="col" className="px-3 py-2 text-start">Pièce</th>
                                    <th scope="col" className="px-3 py-2 text-start">Libellé</th>
                                    <th scope="col" className="px-3 py-2 text-start">Compte</th>
                                    <th scope="col" className="px-3 py-2 text-end">Montant</th>
                                    {gestion && (
                                        // Positionnée : sans ancêtre positionné, le texte sr-only
                                        // (absolu) sortait de la région défilante et élargissait
                                        // la page à 825 px sur un téléphone.
                                        <th scope="col" className="relative px-4 py-2 text-end">
                                            <span className="sr-only">Actions</span>
                                        </th>
                                    )}
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100">
                                {data.data.map((op) => {
                                    const sens = sensDuMontant(op, filtres.compte);
                                    const annulee = op.statut === 'annulee';

                                    return (
                                        <tr key={op.id} className={`align-top hover:bg-slate-50 ${annulee ? 'text-slate-400' : ''}`}>
                                            <td className="whitespace-nowrap px-4 py-2 tabular-nums text-slate-600">{dateFr(op.date)}</td>
                                            <td className="whitespace-nowrap px-3 py-2">
                                                {/* Repère stable de la ligne : le détail y rend le focus
                                                    quand le bouton « Annuler » qui l'a ouvert a disparu. */}
                                                <Link
                                                    to={lienOperation(op.id)}
                                                    replace
                                                    data-journal-operation={op.id}
                                                    className="font-mono text-xs text-emerald-700 hover:underline"
                                                >
                                                    {op.code}
                                                </Link>
                                                <div className="text-xs text-slate-500">
                                                    {TYPES_OPERATION[op.type]}
                                                    {annulee && (
                                                        <>
                                                            {' '}
                                                            <span className="ms-1 rounded bg-red-50 px-1 font-medium text-red-700">annulée</span>
                                                        </>
                                                    )}
                                                </div>
                                            </td>
                                            <td className="min-w-48 max-w-80 px-3 py-2 text-slate-800">
                                                <span className={annulee ? 'line-through decoration-slate-300' : undefined}>{op.libelle ?? '—'}</span>
                                                {op.tiers && <div className="text-xs text-slate-500">{op.tiers.name}</div>}
                                                {op.charge_recurrente && (
                                                    <div className="text-xs text-slate-500">
                                                        Échéance{op.periode ? ` ${libellePeriode(op.periode)}` : ''} ·{' '}
                                                        <Link to={lienCharge(op.charge_recurrente.id)} className="text-emerald-700 hover:underline">
                                                            {op.charge_recurrente.libelle}
                                                        </Link>
                                                    </div>
                                                )}
                                            </td>
                                            {/* Positionnée : le « vers » lu (sr-only) reste dans la région défilante. */}
                                            <td className="relative min-w-32 px-3 py-2 text-slate-600">
                                                {op.type === 'virement' ? (
                                                    // La flèche est muette, « vers » est lu : un aria-label sur un
                                                    // <span> générique est ignoré des lecteurs d'écran.
                                                    <>
                                                        {op.compte_tresorerie?.libelle} <span aria-hidden="true">→</span>
                                                        <span className="sr-only"> vers </span> {op.compte_tresorerie_destination?.libelle}
                                                    </>
                                                ) : estChequeEnTransit(op) ? (
                                                    // Recette reçue par chèque : en 5111 jusqu'à son bordereau.
                                                    <>
                                                        Chèques à encaisser
                                                        <span className="block text-xs text-slate-500">
                                                            {op.remise
                                                                ? `remis par ${op.remise.code}`
                                                                : op.remis_hors_bordereau
                                                                  ? 'remis hors bordereau'
                                                                  : annulee
                                                                    ? '5111'
                                                                    : 'à remettre en banque'}
                                                        </span>
                                                    </>
                                                ) : (
                                                    (op.compte_tresorerie?.libelle ?? '—')
                                                )}
                                            </td>
                                            <td
                                                className={`whitespace-nowrap px-3 py-2 text-end tabular-nums ${
                                                    annulee ? '' : sens < 0 ? 'text-slate-800' : sens > 0 ? 'text-emerald-700' : 'text-slate-700'
                                                }`}
                                            >
                                                {sens < 0 ? '−' : sens > 0 ? '+' : ''}
                                                {formatMAD(op.montant)}
                                            </td>
                                            {gestion && (
                                                <td className="whitespace-nowrap px-4 py-2 text-end">
                                                    {/* Seulement si le serveur l'accepterait (`annulable`, calculé
                                                        pour toute la page) : pointée, lettrée ou d'un exercice
                                                        clôturé, la raison se lit dans le détail de la pièce. */}
                                                    {op.annulable && (
                                                        <button
                                                            type="button"
                                                            onClick={() => onAnnuler(op.id)}
                                                            className="relative rounded-md border border-slate-200 px-2 py-0.5 text-xs text-slate-600 transition hover:border-red-200 hover:bg-red-50 hover:text-red-700"
                                                        >
                                                            Annuler<span className="sr-only"> {op.code}</span>
                                                        </button>
                                                    )}
                                                </td>
                                            )}
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                    <Pagination meta={data.meta} onPage={(p) => onFiltres({ page: p === 1 ? null : p })} />
                </>
            )}
        </div>
    );
}
