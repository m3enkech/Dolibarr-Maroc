import { useState, type FormEvent } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Link, useNavigate, useParams } from 'react-router-dom';
import { api } from '@/lib/api';
import { formatMAD, formatTva } from '@/lib/format';
import { MODES_PAIEMENT, statutClasses, statutLabel, TYPE_LABELS } from '@/pages/ventes/common';
import { useFeatures } from '@/lib/features';
import { useAuth } from '@/lib/auth';
import { etatEcheance } from '@/lib/echeance';
import { BoutonWhatsApp, HistoriqueEnvoisWhatsApp } from '@/components/EnvoiWhatsApp';
import { ChampCompteReglement, LibelleCompteReglement, useCompteReglement } from '@/components/CompteReglement';
import type { DocumentVente } from '@/types';

export default function VenteDetail() {
    const { id } = useParams();
    const navigate = useNavigate();
    const { features } = useFeatures();
    const { can } = useAuth();
    const queryClient = useQueryClient();
    const [error, setError] = useState<string | null>(null);
    const [montant, setMontant] = useState('');
    const [mode, setMode] = useState('virement');
    const [reference, setReference] = useState('');

    const { data: doc, isLoading } = useQuery({
        queryKey: ['vente-detail', id],
        queryFn: async () => {
            const { data } = await api.get<{ data: DocumentVente }>(`/ventes/documents/${id}`);
            return data.data;
        },
    });

    // Banque ou caisse du règlement. Un avoir se REMBOURSE : c'est une sortie,
    // et un chèque émis peut alors partir d'une banque choisie (un chèque
    // reçu, lui, transite par 5111). Le champ ne se montre que s'il y a un
    // choix à faire.
    const regle = Boolean(doc && ['facture', 'avoir'].includes(doc.type) && !['brouillon', 'paye'].includes(doc.statut));
    const compteReglement = useCompteReglement(doc?.type === 'avoir' ? 'decaissement' : 'encaissement', mode, regle);

    const invalidate = () => {
        queryClient.invalidateQueries({ queryKey: ['ventes'] });
        queryClient.invalidateQueries({ queryKey: ['vente-detail', id] });
    };

    const onError = (err: any) => {
        const messages = err?.response?.data?.errors;
        setError(
            messages ? (Object.values(messages).flat() as string[]).join(' ') : 'Action impossible.',
        );
    };

    const action = useMutation({
        mutationFn: ({ path, body }: { path: string; body?: Record<string, unknown> }) =>
            api.post(`/ventes/documents/${id}/${path}`, body ?? {}),
        onSuccess: () => {
            setError(null);
            invalidate();
        },
        onError,
    });

    const tirerEffet = useMutation({
        mutationFn: (dateEcheance: string) =>
            api.post('/effets', { type: 'recevoir', facture_id: Number(id), date_echeance: dateEcheance }),
        onSuccess: () => {
            setError(null);
            navigate('/effets');
        },
        onError,
    });

    /* Livraison partielle : quantités saisies ligne par ligne. */
    const [livraisonOpen, setLivraisonOpen] = useState(false);
    const [aLivrer, setALivrer] = useState<Record<number, string>>({});

    const livrer = useMutation({
        mutationFn: () =>
            api.post(`/ventes/documents/${id}/livrer`, {
                lignes: Object.entries(aLivrer).map(([ligneId, q]) => ({
                    source_ligne_id: Number(ligneId),
                    quantite: Number(q) || 0,
                })),
            }),
        onSuccess: ({ data }) => {
            setLivraisonOpen(false);
            setALivrer({});
            navigate(`/ventes/${data.data.id}`);
        },
        onError: (err: any) => {
            const messages = err?.response?.data?.errors;
            setError(messages ? (Object.values(messages).flat() as string[]).join(' ') : 'Livraison impossible.');
        },
    });

    const transformer = useMutation({
        mutationFn: (targetType: string) =>
            api.post(`/ventes/documents/${id}/transformer`, { type: targetType }),
        onSuccess: ({ data }) => {
            invalidate();
            navigate(`/ventes/${data.data.id}`);
        },
        onError,
    });

    const supprimer = useMutation({
        mutationFn: () => api.delete(`/ventes/documents/${id}`),
        onSuccess: () => {
            invalidate();
            navigate('/ventes');
        },
        onError,
    });

    const telechargerPdf = async () => {
        const response = await api.get(`/ventes/documents/${id}/pdf`, { responseType: 'blob' });
        const url = URL.createObjectURL(response.data);
        const link = document.createElement('a');
        link.href = url;
        link.download = `${doc?.code ?? 'document'}.pdf`;
        link.click();
        URL.revokeObjectURL(url);
    };

    const telechargerEfacture = async () => {
        const response = await api.get(`/ventes/documents/${id}/efacture`, { responseType: 'blob' });
        const url = URL.createObjectURL(response.data);
        const link = document.createElement('a');
        link.href = url;
        link.download = `${doc?.code ?? 'facture'}-efacture.xml`;
        link.click();
        URL.revokeObjectURL(url);
    };

    const ajouterPaiement = (e: FormEvent) => {
        e.preventDefault();
        action.mutate(
            {
                path: 'paiements',
                body: { montant: parseFloat(montant), mode, reference: reference || null, ...compteReglement.corps },
            },
            {
                onSuccess: () => {
                    setMontant('');
                    setReference('');
                    setError(null);
                    invalidate();
                    // La position de trésorerie a bougé.
                    queryClient.invalidateQueries({ queryKey: ['tresorerie'] });
                },
            },
        );
    };

    if (isLoading || !doc) {
        return <div className="py-12 text-center text-slate-400">Chargement…</div>;
    }

    /*
     * WhatsApp : seules la facture et le devis VALIDÉS partent chez le client
     * (un brouillon peut encore changer, le serveur le refuse). La relance ne
     * se propose que sur une facture due ET échue — l'échéance effective étant
     * la date de pièce quand aucune n'est saisie, comme côté serveur. Les
     * boutons vérifient eux-mêmes le droit d'écriture et le module Relances.
     * Écran resté en français : traduire={false}.
     */
    const partageable = ['facture', 'devis'].includes(doc.type) && doc.statut !== 'brouillon';
    const relancable =
        doc.type === 'facture' &&
        doc.statut === 'valide' &&
        parseFloat(doc.reste_a_payer ?? doc.total_ttc) > 0.009 &&
        etatEcheance(doc.date_echeance ?? doc.date_document)?.depassee === true;
    const confirmerPaiements = doc.type === 'facture' && can('ventes', 'write');
    // La colonne « Compte » n'apparaît qu'une fois un règlement passé sur un
    // compte CHOISI : avec une seule banque et une seule caisse, rien ne change.
    const avecCompte = doc.paiements?.some((p) => p.compte_tresorerie) ?? false;

    const btn = 'rounded-md px-3 py-1.5 text-sm font-medium transition';
    const btnPrimary = `${btn} bg-emerald-600 text-white hover:bg-emerald-700`;
    const btnSecondary = `${btn} border border-slate-300 text-slate-700 hover:bg-slate-50`;
    const btnDanger = `${btn} border border-red-200 text-red-600 hover:bg-red-50`;

    return (
        <div className="max-w-5xl space-y-4">
            <div>
                <Link to={`/ventes?type=${doc.type}`} className="text-sm text-emerald-600 hover:underline">
                    ← Retour aux {TYPE_LABELS[doc.type].toLowerCase()}s
                </Link>
                {/* `flex-wrap` : quand les actions ne tiennent plus à côté du
                    titre (boutons WhatsApp compris), elles passent dessous au
                    lieu d'écraser le titre — le code de la pièce se coupait
                    sur son tiret. */}
                <div className="mt-2 flex flex-wrap items-start justify-between gap-3">
                    <div className="min-w-0">
                        <div className="flex items-center gap-3">
                            <h1 className="text-xl font-semibold text-slate-900">
                                {TYPE_LABELS[doc.type]} <span className="whitespace-nowrap">{doc.code}</span>
                            </h1>
                            <span className={`rounded px-2 py-0.5 text-xs ${statutClasses(doc.statut)}`}>
                                {statutLabel(doc)}
                            </span>
                        </div>
                        <p className="mt-1 text-sm text-slate-500">
                            {doc.tiers?.name} — {doc.date_document}
                            {doc.date_echeance && ` · Échéance : ${doc.date_echeance}`}
                            {doc.source && (
                                <>
                                    {' '}· Issu de{' '}
                                    <Link to={`/ventes/${doc.source.id}`} className="text-emerald-600 hover:underline">
                                        {doc.source.code}
                                    </Link>
                                </>
                            )}
                        </p>
                    </div>
                    <div className="flex flex-wrap justify-end gap-2">
                        {doc.statut === 'brouillon' && (
                            <>
                                <button onClick={() => action.mutate({ path: 'valider' })} className={btnPrimary}>
                                    ✓ Valider
                                </button>
                                <Link to={`/ventes/${doc.id}/modifier`} className={btnSecondary}>
                                    Modifier
                                </Link>
                                <button
                                    onClick={() => window.confirm(`Supprimer ${doc.code} ?`) && supprimer.mutate()}
                                    className={btnDanger}
                                >
                                    Supprimer
                                </button>
                            </>
                        )}
                        {doc.type === 'devis' && doc.statut === 'valide' && (
                            <>
                                <button
                                    onClick={() => action.mutate({ path: 'statut', body: { statut: 'accepte' } })}
                                    className={btnPrimary}
                                >
                                    Accepter
                                </button>
                                <button
                                    onClick={() => action.mutate({ path: 'statut', body: { statut: 'refuse' } })}
                                    className={btnDanger}
                                >
                                    Refuser
                                </button>
                            </>
                        )}
                        {doc.type === 'devis' && ['valide', 'accepte'].includes(doc.statut) && (
                            <>
                                <button onClick={() => transformer.mutate('commande')} className={btnSecondary}>
                                    → Commande
                                </button>
                                <button onClick={() => transformer.mutate('bon_livraison')} className={btnSecondary}>
                                    → Bon de livraison
                                </button>
                                <button onClick={() => transformer.mutate('facture')} className={btnSecondary}>
                                    → Facture
                                </button>
                            </>
                        )}
                        {doc.type === 'commande' && doc.statut === 'valide' && (
                            <>
                                {doc.livraison !== 'complete' && (
                                    <>
                                        <button onClick={() => transformer.mutate('bon_livraison')} className={btnSecondary}>
                                            → Livrer en totalité
                                        </button>
                                        <button onClick={() => setLivraisonOpen(true)} className={btnSecondary}>
                                            → Livrer une partie
                                        </button>
                                    </>
                                )}
                                <button onClick={() => transformer.mutate('facture')} className={btnSecondary}>
                                    → Facture
                                </button>
                            </>
                        )}
                        {doc.type === 'bon_livraison' && doc.statut === 'valide' && (
                            <button onClick={() => transformer.mutate('facture')} className={btnSecondary}>
                                → Facture
                            </button>
                        )}
                        {doc.type === 'facture' && ['valide', 'paye'].includes(doc.statut) && (
                            <button
                                onClick={() => transformer.mutate('avoir')}
                                className={btnSecondary}
                                title="Créer un avoir (note de crédit) sur cette facture"
                            >
                                ↩ Créer un avoir
                            </button>
                        )}
                        {features.effets &&
                            doc.type === 'facture' &&
                            doc.statut === 'valide' &&
                            parseFloat(doc.reste_a_payer ?? doc.total_ttc) > 0 && (
                                <button
                                    onClick={() => {
                                        const defaut = new Date();
                                        defaut.setDate(defaut.getDate() + 60);
                                        const saisie = window.prompt(
                                            'Échéance de l\'effet (AAAA-MM-JJ) :',
                                            defaut.toISOString().slice(0, 10),
                                        );
                                        if (saisie) tirerEffet.mutate(saisie);
                                    }}
                                    className={btnSecondary}
                                    title="Tirer un effet à recevoir (LCN) sur cette facture"
                                >
                                    🧾 Tirer un effet
                                </button>
                            )}
                        {partageable && (
                            <BoutonWhatsApp
                                cible={{ type: doc.type as 'facture' | 'devis', documentId: doc.id, code: doc.code }}
                                traduire={false}
                            />
                        )}
                        {relancable && (
                            <BoutonWhatsApp
                                cible={{ type: 'relance', documentId: doc.id, code: doc.code }}
                                traduire={false}
                            />
                        )}
                        <button onClick={telechargerPdf} className={btnSecondary}>
                            ⬇ PDF
                        </button>
                        {doc.type === 'facture' && doc.statut !== 'brouillon' && (
                            <button
                                onClick={telechargerEfacture}
                                className={btnSecondary}
                                title="Facture électronique UBL 2.1 (format DGI e-facturation)"
                            >
                                ⬇ E-facture (XML)
                            </button>
                        )}
                    </div>
                </div>
            </div>

            {error && <div className="rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">{error}</div>}

            <div className="overflow-x-auto rounded-xl bg-white shadow-sm">
                <table className="w-full text-left text-sm">
                    <thead className="border-b border-slate-200 bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                        <tr>
                            <th className="px-4 py-3">Désignation</th>
                            <th className="px-4 py-3 text-right">Qté</th>
                            <th className="px-4 py-3 text-right">P.U. HT</th>
                            <th className="px-4 py-3 text-right">Remise</th>
                            <th className="px-4 py-3 text-right">TVA</th>
                            <th className="px-4 py-3 text-right">Total HT</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100">
                        {doc.lignes?.map((ligne) => (
                            <tr key={ligne.id}>
                                <td className="px-4 py-3 text-slate-900">{ligne.designation}</td>
                                <td className="px-4 py-3 text-right tabular-nums text-slate-600">
                                    {parseFloat(ligne.quantite)}
                                </td>
                                <td className="px-4 py-3 text-right tabular-nums text-slate-600">
                                    {formatMAD(ligne.prix_unitaire)}
                                </td>
                                <td className="px-4 py-3 text-right tabular-nums text-slate-600">
                                    {parseFloat(ligne.remise_percent) > 0 ? `${parseFloat(ligne.remise_percent)} %` : '—'}
                                </td>
                                <td className="px-4 py-3 text-right tabular-nums text-slate-600">
                                    {formatTva(ligne.tva_rate)}
                                </td>
                                <td className="px-4 py-3 text-right tabular-nums font-medium text-slate-900">
                                    {formatMAD(ligne.montant_ht)}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
                <div className="flex justify-end border-t border-slate-200 px-4 py-4">
                    <div className="w-full space-y-1 text-sm sm:w-64">
                        <div className="flex justify-between text-slate-600">
                            <span>Total HT</span>
                            <span className="tabular-nums">{formatMAD(doc.total_ht)}</span>
                        </div>
                        <div className="flex justify-between text-slate-600">
                            <span>TVA</span>
                            <span className="tabular-nums">{formatMAD(doc.total_tva)}</span>
                        </div>
                        <div className="flex justify-between border-t border-slate-200 pt-1 text-base font-semibold text-slate-900">
                            <span>Total TTC</span>
                            <span className="tabular-nums">{formatMAD(doc.total_ttc)}</span>
                        </div>
                    </div>
                </div>
            </div>

            {['facture', 'avoir'].includes(doc.type) && doc.statut !== 'brouillon' && (
                <div className="rounded-xl bg-white p-5 shadow-sm">
                    <div className="mb-3 flex items-center justify-between">
                        <h2 className="font-medium text-slate-900">
                            {doc.type === 'avoir' ? 'Remboursements' : 'Paiements'}
                        </h2>
                        <div className="text-sm text-slate-600">
                            {doc.type === 'avoir' ? 'Remboursé' : 'Payé'} :{' '}
                            <span className="font-medium tabular-nums">{formatMAD(doc.montant_paye ?? 0)}</span>
                            {' — '}
                            Reste :{' '}
                            <span className="font-semibold tabular-nums text-slate-900">
                                {formatMAD(doc.reste_a_payer ?? doc.total_ttc)}
                            </span>
                        </div>
                    </div>

                    {(doc.paiements?.length ?? 0) > 0 && (
                        // Défilant : la colonne WhatsApp élargit le tableau au-delà d'un téléphone.
                        <div className="mb-4 overflow-x-auto">
                            <table className="w-full text-start text-sm">
                                <thead className="text-xs uppercase tracking-wide text-slate-500">
                                    <tr>
                                        <th className="pb-2 text-start">Date</th>
                                        <th className="pb-2 text-start">Mode</th>
                                        <th className="pb-2 text-start">Référence</th>
                                        {avecCompte && <th className="pb-2 text-start">Compte</th>}
                                        <th className="pb-2 text-end">Montant</th>
                                        {confirmerPaiements && (
                                            <th className="relative pb-2">
                                                <span className="sr-only">Confirmer au client</span>
                                            </th>
                                        )}
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100">
                                    {doc.paiements?.map((paiement) => (
                                        <tr key={paiement.id}>
                                            <td className="whitespace-nowrap py-2 pe-3 text-slate-600">{paiement.date_paiement}</td>
                                            <td className="py-2 pe-3 text-slate-600">
                                                {MODES_PAIEMENT[paiement.mode] ?? paiement.mode}
                                                {/* Chèque reçu sans banque choisie : il attend en 5111
                                                    jusqu'à son bordereau de remise (trésorerie). Sans
                                                    bordereau, on ne l'affirme pas « à remettre » : avant
                                                    les bordereaux, une remise passait par une écriture
                                                    manuelle que rien ne relie au règlement — le comptable
                                                    la constate depuis la remise de chèques. */}
                                                {doc.type === 'facture' && paiement.mode === 'cheque' && !paiement.compte_tresorerie && (
                                                    <span className="block text-xs">
                                                        {paiement.remise_id ? (
                                                            can('compta') ? (
                                                                <Link to={`/tresorerie?operation=${paiement.remise_id}`} className="text-emerald-700 hover:underline">
                                                                    remis en banque
                                                                </Link>
                                                            ) : (
                                                                <span className="text-emerald-700">remis en banque</span>
                                                            )
                                                        ) : paiement.remis_hors_bordereau ? (
                                                            <span className="text-emerald-700">remis en banque (hors bordereau)</span>
                                                        ) : (
                                                            <span className="text-slate-500">pas encore sur un bordereau de remise</span>
                                                        )}
                                                    </span>
                                                )}
                                            </td>
                                            <td className="py-2 pe-3 text-slate-500">{paiement.reference ?? '—'}</td>
                                            {avecCompte && (
                                                <td className="py-2 pe-3 text-slate-600">
                                                    <LibelleCompteReglement compte={paiement.compte_tresorerie} />
                                                </td>
                                            )}
                                            <td className="whitespace-nowrap py-2 text-end tabular-nums font-medium text-slate-900">
                                                {formatMAD(paiement.montant)}
                                            </td>
                                            {confirmerPaiements && (
                                                <td className="py-2 ps-3 text-end">
                                                    <BoutonWhatsApp
                                                        cible={{
                                                            type: 'paiement',
                                                            documentId: doc.id,
                                                            code: doc.code,
                                                            paiementId: paiement.id,
                                                        }}
                                                        traduire={false}
                                                        compact
                                                    />
                                                </td>
                                            )}
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}

                    {doc.statut !== 'paye' && (
                        <form onSubmit={ajouterPaiement} className="flex flex-wrap items-end gap-3">
                            <div>
                                <label className="mb-1 block text-xs font-medium text-slate-600">Montant (MAD)</label>
                                <input
                                    type="number"
                                    step="0.01"
                                    min="0.01"
                                    required
                                    value={montant}
                                    onChange={(e) => setMontant(e.target.value)}
                                    className="w-36 rounded-md border border-slate-300 px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none"
                                />
                            </div>
                            <div>
                                <label htmlFor="vente-paiement-mode" className="mb-1 block text-xs font-medium text-slate-600">
                                    Mode
                                </label>
                                <select
                                    id="vente-paiement-mode"
                                    value={mode}
                                    onChange={(e) => setMode(e.target.value)}
                                    className="rounded-md border border-slate-300 px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none"
                                >
                                    {Object.entries(MODES_PAIEMENT).map(([value, labelText]) => (
                                        <option key={value} value={value}>
                                            {labelText}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div>
                                <label className="mb-1 block text-xs font-medium text-slate-600">Référence</label>
                                <input
                                    value={reference}
                                    onChange={(e) => setReference(e.target.value)}
                                    placeholder="N° chèque, virement…"
                                    className="w-44 rounded-md border border-slate-300 px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none"
                                />
                            </div>
                            <ChampCompteReglement etat={compteReglement} id="vente-paiement-compte" />
                            <button type="submit" disabled={action.isPending} className={btnPrimary}>
                                {doc.type === 'avoir' ? 'Rembourser' : 'Encaisser'}
                            </button>
                        </form>
                    )}
                </div>
            )}

            {partageable && <HistoriqueEnvoisWhatsApp documentId={doc.id} traduire={false} />}

            {doc.notes && (
                <div className="rounded-xl bg-white p-5 shadow-sm">
                    <h2 className="mb-2 font-medium text-slate-900">Notes</h2>
                    <p className="whitespace-pre-wrap text-sm text-slate-600">{doc.notes}</p>
                </div>
            )}

            {/* Livraison partielle : on saisit ce qui part aujourd'hui. */}
            {livraisonOpen && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4">
                    <div className="w-full max-w-2xl rounded-xl bg-white p-5 shadow-xl">
                        <h2 className="font-medium text-slate-900">Livrer une partie de la commande</h2>
                        <p className="mt-1 text-sm text-slate-500">
                            Saisissez les quantités qui partent maintenant. Le reste demeure en reliquat sur la
                            commande.
                        </p>

                        <table className="mt-4 w-full text-left text-sm">
                            <thead className="border-b border-slate-200 text-xs uppercase tracking-wide text-slate-500">
                                <tr>
                                    <th className="py-2">Article</th>
                                    <th className="py-2 text-right">Commandé</th>
                                    <th className="py-2 text-right">Déjà livré</th>
                                    <th className="py-2 text-right">Reste</th>
                                    <th className="py-2 text-right">À livrer</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100">
                                {(doc.lignes ?? []).map((ligne) => {
                                    const reste = parseFloat(ligne.reste_a_livrer ?? '0');
                                    return (
                                        <tr key={ligne.id}>
                                            <td className="py-2 text-slate-700">{ligne.designation}</td>
                                            <td className="py-2 text-right tabular-nums text-slate-500">
                                                {parseFloat(ligne.quantite)}
                                            </td>
                                            <td className="py-2 text-right tabular-nums text-slate-500">
                                                {parseFloat(ligne.quantite_livree ?? '0')}
                                            </td>
                                            <td className="py-2 text-right tabular-nums font-medium text-slate-800">
                                                {reste}
                                            </td>
                                            <td className="py-2 text-right">
                                                <input
                                                    type="number"
                                                    min="0"
                                                    max={reste}
                                                    step="any"
                                                    disabled={reste <= 0}
                                                    value={aLivrer[ligne.id] ?? ''}
                                                    onChange={(e) =>
                                                        setALivrer((s) => ({ ...s, [ligne.id]: e.target.value }))
                                                    }
                                                    placeholder="0"
                                                    className="w-24 rounded-md border border-slate-300 px-2 py-1 text-right text-sm disabled:bg-slate-50"
                                                />
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>

                        <div className="mt-5 flex justify-end gap-2">
                            <button
                                onClick={() => { setLivraisonOpen(false); setALivrer({}); }}
                                className="rounded-md border border-slate-300 px-4 py-2 text-sm text-slate-600 hover:bg-slate-50"
                            >
                                Annuler
                            </button>
                            <button
                                onClick={() => livrer.mutate()}
                                disabled={livrer.isPending || Object.values(aLivrer).every((v) => !Number(v))}
                                className="rounded-md bg-emerald-600 px-4 py-2 text-sm font-medium text-white hover:bg-emerald-700 disabled:opacity-50"
                            >
                                {livrer.isPending ? 'Création…' : 'Créer le bon de livraison'}
                            </button>
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}
