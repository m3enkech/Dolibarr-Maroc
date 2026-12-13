import { useId, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { isAxiosError } from 'axios';
import { Link } from 'react-router-dom';
import { api } from '@/lib/api';
import { formatMAD, formatTva } from '@/lib/format';
import { etatEcheance } from '@/lib/echeance';
import Surcouche from '@/components/Surcouche';
import { abandonnerBrouillonsWhatsApp, BoutonWhatsApp, PanneauWhatsApp } from '@/components/EnvoiWhatsApp';
import { statutClasses, statutLabel, TYPE_LABELS } from '@/pages/ventes/common';
import type { DocumentVente } from '@/types';
import { useT } from '@/lib/langue';
import { MEDIA_LG, useMediaQuery } from '@/lib/useMediaQuery';

/**
 * Le détail d'une pièce, EN LECTURE, sans quitter la liste.
 *
 * Trois partis pris.
 *
 * 1. PAS DE MODE ÉDITION. Neuf fois sur dix on clique pour VÉRIFIER — le
 *    montant, la date, ce qu'il y avait dessus. Ouvrir un formulaire pour ça,
 *    c'est proposer de modifier une pièce comptable à quelqu'un qui voulait la
 *    lire, et c'est deux clics pour revenir. Le lien « Ouvrir la fiche » reste
 *    là pour qui veut vraiment agir.
 *
 * 2. UN PANNEAU, PAS UNE LIGNE DÉPLIANTE. Une dépliante pousse toutes les
 *    lignes suivantes vers le bas : sur un tableau qu'on balaie du regard, la
 *    ligne qu'on comparait change de place à chaque clic.
 *
 * 3. SOUS 1024 PX, UNE SURCOUCHE. La colonne collante y deviendrait un piège
 *    sous un long tableau : le contenu passe dans une Surcouche (<dialog>
 *    modal : feuille du bas sur téléphone, panneau latéral sur tablette).
 *    Même contenu, conteneur différent — comme le détail par dépôt de l'écran
 *    de suivi. Franchir le palier aperçu ouvert garde la pièce et l'envoi
 *    WhatsApp en cours (état tenu ici), mais un message retouché dans ce
 *    dernier repart du texte proposé : il vit dans le panneau, remonté à neuf.
 *
 * `surcouche` : panneau posé par-dessus l'écran à TOUTES les largeurs. C'est
 * la forme de la fiche tiers, déjà colonne de droite d'une vue liste + fiche :
 * le panneau latéral y aurait ouvert une troisième colonne de 250 px.
 *
 * L'envoi par WhatsApp prend la place du contenu, dans le même panneau, avec
 * un « Retour » : une surcouche ouverte sur une surcouche se disputerait Échap
 * et le focus, et doublerait le voile.
 */
export default function ApercuVente({
    id,
    onFermer,
    surcouche = false,
    lienClient = true,
}: {
    id: number;
    onFermer: () => void;
    surcouche?: boolean;
    /** « Voir le client » n'a pas de sens ouvert DEPUIS la fiche de ce client. */
    lienClient?: boolean;
}) {
    const t = useT();
    const titre = useId();
    const large = useMediaQuery(MEDIA_LG);
    // La pièce dont on prépare l'envoi, et celle dont on revient (pour rendre
    // le focus à son bouton).
    const [envoiPour, setEnvoiPour] = useState<number | null>(null);
    const [retourDe, setRetourDe] = useState<number | null>(null);

    // Une autre pièce choisie dans la liste remet l'aperçu à zéro : revenir
    // ensuite sur la première rouvre son APERÇU, pas un panneau WhatsApp neuf,
    // et son bouton ne reprend pas le focus d'un retour périmé. (Ajusté au
    // rendu plutôt que dans un effet : sinon un rendu montrerait encore le
    // panneau de la pièce précédente.)
    const [piece, setPiece] = useState(id);
    if (piece !== id) {
        setPiece(id);
        setEnvoiPour(null);
        setRetourDe(null);
    }

    // Échap, le voile, ✕ : un message retouché dans le panneau WhatsApp ne
    // disparaît pas sans confirmation. (Changer de ligne dans la liste pose la
    // même question, côté liste.) Réponse ATTENDUE : la question est posée
    // dans une fenêtre de l'application, pas par un window.confirm qui gèle
    // la page et répond sur-le-champ.
    const fermer = async () => {
        if (await abandonnerBrouillonsWhatsApp()) onFermer();
    };

    const { data: doc, isLoading, isError, error, refetch, isFetching } = useQuery({
        queryKey: ['vente', id],
        queryFn: async () => {
            const { data } = await api.get<{ data: DocumentVente }>(`/ventes/documents/${id}`);
            return data.data;
        },
        // Un refus ou une pièce absente ne changeront pas au second essai :
        // trois relances par défaut n'auraient fait qu'allonger l'attente.
        retry: (echecs, err) => (isAxiosError(err) && err.response !== undefined ? false : echecs < 1),
    });

    // Sans ce cas, un échec laissait « Chargement… » et « … » pour toujours —
    // y compris dans le titre que lit le lecteur d'écran.
    const enEchec = isError && doc === undefined;
    const statut = isAxiosError(error) ? error.response?.status : undefined;
    const definitif = statut !== undefined && statut < 500;

    const contenu = (
        <>
            <div className="flex items-start justify-between gap-3">
                <div id={titre} className="min-w-0">
                    <div className="text-xs uppercase tracking-wide text-slate-500">
                        {doc ? t(TYPE_LABELS[doc.type]) : enEchec ? t('Erreur') : t('Chargement…')}
                    </div>
                    <div className="truncate font-mono text-sm font-semibold text-slate-900">
                        {doc?.code ?? (enEchec ? '—' : '…')}
                    </div>
                </div>
                <button
                    onClick={fermer}
                    className="shrink-0 rounded-md px-2 py-1 text-slate-400 transition hover:bg-slate-100 hover:text-slate-700"
                    aria-label={t('Fermer')}
                >
                    ✕
                </button>
            </div>

            {isLoading && <div className="py-8 text-center text-sm text-slate-400">{t('Chargement…')}</div>}

            {enEchec && (
                <div role="alert" className="mt-4 rounded-lg bg-amber-50 px-3 py-3 text-sm text-amber-800">
                    {statut === 403
                        ? t('Votre rôle ne donne pas accès à ces pièces.')
                        : t('Impossible de charger cette pièce.')}
                    {!definitif && (
                        <button
                            type="button"
                            onClick={() => refetch()}
                            disabled={isFetching}
                            className="ms-2 font-medium text-amber-900 underline disabled:opacity-50"
                        >
                            {t('Réessayer')}
                        </button>
                    )}
                </div>
            )}

            {doc && (
                <>
                    <div className="mt-3 flex flex-wrap items-center gap-2">
                        <span className={`rounded px-1.5 py-0.5 text-xs ${statutClasses(doc.statut)}`}>
                            {statutLabel(doc)}
                        </span>
                        <span className="text-sm text-slate-600">{doc.date_document}</span>
                    </div>

                    <div className="mt-4 space-y-1 border-t border-slate-100 pt-4 text-sm">
                        <Ligne libelle={t('Client')} valeur={doc.tiers?.name} />
                        {doc.tiers?.ice && <Ligne libelle="ICE" valeur={doc.tiers.ice} />}
                        {doc.reference_client && <Ligne libelle={t('Bon de commande')} valeur={doc.reference_client} />}
                        {doc.date_echeance && (
                            <div className="flex items-baseline justify-between gap-3">
                                <span className="shrink-0 text-slate-500">{t('Échéance')}</span>
                                <span className="min-w-0 text-end">
                                    <span className="text-slate-900">{doc.date_echeance}</span>
                                    {/* Le décompte ne vaut que sur une facture encore
                                        due : sur une pièce soldée il ferait croire à un
                                        retard qui n'existe pas. */}
                                    {doc.statut === 'valide' && (() => {
                                        const etat = etatEcheance(doc.date_echeance);

                                        return etat ? (
                                            <span
                                                className={`ms-2 text-xs font-medium ${
                                                    etat.depassee
                                                        ? 'text-red-600'
                                                        : etat.proche
                                                          ? 'text-amber-600'
                                                          : 'text-slate-400'
                                                }`}
                                            >
                                                {t(etat.libelle)}
                                            </span>
                                        ) : null;
                                    })()}
                                </span>
                            </div>
                        )}
                    </div>

                    <div className="mt-4 border-t border-slate-100 pt-4">
                        <div className="mb-2 text-xs uppercase tracking-wide text-slate-500">
                            {t('Lignes')} ({doc.lignes?.length ?? 0})
                        </div>
                        <div className="space-y-2">
                            {doc.lignes?.map((l) => (
                                <div key={l.id} className="flex items-baseline justify-between gap-3 text-sm">
                                    <div className="min-w-0">
                                        <div className="truncate text-slate-900">{l.designation}</div>
                                        <div className="text-xs text-slate-500">
                                            {Number(l.quantite).toLocaleString('fr-MA')} × {formatMAD(l.prix_unitaire)}
                                            {Number(l.remise_percent) > 0 && ` − ${formatTva(l.remise_percent)}`}
                                            {' · '}
                                            {t('TVA')} {formatTva(l.tva_rate)}
                                        </div>
                                    </div>
                                    <div className="shrink-0 tabular-nums text-slate-900">{formatMAD(l.montant_ht)}</div>
                                </div>
                            ))}
                        </div>
                    </div>

                    <div className="mt-4 space-y-1 border-t border-slate-100 pt-4 text-sm">
                        <Ligne libelle={t('Total HT')} valeur={formatMAD(doc.total_ht)} />
                        <Ligne libelle={t('TVA')} valeur={formatMAD(doc.total_tva)} />
                        <div className="flex items-baseline justify-between gap-3 border-t border-slate-200 pt-1 font-semibold text-slate-900">
                            <span>{t('Total TTC')}</span>
                            <span className="tabular-nums">{formatMAD(doc.total_ttc)}</span>
                        </div>
                        {doc.reste_a_payer !== undefined && doc.statut !== 'brouillon' && (
                            <div className="flex items-baseline justify-between gap-3 pt-1">
                                <span className="text-slate-500">
                                    {doc.type === 'avoir' ? t('Reste à rembourser') : t('Reste à payer')}
                                </span>
                                <span
                                    className={`tabular-nums font-medium ${
                                        Number(doc.reste_a_payer) > 0 ? 'text-amber-700' : 'text-emerald-700'
                                    }`}
                                >
                                    {formatMAD(doc.reste_a_payer)}
                                </span>
                            </div>
                        )}
                    </div>

                    {doc.notes && (
                        <p className="mt-4 whitespace-pre-line border-t border-slate-100 pt-4 text-xs text-slate-500">
                            {doc.notes}
                        </p>
                    )}

                    <div className="mt-5 flex flex-wrap gap-2">
                        <Link
                            to={`/ventes/${doc.id}`}
                            className="rounded-md bg-emerald-600 px-3 py-1.5 text-sm font-medium text-white transition hover:bg-emerald-700"
                        >
                            {t('Ouvrir la fiche')}
                        </Link>
                        {doc.tiers && lienClient && (
                            <Link
                                to={`/tiers/${doc.tiers.id}`}
                                className="rounded-md border border-slate-300 px-3 py-1.5 text-sm text-slate-700 transition hover:bg-slate-50"
                            >
                                {t('Voir le client')}
                            </Link>
                        )}
                        {(doc.type === 'facture' || doc.type === 'devis') && doc.statut !== 'brouillon' && (
                            <BoutonWhatsApp
                                cible={{ type: doc.type, documentId: doc.id, code: doc.code }}
                                onOuvrir={() => setEnvoiPour(doc.id)}
                                // Au retour du panneau, le focus revient ici plutôt
                                // que sur <body> : le bouton est remonté à neuf.
                                autoFocus={retourDe === doc.id}
                            />
                        )}
                    </div>
                </>
            )}
        </>
    );

    const affiche =
        doc && envoiPour === doc.id ? (
            <PanneauWhatsApp
                cible={{ type: doc.type as 'facture' | 'devis', documentId: doc.id, code: doc.code }}
                integre
                titreId={titre}
                onFermer={() => {
                    setEnvoiPour(null);
                    setRetourDe(doc.id);
                }}
            />
        ) : (
            contenu
        );

    // Rien n'y porte `data-autofocus` : c'est une pièce qu'on lit, le focus va
    // au panneau et son titre (type et numéro) est lu.
    if (surcouche || !large) {
        return (
            <Surcouche onFermer={fermer} etiquettePar={titre}>
                {affiche}
            </Surcouche>
        );
    }

    // Au bureau, la colonne colle au haut de l'écran : plus haute que lui, son
    // bas (« Ouvrir WhatsApp », les derniers totaux) restait sous le bord tant
    // que la liste n'était pas défilée jusqu'au bout — et défiler la page ne le
    // découvrait pas, puisqu'elle la suit. Bornée à l'écran, elle défile seule.
    // `min-w-0` : élément de grille, un long libellé ne pousse pas la liste.
    return (
        <aside
            aria-labelledby={titre}
            className="sticky top-4 max-h-[calc(100vh-2rem)] min-w-0 self-start overflow-y-auto rounded-xl bg-white p-5 shadow-sm"
        >
            {affiche}
        </aside>
    );
}

function Ligne({ libelle, valeur }: { libelle: string; valeur?: string | null }) {
    if (!valeur) return null;

    return (
        <div className="flex items-baseline justify-between gap-3">
            <span className="shrink-0 text-slate-500">{libelle}</span>
            <span className="min-w-0 truncate text-end text-slate-900">{valeur}</span>
        </div>
    );
}
