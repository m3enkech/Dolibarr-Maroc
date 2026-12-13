import { useId, useState, type FormEvent } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Link, useNavigate, useParams } from 'react-router-dom';
import { api } from '@/lib/api';
import { formatMAD, formatTva } from '@/lib/format';
import { ACHAT_TYPE_LABELS, achatStatutClasses, achatStatutLabel } from '@/pages/achats/common';
import { MODES_PAIEMENT } from '@/pages/ventes/common';
import { useFeatures } from '@/lib/features';
import { ChampCompteReglement, LibelleCompteReglement, useCompteReglement } from '@/components/CompteReglement';
import { useConfirmer } from '@/components/Confirmation';
import Surcouche from '@/components/Surcouche';
import ApercuPdf, { versionPiece } from '@/components/ApercuPdf';
import OngletsFiche, { PanneauOnglet, useOngletUrl } from '@/components/OngletsFiche';
import { CHAMP, EntetePanneau, LIBELLE, useErreursFormulaire } from '@/lib/useErreursFormulaire';
import { aujourdHui, dateFr } from '@/pages/tresorerie/commun';
import type { DocumentAchat } from '@/types';

const ONGLETS = ['detail', 'apercu'] as const;
type OngletFiche = (typeof ONGLETS)[number];

export default function AchatDetail() {
    const { id } = useParams();
    const idBase = useId();
    const [onglet, setOnglet] = useOngletUrl<OngletFiche>(ONGLETS, 'detail');
    const navigate = useNavigate();
    const { features } = useFeatures();
    const queryClient = useQueryClient();
    const confirmer = useConfirmer();
    const [error, setError] = useState<string | null>(null);
    // « Tirer un effet » : la fenêtre de l'échéance (elle remplace le window.prompt).
    const [effetOuvert, setEffetOuvert] = useState(false);
    // Une autre pièce à la même adresse (Précédent du navigateur) : la fenêtre
    // ouverte pour la première ne se rouvre pas sur la seconde — un effet tiré
    // sur une facture qui n'a jamais montré son bouton. Ajusté au rendu, comme
    // dans VenteDetail : aucun rendu ne la montre sur la nouvelle pièce.
    const [piece, setPiece] = useState(id);
    if (piece !== id) {
        setPiece(id);
        setEffetOuvert(false);
    }
    const [montant, setMontant] = useState('');
    const [mode, setMode] = useState('virement');
    const [reference, setReference] = useState('');

    const { data: doc, isLoading } = useQuery({
        queryKey: ['achat-detail', id],
        queryFn: async () => {
            const { data } = await api.get<{ data: DocumentAchat }>(`/achats/documents/${id}`);
            return data.data;
        },
    });

    // Banque ou caisse d'où part le règlement — un chèque émis part d'une
    // banque. Le champ ne se montre que s'il y a un choix à faire.
    const regle = Boolean(doc && doc.type === 'facture' && !['brouillon', 'paye'].includes(doc.statut));
    const compteReglement = useCompteReglement('decaissement', mode, regle);

    const invalidate = () => {
        queryClient.invalidateQueries({ queryKey: ['achats'] });
        queryClient.invalidateQueries({ queryKey: ['achat-detail', id] });
        queryClient.invalidateQueries({ queryKey: ['stock-niveaux'] });
        queryClient.invalidateQueries({ queryKey: ['stock-mouvements'] });
    };

    const onError = (err: any) => {
        const messages = err?.response?.data?.errors;
        setError(messages ? (Object.values(messages).flat() as string[]).join(' ') : 'Action impossible.');
    };

    const action = useMutation({
        mutationFn: ({ path, body }: { path: string; body?: Record<string, unknown> }) =>
            api.post(`/achats/documents/${id}/${path}`, body ?? {}),
        onSuccess: () => {
            setError(null);
            invalidate();
        },
        onError,
    });

    const transformer = useMutation({
        mutationFn: (targetType: string) =>
            api.post(`/achats/documents/${id}/transformer`, { type: targetType }),
        onSuccess: ({ data }) => {
            invalidate();
            navigate(`/achats/${data.data.id}`);
        },
        onError,
    });

    // L'identifiant voyage avec la demande : pendant que la confirmation
    // attend, l'URL a pu changer (Précédent du navigateur) — c'est la pièce
    // NOMMÉE dans la question qu'on supprime.
    const supprimer = useMutation({
        mutationFn: (docId: number) => api.delete(`/achats/documents/${docId}`),
        onSuccess: () => {
            invalidate();
            navigate('/achats');
        },
        onError,
    });

    const telechargerPdf = async () => {
        const response = await api.get(`/achats/documents/${id}/pdf`, { responseType: 'blob' });
        const url = URL.createObjectURL(response.data);
        const link = document.createElement('a');
        link.href = url;
        link.download = `${doc?.code ?? 'document'}.pdf`;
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

    // Un brouillon : rien n'est encore passé en stock ni en comptabilité.
    const demanderSuppression = async () => {
        const oui = await confirmer({
            titre: `Supprimer ${doc.code} ?`,
            message: 'Ce brouillon disparaît, lignes comprises. La suppression est définitive.',
            action: 'Supprimer',
            danger: true,
            traduire: false,
        });
        if (oui) supprimer.mutate(doc.id);
    };

    const isCommande = doc.type === 'commande';
    const peutReceptionner = isCommande && ['valide', 'recue_partielle'].includes(doc.statut);
    const peutFacturer =
        (isCommande && ['valide', 'recue_partielle', 'recue'].includes(doc.statut)) ||
        (doc.type === 'reception' && doc.statut === 'valide');
    // La colonne « Compte » n'apparaît qu'une fois un règlement passé sur un
    // compte CHOISI : avec une seule banque et une seule caisse, rien ne change.
    // Un règlement par compte courant d'associé l'affiche aussi : il n'a pas
    // de trésorerie, et « Par défaut » mentirait.
    const avecCompte = doc.paiements?.some((p) => p.compte_tresorerie || p.compte_contrepartie) ?? false;

    const btn = 'rounded-md px-3 py-1.5 text-sm font-medium transition';
    const btnPrimary = `${btn} bg-emerald-600 text-white hover:bg-emerald-700`;
    const btnSecondary = `${btn} border border-slate-300 text-slate-700 hover:bg-slate-50`;
    const btnDanger = `${btn} border border-red-200 text-red-600 hover:bg-red-50`;

    return (
        <div className="max-w-5xl space-y-4">
            <div>
                <Link to={`/achats?type=${doc.type}`} className="text-sm text-emerald-600 hover:underline">
                    ← Retour aux achats
                </Link>
                <div className="mt-2 flex items-center justify-between">
                    <div>
                        <div className="flex items-center gap-3">
                            <h1 className="text-xl font-semibold text-slate-900">
                                {ACHAT_TYPE_LABELS[doc.type]} {doc.code}
                            </h1>
                            <span className={`rounded px-2 py-0.5 text-xs ${achatStatutClasses(doc.statut)}`}>
                                {achatStatutLabel(doc)}
                            </span>
                        </div>
                        <p className="mt-1 text-sm text-slate-500">
                            {doc.tiers?.name} — {dateFr(doc.date_document)}
                            {doc.entrepot && ` · Entrepôt : ${doc.entrepot.name}`}
                            {doc.ref_fournisseur && ` · Réf. fournisseur : ${doc.ref_fournisseur}`}
                            {doc.source && (
                                <>
                                    {' '}· Issu de{' '}
                                    <Link to={`/achats/${doc.source.id}`} className="text-emerald-600 hover:underline">
                                        {doc.source.code}
                                    </Link>
                                </>
                            )}
                        </p>
                    </div>
                    <div className="flex flex-wrap justify-end gap-2">
                        {/* La fiche achat n'a pas de menu « Plus » : l'impression
                            se range à côté du PDF. */}
                        <Link to={`/achats/${doc.id}/impression`} className={btnSecondary}>
                            🖨 Imprimer
                        </Link>
                        <button onClick={telechargerPdf} className={btnSecondary}>
                            ⬇ PDF
                        </button>
                        {features.effets &&
                            doc.type === 'facture' &&
                            parseFloat(doc.reste_a_payer ?? doc.total_ttc) > 0 && (
                                <button
                                    type="button"
                                    onClick={() => setEffetOuvert(true)}
                                    className={btnSecondary}
                                    title="Accepter un effet à payer (LCN) sur cette facture"
                                >
                                    🧾 Tirer un effet
                                </button>
                            )}
                        {doc.statut === 'brouillon' && (
                            <>
                                <button onClick={() => action.mutate({ path: 'valider' })} className={btnPrimary}>
                                    ✓ Valider
                                </button>
                                <Link to={`/achats/${doc.id}/modifier`} className={btnSecondary}>
                                    Modifier
                                </Link>
                                <button type="button" onClick={demanderSuppression} className={btnDanger}>
                                    Supprimer
                                </button>
                            </>
                        )}
                        {peutReceptionner && (
                            <button onClick={() => transformer.mutate('reception')} className={btnPrimary}>
                                📦 Réceptionner le reste
                            </button>
                        )}
                        {peutFacturer && (
                            <button onClick={() => transformer.mutate('facture')} className={btnSecondary}>
                                → Facture fournisseur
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

            {/* Détail / Aperçu PDF, l'onglet dans l'adresse (voir OngletsFiche). */}
            <OngletsFiche<OngletFiche>
                idBase={idBase}
                etiquette={`Vues de ${ACHAT_TYPE_LABELS[doc.type].toLowerCase()} ${doc.code}`}
                courant={onglet}
                onChoisir={setOnglet}
                onglets={[
                    { valeur: 'detail', libelle: 'Détail' },
                    { valeur: 'apercu', libelle: 'Aperçu PDF' },
                ]}
            />

            <PanneauOnglet idBase={idBase} valeur="apercu" courant={onglet}>
                <div className="rounded-xl bg-white p-3 shadow-sm sm:p-4">
                    <ApercuPdf
                        chemin={`/achats/documents/${doc.id}/pdf`}
                        nomFichier={`${doc.code}.pdf`}
                        titre={`Aperçu PDF ${ACHAT_TYPE_LABELS[doc.type].toLowerCase()} ${doc.code}`}
                        version={versionPiece(doc)}
                        actif={onglet === 'apercu'}
                    />
                </div>
            </PanneauOnglet>

            <PanneauOnglet idBase={idBase} valeur="detail" courant={onglet}>
                <div className="space-y-4">
                    <div className="overflow-x-auto rounded-xl bg-white shadow-sm">
                        <table className="w-full text-left text-sm">
                            <thead className="border-b border-slate-200 bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                                <tr>
                                    <th className="px-4 py-3">Désignation</th>
                                    <th className="px-4 py-3 text-right">Qté</th>
                                    {isCommande && <th className="px-4 py-3 text-right">Reçu</th>}
                                    <th className="px-4 py-3 text-right">P.U. HT</th>
                                    <th className="px-4 py-3 text-right">TVA</th>
                                    <th className="px-4 py-3 text-right">Total HT</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100">
                                {doc.lignes?.map((ligne) => {
                                    const recue = parseFloat(ligne.quantite_recue);
                                    const commandee = parseFloat(ligne.quantite);
                                    return (
                                        <tr key={ligne.id}>
                                            <td className="px-4 py-3 text-slate-900">{ligne.designation}</td>
                                            <td className="px-4 py-3 text-right tabular-nums text-slate-600">{commandee}</td>
                                            {isCommande && (
                                                <td className="px-4 py-3 text-right tabular-nums">
                                                    <span
                                                        className={
                                                            recue >= commandee
                                                                ? 'text-emerald-600'
                                                                : recue > 0
                                                                  ? 'text-amber-600'
                                                                  : 'text-slate-400'
                                                        }
                                                    >
                                                        {recue} / {commandee}
                                                    </span>
                                                </td>
                                            )}
                                            <td className="px-4 py-3 text-right tabular-nums text-slate-600">
                                                {formatMAD(ligne.prix_unitaire)}
                                            </td>
                                            <td className="px-4 py-3 text-right tabular-nums text-slate-600">
                                                {formatTva(ligne.tva_rate)}
                                            </td>
                                            <td className="px-4 py-3 text-right tabular-nums font-medium text-slate-900">
                                                {formatMAD(ligne.montant_ht)}
                                            </td>
                                        </tr>
                                    );
                                })}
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

                    {doc.type === 'facture' && doc.statut !== 'brouillon' && (
                        <div className="rounded-xl bg-white p-5 shadow-sm">
                            <div className="mb-3 flex items-center justify-between">
                                <h2 className="font-medium text-slate-900">Règlements fournisseur</h2>
                                <div className="text-sm text-slate-600">
                                    Payé : <span className="font-medium tabular-nums">{formatMAD(doc.montant_paye ?? 0)}</span>
                                    {' — '}
                                    Reste :{' '}
                                    <span className="font-semibold tabular-nums text-slate-900">
                                        {formatMAD(doc.reste_a_payer ?? doc.total_ttc)}
                                    </span>
                                </div>
                            </div>

                            {(doc.paiements?.length ?? 0) > 0 && (
                                // Défilant : avec la colonne « Compte », le tableau dépasse un téléphone.
                                <div className="mb-4 overflow-x-auto">
                                    <table className="w-full text-left text-sm">
                                        <thead className="text-xs uppercase tracking-wide text-slate-500">
                                            <tr>
                                                <th className="pb-2">Date</th>
                                                <th className="pb-2">Mode</th>
                                                <th className="pb-2">Référence</th>
                                                {avecCompte && <th className="pb-2 text-start">Compte</th>}
                                                <th className="pb-2 text-right">Montant</th>
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y divide-slate-100">
                                            {doc.paiements?.map((paiement) => (
                                                <tr key={paiement.id}>
                                                    <td className="whitespace-nowrap py-2 pe-3 text-slate-600">{dateFr(paiement.date_paiement)}</td>
                                                    <td className="py-2 pe-3 text-slate-600">{MODES_PAIEMENT[paiement.mode] ?? paiement.mode}</td>
                                                    <td className="py-2 pe-3 text-slate-500">{paiement.reference ?? '—'}</td>
                                                    {avecCompte && (
                                                        <td className="py-2 pe-3 text-slate-600">
                                                            {paiement.compte_contrepartie ? (
                                                                <span title={paiement.compte_contrepartie.libelle}>
                                                                    Compte courant d'associé ({paiement.compte_contrepartie.code})
                                                                </span>
                                                            ) : (
                                                                <LibelleCompteReglement compte={paiement.compte_tresorerie} />
                                                            )}
                                                        </td>
                                                    )}
                                                    <td className="whitespace-nowrap py-2 text-right tabular-nums font-medium text-slate-900">
                                                        {formatMAD(paiement.montant)}
                                                    </td>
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
                                        <label htmlFor="achat-paiement-mode" className="mb-1 block text-xs font-medium text-slate-600">
                                            Mode
                                        </label>
                                        <select
                                            id="achat-paiement-mode"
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
                                    <ChampCompteReglement etat={compteReglement} id="achat-paiement-compte" />
                                    <button type="submit" disabled={action.isPending} className={btnPrimary}>
                                        Régler
                                    </button>
                                </form>
                            )}
                        </div>
                    )}

                    {doc.notes && (
                        <div className="rounded-xl bg-white p-5 shadow-sm">
                            <h2 className="mb-2 font-medium text-slate-900">Notes</h2>
                            <p className="whitespace-pre-wrap text-sm text-slate-600">{doc.notes}</p>
                        </div>
                    )}
                </div>
            </PanneauOnglet>

            {effetOuvert && <FormulaireEffet doc={doc} onFermer={() => setEffetOuvert(false)} />}
        </div>
    );
}

/** Dans `jours` jours, en date LOCALE : `toISOString()` donnait la veille après minuit au Maroc. */
function dansJours(jours: number): string {
    const d = new Date();
    d.setDate(d.getDate() + jours);

    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

type ChampEffet = 'date_echeance';
const ORDRE_EFFET: ChampEffet[] = ['date_echeance'];

/**
 * « Tirer un effet » : l'effet à payer (LCN) accepté sur cette facture. Une
 * vraie date (sélecteur natif) à la place du window.prompt qui demandait
 * « AAAA-MM-JJ » en texte libre et laissait partir une faute de frappe.
 *
 * CE QUI PART : l'effet porte le RESTE À PAYER de la facture ; son écriture,
 * datée du jour, solde la dette fournisseur, qui passe en effets à payer
 * (4415) jusqu'au paiement à l'échéance.
 *
 * L'ÉCHÉANCE : 60 jours par défaut, comme avant. Le serveur accepte une date
 * passée (régularisation d'une traite déjà acceptée) : l'écran ne la bloque
 * pas, il prévient que l'effet naîtra échu.
 *
 * Fenêtre centrée qu'un clic à côté referme (`fermeture` libre) : un seul
 * champ, déjà rempli, rien de long à perdre. Écran resté en français.
 */
function FormulaireEffet({ doc, onFermer }: { doc: DocumentAchat; onFermer: () => void }) {
    const navigate = useNavigate();
    const base = useId();
    const titre = `${base}-titre`;
    const idAide = `${base}-aide`;
    const idMontant = `${base}-montant`;
    const e = useErreursFormulaire<ChampEffet>(base, ORDRE_EFFET);
    const [date, setDate] = useState(() => dansJours(60));
    const passee = date !== '' && date < aujourdHui();

    const tirer = useMutation({
        // La facture voyage avec la demande, pas l'URL du moment.
        mutationFn: (corps: { facture_id: number; date_echeance: string }) => api.post('/effets', { type: 'payer', ...corps }),
        onSuccess: () => navigate('/effets'),
        // « facture » (déjà soldée) ou un exercice clôturé ne visent pas le
        // champ : message général, lu par role="alert".
        onError: (err) => e.refus(err, "L'effet n'a pas pu être tiré."),
    });

    const envoyer = (ev: FormEvent) => {
        ev.preventDefault();
        if (tirer.isPending) return;
        if (e.bloquer(/^\d{4}-\d{2}-\d{2}$/.test(date) ? {} : { date_echeance: "Saisissez la date d'échéance." })) return;

        e.vider();
        tirer.mutate({ facture_id: doc.id, date_echeance: date });
    };

    return (
        // Le montant et l'écriture, lus avec le titre : ce que l'effet engage.
        <Surcouche forme="centre" onFermer={onFermer} etiquettePar={titre} decritPar={idMontant}>
            <div lang="fr">
                <EntetePanneau
                    id={titre}
                    titre="Tirer un effet à payer"
                    sousTitre={
                        <>
                            {doc.code}
                            {doc.tiers && ` · ${doc.tiers.name}`}
                        </>
                    }
                    onFermer={onFermer}
                />

                <form onSubmit={envoyer} noValidate className="mt-4 space-y-4">
                    <p id={idMontant} className="rounded-lg bg-slate-50 px-3 py-2 text-sm text-slate-700">
                        Montant de l'effet : le reste à payer,{' '}
                        <strong className="tabular-nums">{formatMAD(doc.reste_a_payer ?? doc.total_ttc)}</strong>. Il solde la dette
                        fournisseur, qui passe en effets à payer (4415) jusqu'au paiement à l'échéance.
                    </p>

                    <div className="min-w-0">
                        <label htmlFor={e.idChamp('date_echeance')} className={LIBELLE}>
                            Date d'échéance <span aria-hidden className="text-red-600">*</span>
                        </label>
                        <input
                            {...e.aria('date_echeance', idAide)}
                            name="date_echeance"
                            type="date"
                            required
                            data-autofocus
                            value={date}
                            onChange={(ev) => {
                                setDate(ev.target.value);
                                e.effacer('date_echeance');
                            }}
                            className={`${CHAMP} ${e.bordure('date_echeance')}`}
                        />
                        {e.message('date_echeance')}
                        <p id={idAide} className={`mt-1 text-xs ${passee ? 'text-amber-800' : 'text-slate-500'}`}>
                            {passee
                                ? `Échéance déjà passée (${dateFr(date)}) : l'effet sera échu dès sa création.`
                                : 'Par défaut à 60 jours.'}
                        </p>
                    </div>

                    {/* Présente dès l'ouverture, seul son texte change : un refus
                        qui ne vise pas le champ (facture soldée, exercice clos)
                        est lu, le focus restant sur « Tirer l'effet ». Vide,
                        `empty:m-0` lui ôte l'écart de space-y. */}
                    <div role="alert" className="empty:m-0">
                        {e.erreurGenerale && <p className="rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">{e.erreurGenerale}</p>}
                    </div>

                    <div className="flex flex-wrap items-center gap-2">
                        {/* `aria-disabled` et non `disabled` : un bouton désactivé
                            perd le focus, qui tomberait sur <body> hors de la
                            fenêtre. Le second envoi est écarté par `envoyer`. */}
                        <button
                            type="submit"
                            aria-disabled={tirer.isPending || undefined}
                            className="rounded-md bg-emerald-600 px-4 py-2 text-sm font-medium text-white transition hover:bg-emerald-700 aria-disabled:cursor-wait aria-disabled:opacity-60"
                        >
                            {tirer.isPending ? 'Enregistrement…' : "Tirer l'effet"}
                        </button>
                        <button
                            type="button"
                            onClick={onFermer}
                            className="rounded-md border border-slate-300 px-4 py-2 text-sm text-slate-600 transition hover:bg-slate-50"
                        >
                            Annuler
                        </button>
                    </div>
                </form>
            </div>
        </Surcouche>
    );
}
