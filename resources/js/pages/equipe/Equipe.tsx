import { useRef, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { api } from '@/lib/api';
import { useAuth } from '@/lib/auth';
import type { EquipeData, EquipeInvitation, RoleOption } from '@/types';
import { useT } from '@/lib/langue';
import { useConfirmer } from '@/components/Confirmation';

function lienInvitation(token: string): string {
    return `${window.location.origin}/rejoindre/${token}`;
}

/** Petit bouton « copier le lien » avec retour visuel. */
function BoutonCopier({ token }: { token: string }) {
    const [copie, setCopie] = useState(false);
    const copier = async () => {
        await navigator.clipboard.writeText(lienInvitation(token));
        setCopie(true);
        setTimeout(() => setCopie(false), 1800);
    };
    return (
        <button
            onClick={copier}
            className="rounded-md border border-slate-300 px-2.5 py-1 text-xs font-medium text-slate-600 transition hover:bg-slate-50"
        >
            {copie ? '✓ Copié' : '📋 Copier le lien'}
        </button>
    );
}

export default function Equipe() {
    const t = useT();
    const queryClient = useQueryClient();
    const { user } = useAuth();
    const [email, setEmail] = useState('');
    const [role, setRole] = useState('commercial');
    const [erreur, setErreur] = useState<string | null>(null);
    const [dernierLien, setDernierLien] = useState<EquipeInvitation | null>(null);
    const confirmer = useConfirmer();
    // Le refus du serveur sur un membre (dernier administrateur, propre
    // compte…) : affiché SUR SA LIGNE, à côté de l'action, à la place de
    // l'alert() qui figeait la page. Effacé au geste suivant sur un membre.
    const [refusMembre, setRefusMembre] = useState<{ id: number; message: string } | null>(null);
    // Supprimé, le membre emporte sa ligne et le focus avec : il va au tableau.
    const tableau = useRef<HTMLTableElement>(null);

    const { data, isLoading } = useQuery({
        queryKey: ['equipe'],
        queryFn: async () => (await api.get<{ data: EquipeData }>('/equipe')).data.data,
    });

    const rafraichir = () => queryClient.invalidateQueries({ queryKey: ['equipe'] });

    const inviter = useMutation({
        mutationFn: () => api.post('/equipe/invitations', { email, role }),
        onSuccess: (res) => {
            setErreur(null);
            setEmail('');
            setDernierLien(res.data.invitation);
            rafraichir();
        },
        onError: (err: any) => {
            const messages = err?.response?.data?.errors;
            setErreur(messages ? (Object.values(messages).flat() as string[]).join(' ') : 'Invitation impossible.');
        },
    });

    const refus = (err: any, id: number, repli: string) => {
        const messages = err?.response?.data?.errors;
        setRefusMembre({ id, message: messages ? (Object.values(messages).flat() as string[]).join(' ') : repli });
    };

    const majUser = useMutation({
        mutationFn: (v: { id: number; role?: string; is_active?: boolean }) =>
            api.put(`/equipe/users/${v.id}`, { role: v.role, is_active: v.is_active }),
        onMutate: () => setRefusMembre(null),
        onSuccess: rafraichir,
        onError: (err: any, v) => refus(err, v.id, t('Action impossible.')),
    });

    const supprimerUser = useMutation({
        mutationFn: (id: number) => api.delete(`/equipe/users/${id}`),
        onMutate: () => setRefusMembre(null),
        onSuccess: () => {
            rafraichir();
            tableau.current?.focus();
        },
        onError: (err: any, id) => refus(err, id, t('Suppression impossible.')),
    });

    // Suppression définitive (le compte et ses sessions) ; désactiver coupe
    // l'accès sans rien perdre, on le rappelle.
    const demanderSuppression = async (u: { id: number; name: string; email: string }) => {
        setRefusMembre(null);
        const oui = await confirmer({
            titre: t('Supprimer « {nom} » ?', { nom: u.name }),
            message: t(
                "Son compte ({email}) est supprimé et ses sessions fermées : il ne pourra plus se connecter. La suppression est définitive ; pour lui couper l'accès sans rien effacer, désactivez-le plutôt.",
                { email: u.email },
            ),
            action: t('Supprimer'),
            danger: true,
        });
        if (oui) supprimerUser.mutate(u.id);
    };

    const revoquer = useMutation({
        mutationFn: (id: number) => api.delete(`/equipe/invitations/${id}`),
        onSuccess: rafraichir,
    });

    const abonnement = useMutation({
        mutationFn: (v: { plan?: string; extra_seats?: number }) => api.put('/equipe/abonnement', v),
        onSuccess: rafraichir,
    });

    if (isLoading || !data) {
        return <div className="text-sm text-slate-400">{t('Chargement…')}</div>;
    }

    const s = data.subscription;
    const pct = Math.min(100, Math.round((s.seats_used / Math.max(1, s.seat_limit)) * 100));
    const plein = s.seats_available === 0;

    return (
        <div className="max-w-4xl space-y-6">
            <div>
                <h1 className="text-xl font-semibold text-slate-900">{t('Équipe')}</h1>
                <p className="mt-1 text-sm text-slate-500">
                    {t("Invitez vos collaborateurs et gérez leurs droits d'accès.")}
                </p>
            </div>

            {/* Jauge de sièges */}
            <section className="rounded-xl bg-white p-6 shadow-sm">
                <div className="flex items-end justify-between">
                    <div>
                        <div className="text-sm font-medium text-slate-900">
                            {t('Plan {plan}', { plan: s.plan_label })}
                        </div>
                        <div className="mt-0.5 text-sm text-slate-500">
                            {t('{utilises} utilisateur(s) actif(s) sur {total} sièges', { utilises: s.seats_used, total: s.seat_limit })}
                            {s.pending_invitations > 0 && ' · ' + t('{n} invitation(s) en attente', { n: s.pending_invitations })}
                        </div>
                    </div>
                    <div className="text-right text-sm text-slate-500">
                        {t('{n} inclus', { n: s.included_seats })}
                        {s.extra_seats > 0 && ' + ' + t('{n} en supplément', { n: s.extra_seats })}
                    </div>
                </div>
                <div className="mt-3 h-2 w-full overflow-hidden rounded-full bg-slate-100">
                    <div
                        className={`h-full rounded-full transition-all ${plein ? 'bg-amber-500' : 'bg-emerald-600'}`}
                        style={{ width: `${pct}%` }}
                    />
                </div>
                {plein && (
                    <p className="mt-3 rounded-md bg-amber-50 px-3 py-2 text-xs text-amber-800">
                        {t('Tous vos sièges sont occupés. Ajoutez des sièges supplémentaires ({prix} DH HT / mois chacun) ou passez à un plan supérieur pour inviter davantage de collaborateurs.', { prix: s.extra_seat_price })}
                    </p>
                )}

                {/* Réservé au superadmin plateforme : ajuste plan + sièges extra (facturation). */}
                {user?.is_superadmin && (
                    <div className="mt-4 flex flex-wrap items-end gap-3 rounded-md border border-dashed border-slate-300 p-3">
                        <div className="text-xs font-medium text-slate-500">{t('Superadmin :')}</div>
                        <label className="text-xs text-slate-500">
                            Plan
                            <select
                                defaultValue={s.plan}
                                onChange={(e) => abonnement.mutate({ plan: e.target.value })}
                                className="ml-2 rounded border border-slate-300 px-2 py-1 text-sm"
                            >
                                {['free', 'essentiel', 'business', 'premium'].map((p) => (
                                    <option key={p} value={p}>{p}</option>
                                ))}
                            </select>
                        </label>
                        <label className="text-xs text-slate-500">
                            {t('Sièges extra')}
                            <input
                                type="number"
                                min={0}
                                defaultValue={s.extra_seats}
                                onBlur={(e) => abonnement.mutate({ extra_seats: Number(e.target.value) })}
                                className="ml-2 w-20 rounded border border-slate-300 px-2 py-1 text-sm"
                            />
                        </label>
                    </div>
                )}
            </section>

            {/* Inviter */}
            <section className="rounded-xl bg-white p-6 shadow-sm">
                <h2 className="font-medium text-slate-900">{t('Inviter un collaborateur')}</h2>
                <p className="mt-1 text-sm text-slate-500">
                    {t("Un lien d'invitation est généré : partagez-le à votre collègue, il choisira son mot de passe.")}
                </p>
                {erreur && (
                    <div className="mt-3 rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">{erreur}</div>
                )}
                <div className="mt-4 flex flex-wrap items-end gap-3">
                    <div className="flex-1 min-w-[220px]">
                        <label className="mb-1 block text-xs font-medium text-slate-600">{t('Email')}</label>
                        <input
                            type="email"
                            value={email}
                            onChange={(e) => setEmail(e.target.value)}
                            placeholder={t('collaborateur@entreprise.ma')}
                            className="w-full rounded-md border border-slate-300 px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500"
                        />
                    </div>
                    <div>
                        <label className="mb-1 block text-xs font-medium text-slate-600">{t('Rôle')}</label>
                        <select
                            value={role}
                            onChange={(e) => setRole(e.target.value)}
                            className="rounded-md border border-slate-300 px-3 py-2 text-sm"
                        >
                            {data.roles.map((r: RoleOption) => (
                                <option key={r.value} value={r.value}>{t(r.label)}</option>
                            ))}
                        </select>
                    </div>
                    <button
                        disabled={inviter.isPending || !email || plein}
                        onClick={() => inviter.mutate()}
                        className="rounded-md bg-emerald-600 px-4 py-2 text-sm font-medium text-white transition hover:bg-emerald-700 disabled:opacity-50"
                    >
                        {t("Générer l'invitation")}
                    </button>
                </div>

                {dernierLien && (
                    <div className="mt-4 rounded-md border border-emerald-200 bg-emerald-50 p-3">
                        <div className="text-xs font-medium text-emerald-800">
                            Invitation créée pour {dernierLien.email}. Partagez ce lien :
                        </div>
                        <div className="mt-2 flex items-center gap-2">
                            <input
                                readOnly
                                value={lienInvitation(dernierLien.token)}
                                className="flex-1 rounded border border-emerald-300 bg-white px-2 py-1 text-xs text-slate-700"
                            />
                            <BoutonCopier token={dernierLien.token} />
                        </div>
                    </div>
                )}
            </section>

            {/* Membres */}
            <section className="rounded-xl bg-white p-6 shadow-sm">
                <h2 className="font-medium text-slate-900">{t('Membres ({n})', { n: data.users.length })}</h2>
                <div className="mt-4 overflow-x-auto">
                    <table
                        ref={tableau}
                        tabIndex={-1}
                        aria-label={t('Membres ({n})', { n: data.users.length })}
                        className="w-full text-sm focus:outline-none"
                    >
                        <thead>
                            <tr className="border-b border-slate-100 text-left text-xs uppercase text-slate-400">
                                <th className="pb-2">{t('Nom')}</th>
                                <th className="pb-2">{t('Email')}</th>
                                <th className="pb-2">{t('Rôle')}</th>
                                <th className="pb-2">{t('Statut')}</th>
                                <th className="pb-2 text-right">{t('Actions')}</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-50">
                            {data.users.map((u) => {
                                const moi = u.id === user?.id;
                                return (
                                    <tr key={u.id} className={u.is_active ? '' : 'opacity-50'}>
                                        <td className="py-3 font-medium text-slate-800">
                                            {u.name}
                                            {moi && <span className="ml-1 text-xs text-slate-400">{t('(vous)')}</span>}
                                        </td>
                                        <td className="py-3 text-slate-600">{u.email}</td>
                                        <td className="py-3">
                                            <select
                                                value={u.role}
                                                disabled={u.is_superadmin}
                                                onChange={(e) => majUser.mutate({ id: u.id, role: e.target.value })}
                                                className="rounded border border-slate-200 px-2 py-1 text-xs"
                                            >
                                                {data.roles.map((r) => (
                                                    <option key={r.value} value={r.value}>{t(r.label)}</option>
                                                ))}
                                            </select>
                                        </td>
                                        <td className="py-3">
                                            <button
                                                onClick={() => majUser.mutate({ id: u.id, is_active: !u.is_active })}
                                                disabled={moi}
                                                className={`rounded-full px-2.5 py-0.5 text-xs font-medium disabled:opacity-60 ${
                                                    u.is_active
                                                        ? 'bg-emerald-100 text-emerald-700'
                                                        : 'bg-slate-200 text-slate-600'
                                                }`}
                                            >
                                                {u.is_active ? t('Actif') : t('Désactivé')}
                                            </button>
                                        </td>
                                        <td className="py-3 text-right">
                                            <button
                                                type="button"
                                                onClick={() => demanderSuppression(u)}
                                                disabled={moi}
                                                className="text-xs text-red-600 hover:underline disabled:opacity-40"
                                            >
                                                {t('Supprimer')}
                                            </button>
                                            {/* Région TOUJOURS présente : un refus qui y arrive est
                                                annoncé (une région qui apparaît avec son texte ne
                                                l'est pas à coup sûr). */}
                                            <div role="alert">
                                                {/* En bloc en ligne : il suit l'alignement de la
                                                    cellule, comme le bouton au-dessus. */}
                                                {refusMembre?.id === u.id && (
                                                    <p className="mt-1 inline-block max-w-56 text-start text-xs text-red-700">
                                                        {refusMembre.message}
                                                    </p>
                                                )}
                                            </div>
                                        </td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                </div>
            </section>

            {/* Invitations en attente */}
            {data.invitations.length > 0 && (
                <section className="rounded-xl bg-white p-6 shadow-sm">
                    <h2 className="font-medium text-slate-900">
                        {t('Invitations en attente ({n})', { n: data.invitations.length })}
                    </h2>
                    <ul className="mt-4 divide-y divide-slate-50">
                        {data.invitations.map((i) => (
                            <li key={i.id} className="flex flex-wrap items-center justify-between gap-3 py-3">
                                <div>
                                    <div className="text-sm font-medium text-slate-800">{i.email}</div>
                                    <div className="text-xs text-slate-400">
                                        {t(i.role_label)} · {t('expire le {date}', { date: new Date(i.expires_at).toLocaleDateString('fr-MA') })}
                                    </div>
                                </div>
                                <div className="flex items-center gap-2">
                                    <BoutonCopier token={i.token} />
                                    <button
                                        onClick={() => revoquer.mutate(i.id)}
                                        className="text-xs text-red-600 hover:underline"
                                    >
                                        {t('Révoquer')}
                                    </button>
                                </div>
                            </li>
                        ))}
                    </ul>
                </section>
            )}
        </div>
    );
}
