import { useEffect, useMemo, useRef, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import SelecteurProduit from '@/components/SelecteurProduit';
import { api } from '@/lib/api';
import type { Entrepot, Inventaire, Paginated, Produit } from '@/types';
import { useT } from '@/lib/langue';
import { useConfirmer } from '@/components/Confirmation';

const STATUT_BADGE: Record<string, string> = {
    brouillon: 'bg-slate-100 text-slate-600',
    valide: 'bg-emerald-100 text-emerald-700',
};

/* ------------------------------------------------------------------ */
/* Liste + création                                                    */
/* ------------------------------------------------------------------ */

export default function Inventaires({ entrepots }: { entrepots: Entrepot[] }) {
    const t = useT();
    const [selectedId, setSelectedId] = useState<number | null>(null);
    const [creating, setCreating] = useState(false);
    const [entrepotId, setEntrepotId] = useState('');
    const [note, setNote] = useState('');
    const [error, setError] = useState<string | null>(null);
    const queryClient = useQueryClient();

    // Retour à la liste (« Retour », ou l'inventaire supprimé après sa
    // confirmation) : le bouton qui avait le focus a disparu avec le détail, il
    // tomberait sur <body>. La liste le reprend.
    const tableau = useRef<HTMLTableElement>(null);
    const retourListe = useRef(false);
    useEffect(() => {
        if (selectedId !== null || !retourListe.current) return;
        retourListe.current = false;
        tableau.current?.focus();
    }, [selectedId]);

    const { data, isLoading } = useQuery({
        queryKey: ['inventaires'],
        queryFn: async () => {
            const { data } = await api.get<Paginated<Inventaire>>('/stock/inventaires');
            return data.data;
        },
    });

    const creer = useMutation({
        mutationFn: async () => {
            const { data } = await api.post<{ data: Inventaire }>('/stock/inventaires', {
                entrepot_id: parseInt(entrepotId, 10),
                note: note || null,
            });
            return data.data;
        },
        onSuccess: (inventaire) => {
            setError(null);
            setCreating(false);
            setNote('');
            setEntrepotId('');
            queryClient.invalidateQueries({ queryKey: ['inventaires'] });
            setSelectedId(inventaire.id);
        },
        onError: (err: any) => {
            const messages = err?.response?.data?.errors;
            setError(messages ? (Object.values(messages).flat() as string[]).join(' ') : 'Création impossible.');
        },
    });

    if (selectedId !== null) {
        return (
            <InventaireDetail
                id={selectedId}
                onBack={() => {
                    retourListe.current = true;
                    setSelectedId(null);
                }}
            />
        );
    }

    const input =
        'rounded-md border border-slate-300 bg-white px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none';

    return (
        <div className="space-y-4">
            <div className="flex items-center justify-between">
                <p className="text-sm text-slate-500">
                    Un inventaire fige les quantités théoriques d'un entrepôt ; la validation génère les
                    ajustements de stock.
                </p>
                <button
                    onClick={() => setCreating((v) => !v)}
                    disabled={entrepots.length === 0}
                    className="rounded-md bg-emerald-600 px-4 py-2 text-sm font-medium text-white transition hover:bg-emerald-700 disabled:opacity-60"
                >
                    {t('+ Nouvel inventaire')}
                </button>
            </div>

            {creating && (
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        creer.mutate();
                    }}
                    className="flex flex-wrap items-end gap-3 rounded-xl bg-white p-5 shadow-sm"
                >
                    {error && (
                        <div className="w-full rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">{error}</div>
                    )}
                    <div>
                        <label className="mb-1 block text-xs font-medium text-slate-600">{t('Entrepôt à inventorier')}</label>
                        <select required value={entrepotId} onChange={(e) => setEntrepotId(e.target.value)} className={input}>
                            <option value="">{t('— Choisir —')}</option>
                            {entrepots.map((entrepot) => (
                                <option key={entrepot.id} value={entrepot.id}>
                                    {entrepot.name}
                                </option>
                            ))}
                        </select>
                    </div>
                    <div className="flex-1">
                        <label className="mb-1 block text-xs font-medium text-slate-600">{t('Note')}</label>
                        <input value={note} onChange={(e) => setNote(e.target.value)} className={`${input} w-full`} />
                    </div>
                    <button
                        type="submit"
                        disabled={creer.isPending}
                        className="rounded-md bg-emerald-600 px-4 py-2 text-sm font-medium text-white transition hover:bg-emerald-700 disabled:opacity-60"
                    >
                        {t('Démarrer le comptage')}
                    </button>
                </form>
            )}

            <div className="overflow-x-auto rounded-xl bg-white shadow-sm">
                <table ref={tableau} tabIndex={-1} aria-label={t('Inventaire')} className="w-full text-left text-sm focus:outline-none">
                    <thead className="border-b border-slate-200 bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                        <tr>
                            <th className="px-4 py-3">{t('Code')}</th>
                            <th className="px-4 py-3">{t('Entrepôt')}</th>
                            <th className="px-4 py-3">{t('Statut')}</th>
                            <th className="px-4 py-3">{t('Date')}</th>
                            <th className="px-4 py-3 text-right">{t('Action')}</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100">
                        {isLoading && (
                            <tr>
                                <td colSpan={5} className="px-4 py-8 text-center text-slate-400">{t('Chargement…')}</td>
                            </tr>
                        )}
                        {!isLoading && data?.length === 0 && (
                            <tr>
                                <td colSpan={5} className="px-4 py-10 text-center text-slate-400">
                                    {t('Aucun inventaire. Démarrez-en un pour compter votre stock physique.')}
                                </td>
                            </tr>
                        )}
                        {data?.map((inventaire) => (
                            <tr key={inventaire.id} className="hover:bg-slate-50">
                                <td className="px-4 py-3 font-mono text-xs text-slate-600">{inventaire.code}</td>
                                <td className="px-4 py-3 text-slate-700">{inventaire.entrepot?.name ?? '—'}</td>
                                <td className="px-4 py-3">
                                    <span className={`rounded px-1.5 py-0.5 text-xs ${STATUT_BADGE[inventaire.statut]}`}>
                                        {inventaire.statut === 'valide' ? 'Validé' : 'Brouillon'}
                                    </span>
                                </td>
                                <td className="px-4 py-3 text-slate-500">
                                    {new Date(inventaire.created_at).toLocaleDateString('fr-FR')}
                                </td>
                                <td className="px-4 py-3 text-right">
                                    <button
                                        onClick={() => setSelectedId(inventaire.id)}
                                        className="text-sm font-medium text-emerald-600 hover:underline"
                                    >
                                        {inventaire.statut === 'valide' ? 'Consulter' : 'Compter →'}
                                    </button>
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </div>
    );
}

/* ------------------------------------------------------------------ */
/* Détail : saisie du comptage + validation                            */
/* ------------------------------------------------------------------ */

function InventaireDetail({ id, onBack }: { id: number; onBack: () => void }) {
    const t = useT();
    const confirmer = useConfirmer();
    // Validé, l'inventaire perd ses boutons : le focus, revenu sur « Valider »
    // après la confirmation, irait sur <body>. Le titre, lui, reste.
    const titre = useRef<HTMLHeadingElement>(null);
    const [counts, setCounts] = useState<Record<number, string>>({});
    const [extra, setExtra] = useState<{ id: number; code: string; name: string; unit: string | null }[]>([]);
    // L'article complet choisi dans le sélecteur : son code, son nom et son
    // unité rejoignent les lignes à l'ajout, sans le relire.
    const [aAjouter, setAAjouter] = useState<Produit | null>(null);
    const [error, setError] = useState<string | null>(null);
    const queryClient = useQueryClient();

    const { data: inventaire, isLoading } = useQuery({
        queryKey: ['inventaire', id],
        queryFn: async () => {
            const { data } = await api.get<{ data: Inventaire }>(`/stock/inventaires/${id}`);
            return data.data;
        },
    });

    const readonly = inventaire?.statut === 'valide';

    // Initialise les quantités comptées à partir des lignes chargées.
    useEffect(() => {
        if (inventaire?.lignes) {
            const initial: Record<number, string> = {};
            for (const ligne of inventaire.lignes) {
                initial[ligne.produit_id] = ligne.quantite_comptee !== null ? String(parseFloat(ligne.quantite_comptee)) : '';
            }
            setCounts(initial);
        }
    }, [inventaire]);

    const comptagesPayload = () => {
        const ids = new Set<number>([...(inventaire?.lignes?.map((l) => l.produit_id) ?? []), ...extra.map((e) => e.id)]);
        return [...ids].map((produitId) => ({
            produit_id: produitId,
            quantite_comptee: counts[produitId] === '' || counts[produitId] === undefined ? null : parseFloat(counts[produitId]),
        }));
    };

    const invalidate = () => {
        queryClient.invalidateQueries({ queryKey: ['inventaire', id] });
        queryClient.invalidateQueries({ queryKey: ['inventaires'] });
        queryClient.invalidateQueries({ queryKey: ['stock-niveaux'] });
        queryClient.invalidateQueries({ queryKey: ['stock-mouvements'] });
    };

    const onError = (err: any) => {
        const messages = err?.response?.data?.errors;
        setError(messages ? (Object.values(messages).flat() as string[]).join(' ') : 'Action impossible.');
    };

    const enregistrer = useMutation({
        mutationFn: () => api.put(`/stock/inventaires/${id}`, { comptages: comptagesPayload() }),
        onSuccess: () => {
            setError(null);
            setExtra([]);
            invalidate();
        },
        onError,
    });

    const valider = useMutation({
        mutationFn: async () => {
            await api.put(`/stock/inventaires/${id}`, { comptages: comptagesPayload() });
            return api.post(`/stock/inventaires/${id}/valider`);
        },
        onSuccess: () => {
            setError(null);
            setExtra([]);
            invalidate();
            titre.current?.focus();
        },
        onError,
    });

    const supprimer = useMutation({
        mutationFn: () => api.delete(`/stock/inventaires/${id}`),
        onSuccess: () => {
            queryClient.invalidateQueries({ queryKey: ['inventaires'] });
            onBack();
        },
        onError,
    });

    /*
     * Articles déjà dans l'inventaire. On les écartait d'une liste chargée
     * d'avance — les 200 premiers produits, les suivants n'étaient pas
     * ajoutables. Ils se cherchent désormais parmi TOUS les produits ; un
     * article déjà présent reste visible dans les résultats, marqué comme tel
     * (le cacher ferait croire, sur une recherche par référence, qu'il
     * n'existe pas), et son ajout est refusé.
     */
    const presents = useMemo(
        () => new Set<number>([...(inventaire?.lignes?.map((l) => l.produit_id) ?? []), ...extra.map((e) => e.id)]),
        [inventaire, extra],
    );
    const dejaPresent = aAjouter !== null && presents.has(aAjouter.id);

    // Rien n'a encore touché le stock : seul le comptage saisi se perd.
    const demanderSuppression = async (code: string) => {
        const oui = await confirmer({
            titre: t("Supprimer l'inventaire {code} ?", { code }),
            message: t("Les quantités comptées sont perdues ; le stock n'a pas encore été ajusté. La suppression est définitive."),
            action: t('Supprimer'),
            danger: true,
        });
        if (oui) supprimer.mutate();
    };

    // Le geste qui ajuste le stock, sans retour : la fenêtre dit lequel, et ce
    // que deviennent les articles laissés sans quantité.
    const demanderValidation = async (code: string, entrepot: string) => {
        const oui = await confirmer({
            titre: t("Valider l'inventaire {code} ?", { code }),
            message: t(
                "Le comptage est enregistré, puis le stock de « {entrepot} » prend les quantités comptées : chaque écart devient un mouvement d'ajustement. Les articles sans quantité comptée ne bougent pas. Un inventaire validé ne se modifie plus.",
                { entrepot },
            ),
            action: t('Valider et ajuster le stock'),
        });
        if (oui) valider.mutate();
    };

    if (isLoading || !inventaire) {
        return <div className="py-8 text-center text-slate-400">{t('Chargement…')}</div>;
    }

    const rows = [
        ...(inventaire.lignes ?? []).map((l) => ({
            produit_id: l.produit_id,
            code: l.produit?.code ?? '—',
            name: l.produit?.name ?? '—',
            unit: l.produit?.unit ?? null,
            theorique: parseFloat(l.quantite_theorique),
        })),
        ...extra.map((e) => ({ produit_id: e.id, code: e.code, name: e.name, unit: e.unit, theorique: 0 })),
    ];

    const input =
        'rounded-md border border-slate-300 bg-white px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none';

    return (
        <div className="space-y-4">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <button onClick={onBack} className="text-sm text-emerald-600 hover:underline">
                        {t('← Retour aux inventaires')}
                    </button>
                    <h2 ref={titre} tabIndex={-1} className="mt-1 flex items-center gap-2 text-lg font-semibold text-slate-900 focus:outline-none">
                        <span className="font-mono">{inventaire.code}</span>
                        <span className={`rounded px-1.5 py-0.5 text-xs ${STATUT_BADGE[inventaire.statut]}`}>
                            {readonly ? 'Validé' : 'Brouillon'}
                        </span>
                    </h2>
                    <p className="text-sm text-slate-500">{inventaire.entrepot?.name}</p>
                </div>
                {!readonly && (
                    <div className="flex gap-2">
                        <button
                            type="button"
                            onClick={() => demanderSuppression(inventaire.code)}
                            className="rounded-md border border-slate-300 px-3 py-2 text-sm text-red-600 transition hover:bg-red-50"
                        >
                            {t('Supprimer')}
                        </button>
                        <button
                            onClick={() => enregistrer.mutate()}
                            disabled={enregistrer.isPending}
                            className="rounded-md border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 transition hover:bg-slate-50 disabled:opacity-60"
                        >
                            {enregistrer.isPending ? 'Enregistrement…' : 'Enregistrer le comptage'}
                        </button>
                        <button
                            type="button"
                            onClick={() => demanderValidation(inventaire.code, inventaire.entrepot?.name ?? '—')}
                            disabled={valider.isPending}
                            className="rounded-md bg-emerald-600 px-4 py-2 text-sm font-medium text-white transition hover:bg-emerald-700 disabled:opacity-60"
                        >
                            {valider.isPending ? 'Validation…' : 'Valider l\'inventaire'}
                        </button>
                    </div>
                )}
            </div>

            {/* Région toujours là, seul son texte change : une région qui naît
                avec son message n'est pas lue partout (VoiceOver). Après une
                confirmation, le focus est loin d'ici. Vide, `empty:m-0` lui ôte
                l'écart de space-y. */}
            <div role="alert" className="empty:m-0">
                {error && <p className="rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">{error}</p>}
            </div>

            <div className="overflow-x-auto rounded-xl bg-white shadow-sm">
                <table className="w-full text-left text-sm">
                    <thead className="border-b border-slate-200 bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                        <tr>
                            <th className="px-4 py-3">{t('Code')}</th>
                            <th className="px-4 py-3">{t('Produit')}</th>
                            <th className="px-4 py-3 text-right">{t('Théorique')}</th>
                            <th className="px-4 py-3 text-right">{t('Compté')}</th>
                            <th className="px-4 py-3 text-right">{t('Écart')}</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100">
                        {rows.length === 0 && (
                            <tr>
                                <td colSpan={5} className="px-4 py-10 text-center text-slate-400">
                                    {t('Aucun stock recensé dans cet entrepôt.')}
                                    {!readonly && ' Ajoutez les produits comptés ci-dessous.'}
                                </td>
                            </tr>
                        )}
                        {rows.map((row) => {
                            const val = counts[row.produit_id] ?? '';
                            const ecart = val === '' ? null : Math.round((parseFloat(val) - row.theorique) * 1000) / 1000;
                            return (
                                <tr key={row.produit_id} className="hover:bg-slate-50">
                                    <td className="px-4 py-3 font-mono text-xs text-slate-600">{row.code}</td>
                                    <td className="px-4 py-3 font-medium text-slate-900">
                                        {row.name}
                                        {row.unit && <span className="ml-1 text-xs text-slate-400">/ {row.unit}</span>}
                                    </td>
                                    <td className="px-4 py-3 text-right tabular-nums text-slate-500">{row.theorique}</td>
                                    <td className="px-4 py-3 text-right">
                                        {readonly ? (
                                            <span className="tabular-nums text-slate-900">{val === '' ? '—' : parseFloat(val)}</span>
                                        ) : (
                                            <input
                                                type="number"
                                                step="0.001"
                                                min="0"
                                                value={val}
                                                onChange={(e) =>
                                                    setCounts((c) => ({ ...c, [row.produit_id]: e.target.value }))
                                                }
                                                className={`${input} w-28 text-right`}
                                                placeholder="—"
                                            />
                                        )}
                                    </td>
                                    <td
                                        className={`px-4 py-3 text-right font-semibold tabular-nums ${
                                            ecart === null || ecart === 0
                                                ? 'text-slate-400'
                                                : ecart > 0
                                                  ? 'text-emerald-700'
                                                  : 'text-red-600'
                                        }`}
                                    >
                                        {ecart === null ? '—' : `${ecart > 0 ? '+' : ''}${ecart}`}
                                    </td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
            </div>

            {!readonly && (
                <div className="flex flex-wrap items-end gap-3 rounded-xl bg-white p-4 shadow-sm">
                    <div className="min-w-0 flex-1">
                        <label htmlFor={`inventaire-${id}-ajout`} className="mb-1 block text-xs font-medium text-slate-600">
                            {t('Ajouter un produit trouvé')}
                        </label>
                        <SelecteurProduit
                            id={`inventaire-${id}-ajout`}
                            type="product"
                            value={aAjouter?.id ?? null}
                            produitConnu={aAjouter}
                            onChange={(_, produit) => setAAjouter(produit)}
                            mention={(p) => (presents.has(p.id) ? t("déjà dans l'inventaire") : null)}
                        />
                        {dejaPresent && (
                            <p className="mt-1 text-xs text-amber-700">
                                {t("Cet article est déjà dans l'inventaire : saisissez son comptage dans le tableau.")}
                            </p>
                        )}
                    </div>
                    <button
                        onClick={() => {
                            if (aAjouter !== null && !dejaPresent) {
                                setExtra((e) => [
                                    ...e,
                                    { id: aAjouter.id, code: aAjouter.code, name: aAjouter.name, unit: aAjouter.unit },
                                ]);
                                setAAjouter(null);
                            }
                        }}
                        disabled={aAjouter === null || dejaPresent}
                        className="rounded-md border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 transition hover:bg-slate-50 disabled:opacity-40"
                    >
                        {t('Ajouter')}
                    </button>
                </div>
            )}
        </div>
    );
}
