import { useId, useState, type FormEvent } from 'react';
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
import { useConfirmer } from '@/components/Confirmation';
import Surcouche from '@/components/Surcouche';
import { CHAMP, EntetePanneau, LIBELLE, useErreursFormulaire } from '@/lib/useErreursFormulaire';
import type { DocumentVente } from '@/types';

export default function VenteDetail() {
    const { id } = useParams();
    const navigate = useNavigate();
    const { features } = useFeatures();
    const { can } = useAuth();
    const queryClient = useQueryClient();
    const confirmer = useConfirmer();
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

    // Les deux fenêtres de saisie de la pièce (plus bas) : tirer un effet,
    // livrer une partie de la commande. Chacune tient sa saisie et sa requête,
    // et repart de zéro à chaque ouverture.
    const [effetOuvert, setEffetOuvert] = useState(false);
    const [livraisonOpen, setLivraisonOpen] = useState(false);

    // Une autre pièce à la même adresse (bouton Précédent du navigateur) : la
    // fenêtre ouverte pour la première ne se rouvre pas sur la seconde — un
    // effet tiré sur la mauvaise facture. Ajusté au rendu, pas dans un effet :
    // aucun rendu ne la montre sur la nouvelle pièce.
    const [piece, setPiece] = useState(id);
    if (piece !== id) {
        setPiece(id);
        setEffetOuvert(false);
        setLivraisonOpen(false);
    }

    const transformer = useMutation({
        mutationFn: (targetType: string) =>
            api.post(`/ventes/documents/${id}/transformer`, { type: targetType }),
        onSuccess: ({ data }) => {
            invalidate();
            navigate(`/ventes/${data.data.id}`);
        },
        onError,
    });

    // La pièce voyage avec la demande : si l'adresse change pendant que la
    // confirmation attend (Précédent), c'est bien le brouillon NOMMÉ qui part,
    // pas celui de la nouvelle URL.
    const supprimer = useMutation({
        mutationFn: (pieceId: number) => api.delete(`/ventes/documents/${pieceId}`),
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
                                    type="button"
                                    onClick={async () => {
                                        const oui = await confirmer({
                                            titre: `Supprimer le brouillon ${doc.code} ?`,
                                            message: 'Le brouillon et ses lignes seront supprimés. Cette action est définitive.',
                                            action: 'Supprimer',
                                            danger: true,
                                            traduire: false,
                                        });
                                        if (oui) supprimer.mutate(doc.id);
                                    }}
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
                                    type="button"
                                    onClick={() => setEffetOuvert(true)}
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

            {effetOuvert && <TirerEffet doc={doc} onFermer={() => setEffetOuvert(false)} />}

            {livraisonOpen && <LivraisonPartielle doc={doc} onFermer={() => setLivraisonOpen(false)} />}
        </div>
    );
}

/**
 * Aujourd'hui + `jours`, au format d'un <input type="date">, en date LOCALE :
 * `toISOString()` donne la date de Greenwich, la veille entre minuit et 1 h
 * à Casablanca.
 */
function dansJours(jours: number): string {
    const d = new Date();
    d.setDate(d.getDate() + jours);

    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

// `aria-disabled` (et non `disabled`) pendant l'envoi : un bouton désactivé
// perd le focus, qui tomberait sur <body> hors de la fenêtre ; le second
// envoi est écarté par le gestionnaire.
const BOUTON_PRINCIPAL =
    'rounded-md bg-emerald-600 px-4 py-2 text-sm font-medium text-white transition hover:bg-emerald-700 aria-disabled:cursor-wait aria-disabled:opacity-60';
const BOUTON_ANNULER = 'rounded-md border border-slate-300 px-4 py-2 text-sm text-slate-600 transition hover:bg-slate-50';

type ChampEffet = 'date_echeance';
const ORDRE_EFFET: readonly ChampEffet[] = ['date_echeance'];

/**
 * Tirer un effet à recevoir (LCN) sur la facture. Une seule chose à choisir,
 * l'échéance : le montant est le reste à payer, que le serveur recalcule.
 *
 * Remplace un window.prompt : un vrai champ date (plus de « AAAA-MM-JJ » à
 * taper de mémoire), ce qui va être écrit dit AVANT d'envoyer, et un refus
 * du serveur affiché DANS la fenêtre — sous le champ, ou en tête s'il vise la
 * facture (déjà soldée…) — au lieu du bandeau de la page, sous le voile.
 *
 * Fermée par Échap, ✕ ou « Annuler », pas par un clic à côté
 * (`fermeture="echap"`) : c'est une saisie.
 */
function TirerEffet({ doc, onFermer }: { doc: DocumentVente; onFermer: () => void }) {
    const navigate = useNavigate();
    const base = useId();
    const titre = `${base}-titre`;
    const aide = `${base}-aide`;
    const e = useErreursFormulaire<ChampEffet>(base, ORDRE_EFFET);
    // Soixante jours : l'échéance d'usage, celle que proposait déjà l'invite.
    const [date, setDate] = useState(() => dansJours(60));

    const tirer = useMutation({
        mutationFn: (dateEcheance: string) =>
            api.post('/effets', { type: 'recevoir', facture_id: doc.id, date_echeance: dateEcheance }),
        onSuccess: () => {
            onFermer();
            navigate('/effets');
        },
        onError: (err) => e.refus(err, "L'effet n'a pas pu être tiré."),
    });

    // Un champ date à moitié rempli vaut '' : le même message couvre les deux cas.
    const erreurDate = (valeur: string) => (valeur === '' ? "Saisissez la date d'échéance complète (jour, mois, année)." : null);

    const envoyer = (ev: FormEvent) => {
        ev.preventDefault();
        if (tirer.isPending) return;
        const message = erreurDate(date);
        if (e.bloquer(message ? { date_echeance: message } : {})) return;

        e.vider();
        tirer.mutate(date);
    };

    return (
        <Surcouche forme="centre" fermeture="echap" onFermer={onFermer} etiquettePar={titre} decritPar={aide}>
            <div lang="fr">
                <p aria-live="polite" className="sr-only">
                    {e.annonce}
                </p>
                <EntetePanneau
                    id={titre}
                    titre="Tirer un effet à recevoir"
                    sousTitre={[`Facture ${doc.code}`, doc.tiers?.name].filter(Boolean).join(' · ')}
                    onFermer={onFermer}
                />

                <form onSubmit={envoyer} noValidate className="mt-4 space-y-4">
                    <p id={aide} className="rounded-lg bg-slate-50 px-3 py-2 text-xs leading-relaxed text-slate-600">
                        Une LCN de <span className="font-medium tabular-nums">{formatMAD(doc.reste_a_payer ?? doc.total_ttc)}</span>, le
                        reste à payer de la facture, est créée en portefeuille : la créance client (3421) passe en effets à recevoir (3425).
                    </p>

                    <div>
                        <label htmlFor={e.idChamp('date_echeance')} className={LIBELLE}>
                            Échéance de l'effet <span aria-hidden className="text-red-600">*</span>
                        </label>
                        <input
                            {...e.aria('date_echeance')}
                            name="date_echeance"
                            type="date"
                            required
                            data-autofocus
                            value={date}
                            onChange={(ev) => {
                                setDate(ev.target.value);
                                e.effacer('date_echeance');
                            }}
                            onBlur={(ev) => e.controler('date_echeance', "Échéance de l'effet", erreurDate(ev.target.value))}
                            className={`${CHAMP} ${e.bordure('date_echeance')}`}
                        />
                        {e.message('date_echeance')}
                    </div>

                    {/* Présente dès l'ouverture, seul son texte change : un refus
                        qui ne vise pas le champ (facture soldée) est lu, le focus
                        restant sur « Tirer l'effet ». Vide, `empty:m-0` lui ôte
                        l'écart de space-y. */}
                    <div role="alert" className="empty:m-0">
                        {e.erreurGenerale && <p className="rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">{e.erreurGenerale}</p>}
                    </div>

                    <div className="flex flex-wrap items-center gap-2">
                        <button type="submit" aria-disabled={tirer.isPending || undefined} className={BOUTON_PRINCIPAL}>
                            {tirer.isPending ? 'Création…' : "Tirer l'effet"}
                        </button>
                        <button type="button" onClick={onFermer} className={BOUTON_ANNULER}>
                            Annuler
                        </button>
                    </div>
                </form>
            </div>
        </Surcouche>
    );
}

/** Le champ « à livrer » d'une ligne, pour useErreursFormulaire. */
const champLigne = (ligneId: number) => `ligne-${ligneId}`;

/** Une quantité saisie à livrer : vide (rien cette fois), ou entre 0 et le reste. */
function erreurQuantite(saisie: string, reste: number): string | null {
    if (saisie.trim() === '') return null;
    const quantite = Number(saisie);
    if (!Number.isFinite(quantite) || quantite < 0) return 'Saisissez une quantité positive, ou laissez vide.';
    // La même tolérance que le serveur, qui arrondit au millième.
    if (quantite > reste + 0.0009) return `Au plus ${reste}, le reste à livrer.`;

    return null;
}

/**
 * Livrer une partie de la commande : on saisit, ligne par ligne, ce qui part
 * aujourd'hui ; le reste demeure en reliquat sur la commande. Le bon de
 * livraison créé (brouillon) s'ouvre ensuite.
 *
 * Centrée et large (`max-w-2xl`) : le tableau a cinq colonnes, trop pour le
 * panneau latéral ; sur un téléphone, il défile en largeur DANS la fenêtre.
 * Fermée par Échap, ✕ ou « Annuler », pas par un clic à côté
 * (`fermeture="echap"`) : un geste de travers ferait perdre les quantités
 * tapées.
 *
 * Contrôlée AVANT l'envoi, et non plus par un bouton grisé muet : une
 * quantité au-delà du reste est signalée sous sa ligne ; aucune quantité du
 * tout, en tête. Les refus du serveur (sur-livraison constatée entre-temps)
 * s'affichent ici aussi — ils tombaient dans le bandeau de la page, sous le
 * voile.
 */
function LivraisonPartielle({ doc, onFermer }: { doc: DocumentVente; onFermer: () => void }) {
    const navigate = useNavigate();
    const base = useId();
    const titre = `${base}-titre`;
    const aide = `${base}-aide`;
    const [aLivrer, setALivrer] = useState<Record<number, string>>({});

    const lignes = (doc.lignes ?? []).map((ligne) => ({ ligne, reste: parseFloat(ligne.reste_a_livrer ?? '0') }));
    const livrables = lignes.filter(({ reste }) => reste > 0);
    const e = useErreursFormulaire<string>(
        base,
        livrables.map(({ ligne }) => champLigne(ligne.id)),
    );

    const livrer = useMutation({
        mutationFn: () =>
            api.post<{ data: DocumentVente }>(`/ventes/documents/${doc.id}/livrer`, {
                lignes: Object.entries(aLivrer).map(([ligneId, q]) => ({
                    source_ligne_id: Number(ligneId),
                    quantite: Number(q) || 0,
                })),
            }),
        onSuccess: ({ data }) => {
            onFermer();
            navigate(`/ventes/${data.data.id}`);
        },
        onError: (err) => e.refus(err, 'Livraison impossible.'),
    });

    const envoyer = (ev: FormEvent) => {
        ev.preventDefault();
        if (livrer.isPending) return;
        const locales: Record<string, string> = {};
        for (const { ligne, reste } of livrables) {
            const message = erreurQuantite(aLivrer[ligne.id] ?? '', reste);
            if (message) locales[champLigne(ligne.id)] = message;
        }
        if (e.bloquer(locales)) return;

        e.vider();
        if (!livrables.some(({ ligne }) => Number(aLivrer[ligne.id]) > 0)) {
            // Rien à livrer : dit en tête (lu par role="alert"), et le focus
            // retourne à la première quantité.
            e.setErreurGenerale('Saisissez au moins une quantité à livrer.');
            if (livrables[0]) document.getElementById(e.idChamp(champLigne(livrables[0].ligne.id)))?.focus();

            return;
        }
        livrer.mutate();
    };

    return (
        <Surcouche forme="centre" largeur="max-w-2xl" fermeture="echap" onFermer={onFermer} etiquettePar={titre} decritPar={aide}>
            <div lang="fr">
                <p aria-live="polite" className="sr-only">
                    {e.annonce}
                </p>
                <EntetePanneau
                    id={titre}
                    titre="Livrer une partie de la commande"
                    sousTitre={
                        <span id={aide}>
                            Saisissez les quantités qui partent maintenant. Le reste demeure en reliquat sur la commande.
                        </span>
                    }
                    onFermer={onFermer}
                />

                <form onSubmit={envoyer} noValidate className="mt-4">
                    <div className="overflow-x-auto">
                        <table className="w-full text-start text-sm">
                            <thead className="border-b border-slate-200 text-xs uppercase tracking-wide text-slate-500">
                                <tr>
                                    <th className="py-2 pe-3 text-start">Article</th>
                                    <th className="py-2 pe-3 text-end">Commandé</th>
                                    <th className="py-2 pe-3 text-end">Déjà livré</th>
                                    <th className="py-2 pe-3 text-end">Reste</th>
                                    <th className="py-2 text-end">À livrer</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100">
                                {lignes.map(({ ligne, reste }) => {
                                    const champ = champLigne(ligne.id);
                                    const saisie = aLivrer[ligne.id] ?? '';

                                    return (
                                        <tr key={ligne.id} className="align-top">
                                            <td className="py-2 pe-3 text-slate-700">{ligne.designation}</td>
                                            <td className="py-2 pe-3 text-end tabular-nums text-slate-500">{parseFloat(ligne.quantite)}</td>
                                            <td className="py-2 pe-3 text-end tabular-nums text-slate-500">
                                                {parseFloat(ligne.quantite_livree ?? '0')}
                                            </td>
                                            <td className="py-2 pe-3 text-end tabular-nums font-medium text-slate-800">{reste}</td>
                                            <td className="py-2 text-end">
                                                {/* Ligne déjà livrée : champ inactif, hors du contrôle
                                                    et de l'ordre du focus. */}
                                                <input
                                                    {...(reste > 0 ? e.aria(champ) : {})}
                                                    type="number"
                                                    inputMode="decimal"
                                                    min="0"
                                                    max={reste}
                                                    step="any"
                                                    disabled={reste <= 0}
                                                    data-autofocus={(reste > 0 && livrables[0]?.ligne.id === ligne.id) || undefined}
                                                    aria-label={`À livrer : ${ligne.designation}`}
                                                    value={saisie}
                                                    onChange={(ev) => {
                                                        setALivrer((s) => ({ ...s, [ligne.id]: ev.target.value }));
                                                        e.effacer(champ);
                                                        if (e.erreurGenerale) e.setErreurGenerale(null);
                                                    }}
                                                    onBlur={(ev) =>
                                                        e.controler(champ, ligne.designation, erreurQuantite(ev.target.value, reste))
                                                    }
                                                    placeholder="0"
                                                    className={`w-24 rounded-md border px-2 py-1 text-end text-sm disabled:bg-slate-50 ${
                                                        reste > 0 ? e.bordure(champ) : 'border-slate-300'
                                                    }`}
                                                />
                                                {e.message(champ)}
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>

                    {/* Présente dès l'ouverture, seul son texte change : le refus
                        est lu, le focus restant sur le bouton d'envoi. */}
                    <div role="alert">
                        {e.erreurGenerale && <p className="mt-4 rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">{e.erreurGenerale}</p>}
                    </div>

                    <div className="mt-5 flex flex-wrap justify-end gap-2">
                        <button type="button" onClick={onFermer} className={BOUTON_ANNULER}>
                            Annuler
                        </button>
                        <button type="submit" aria-disabled={livrer.isPending || undefined} className={BOUTON_PRINCIPAL}>
                            {livrer.isPending ? 'Création…' : 'Créer le bon de livraison'}
                        </button>
                    </div>
                </form>
            </div>
        </Surcouche>
    );
}
