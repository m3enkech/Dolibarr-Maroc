import { useId, useState, type FormEvent, type ReactNode } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Link, useNavigate, useParams } from 'react-router-dom';
import { api } from '@/lib/api';
import { formatMAD, formatTva } from '@/lib/format';
import { MODES_PAIEMENT, statutClasses, statutLabel, TYPE_LABELS, TYPE_LABELS_PLURAL } from '@/pages/ventes/common';
import { useFeatures } from '@/lib/features';
import { useAuth } from '@/lib/auth';
import { etatEcheance } from '@/lib/echeance';
import { BoutonWhatsApp, HistoriqueEnvoisWhatsApp, PanneauWhatsApp, domaineWhatsApp, type CibleWhatsApp } from '@/components/EnvoiWhatsApp';
import { ChampCompteReglement, LibelleCompteReglement, useCompteReglement } from '@/components/CompteReglement';
import { useConfirmer } from '@/components/Confirmation';
import Surcouche from '@/components/Surcouche';
import MenuDeroulant, { type ElementMenu } from '@/components/MenuDeroulant';
import MiniatureProduit from '@/components/MiniatureProduit';
import ApercuPdf, { versionPiece } from '@/components/ApercuPdf';
import OngletsFiche, { PanneauOnglet, useOngletUrl } from '@/components/OngletsFiche';
import { dateFr } from '@/pages/tresorerie/commun';
import { CHAMP, EntetePanneau, LIBELLE, useErreursFormulaire } from '@/lib/useErreursFormulaire';
import type { DocumentStatut, DocumentType, DocumentVente } from '@/types';

/*
 * Un INSTANT (validated_at, sérialisé en UTC) se lit dans le fuseau du poste :
 * couper la chaîne ISO gardait le jour UTC, et une pièce validée le 14/12 à
 * 00:30 à Casablanca s'affichait du 13/12. `dateFr` reste pour les DATES
 * calendaires ('2026-12-14'), qui n'ont pas de fuseau.
 */
const jourLocal = new Intl.DateTimeFormat('fr-MA', { day: '2-digit', month: '2-digit', year: 'numeric' });
const instantFr = (iso: string): string => {
    const d = new Date(iso);

    return Number.isNaN(d.getTime()) ? dateFr(iso.slice(0, 10)) : jourLocal.format(d);
};

/** Une pièce de la chaîne (devis › commande › BL › facture › avoir), servie par `?fiche=1`. */
interface PieceLiee {
    id: number;
    type: DocumentType;
    code: string;
    statut: DocumentStatut;
    date_document: string | null;
    total_ttc: string;
    /** Pièces en aval : 1 = tirée de celle-ci, 2 = tirée d'une pièce tirée d'elle… */
    niveau?: number;
}

/** Ce que la fiche reçoit en plus de la pièce (FicheVenteService). */
interface FicheVente {
    client: {
        id: number;
        code: string;
        name: string;
        ice: string | null;
        phone: string | null;
        email: string | null;
        address: string | null;
        city: string | null;
        postal_code: string | null;
        contact_name: string | null;
        /** Solde SIGNÉ au grand livre : négatif = c'est l'entreprise qui doit au client. */
        solde: string;
        factures_en_retard: number;
        montant_en_retard: string;
    } | null;
    entrepot: { id: number; name: string } | null;
    opportunite: { id: number; code: string | null; titre: string } | null;
    chaine: { amont: PieceLiee[]; aval: PieceLiee[] };
    tva: { taux: string; base: string; tva: string }[];
    brut_ht: string;
    remise_totale: string;
    montant_en_lettres: string;
}

const ONGLETS = ['detail', 'apercu'] as const;
type OngletFiche = (typeof ONGLETS)[number];

/** « 1 jour », « 3 jours ». */
const jours = (n: number) => `${n} jour${n > 1 ? 's' : ''}`;

/**
 * Validité d'un devis, échéance d'une facture : la date, et ce qu'il en reste
 * tant que la pièce attend (devis non accepté, facture non soldée). Le
 * dépassement se dit en MOTS (« expiré », « en retard de 4 jours »), pas
 * seulement en rouge.
 */
function delaiDe(doc: DocumentVente): { libelle: string; date: string; etat: string | null; alerte: boolean } | null {
    if (!doc.date_echeance) return null;

    const delai = etatEcheance(doc.date_echeance);
    const date = dateFr(doc.date_echeance);

    if (doc.type === 'devis') {
        const enAttente = ['brouillon', 'valide'].includes(doc.statut);
        if (!enAttente || !delai) return { libelle: 'Validité', date: `jusqu’au ${date}`, etat: null, alerte: false };
        if (delai.jours < 0) return { libelle: 'Validité', date: `jusqu’au ${date}`, etat: 'expiré', alerte: true };
        if (delai.jours === 0) return { libelle: 'Validité', date: `jusqu’au ${date}`, etat: 'expire aujourd’hui', alerte: true };

        return { libelle: 'Validité', date: `jusqu’au ${date}`, etat: `expire dans ${jours(delai.jours)}`, alerte: delai.jours <= 3 };
    }

    if (doc.type === 'facture' && doc.statut === 'valide' && delai) {
        if (delai.jours < 0) return { libelle: 'Échéance', date, etat: `en retard de ${jours(-delai.jours)}`, alerte: true };
        if (delai.jours === 0) return { libelle: 'Échéance', date, etat: 'due aujourd’hui', alerte: true };

        return { libelle: 'Échéance', date, etat: `dans ${jours(delai.jours)}`, alerte: false };
    }

    return { libelle: 'Échéance', date, etat: null, alerte: false };
}

/* ------------------------------------------------------------------------ */
/* Parcours de la pièce                                                     */
/* ------------------------------------------------------------------------ */

type EtatEtape = 'fait' | 'encours' | 'afaire' | 'saute';

interface Etape {
    libelle: string;
    etat: EtatEtape;
}

/**
 * Les étapes de la pièce, adaptées à son type, et celles qu'elle a atteintes —
 * déduites de son statut et des pièces tirées d'elle (une commande créée
 * depuis le devis le rend « Commandé », même sans « Accepter »).
 */
function parcoursDe(doc: DocumentVente, aval: PieceLiee[]): Etape[] {
    const aPiece = (type: DocumentType) => aval.some((p) => p.type === type && p.statut !== 'brouillon');
    const valide = doc.statut !== 'brouillon';
    /*
     * Le 3e élément dit si l'étape se DÉDUIT des suivantes : un devis facturé
     * a bien été validé et accepté, même sans clic « Accepter ». Commande et
     * livraison, elles, se constatent (pièce tirée, quantités livrées) : une
     * commande facturée sans BL n'a pas été livrée pour autant.
     */
    const etapes: [string, EtatEtape, boolean][] = [['Brouillon', 'fait', true]];
    const fait = (oui: boolean): EtatEtape => (oui ? 'fait' : 'afaire');
    const ajouter = (...liste: [string, EtatEtape, boolean?][]) =>
        liste.forEach(([libelle, etat, deduite = true]) => etapes.push([libelle, etat, deduite]));

    switch (doc.type) {
        case 'devis': {
            const suite = aPiece('commande') || aPiece('bon_livraison') || aPiece('facture');
            ajouter(['Validé', fait(valide)]);
            if (doc.statut === 'refuse') {
                ajouter(['Refusé', 'fait']);
                break;
            }
            ajouter(
                ['Accepté', fait(doc.statut === 'accepte' || suite)],
                ['Commandé', fait(aPiece('commande')), false],
                ['Livré', fait(aPiece('bon_livraison')), false],
                ['Facturé', fait(aPiece('facture'))],
            );
            break;
        }
        case 'commande':
            ajouter(
                ['Validée', fait(valide)],
                [
                    doc.livraison === 'partielle' ? 'Livrée en partie' : 'Livrée',
                    doc.livraison === 'complete' ? 'fait' : doc.livraison === 'partielle' ? 'encours' : 'afaire',
                    false,
                ],
                ['Facturée', fait(aPiece('facture'))],
            );
            break;
        case 'bon_livraison':
            ajouter(['Livré', fait(valide)], ['Facturé', fait(aPiece('facture'))]);
            break;
        case 'facture': {
            const paye = parseFloat(doc.montant_paye ?? '0') > 0.009;
            ajouter(
                ['Validée', fait(valide)],
                [
                    doc.statut !== 'paye' && paye ? 'Payée en partie' : 'Payée',
                    doc.statut === 'paye' ? 'fait' : paye ? 'encours' : 'afaire',
                ],
            );
            break;
        }
        case 'avoir':
            ajouter(['Validé', fait(valide)], ['Remboursé', fait(doc.statut === 'paye')]);
            break;
    }

    // Une étape franchie entraîne les précédentes qui s'en DÉDUISENT. Celles
    // qui se constatent et n'ont pas eu lieu (commande ou livraison) sont
    // SAUTÉES, pas cochées. Une étape EN COURS le reste : une commande
    // facturée sur un BL partiel n'est pas livrée pour autant.
    let franchie = false;
    for (let i = etapes.length - 1; i >= 0; i--) {
        if (franchie && etapes[i][1] === 'afaire') etapes[i][1] = etapes[i][2] ? 'fait' : 'saute';
        else if (etapes[i][1] !== 'afaire') franchie = true;
    }

    return etapes.map(([libelle, etat]) => ({ libelle, etat }));
}

/**
 * Le parcours, lisible sans les couleurs : une coche pour une étape franchie,
 * un demi-disque pour une étape en cours, un tiret pour une étape sautée (une
 * commande facturée sans livraison), un numéro pour une étape à venir, et
 * l'étape actuelle en gras, désignée par `aria-current="step"`.
 */
function Parcours({ etapes }: { etapes: Etape[] }) {
    const actuelle = etapes.reduce((dernier, e, i) => (e.etat === 'fait' || e.etat === 'encours' ? i : dernier), 0);

    return (
        <ol aria-label="Parcours de la pièce" className="flex flex-wrap items-center gap-x-1 gap-y-2 text-sm">
            {etapes.map((etape, i) => (
                <li
                    key={etape.libelle}
                    aria-current={i === actuelle ? 'step' : undefined}
                    className="flex items-center gap-1"
                >
                    {i > 0 && (
                        <span aria-hidden="true" className="px-1 text-slate-300 rtl:-scale-x-100">
                            ›
                        </span>
                    )}
                    <span
                        aria-hidden="true"
                        className={`inline-flex h-5 w-5 shrink-0 items-center justify-center rounded-full border text-[0.6875rem] font-semibold ${
                            etape.etat === 'fait'
                                ? 'border-emerald-600 bg-emerald-600 text-white'
                                : etape.etat === 'encours'
                                  ? 'border-amber-500 bg-amber-50 text-amber-700'
                                  : etape.etat === 'saute'
                                    ? 'border-dashed border-slate-300 bg-white text-slate-400'
                                    : 'border-slate-300 bg-white text-slate-400'
                        }`}
                    >
                        {etape.etat === 'fait' ? '✓' : etape.etat === 'encours' ? '◐' : etape.etat === 'saute' ? '–' : i + 1}
                    </span>
                    <span
                        className={`${i === actuelle ? 'font-semibold text-slate-900 underline decoration-2 underline-offset-4' : etape.etat === 'afaire' ? 'text-slate-400' : etape.etat === 'saute' ? 'text-slate-400 line-through' : 'text-slate-600'}`}
                    >
                        {etape.libelle}
                    </span>
                    <span className="sr-only">
                        {etape.etat === 'fait'
                            ? ' (franchie)'
                            : etape.etat === 'encours'
                              ? ' (en cours)'
                              : etape.etat === 'saute'
                                ? ' (sans objet)'
                                : ' (à venir)'}
                    </span>
                </li>
            ))}
        </ol>
    );
}

/* ------------------------------------------------------------------------ */
/* Fiche                                                                    */
/* ------------------------------------------------------------------------ */

export default function VenteDetail() {
    const { id } = useParams();
    const navigate = useNavigate();
    const { features } = useFeatures();
    const { can } = useAuth();
    const queryClient = useQueryClient();
    const confirmer = useConfirmer();
    const idBase = useId();
    const [onglet, setOnglet] = useOngletUrl<OngletFiche>(ONGLETS, 'detail');
    const [error, setError] = useState<string | null>(null);
    const [montant, setMontant] = useState('');
    const [mode, setMode] = useState('virement');
    const [reference, setReference] = useState('');

    // Clé distincte de celle du formulaire (['vente-detail', id]) : la
    // réponse n'a pas la même forme. Le préfixe commun garde les
    // invalidations existantes (['vente-detail']) valables pour les deux.
    const { data, isLoading } = useQuery({
        queryKey: ['vente-detail', id, 'fiche'],
        queryFn: async () => {
            const { data: reponse } = await api.get<{ data: DocumentVente; fiche: FicheVente }>(`/ventes/documents/${id}`, {
                params: { fiche: 1 },
            });
            return reponse;
        },
    });
    const doc = data?.data;
    const fiche = data?.fiche;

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

    // Les fenêtres de la pièce (plus bas) : tirer un effet, livrer une partie
    // de la commande, envoyer par WhatsApp. Chacune tient sa saisie et sa
    // requête, et repart de zéro à chaque ouverture.
    const [effetOuvert, setEffetOuvert] = useState(false);
    const [livraisonOpen, setLivraisonOpen] = useState(false);
    const [whatsapp, setWhatsapp] = useState<CibleWhatsApp | null>(null);

    // Une autre pièce à la même adresse (bouton Précédent du navigateur) : la
    // fenêtre ouverte pour la première ne se rouvre pas sur la seconde — un
    // effet tiré sur la mauvaise facture. Ajusté au rendu, pas dans un effet :
    // aucun rendu ne la montre sur la nouvelle pièce.
    const [piece, setPiece] = useState(id);
    if (piece !== id) {
        setPiece(id);
        setEffetOuvert(false);
        setLivraisonOpen(false);
        setWhatsapp(null);
    }

    const transformer = useMutation({
        mutationFn: (targetType: string) =>
            api.post(`/ventes/documents/${id}/transformer`, { type: targetType }),
        onSuccess: ({ data: reponse }) => {
            invalidate();
            navigate(`/ventes/${reponse.data.id}`);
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

    const telecharger = async (chemin: string, nom: string) => {
        try {
            const response = await api.get(chemin, { responseType: 'blob' });
            const url = URL.createObjectURL(response.data);
            const link = document.createElement('a');
            link.href = url;
            link.download = nom;
            link.click();
            URL.revokeObjectURL(url);
        } catch {
            setError('Le téléchargement a échoué. Vérifiez la connexion, puis réessayez.');
        }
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

    if (isLoading || !doc || !fiche) {
        return (
            <div role="status" className="py-12 text-center text-slate-400">
                Chargement…
            </div>
        );
    }

    const idMontant = `${idBase}-paiement-montant`;
    // « Encaisser » / « Rembourser » mènent au formulaire de règlement, plus
    // bas dans l'onglet Détail.
    const allerAuReglement = () => {
        setOnglet('detail');
        requestAnimationFrame(() => {
            const champ = document.getElementById(idMontant);
            champ?.scrollIntoView({ block: 'center' });
            champ?.focus();
        });
    };

    const demanderSuppression = async () => {
        const oui = await confirmer({
            titre: `Supprimer le brouillon ${doc.code} ?`,
            message: 'Le brouillon et ses lignes seront supprimés. Cette action est définitive.',
            action: 'Supprimer',
            danger: true,
            traduire: false,
        });
        if (oui) supprimer.mutate(doc.id);
    };

    /*
     * WhatsApp : seules la facture et le devis VALIDÉS partent chez le client
     * (un brouillon peut encore changer, le serveur le refuse). La relance ne
     * se propose que sur une facture due ET échue — l'échéance effective étant
     * la date de pièce quand aucune n'est saisie, comme côté serveur.
     */
    const partageable = ['facture', 'devis'].includes(doc.type) && doc.statut !== 'brouillon';
    const relancable =
        doc.type === 'facture' &&
        doc.statut === 'valide' &&
        parseFloat(doc.reste_a_payer ?? doc.total_ttc) > 0.009 &&
        etatEcheance(doc.date_echeance ?? doc.date_document)?.depassee === true;
    const peutWhatsApp = partageable && can(domaineWhatsApp(doc.type as 'facture' | 'devis'), 'write');
    const peutRelancer = relancable && features.relances && can(domaineWhatsApp('relance'), 'write');
    const confirmerPaiements = doc.type === 'facture' && can('ventes', 'write');
    // La colonne « Compte » n'apparaît qu'une fois un règlement passé sur un
    // compte CHOISI : avec une seule banque et une seule caisse, rien ne change.
    const avecCompte = doc.paiements?.some((p) => p.compte_tresorerie) ?? false;
    const resteDu = parseFloat(doc.reste_a_payer ?? doc.total_ttc);

    /*
     * UNE action principale, celle de l'étape où en est la pièce ; tout le
     * reste dans « Plus ». Une rangée de dix boutons de même poids ne disait
     * pas quoi faire ensuite, et débordait d'un téléphone.
     */
    let principale: { libelle: string; onClick: () => void; enCours?: boolean } | null = null;
    const suite: ElementMenu[] = [];
    const vers = (type: string) => () => transformer.mutate(type);
    /*
     * Les pièces déjà tirées de celle-ci, brouillons compris : la source reste
     * « valide » après une transformation (seul le devis passe à « accepté »),
     * son statut ne dit donc pas si l'étape suivante est faite. Sans ce
     * contrôle, « Créer la facture » restait le bouton principal d'un BL déjà
     * facturé, et un clic tirait une seconde facture.
     */
    const derniereTiree = (type: DocumentType, toutNiveau = false) =>
        fiche.chaine.aval.filter((p) => p.type === type && (toutNiveau || p.niveau === 1)).slice(-1)[0];
    const ouvrir = (piece: PieceLiee, article: string) => ({
        libelle: `Ouvrir ${article} ${piece.code}`,
        onClick: () => navigate(`/ventes/${piece.id}`),
    });
    const commandeTiree = derniereTiree('commande');
    const factureDirecte = derniereTiree('facture');
    const blDirect = derniereTiree('bon_livraison');
    const libelleFacture = (deja: boolean) => (deja ? 'Créer une autre facture' : 'Créer la facture');

    if (doc.statut === 'brouillon') {
        principale = { libelle: '✓ Valider', onClick: () => action.mutate({ path: 'valider' }), enCours: action.isPending };
        suite.push(
            { genre: 'lien', cle: 'modifier', libelle: 'Modifier', vers: `/ventes/${doc.id}/modifier` },
            { genre: 'action', cle: 'supprimer', libelle: 'Supprimer le brouillon', onChoisir: demanderSuppression, danger: true },
        );
    } else if (doc.type === 'devis' && ['valide', 'accepte'].includes(doc.statut) && commandeTiree) {
        // Déjà converti : l'étape suivante se joue sur la commande, pas ici —
        // « Convertir en commande » en doublerait une seconde.
        principale = ouvrir(commandeTiree, 'la commande');
        suite.push(
            { genre: 'action', cle: 'commande', libelle: 'Convertir en une autre commande', onChoisir: vers('commande') },
            { genre: 'action', cle: 'bl', libelle: 'Créer le bon de livraison', onChoisir: vers('bon_livraison') },
            { genre: 'action', cle: 'facture', libelle: libelleFacture(!!factureDirecte), onChoisir: vers('facture') },
        );
    } else if (doc.type === 'devis' && ['valide', 'accepte'].includes(doc.statut) && (factureDirecte || blDirect)) {
        // Devis transformé directement en BL ou en facture (sans commande) :
        // même règle, on ouvre la pièce tirée au lieu d'en proposer une autre.
        principale = factureDirecte ? ouvrir(factureDirecte, 'la facture') : ouvrir(blDirect!, 'le BL');
        suite.push(
            { genre: 'action', cle: 'commande', libelle: 'Convertir en commande', onChoisir: vers('commande') },
            {
                genre: 'action',
                cle: 'bl',
                libelle: blDirect ? 'Créer un autre bon de livraison' : 'Créer le bon de livraison',
                onChoisir: vers('bon_livraison'),
            },
            { genre: 'action', cle: 'facture', libelle: libelleFacture(!!factureDirecte), onChoisir: vers('facture') },
        );
    } else if (doc.type === 'devis' && doc.statut === 'valide') {
        principale = {
            libelle: 'Accepter',
            onClick: () => action.mutate({ path: 'statut', body: { statut: 'accepte' } }),
            enCours: action.isPending,
        };
        suite.push(
            { genre: 'action', cle: 'commande', libelle: 'Convertir en commande', onChoisir: vers('commande') },
            { genre: 'action', cle: 'bl', libelle: 'Créer le bon de livraison', onChoisir: vers('bon_livraison') },
            { genre: 'action', cle: 'facture', libelle: 'Créer la facture', onChoisir: vers('facture') },
            { genre: 'separateur', cle: 's-refus' },
            {
                genre: 'action',
                cle: 'refuser',
                libelle: 'Marquer refusé',
                onChoisir: () => action.mutate({ path: 'statut', body: { statut: 'refuse' } }),
                danger: true,
            },
        );
    } else if (doc.type === 'devis' && doc.statut === 'accepte') {
        principale = { libelle: 'Convertir en commande', onClick: vers('commande'), enCours: transformer.isPending };
        suite.push(
            { genre: 'action', cle: 'bl', libelle: 'Créer le bon de livraison', onChoisir: vers('bon_livraison') },
            { genre: 'action', cle: 'facture', libelle: 'Créer la facture', onChoisir: vers('facture') },
        );
    } else if (doc.type === 'commande' && doc.statut === 'valide') {
        // Facture déjà tirée : de la commande elle-même, ou (livraison
        // complète) d'un de ses BL.
        const factureTiree = doc.livraison === 'complete' ? derniereTiree('facture', true) : factureDirecte;
        if (factureTiree) {
            principale = ouvrir(factureTiree, 'la facture');
            if (doc.livraison !== 'complete') {
                suite.push(
                    { genre: 'action', cle: 'livrer', libelle: 'Livrer en totalité', onChoisir: vers('bon_livraison') },
                    { genre: 'action', cle: 'partiel', libelle: 'Livrer une partie…', onChoisir: () => setLivraisonOpen(true) },
                );
            }
            suite.push({ genre: 'action', cle: 'facture', libelle: libelleFacture(true), onChoisir: vers('facture') });
        } else if (doc.livraison !== 'complete') {
            principale = { libelle: 'Livrer en totalité', onClick: vers('bon_livraison'), enCours: transformer.isPending };
            suite.push({ genre: 'action', cle: 'partiel', libelle: 'Livrer une partie…', onChoisir: () => setLivraisonOpen(true) });
            suite.push({
                genre: 'action',
                cle: 'facture',
                libelle: libelleFacture(!!derniereTiree('facture', true)),
                onChoisir: vers('facture'),
            });
        } else {
            principale = { libelle: 'Créer la facture', onClick: vers('facture'), enCours: transformer.isPending };
        }
    } else if (doc.type === 'bon_livraison' && doc.statut === 'valide') {
        if (factureDirecte) {
            principale = ouvrir(factureDirecte, 'la facture');
            suite.push({ genre: 'action', cle: 'facture', libelle: libelleFacture(true), onChoisir: vers('facture') });
        } else {
            principale = { libelle: 'Créer la facture', onClick: vers('facture'), enCours: transformer.isPending };
        }
    } else if (doc.type === 'facture' && doc.statut === 'valide') {
        principale = { libelle: 'Encaisser un règlement', onClick: allerAuReglement };
    } else if (doc.type === 'avoir' && doc.statut === 'valide') {
        principale = { libelle: 'Rembourser', onClick: allerAuReglement };
    }

    if (doc.type === 'facture' && ['valide', 'paye'].includes(doc.statut)) {
        suite.push({ genre: 'separateur', cle: 's-facture' });
        suite.push({ genre: 'action', cle: 'avoir', libelle: '↩ Créer un avoir', onChoisir: vers('avoir') });
        if (features.effets && doc.statut === 'valide' && resteDu > 0) {
            suite.push({ genre: 'action', cle: 'effet', libelle: 'Tirer un effet (LCN)…', onChoisir: () => setEffetOuvert(true) });
        }
        suite.push({
            genre: 'action',
            cle: 'efacture',
            libelle: 'E-facture (XML UBL)',
            onChoisir: () => telecharger(`/ventes/documents/${doc.id}/efacture`, `${doc.code}-efacture.xml`),
        });
    }

    suite.push({ genre: 'separateur', cle: 's-envoi' });
    if (peutWhatsApp) {
        suite.push({
            genre: 'action',
            cle: 'whatsapp',
            libelle: 'Envoyer par WhatsApp…',
            onChoisir: () => setWhatsapp({ type: doc.type as 'facture' | 'devis', documentId: doc.id, code: doc.code }),
        });
    }
    if (peutRelancer) {
        suite.push({
            genre: 'action',
            cle: 'relance',
            libelle: 'Relancer par WhatsApp…',
            onChoisir: () => setWhatsapp({ type: 'relance', documentId: doc.id, code: doc.code }),
        });
    }
    suite.push(
        // Page d'impression du navigateur (hors de la coquille) : un lien, pour
        // que « ouvrir dans un onglet » et le clic du milieu restent possibles.
        { genre: 'lien', cle: 'imprimer', libelle: '🖨 Imprimer', vers: `/ventes/${doc.id}/impression` },
        { genre: 'action', cle: 'apercu', libelle: 'Aperçu PDF', onChoisir: () => setOnglet('apercu') },
        {
            genre: 'action',
            cle: 'pdf',
            libelle: '⬇ Télécharger le PDF',
            onChoisir: () => telecharger(`/ventes/documents/${doc.id}/pdf`, `${doc.code}.pdf`),
        },
    );

    const delai = delaiDe(doc);
    const etapes = parcoursDe(doc, fiche.chaine.aval);
    const estCommande = doc.type === 'commande';
    const remise = parseFloat(fiche.remise_totale) > 0.004;
    const regleLibelle = doc.type === 'avoir' ? 'Remboursé' : 'Réglé';
    const resteLibelle = doc.type === 'avoir' ? 'Reste à rembourser' : 'Reste dû';
    const montrerReglement = ['facture', 'avoir'].includes(doc.type) && doc.statut !== 'brouillon';

    const btn = 'rounded-md px-3 py-1.5 text-sm font-medium transition';
    const btnPrimary = `${btn} bg-emerald-600 text-white hover:bg-emerald-700 aria-disabled:cursor-wait aria-disabled:opacity-60`;
    const btnPlus = `${btn} border border-slate-300 bg-white text-slate-700 hover:bg-slate-50`;

    return (
        <div className="max-w-6xl space-y-4">
            <Link to={`/ventes?type=${doc.type}`} className="text-sm text-emerald-600 hover:underline">
                ← Retour aux {TYPE_LABELS_PLURAL[doc.type].toLowerCase()}
            </Link>

            {/* En-tête : qui, où en est la pièce, et ce qu'on fait ensuite. */}
            <header className="space-y-4 rounded-xl bg-white p-4 shadow-sm sm:p-5">
                {/* `flex-wrap` : quand les actions ne tiennent plus à côté du
                    titre, elles passent dessous au lieu de l'écraser. */}
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div className="min-w-0">
                        <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
                            <h1 className="text-xl font-semibold text-slate-900">
                                {TYPE_LABELS[doc.type]} <span className="whitespace-nowrap">{doc.code}</span>
                            </h1>
                            <span className={`rounded px-2 py-0.5 text-xs ${statutClasses(doc.statut)}`}>{statutLabel(doc)}</span>
                        </div>
                        {fiche.client && (
                            <p className="mt-1 text-sm text-slate-600">
                                <Link to={`/tiers/${fiche.client.id}`} dir="auto" className="font-medium text-emerald-700 hover:underline">
                                    {fiche.client.name}
                                </Link>
                            </p>
                        )}
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        {principale && (
                            <button
                                type="button"
                                onClick={() => !principale.enCours && principale.onClick()}
                                aria-disabled={principale.enCours || undefined}
                                className={btnPrimary}
                            >
                                {principale.libelle}
                            </button>
                        )}
                        <MenuDeroulant libelle="Plus ▾" etiquette="Plus d’actions" elements={suite} classeBouton={btnPlus} />
                    </div>
                </div>

                <Parcours etapes={etapes} />

                <dl className="grid grid-cols-2 gap-x-4 gap-y-3 border-t border-slate-100 pt-4 text-sm lg:grid-cols-4">
                    <Info terme="Date">{dateFr(doc.date_document)}</Info>
                    {delai && (
                        <Info terme={delai.libelle}>
                            {delai.date}
                            {delai.etat && (
                                <span className={`block text-xs ${delai.alerte ? 'font-medium text-red-700' : 'text-slate-500'}`}>
                                    {delai.alerte && <span aria-hidden="true">⚠ </span>}
                                    {delai.etat}
                                </span>
                            )}
                        </Info>
                    )}
                    <Info terme="Référence client">{doc.reference_client || '—'}</Info>
                    <Info terme="Dépôt">{fiche.entrepot?.name ?? '—'}</Info>
                    {doc.validated_at && <Info terme="Date de validation">{instantFr(doc.validated_at)}</Info>}
                </dl>
            </header>

            {/* Région toujours là, seul son texte change : une région qui naît
                avec son message n'est pas lue partout (VoiceOver). Vide,
                `empty:m-0` lui ôte l'écart de space-y. */}
            <div role="alert" className="empty:m-0">
                {error && <p className="rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">{error}</p>}
            </div>

            <OngletsFiche<OngletFiche>
                idBase={idBase}
                etiquette={`Vues de ${TYPE_LABELS[doc.type].toLowerCase()} ${doc.code}`}
                courant={onglet}
                onChoisir={setOnglet}
                onglets={[
                    { valeur: 'detail', libelle: 'Détail' },
                    { valeur: 'apercu', libelle: 'Aperçu PDF' },
                ]}
            />

            <PanneauOnglet idBase={idBase} valeur="detail" courant={onglet}>
                <div className="space-y-4">
                    <div className="grid gap-4 md:grid-cols-2">
                        <EncadreClient client={fiche.client} />
                        <DocumentsLies doc={doc} fiche={fiche} />
                    </div>

                    <section aria-labelledby={`${idBase}-lignes`} className="rounded-xl bg-white shadow-sm">
                        <h2 id={`${idBase}-lignes`} className="px-4 pt-4 font-medium text-slate-900">
                            Lignes <span className="text-sm font-normal text-slate-500">({doc.lignes?.length ?? 0})</span>
                        </h2>

                        {/* Téléphone : une carte par ligne, rien ne défile de côté. */}
                        <ul className="divide-y divide-slate-100 md:hidden">
                            {doc.lignes?.map((ligne) => (
                                <li key={ligne.id} className="flex gap-3 px-4 py-3">
                                    <MiniatureProduit url={ligne.produit?.image_mini_url} nom={ligne.designation} taille={40} decorative />
                                    <div className="min-w-0 flex-1 space-y-1 text-sm">
                                        <p dir="auto" className="break-words font-medium text-slate-900">
                                            {ligne.designation}
                                        </p>
                                        {ligne.produit && <p className="font-mono text-xs text-slate-500">{ligne.produit.code}</p>}
                                        <p className="text-slate-600 tabular-nums">
                                            {parseFloat(ligne.quantite)} × {formatMAD(ligne.prix_unitaire)}
                                            {parseFloat(ligne.remise_percent) > 0 && ` − ${parseFloat(ligne.remise_percent)} %`}
                                            {` · TVA ${formatTva(ligne.tva_rate)}`}
                                        </p>
                                        {estCommande && (
                                            <p className="text-xs text-slate-500 tabular-nums">
                                                Livré {parseFloat(ligne.quantite_livree ?? '0')} · Reste à livrer{' '}
                                                <span className="font-medium text-slate-700">{parseFloat(ligne.reste_a_livrer ?? '0')}</span>
                                            </p>
                                        )}
                                        <p className="text-end font-medium text-slate-900 tabular-nums">{formatMAD(ligne.montant_ht)} HT</p>
                                    </div>
                                </li>
                            ))}
                        </ul>

                        {/* Bureau : le tableau, dans une région qui défile si la
                            place manque (atteignable au clavier, nommée). */}
                        <div
                            role="region"
                            tabIndex={0}
                            aria-labelledby={`${idBase}-lignes`}
                            className="hidden overflow-x-auto md:block"
                        >
                            <table className="mt-3 w-full text-start text-sm">
                                <thead className="border-y border-slate-200 bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                                    <tr>
                                        <th scope="col" className="px-4 py-3 text-start">
                                            <span className="sr-only">Image</span>
                                        </th>
                                        <th scope="col" className="px-2 py-3 text-start">Réf.</th>
                                        <th scope="col" className="px-2 py-3 text-start">Désignation</th>
                                        <th scope="col" className="px-2 py-3 text-end">Qté</th>
                                        {estCommande && (
                                            <>
                                                <th scope="col" className="px-2 py-3 text-end">Livré</th>
                                                <th scope="col" className="px-2 py-3 text-end">Reste</th>
                                            </>
                                        )}
                                        <th scope="col" className="px-2 py-3 text-end">P.U. HT</th>
                                        <th scope="col" className="px-2 py-3 text-end">Remise</th>
                                        <th scope="col" className="px-2 py-3 text-end">TVA</th>
                                        <th scope="col" className="px-4 py-3 text-end">Total HT</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100">
                                    {doc.lignes?.map((ligne) => {
                                        const reste = parseFloat(ligne.reste_a_livrer ?? '0');

                                        return (
                                            <tr key={ligne.id}>
                                                <td className="w-12 px-4 py-2">
                                                    <MiniatureProduit url={ligne.produit?.image_mini_url} nom={ligne.designation} taille={32} decorative />
                                                </td>
                                                <td className="whitespace-nowrap px-2 py-2 font-mono text-xs text-slate-500">{ligne.produit?.code ?? '—'}</td>
                                                <td dir="auto" className="px-2 py-2 text-slate-900">{ligne.designation}</td>
                                                <td className="px-2 py-2 text-end tabular-nums text-slate-600">{parseFloat(ligne.quantite)}</td>
                                                {estCommande && (
                                                    <>
                                                        <td className="px-2 py-2 text-end tabular-nums text-slate-600">
                                                            {parseFloat(ligne.quantite_livree ?? '0')}
                                                        </td>
                                                        <td className={`px-2 py-2 text-end tabular-nums ${reste > 0 ? 'font-medium text-amber-700' : 'text-slate-400'}`}>
                                                            {reste}
                                                        </td>
                                                    </>
                                                )}
                                                <td className="whitespace-nowrap px-2 py-2 text-end tabular-nums text-slate-600">{formatMAD(ligne.prix_unitaire)}</td>
                                                <td className="px-2 py-2 text-end tabular-nums text-slate-600">
                                                    {parseFloat(ligne.remise_percent) > 0 ? `${parseFloat(ligne.remise_percent)} %` : '—'}
                                                </td>
                                                <td className="px-2 py-2 text-end tabular-nums text-slate-600">{formatTva(ligne.tva_rate)}</td>
                                                <td className="whitespace-nowrap px-4 py-2 text-end font-medium tabular-nums text-slate-900">
                                                    {formatMAD(ligne.montant_ht)}
                                                </td>
                                            </tr>
                                        );
                                    })}
                                </tbody>
                            </table>
                        </div>

                        <div className="flex flex-col items-end gap-3 border-t border-slate-200 px-4 py-4">
                            <dl className="w-full space-y-1 text-sm sm:w-96">
                                {remise && (
                                    <>
                                        <Total terme="Total brut HT">{formatMAD(fiche.brut_ht)}</Total>
                                        <Total terme="Remise">− {formatMAD(fiche.remise_totale)}</Total>
                                    </>
                                )}
                                <Total terme="Total HT">{formatMAD(doc.total_ht)}</Total>
                                {fiche.tva.map((ligne) => (
                                    <Total key={ligne.taux} terme={`TVA ${formatTva(ligne.taux)} sur ${formatMAD(ligne.base)}`}>
                                        {formatMAD(ligne.tva)}
                                    </Total>
                                ))}
                                <Total terme="Total TTC" fort>
                                    {formatMAD(doc.total_ttc)}
                                </Total>
                                {montrerReglement && (
                                    <>
                                        <Total terme={regleLibelle}>{formatMAD(doc.montant_paye ?? 0)}</Total>
                                        <Total terme={resteLibelle} fort={resteDu > 0.009}>
                                            {formatMAD(doc.reste_a_payer ?? doc.total_ttc)}
                                        </Total>
                                    </>
                                )}
                            </dl>
                            <p className="w-full text-sm text-slate-600 sm:w-96">
                                <span className="text-slate-500">Montant en lettres : </span>
                                <span className="italic">{fiche.montant_en_lettres}</span>
                            </p>
                        </div>
                    </section>

                    {montrerReglement && (
                        <section aria-labelledby={`${idBase}-reglements`} className="rounded-xl bg-white p-4 shadow-sm sm:p-5">
                            <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                                <h2 id={`${idBase}-reglements`} className="font-medium text-slate-900">
                                    {doc.type === 'avoir' ? 'Remboursements' : 'Paiements'}
                                </h2>
                                <div className="text-sm text-slate-600">
                                    {regleLibelle} : <span className="font-medium tabular-nums">{formatMAD(doc.montant_paye ?? 0)}</span>
                                    {' — '}
                                    {resteLibelle} :{' '}
                                    <span className="font-semibold tabular-nums text-slate-900">{formatMAD(doc.reste_a_payer ?? doc.total_ttc)}</span>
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
                                                    <td className="whitespace-nowrap py-2 pe-3 text-slate-600">{dateFr(paiement.date_paiement)}</td>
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
                                                    <td className="whitespace-nowrap py-2 text-end font-medium tabular-nums text-slate-900">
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
                                        <label htmlFor={idMontant} className="mb-1 block text-xs font-medium text-slate-600">
                                            Montant (MAD)
                                        </label>
                                        <input
                                            id={idMontant}
                                            type="number"
                                            inputMode="decimal"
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
                                        <label htmlFor={`${idBase}-paiement-reference`} className="mb-1 block text-xs font-medium text-slate-600">
                                            Référence
                                        </label>
                                        <input
                                            id={`${idBase}-paiement-reference`}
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
                        </section>
                    )}

                    {partageable && <HistoriqueEnvoisWhatsApp documentId={doc.id} traduire={false} />}

                    {doc.notes && (
                        <section className="rounded-xl bg-white p-4 shadow-sm sm:p-5">
                            <h2 className="mb-2 font-medium text-slate-900">Notes</h2>
                            <p className="whitespace-pre-wrap text-sm text-slate-600">{doc.notes}</p>
                        </section>
                    )}
                </div>
            </PanneauOnglet>

            <PanneauOnglet idBase={idBase} valeur="apercu" courant={onglet}>
                <div className="rounded-xl bg-white p-3 shadow-sm sm:p-4">
                    <ApercuPdf
                        chemin={`/ventes/documents/${doc.id}/pdf`}
                        nomFichier={`${doc.code}.pdf`}
                        titre={`Aperçu PDF ${TYPE_LABELS[doc.type].toLowerCase()} ${doc.code}`}
                        version={versionPiece(doc)}
                        actif={onglet === 'apercu'}
                    />
                </div>
            </PanneauOnglet>

            {effetOuvert && <TirerEffet doc={doc} onFermer={() => setEffetOuvert(false)} />}

            {livraisonOpen && <LivraisonPartielle doc={doc} onFermer={() => setLivraisonOpen(false)} />}

            {whatsapp && <PanneauWhatsApp cible={whatsapp} traduire={false} onFermer={() => setWhatsapp(null)} />}
        </div>
    );
}

/** Une information de l'en-tête : son nom, au-dessus de sa valeur. */
function Info({ terme, children }: { terme: string; children: ReactNode }) {
    return (
        <div className="min-w-0">
            <dt className="text-xs text-slate-500">{terme}</dt>
            <dd className="break-words text-slate-900">{children}</dd>
        </div>
    );
}

/** Une ligne du bloc des totaux. */
function Total({ terme, children, fort = false }: { terme: string; children: ReactNode; fort?: boolean }) {
    return (
        <div
            className={`flex justify-between gap-4 ${
                fort ? 'border-t border-slate-200 pt-1 text-base font-semibold text-slate-900' : 'text-slate-600'
            }`}
        >
            <dt>{terme}</dt>
            <dd className="whitespace-nowrap tabular-nums">{children}</dd>
        </div>
    );
}

/**
 * Le client de la pièce : de quoi l'appeler, lui écrire, le livrer — et ce
 * qu'il doit déjà (solde au grand livre, factures échues), avant d'accepter
 * une nouvelle commande ou de relancer.
 */
function EncadreClient({ client }: { client: FicheVente['client'] }) {
    const idTitre = useId();
    if (!client) return null;

    const solde = parseFloat(client.solde);
    const adresse = [client.address, [client.postal_code, client.city].filter(Boolean).join(' ')].filter(Boolean).join(', ');

    return (
        <section aria-labelledby={idTitre} className="rounded-xl bg-white p-4 shadow-sm sm:p-5">
            <h2 id={idTitre} className="mb-2 text-sm font-medium text-slate-500">
                Client
            </h2>
            <p className="font-medium">
                <Link to={`/tiers/${client.id}`} dir="auto" className="break-words text-emerald-700 hover:underline">
                    {client.name}
                </Link>{' '}
                <span className="font-mono text-xs text-slate-400">{client.code}</span>
            </p>
            <dl className="mt-3 grid grid-cols-[auto_1fr] gap-x-3 gap-y-1.5 text-sm">
                <dt className="text-slate-500">ICE</dt>
                <dd className="break-all text-slate-800">{client.ice || '—'}</dd>
                <dt className="text-slate-500">Téléphone</dt>
                <dd className="text-slate-800">
                    {client.phone ? (
                        <a href={`tel:${client.phone.replace(/\s+/g, '')}`} dir="ltr" className="text-emerald-700 hover:underline">
                            {client.phone}
                        </a>
                    ) : (
                        '—'
                    )}
                </dd>
                <dt className="text-slate-500">E-mail</dt>
                <dd className="min-w-0 break-all text-slate-800">
                    {client.email ? (
                        <a href={`mailto:${client.email}`} className="text-emerald-700 hover:underline">
                            {client.email}
                        </a>
                    ) : (
                        '—'
                    )}
                </dd>
                <dt className="text-slate-500">Adresse</dt>
                <dd dir="auto" className="break-words text-slate-800">
                    {adresse || '—'}
                </dd>
            </dl>

            <div className="mt-4 space-y-1 border-t border-slate-100 pt-3 text-sm">
                <p className="flex justify-between gap-3">
                    <span className="text-slate-500">{solde < -0.004 ? 'Crédit en faveur du client' : 'Montant dû (encours)'}</span>
                    <span className="font-semibold tabular-nums text-slate-900">{formatMAD(Math.abs(solde))}</span>
                </p>
                {client.factures_en_retard > 0 ? (
                    <p className="font-medium text-red-700">
                        <span aria-hidden="true">⚠ </span>
                        {client.factures_en_retard} facture{client.factures_en_retard > 1 ? 's' : ''} en retard ·{' '}
                        <span className="tabular-nums">{formatMAD(client.montant_en_retard)}</span>
                    </p>
                ) : (
                    <p className="text-slate-500">Aucune facture en retard.</p>
                )}
            </div>
        </section>
    );
}

/**
 * La chaîne de la pièce — d'où elle vient (devis › commande › BL), ce qui en
 * a été tiré (BL, facture, avoir) — et l'opportunité CRM d'origine.
 */
function DocumentsLies({ doc, fiche }: { doc: DocumentVente; fiche: FicheVente }) {
    const idTitre = useId();
    const { amont, aval } = fiche.chaine;
    const vide = amont.length === 0 && aval.length === 0;

    const ligne = (p: PieceLiee, retrait = 0) => (
        <li key={p.id} style={{ paddingInlineStart: `${retrait}rem` }} className="flex flex-wrap items-baseline justify-between gap-x-3 py-1.5">
            <span className="min-w-0">
                {retrait > 0 && (
                    <span aria-hidden="true" className="me-1 text-slate-300">
                        └
                    </span>
                )}
                <Link to={`/ventes/${p.id}`} className="font-medium text-emerald-700 hover:underline">
                    {TYPE_LABELS[p.type]} <span className="whitespace-nowrap">{p.code}</span>
                </Link>{' '}
                <span className="text-xs text-slate-500">
                    {statutLabel(p)} · {dateFr(p.date_document)}
                </span>
            </span>
            <span className="text-xs tabular-nums text-slate-600">{formatMAD(p.total_ttc)}</span>
        </li>
    );

    return (
        <section aria-labelledby={idTitre} className="rounded-xl bg-white p-4 shadow-sm sm:p-5">
            <h2 id={idTitre} className="mb-2 text-sm font-medium text-slate-500">
                Documents liés
            </h2>
            {vide ? (
                <p className="text-sm text-slate-500">Aucune pièce liée : cette pièce n’a été tirée d’aucune autre, et rien n’en a encore été tiré.</p>
            ) : (
                <ol className="divide-y divide-slate-100 text-sm">
                    {amont.map((p) => ligne(p))}
                    <li aria-current="page" className="flex flex-wrap items-baseline justify-between gap-x-3 py-1.5">
                        <span className="font-semibold text-slate-900">
                            {TYPE_LABELS[doc.type]} <span className="whitespace-nowrap">{doc.code}</span>{' '}
                            <span className="text-xs font-normal text-slate-500">(cette pièce)</span>
                        </span>
                        <span className="text-xs tabular-nums text-slate-600">{formatMAD(doc.total_ttc)}</span>
                    </li>
                    {aval.map((p) => ligne(p, Math.min(p.niveau ?? 1, 4) * 0.75))}
                </ol>
            )}
            {fiche.opportunite && (
                <p className="mt-3 border-t border-slate-100 pt-3 text-sm">
                    <span className="text-slate-500">Opportunité CRM : </span>
                    <Link to={`/crm/opportunites/${fiche.opportunite.id}`} className="font-medium text-emerald-700 hover:underline">
                        {[fiche.opportunite.code, fiche.opportunite.titre].filter(Boolean).join(' — ')}
                    </Link>
                </p>
            )}
        </section>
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
