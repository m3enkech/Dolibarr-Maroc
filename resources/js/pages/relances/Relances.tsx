import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { api } from '@/lib/api';
import { formatMAD } from '@/lib/format';
import { BoutonWhatsApp } from '@/components/EnvoiWhatsApp';
import type { RelanceLigne } from '@/types';
import CarteLigne, { CartesVides, ListeCartes } from '@/components/CarteLigne';
import { MEDIA_SM, useMediaQuery } from '@/lib/useMediaQuery';

const NIVEAUX: Record<number, { label: string; classes: string }> = {
    1: { label: 'Rappel', classes: 'bg-blue-100 text-blue-700' },
    2: { label: 'Relance ferme', classes: 'bg-orange-100 text-orange-700' },
    3: { label: 'Mise en demeure', classes: 'bg-red-100 text-red-700' },
};

/** Miroir de Relance::CANAUX : la ligne dit par où est partie la dernière relance. */
const CANAUX: Record<string, string> = {
    courrier: 'Courrier',
    email: 'E-mail',
    telephone: 'Téléphone',
    whatsapp: 'WhatsApp',
    autre: 'Autre',
};

/** « 2026-10-18 » → « 18/10/2026 », sans passer par Date (fuseau). */
function dateCourte(iso: string): string {
    return `${iso.slice(8, 10)}/${iso.slice(5, 7)}/${iso.slice(0, 4)}`;
}

function retardClasses(jours: number): string {
    if (jours > 90) return 'text-red-600 font-semibold';
    if (jours > 30) return 'text-orange-600';
    return 'text-slate-700';
}

/**
 * Une facture à relancer : ligne de tableau au bureau, CARTE au téléphone
 * (`carte`). Un seul composant pour les deux : le niveau choisi sur la ligne
 * est un état propre à elle, il ne doit pas exister en deux exemplaires.
 */
function RelanceRow({ ligne, onDone, carte = false }: { ligne: RelanceLigne; onDone: () => void; carte?: boolean }) {
    const suggested = Math.min(3, (ligne.dernier_niveau ?? 0) + 1);
    // Le choix de l'utilisateur ne vaut que pour l'état de la ligne où il l'a
    // fait : une fois la relance passée (WhatsApp ou ✓), la liste relue avance
    // le dernier niveau, et la suggestion suivante reprend la main.
    const [choisi, setChoisi] = useState<{ pour: number | null; niveau: number } | null>(null);
    const niveau = choisi !== null && choisi.pour === ligne.dernier_niveau ? choisi.niveau : suggested;
    const setNiveau = (n: number) => setChoisi({ pour: ligne.dernier_niveau, niveau: n });

    const marquer = useMutation({
        mutationFn: () =>
            api.post('/relances', { document_vente_id: ligne.document_vente_id, niveau, canal: 'courrier' }),
        onSuccess: onDone,
    });

    const telechargerLettre = async () => {
        const res = await api.get(`/relances/${ligne.document_vente_id}/lettre?niveau=${niveau}`, {
            responseType: 'blob',
        });
        const url = URL.createObjectURL(res.data);
        const link = document.createElement('a');
        link.href = url;
        link.download = `relance-${ligne.code}.pdf`;
        link.click();
        URL.revokeObjectURL(url);
    };

    const derniere = (
        <>
            {ligne.dernier_niveau ? (
                <>
                    <span className={`rounded px-1.5 py-0.5 text-xs ${NIVEAUX[ligne.dernier_niveau].classes}`}>
                        {NIVEAUX[ligne.dernier_niveau].label} ({ligne.nb_relances})
                    </span>
                    {ligne.derniere_relance && (
                        <div className="mt-1 whitespace-nowrap text-xs text-slate-500">
                            {dateCourte(ligne.derniere_relance)}
                            {ligne.dernier_canal && ` · ${CANAUX[ligne.dernier_canal] ?? ligne.dernier_canal}`}
                        </div>
                    )}
                </>
            ) : (
                <span className="text-xs text-slate-400">jamais relancé</span>
            )}
        </>
    );

    const actions = (
        <div className={`flex flex-wrap items-center gap-2 ${carte ? '' : 'justify-end'}`}>
            {/* Le niveau choisi sur la ligne sert de point de départ ; le
                panneau permet encore d'en changer. Écran resté en
                français : traduire={false}. */}
            <BoutonWhatsApp
                cible={{ type: 'relance', documentId: ligne.document_vente_id, code: ligne.code, niveau }}
                traduire={false}
                compact
            />
            <select
                value={niveau}
                aria-label="Niveau de relance"
                onChange={(e) => setNiveau(parseInt(e.target.value, 10))}
                className="rounded-md border border-slate-300 bg-white px-2 py-1 text-xs focus:border-emerald-500 focus:outline-none"
            >
                {Object.entries(NIVEAUX).map(([value, { label }]) => (
                    <option key={value} value={value}>
                        {label}
                    </option>
                ))}
            </select>
            <button
                onClick={telechargerLettre}
                className="rounded-md border border-slate-300 px-2.5 py-1 text-xs font-medium text-slate-700 transition hover:bg-slate-50"
            >
                ⬇ Lettre
            </button>
            <button
                onClick={() => marquer.mutate()}
                disabled={marquer.isPending}
                className="rounded-md bg-emerald-600 px-2.5 py-1 text-xs font-medium text-white transition hover:bg-emerald-700 disabled:opacity-60"
            >
                ✓ Relancé
            </button>
        </div>
    );

    if (carte) {
        return (
            <CarteLigne
                code={ligne.code}
                etat={<span className={`text-sm tabular-nums ${retardClasses(ligne.jours_retard)}`}>{ligne.jours_retard} j</span>}
                titre={ligne.tiers ?? '—'}
                details={
                    <>
                        <span className="block">
                            Échéance <span className="tabular-nums">{ligne.date_echeance}</span>
                        </span>
                        <div className="mt-1">{derniere}</div>
                    </>
                }
                montant={formatMAD(ligne.reste_a_payer)}
                actions={actions}
            />
        );
    }

    return (
        <tr className="hover:bg-slate-50">
            <td className="px-4 py-2.5 font-mono text-xs text-slate-600">{ligne.code}</td>
            <td className="px-4 py-2.5 font-medium text-slate-900">{ligne.tiers ?? '—'}</td>
            <td className="px-4 py-2.5 text-slate-600">{ligne.date_echeance}</td>
            <td className={`px-4 py-2.5 text-right tabular-nums ${retardClasses(ligne.jours_retard)}`}>
                {ligne.jours_retard} j
            </td>
            <td className="px-4 py-2.5 text-right font-semibold tabular-nums text-slate-900">
                {formatMAD(ligne.reste_a_payer)}
            </td>
            <td className="px-4 py-2.5">{derniere}</td>
            <td className="px-4 py-2.5">{actions}</td>
        </tr>
    );
}

export default function Relances() {
    const queryClient = useQueryClient();
    const large = useMediaQuery(MEDIA_SM);
    const [au, setAu] = useState('');

    const { data, isLoading } = useQuery({
        queryKey: ['relances-a-relancer', { au }],
        queryFn: async () => {
            const { data } = await api.get<{ data: RelanceLigne[] }>('/relances/a-relancer', {
                params: { au: au || undefined },
            });
            return data.data;
        },
    });

    const refresh = () => queryClient.invalidateQueries({ queryKey: ['relances-a-relancer'] });

    const totalDu = (data ?? []).reduce((sum, l) => sum + parseFloat(l.reste_a_payer), 0);

    return (
        <div className="space-y-4">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div className="min-w-0">
                    <h1 className="text-xl font-semibold text-slate-900">Relances</h1>
                    <p className="mt-1 text-sm text-slate-500">
                        Factures échues non soldées — relancez et générez la lettre en un clic
                    </p>
                </div>
                {data && data.length > 0 && (
                    <div className="text-right">
                        <div className="text-xs uppercase tracking-wide text-slate-400">Total à recouvrer</div>
                        <div className="text-xl font-bold tabular-nums text-red-600">{formatMAD(totalDu)}</div>
                    </div>
                )}
            </div>

            <div className="flex flex-wrap items-center gap-2">
                <label className="text-sm text-slate-600">Arrêté au</label>
                <input
                    type="date"
                    value={au}
                    onChange={(e) => setAu(e.target.value)}
                    className="rounded-md border border-slate-300 bg-white px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none"
                />
                {au && (
                    <button onClick={() => setAu('')} className="text-sm text-emerald-600 hover:underline">
                        Aujourd'hui
                    </button>
                )}
            </div>

            {!large ? (
                <>
                    {isLoading && <CartesVides>Chargement…</CartesVides>}
                    {!isLoading && data?.length === 0 && <CartesVides>✓ Aucune facture échue impayée. Tout est à jour !</CartesVides>}
                    {data && data.length > 0 && (
                        <ListeCartes etiquette="Factures à relancer">
                            {data.map((ligne) => (
                                <RelanceRow key={ligne.document_vente_id} ligne={ligne} onDone={refresh} carte />
                            ))}
                        </ListeCartes>
                    )}
                </>
            ) : (
            <div
                role="region"
                aria-label="Factures à relancer"
                tabIndex={0}
                className="overflow-x-auto rounded-xl bg-white shadow-sm focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-500"
            >
                <table className="w-full text-left text-sm">
                    <thead className="border-b border-slate-200 bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                        <tr>
                            <th className="px-4 py-3">Facture</th>
                            <th className="px-4 py-3">Client</th>
                            <th className="px-4 py-3">Échéance</th>
                            <th className="px-4 py-3 text-right">Retard</th>
                            <th className="px-4 py-3 text-right">Reste dû</th>
                            <th className="px-4 py-3">Dernière relance</th>
                            <th className="px-4 py-3 text-right">Action</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100">
                        {isLoading && (
                            <tr><td colSpan={7} className="px-4 py-8 text-center text-slate-400">Chargement…</td></tr>
                        )}
                        {!isLoading && data?.length === 0 && (
                            <tr>
                                <td colSpan={7} className="px-4 py-10 text-center text-slate-400">
                                    ✓ Aucune facture échue impayée. Tout est à jour !
                                </td>
                            </tr>
                        )}
                        {data?.map((ligne) => (
                            <RelanceRow key={ligne.document_vente_id} ligne={ligne} onDone={refresh} />
                        ))}
                    </tbody>
                </table>
            </div>
            )}
        </div>
    );
}
