import { useRef, useState, type FormEvent } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { api } from '@/lib/api';
import type { Entrepot } from '@/types';
import { useT } from '@/lib/langue';
import { useConfirmer } from '@/components/Confirmation';

export default function Entrepots({ entrepots }: { entrepots: Entrepot[] }) {
    const t = useT();
    const confirmer = useConfirmer();
    const [name, setName] = useState('');
    const [address, setAddress] = useState('');
    const [error, setError] = useState<string | null>(null);
    const queryClient = useQueryClient();

    const invalidate = () => queryClient.invalidateQueries({ queryKey: ['entrepots'] });

    const onError = (err: any) => {
        const messages = err?.response?.data?.errors;
        setError(messages ? (Object.values(messages).flat() as string[]).join(' ') : 'Action impossible.');
    };

    const creer = useMutation({
        mutationFn: () => api.post('/stock/entrepots', { name, address: address || null }),
        onSuccess: () => {
            setName('');
            setAddress('');
            setError(null);
            invalidate();
        },
        onError,
    });

    const definirDefaut = useMutation({
        mutationFn: (id: number) => api.put(`/stock/entrepots/${id}`, { is_default: true }),
        onSuccess: () => {
            setError(null);
            invalidate();
        },
        onError,
    });

    // La fenêtre de confirmation rend le focus au bouton « Supprimer » de la
    // ligne ; la ligne partie, il tomberait sur <body>. Le tableau, lui, reste.
    const tableau = useRef<HTMLTableElement>(null);

    const supprimer = useMutation({
        mutationFn: (id: number) => api.delete(`/stock/entrepots/${id}`),
        onSuccess: () => {
            setError(null);
            invalidate();
            tableau.current?.focus();
        },
        onError,
    });

    const handleSubmit = (e: FormEvent) => {
        e.preventDefault();
        creer.mutate();
    };

    // Le serveur refuse un entrepôt qui a des mouvements : on le dit AVANT,
    // plutôt que de laisser découvrir le refus après avoir confirmé.
    const demanderSuppression = async (entrepot: Entrepot) => {
        const oui = await confirmer({
            titre: t('Supprimer « {nom} » ?', { nom: entrepot.name }),
            message: (
                <>
                    <p>{t('La suppression est définitive. Un entrepôt qui a des mouvements de stock ne peut pas être supprimé.')}</p>
                    {entrepot.is_default && (
                        <p className="mt-2">{t("C'est l'entrepôt par défaut : le plus ancien des autres prendra sa place.")}</p>
                    )}
                </>
            ),
            action: t('Supprimer'),
            danger: true,
        });
        if (oui) supprimer.mutate(entrepot.id);
    };

    const input =
        'rounded-md border border-slate-300 bg-white px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500';

    return (
        <div className="space-y-4">
            {/* Région toujours là, seul son texte change : une région qui naît
                avec son message n'est pas lue partout (VoiceOver). Après une
                confirmation, le focus est loin d'ici. Vide, `empty:m-0` lui ôte
                l'écart de space-y. */}
            <div role="alert" className="empty:m-0">
                {error && <p className="rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">{error}</p>}
            </div>

            <form onSubmit={handleSubmit} className="flex flex-wrap items-end gap-3 rounded-xl bg-white p-5 shadow-sm">
                <div>
                    <label className="mb-1 block text-xs font-medium text-slate-600">{t("Nom de l'entrepôt")}</label>
                    <input required value={name} onChange={(e) => setName(e.target.value)} className={`${input} w-64`} />
                </div>
                <div className="flex-1">
                    <label className="mb-1 block text-xs font-medium text-slate-600">{t('Adresse')}</label>
                    <input value={address} onChange={(e) => setAddress(e.target.value)} className={`${input} w-full`} />
                </div>
                <button
                    type="submit"
                    disabled={creer.isPending}
                    className="rounded-md bg-emerald-600 px-4 py-2 text-sm font-medium text-white transition hover:bg-emerald-700 disabled:opacity-60"
                >
                    {t('+ Ajouter')}
                </button>
            </form>

            <div className="overflow-x-auto rounded-xl bg-white shadow-sm">
                <table ref={tableau} tabIndex={-1} aria-label={t('Entrepôts')} className="w-full text-left text-sm focus:outline-none">
                    <thead className="border-b border-slate-200 bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                        <tr>
                            <th className="px-4 py-3">{t('Code')}</th>
                            <th className="px-4 py-3">{t('Nom')}</th>
                            <th className="px-4 py-3">{t('Adresse')}</th>
                            <th className="px-4 py-3">{t('Par défaut')}</th>
                            <th className="px-4 py-3 text-right">{t('Actions')}</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100">
                        {entrepots.length === 0 && (
                            <tr>
                                <td colSpan={5} className="px-4 py-8 text-center text-slate-400">
                                    {t("Aucun entrepôt. Le premier créé deviendra l'entrepôt par défaut.")}
                                </td>
                            </tr>
                        )}
                        {entrepots.map((entrepot) => (
                            <tr key={entrepot.id} className="hover:bg-slate-50">
                                <td className="px-4 py-3 font-mono text-xs text-slate-600">{entrepot.code}</td>
                                <td className="px-4 py-3 font-medium text-slate-900">{entrepot.name}</td>
                                <td className="px-4 py-3 text-slate-600">{entrepot.address ?? '—'}</td>
                                <td className="px-4 py-3">
                                    {entrepot.is_default ? (
                                        <span className="rounded bg-emerald-100 px-1.5 py-0.5 text-xs text-emerald-700">
                                            {t('Par défaut')}
                                        </span>
                                    ) : (
                                        <button
                                            onClick={() => definirDefaut.mutate(entrepot.id)}
                                            className="text-xs text-emerald-600 hover:underline"
                                        >
                                            {t('Définir par défaut')}
                                        </button>
                                    )}
                                </td>
                                <td className="px-4 py-3 text-right">
                                    <button
                                        type="button"
                                        onClick={() => demanderSuppression(entrepot)}
                                        className="text-red-500 hover:underline"
                                    >
                                        {t('Supprimer')}
                                    </button>
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>

            <p className="text-xs text-slate-500">
                Les sorties de stock automatiques (validation de facture) utilisent l'entrepôt par défaut.
                Un entrepôt ayant des mouvements ne peut pas être supprimé.
            </p>
        </div>
    );
}
