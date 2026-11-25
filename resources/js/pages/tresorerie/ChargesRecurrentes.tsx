import { useEffect, useId, useRef, useState } from 'react';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { Link } from 'react-router-dom';
import { api } from '@/lib/api';
import { formatMAD } from '@/lib/format';
import { dateFr, EN_FRANCAIS, periodiciteLisible } from '@/pages/tresorerie/commun';
import DetailCharge from '@/pages/tresorerie/DetailCharge';
import EcheancesCharges from '@/pages/tresorerie/EcheancesCharges';
import FormulaireCharge from '@/pages/tresorerie/FormulaireCharge';
import type { ChargeRecurrente, EcheanceCharge, EcheancierCharges } from '@/types';

/** Le jour J + n, en date LOCALE : `toISOString()` donnerait la veille après minuit à l'est de Greenwich. */
function dansJours(n: number): string {
    const d = new Date();
    d.setDate(d.getDate() + n);

    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

/** « 2 dépenses · 4 999,00 MAD », « 1 recette · 6 000,00 MAD » : sorties et entrées ne s'additionnent pas. */
function resume(echeances: EcheanceCharge[]): string {
    const parts: string[] = [];
    for (const [type, un, plusieurs] of [
        ['depense', 'dépense', 'dépenses'],
        ['recette', 'recette', 'recettes'],
    ] as const) {
        const liste = echeances.filter((e) => e.charge.type === type);
        if (liste.length === 0) continue;
        const total = liste.reduce((s, e) => s + Math.round(parseFloat(e.montant_prevu) * 100), 0);
        parts.push(`${liste.length} ${liste.length > 1 ? plusieurs : un} · ${formatMAD(total / 100)}`);
    }

    return parts.join(' ; ');
}

/**
 * Charges et recettes récurrentes : les ÉCHÉANCES À PAYER d'abord (en retard,
 * puis les 30 prochains jours) — c'est là qu'on agit —, puis la liste des
 * charges, dont la fiche s'ouvre par l'URL (`?charge=12`) : un lien du
 * prévisionnel y mène directement.
 */
export default function ChargesRecurrentes({
    gestion,
    chargeId,
    lienCharge,
    fermerCharge,
    lienOperation,
}: {
    gestion: boolean;
    chargeId: number | null;
    lienCharge: (id: number) => string;
    fermerCharge: () => void;
    lienOperation: (id: number) => string;
}) {
    const ids = useId();
    const [creation, setCreation] = useState(false);
    const [filtre, setFiltre] = useState<'' | 'depense' | 'recette'>('');
    const [avis, setAvis] = useState<{ texte: string; chargeId?: number } | null>(null);
    const messageAvis = useRef<HTMLParagraphElement>(null);
    const au = dansJours(30);

    // Un avis neuf prend le focus — une fois les panneaux FERMÉS : la fiche
    // d'une charge supprimée se ferme par l'URL, parfois un rendu plus tard ;
    // tant qu'elle est ouverte, le reste de la page est inerte et l'avis ne
    // peut pas recevoir le focus.
    const avisAFocaliser = useRef(false);
    useEffect(() => {
        if (avis) avisAFocaliser.current = true;
    }, [avis]);
    useEffect(() => {
        if (avisAFocaliser.current && chargeId === null && !creation) {
            avisAFocaliser.current = false;
            messageAvis.current?.focus();
        }
    }, [avis, chargeId, creation]);

    const echeances = useQuery({
        queryKey: ['tresorerie', 'echeances', 'a-payer', au],
        queryFn: async () =>
            (
                await api.get<EcheancierCharges>('/tresorerie/charges/echeances', {
                    ...EN_FRANCAIS,
                    params: { etat: 'en_retard,a_venir', au },
                })
            ).data,
        placeholderData: keepPreviousData,
    });

    const charges = useQuery({
        queryKey: ['tresorerie', 'charges', filtre],
        queryFn: async () =>
            (await api.get<{ data: ChargeRecurrente[] }>('/tresorerie/charges', { ...EN_FRANCAIS, params: { type: filtre || undefined } })).data
                .data,
        placeholderData: keepPreviousData,
    });

    const enRetard = (echeances.data?.data ?? []).filter((e) => e.etat === 'en_retard');
    const aVenir = (echeances.data?.data ?? []).filter((e) => e.etat === 'a_venir');

    return (
        <div className="min-w-0 space-y-6">
            {/* Toujours présente ET affichée (vide, sans marge) : une région d'état n'annonce que ce qui change en elle. */}
            <div role="status" className="empty:mb-0">
                {avis && (
                    <p
                        ref={messageAvis}
                        tabIndex={-1}
                        className="flex flex-wrap items-center gap-x-3 gap-y-1 rounded-md bg-emerald-50 px-4 py-2 text-sm text-emerald-800 focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-500"
                    >
                        <span className="min-w-0">{avis.texte}</span>
                        {avis.chargeId !== undefined && (
                            <Link to={lienCharge(avis.chargeId)} className="font-medium underline">
                                Ouvrir la fiche
                            </Link>
                        )}
                        <button
                            type="button"
                            onClick={() => setAvis(null)}
                            aria-label="Masquer ce message"
                            className="ms-auto rounded px-1.5 text-lg leading-none text-emerald-700 hover:bg-emerald-100"
                        >
                            <span aria-hidden>×</span>
                        </button>
                    </p>
                )}
            </div>

            <section aria-labelledby="tresorerie-echeances" className="min-w-0 rounded-xl bg-white p-4 shadow-sm sm:p-5">
                <h2 id="tresorerie-echeances" tabIndex={-1} className="font-medium text-slate-900 focus:outline-none">
                    Échéances à payer
                </h2>
                <p className="mt-0.5 text-xs text-slate-500">
                    En retard, et d'ici le {dateFr(au)}. Payer crée la dépense (ou la recette) liée ; rien n'est passé sans ce geste.
                </p>
                {echeances.data && (enRetard.length > 0 || aVenir.length > 0) && (
                    <dl className="mt-2 flex flex-wrap gap-x-6 gap-y-1 text-sm">
                        {enRetard.length > 0 && (
                            <div className="flex flex-wrap gap-x-1.5">
                                <dt className="font-medium text-red-700">En retard :</dt>
                                <dd className="tabular-nums text-slate-800">{resume(enRetard)}</dd>
                            </div>
                        )}
                        {aVenir.length > 0 && (
                            <div className="flex flex-wrap gap-x-1.5">
                                <dt className="font-medium text-slate-700">À venir sous 30 jours :</dt>
                                <dd className="tabular-nums text-slate-800">{resume(aVenir)}</dd>
                            </div>
                        )}
                    </dl>
                )}
                <div className={`mt-3 ${echeances.isFetching && echeances.data ? 'opacity-60 transition-opacity' : ''}`}>
                    {echeances.isError ? (
                        <p className="flex flex-wrap items-center gap-3 rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">
                            Les échéances n'ont pas pu être chargées.
                            <button type="button" onClick={() => echeances.refetch()} className="font-medium underline">
                                Réessayer
                            </button>
                        </p>
                    ) : !echeances.data ? (
                        <p className="text-sm text-slate-400">Chargement des échéances…</p>
                    ) : (
                        <EcheancesCharges
                            echeances={echeances.data.data}
                            gestion={gestion}
                            legende="Échéances de charges et recettes récurrentes à payer : en retard et sous 30 jours"
                            vide="Rien à payer : aucune échéance en retard ni dans les 30 prochains jours."
                            lienCharge={lienCharge}
                            lienOperation={lienOperation}
                            titreRepli={() => document.getElementById('tresorerie-echeances')}
                        />
                    )}
                </div>
            </section>

            <section aria-labelledby="tresorerie-charges" className="min-w-0 rounded-xl bg-white shadow-sm">
                <div className="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 px-4 py-3 sm:px-5">
                    <div className="min-w-0">
                        <h2 id="tresorerie-charges" tabIndex={-1} className="font-medium text-slate-900 focus:outline-none">
                            Charges et recettes récurrentes
                        </h2>
                        <p className="text-xs text-slate-500">Loyers, abonnements, assurances, sous-locations… : des modèles, payés échéance par échéance.</p>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        <label htmlFor={`${ids}-filtre`} className="sr-only">
                            Afficher
                        </label>
                        <select
                            id={`${ids}-filtre`}
                            value={filtre}
                            onChange={(e) => setFiltre(e.target.value as typeof filtre)}
                            className="min-w-0 rounded-md border border-slate-300 bg-white px-2.5 py-1.5 text-sm focus:border-emerald-500 focus:outline-none"
                        >
                            <option value="">Dépenses et recettes</option>
                            <option value="depense">Dépenses</option>
                            <option value="recette">Recettes</option>
                        </select>
                        {gestion && (
                            <button
                                type="button"
                                onClick={() => {
                                    setAvis(null);
                                    setCreation(true);
                                }}
                                className="rounded-md bg-emerald-600 px-3 py-2 text-sm font-medium text-white transition hover:bg-emerald-700"
                            >
                                Nouvelle charge récurrente
                            </button>
                        )}
                    </div>
                </div>

                {charges.isError ? (
                    <p className="m-4 flex flex-wrap items-center gap-3 rounded-md bg-red-50 px-3 py-2 text-sm text-red-700 sm:m-5">
                        Les charges n'ont pas pu être chargées.
                        <button type="button" onClick={() => charges.refetch()} className="font-medium underline">
                            Réessayer
                        </button>
                    </p>
                ) : !charges.data ? (
                    <p className="px-4 py-6 text-sm text-slate-400 sm:px-5">Chargement des charges…</p>
                ) : charges.data.length === 0 ? (
                    <p className="px-4 py-6 text-sm text-slate-500 sm:px-5">
                        {filtre !== ''
                            ? 'Aucune charge de ce type.'
                            : gestion
                              ? 'Aucune charge récurrente : « Nouvelle charge récurrente » en ajoute une (loyer, abonnement…).'
                              : 'Aucune charge récurrente.'}
                    </p>
                ) : (
                    <div
                        tabIndex={0}
                        role="region"
                        aria-labelledby={`${ids}-legende`}
                        className={`overflow-x-auto rounded-b-xl focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-emerald-500 ${
                            charges.isFetching ? 'opacity-60' : ''
                        }`}
                    >
                        <table className="w-full text-sm">
                            <caption id={`${ids}-legende`} className="sr-only">
                                Charges et recettes récurrentes, par ordre alphabétique
                            </caption>
                            <thead className="border-b border-slate-200 bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                                <tr>
                                    <th scope="col" className="px-4 py-2 text-start font-medium">
                                        Libellé
                                    </th>
                                    <th scope="col" className="px-3 py-2 text-start font-medium">
                                        Échéance
                                    </th>
                                    <th scope="col" className="px-3 py-2 text-end font-medium">
                                        Montant prévu
                                    </th>
                                    <th scope="col" className="px-3 py-2 text-start font-medium">
                                        Prochaine
                                    </th>
                                    <th scope="col" className="px-4 py-2 text-start font-medium">
                                        État
                                    </th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100">
                                {charges.data.map((c) => (
                                    <tr key={c.id} className="align-top hover:bg-slate-50">
                                        <td className="min-w-48 px-4 py-2">
                                            <Link
                                                to={lienCharge(c.id)}
                                                data-charge={c.id}
                                                aria-current={chargeId === c.id ? 'true' : undefined}
                                                className="font-medium text-emerald-700 hover:underline"
                                            >
                                                {c.libelle}
                                            </Link>
                                            <span className="block text-xs text-slate-500">
                                                {c.type === 'depense' ? 'Dépense' : 'Recette'}
                                                {c.tiers && ` · ${c.tiers.name}`}
                                            </span>
                                        </td>
                                        <td className="min-w-40 px-3 py-2 text-slate-700">{periodiciteLisible(c)}</td>
                                        <td className="whitespace-nowrap px-3 py-2 text-end tabular-nums text-slate-900">
                                            {c.type === 'depense' ? '−' : '+'}
                                            {formatMAD(c.montant)}
                                        </td>
                                        <td className="whitespace-nowrap px-3 py-2 tabular-nums text-slate-700">
                                            {c.prochaine_echeance ? (
                                                <>
                                                    {dateFr(c.prochaine_echeance.date)}
                                                    <span className="block text-xs text-slate-500">{c.prochaine_echeance.libelle_periode}</span>
                                                </>
                                            ) : (
                                                <span className="text-slate-400">—</span>
                                            )}
                                        </td>
                                        <td className="min-w-32 px-4 py-2 text-xs">
                                            {c.terminee ? (
                                                <span className="text-slate-500">Terminée le {dateFr(c.date_fin)}</span>
                                            ) : c.statut === 'suspendue' ? (
                                                <span className="font-medium text-amber-700">Suspendue</span>
                                            ) : (
                                                <span className="text-emerald-700">Active</span>
                                            )}
                                            {c.date_fin && !c.terminee && <span className="block text-slate-500">jusqu'au {dateFr(c.date_fin)}</span>}
                                            {c.en_retard.nombre > 0 && (
                                                <span className="block font-medium text-red-700">
                                                    {c.en_retard.nombre} échéance{c.en_retard.nombre > 1 ? 's' : ''} en retard
                                                </span>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </section>

            {creation && (
                <FormulaireCharge
                    onFermer={() => setCreation(false)}
                    onEnregistree={(c) => {
                        setCreation(false);
                        setAvis({
                            texte: `Charge « ${c.libelle} » créée — ${periodiciteLisible(c)}${
                                c.prochaine_echeance ? `, prochaine échéance le ${dateFr(c.prochaine_echeance.date)}` : ''
                            }.`,
                            chargeId: c.id,
                        });
                    }}
                />
            )}

            {chargeId !== null && (
                <DetailCharge
                    key={chargeId}
                    id={chargeId}
                    gestion={gestion}
                    lienOperation={lienOperation}
                    onFermer={fermerCharge}
                    onSupprimee={(libelle) => {
                        fermerCharge();
                        setAvis({ texte: `Charge « ${libelle} » supprimée.` });
                    }}
                />
            )}
        </div>
    );
}
