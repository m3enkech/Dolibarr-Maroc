import { useCallback, useEffect, useRef, useState, type MouseEvent } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Link, useLocation, useNavigate, useParams } from 'react-router-dom';
import { api } from '@/lib/api';
import { etatEcheance } from '@/lib/echeance';
import { formatMAD } from '@/lib/format';
import { useLangue } from '@/lib/langue';
import { NOM_APPLICATION } from '@/lib/marque';
import { ACHAT_TYPE_LABELS, achatStatutLabel } from '@/pages/achats/common';
import { TYPE_LABELS, statutLabel } from '@/pages/ventes/common';
import type { DocumentAchat, DocumentVente } from '@/types';

/**
 * Page d'impression d'une pièce (/ventes/:id/impression, /achats/:id/impression),
 * hors de la coquille de l'application : une barre sombre (non imprimée), et
 * la feuille A4 au centre d'un fond gris.
 *
 * LA FEUILLE EST LE MODÈLE DU PDF, rendu en HTML par le serveur
 * (GET /api/v1/{module}/documents/:id/impression) : même habillage, même logo,
 * mêmes mentions. L'API est derrière un jeton Bearer qu'une <iframe src> ne
 * peut pas envoyer : le HTML est lu avec le jeton, puis posé dans une
 * <iframe srcdoc>.
 *
 * Sandbox au minimum nécessaire : `allow-same-origin` pour que cette page
 * mesure la hauteur de la feuille et appelle son impression, `allow-modals`
 * pour que la boîte d'impression puisse s'ouvrir — et PAS `allow-scripts` :
 * aucun script ne s'exécute dans le document (sa politique de sécurité, posée
 * par le serveur, n'autorise de surcroît ni script ni ressource distante).
 *
 * « Imprimer » imprime la fenêtre de l'<iframe> : seul le document part à
 * l'imprimante, avec ses propres règles @page (A4, bandeau légal répété sur
 * chaque page). Ctrl P / ⌘ P font de même plutôt que d'imprimer la page
 * entière (barre comprise, feuille réduite), y compris le focus dans la feuille.
 *
 * Sur un écran plus étroit que la feuille (téléphone), elle est mise à
 * l'échelle (transform) : la page ne défile jamais à l'horizontale, et la
 * feuille garde sa mise en page de papier.
 *
 * Langue : la barre suit la langue de l'utilisateur (et le sens de lecture) ;
 * le document reste en français, par décision (facturation).
 */

/** 210 mm à 96 px par pouce : la largeur CSS d'une feuille A4. */
const LARGEUR_A4 = (210 / 25.4) * 96;
/** 297 mm : la hauteur minimale de la feuille, avant que le contenu ne la mesure. */
const HAUTEUR_A4 = (297 / 25.4) * 96;

type Module = 'ventes' | 'achats';
type Ton = 'neutre' | 'ok' | 'alerte';

function etatVente(doc: DocumentVente): { libelle: string; vars?: Record<string, string>; ton: Ton } {
    if (doc.statut === 'brouillon') return { libelle: 'Brouillon', ton: 'neutre' };

    const reste = parseFloat(doc.reste_a_payer ?? doc.total_ttc);
    if (doc.type === 'facture' || doc.type === 'avoir') {
        const avoir = doc.type === 'avoir';
        if (doc.statut === 'paye' || !(reste > 0.004)) return { libelle: avoir ? 'Remboursé' : 'Soldée', ton: 'ok' };

        return {
            libelle: avoir ? 'Reste à rembourser {montant}' : 'Reste dû {montant}',
            vars: { montant: formatMAD(reste) },
            ton: 'alerte',
        };
    }

    if (doc.type === 'devis' && doc.statut === 'valide') {
        const delai = etatEcheance(doc.date_echeance);
        if (delai && delai.jours < 0) return { libelle: 'Expiré', ton: 'alerte' };
    }

    return { libelle: statutLabel(doc), ton: ['accepte', 'paye'].includes(doc.statut) ? 'ok' : 'neutre' };
}

function etatAchat(doc: DocumentAchat): { libelle: string; vars?: Record<string, string>; ton: Ton } {
    if (doc.statut === 'brouillon') return { libelle: 'Brouillon', ton: 'neutre' };

    if (doc.type === 'facture') {
        const reste = parseFloat(doc.reste_a_payer ?? doc.total_ttc);
        if (doc.statut === 'paye' || !(reste > 0.004)) return { libelle: 'Soldée', ton: 'ok' };

        return { libelle: 'Reste à payer {montant}', vars: { montant: formatMAD(reste) }, ton: 'alerte' };
    }

    return { libelle: achatStatutLabel(doc), ton: doc.statut === 'recue' ? 'ok' : 'neutre' };
}

const TONS: Record<Ton, string> = {
    neutre: 'bg-slate-700 text-slate-100',
    ok: 'bg-emerald-900 text-emerald-100',
    alerte: 'bg-red-950 text-red-100',
};

export default function PageImpression({ module }: { module: Module }) {
    const { id } = useParams();
    const { t, dir } = useLangue();
    const navigate = useNavigate();
    const location = useLocation();
    const fiche = `/${module}/${id}`;

    const piece = useQuery({
        queryKey: [module === 'ventes' ? 'vente-detail' : 'achat-detail', id, 'impression'],
        queryFn: async () => {
            const { data } = await api.get<{ data: DocumentVente | DocumentAchat }>(`/${module}/documents/${id}`);
            return data.data;
        },
    });

    const document_ = useQuery({
        queryKey: [module === 'ventes' ? 'vente-detail' : 'achat-detail', id, 'impression-html'],
        queryFn: async () => {
            const { data } = await api.get<string>(`/${module}/documents/${id}/impression`, {
                responseType: 'text',
                // Le document est en français, quelle que soit la langue de l'écran.
                headers: { Accept: 'text/html', 'Accept-Language': 'fr' },
            });
            return data;
        },
        // Toujours la version du moment : on imprime ce que dit la pièce maintenant.
        staleTime: 0,
        gcTime: 0,
    });

    const doc = piece.data;
    const libelleType = doc
        ? module === 'ventes'
            ? TYPE_LABELS[(doc as DocumentVente).type]
            : ACHAT_TYPE_LABELS[(doc as DocumentAchat).type]
        : null;
    const titre = doc && libelleType ? `${t(libelleType)} ${doc.code}` : t('Impression');
    const etat = doc ? (module === 'ventes' ? etatVente(doc as DocumentVente) : etatAchat(doc as DocumentAchat)) : null;

    useEffect(() => {
        const avant = document.title;
        document.title = doc ? `${titre} — ${t('Impression')} — ${NOM_APPLICATION}` : `${t('Impression')} — ${NOM_APPLICATION}`;

        return () => {
            document.title = avant;
        };
    }, [doc, titre, t]);

    /* --- La feuille : hauteur mesurée, échelle ajustée à la largeur. --- */
    const iframe = useRef<HTMLIFrameElement>(null);
    const zone = useRef<HTMLDivElement>(null);
    const [hauteur, setHauteur] = useState(HAUTEUR_A4);
    const [echelle, setEchelle] = useState(1);
    const [erreurImpression, setErreurImpression] = useState(false);

    useEffect(() => {
        const element = zone.current;
        if (!element) return;

        const observateur = new ResizeObserver(([entree]) => {
            const largeur = entree.contentRect.width;
            setEchelle(largeur > 0 ? Math.min(1, largeur / LARGEUR_A4) : 1);
        });
        observateur.observe(element);

        return () => observateur.disconnect();
    }, []);

    // À chaque chargement du document : sa hauteur, puis chaque fois qu'elle
    // change (polices arrivées après coup, logo décodé).
    const suivi = useRef<ResizeObserver | null>(null);
    // Écouteur de Ctrl P posé dans la fenêtre de l'<iframe> : retiré au
    // chargement suivant et au démontage.
    const ecouteFeuille = useRef<AbortController | null>(null);
    const toucheRef = useRef<(e: KeyboardEvent) => void>(() => {});
    useEffect(
        () => () => {
            suivi.current?.disconnect();
            ecouteFeuille.current?.abort();
        },
        [],
    );

    const auChargement = () => {
        const contenu = iframe.current?.contentDocument?.documentElement;
        if (!contenu) return;

        const mesurer = () => setHauteur(Math.max(HAUTEUR_A4, Math.ceil(contenu.scrollHeight)));
        mesurer();
        suivi.current?.disconnect();
        suivi.current = new ResizeObserver(mesurer);
        suivi.current.observe(contenu);

        // Un keydown né dans le document de l'<iframe> (clic sur la feuille,
        // ou focus laissé là par « Imprimer ») ne remonte PAS à cette fenêtre :
        // sans cet écouteur, Ctrl P imprimerait la page entière, feuille
        // réduite et sans ses @page (bandeau légal, pagination). Le rappel
        // appartient à cette page : il s'exécute malgré l'absence de
        // `allow-scripts`, `allow-same-origin` donnant l'accès.
        ecouteFeuille.current?.abort();
        const fenetre = iframe.current?.contentWindow;
        if (!fenetre) return;
        ecouteFeuille.current = new AbortController();
        fenetre.addEventListener('keydown', (e) => toucheRef.current(e), { signal: ecouteFeuille.current.signal });
    };

    const imprimer = useCallback(() => {
        const fenetre = iframe.current?.contentWindow;
        if (!fenetre) return;

        try {
            setErreurImpression(false);
            fenetre.focus();
            fenetre.print();
        } catch {
            setErreurImpression(true);
        }
    }, []);

    // Ctrl P / ⌘ P : le document, pas la page — que le focus soit dans cette
    // page ou dans la feuille (écouteur posé par auChargement). `code` en plus
    // de `key` : sur un clavier arabe, la touche P ne donne pas « p ».
    const pret = document_.isSuccess;
    useEffect(() => {
        if (!pret) return;

        const touche = (e: KeyboardEvent) => {
            if ((e.ctrlKey || e.metaKey) && !e.altKey && (e.key.toLowerCase() === 'p' || e.code === 'KeyP')) {
                e.preventDefault();
                imprimer();
            }
        };
        toucheRef.current = touche;
        window.addEventListener('keydown', touche);

        return () => {
            toucheRef.current = () => {};
            window.removeEventListener('keydown', touche);
        };
    }, [pret, imprimer]);

    // « Fermer » : arrivé ici depuis la fiche (navigation dans l'application),
    // on y retourne ; ouvert seul dans un onglet, on le ferme ; si le
    // navigateur refuse de fermer l'onglet, on va à la fiche.
    const fermer = (e: MouseEvent<HTMLAnchorElement>) => {
        if (e.ctrlKey || e.metaKey || e.shiftKey || e.button !== 0) return;
        e.preventDefault();

        if (location.key !== 'default') {
            navigate(-1);

            return;
        }

        window.close();
        window.setTimeout(() => navigate(fiche, { replace: true }), 150);
    };

    const erreur = piece.isError || document_.isError;
    const bouton =
        'inline-flex min-h-10 items-center gap-1.5 rounded-md px-3 py-2 text-sm font-semibold transition focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white';

    return (
        <div className="min-h-dvh bg-slate-300 print:bg-white">
            <header className="sticky top-0 z-10 bg-slate-900 text-slate-200 shadow print:hidden">
                <div className="mx-auto flex max-w-5xl flex-wrap items-center gap-x-3 gap-y-2 px-3 py-2 sm:px-4">
                    <Link to={fiche} onClick={fermer} className={`${bouton} bg-slate-700 text-white hover:bg-slate-600`}>
                        <span aria-hidden="true">{dir === 'rtl' ? '→' : '←'}</span> {t('Fermer')}
                    </Link>
                    <h1 className="min-w-0 flex-1 truncate text-sm font-semibold text-white sm:text-base">
                        <bdi>{titre}</bdi>
                    </h1>
                    {etat && (
                        <span className={`rounded-full px-2.5 py-1 text-xs font-semibold ${TONS[etat.ton]}`}>
                            {t(etat.libelle, etat.vars)}
                        </span>
                    )}
                    <button
                        type="button"
                        onClick={imprimer}
                        disabled={!pret}
                        className={`${bouton} bg-emerald-600 text-white hover:bg-emerald-500 disabled:cursor-wait disabled:opacity-60`}
                    >
                        <span aria-hidden="true">🖨</span> {t('Imprimer ou enregistrer en PDF')}
                    </button>
                </div>
            </header>

            <main className="px-2 py-4 sm:px-6 sm:py-6 print:p-0">
                {/* Toujours présentes, seul leur texte change : une région qui
                    naît avec son message n'est pas lue partout. */}
                <p role="status" className="sr-only">
                    {document_.isPending && !erreur ? t('Préparation du document…') : pret ? t('Document prêt à imprimer.') : ''}
                </p>
                <div role="alert" className="empty:hidden">
                    {(erreur || erreurImpression) && (
                        <div className="mx-auto mb-4 flex max-w-3xl flex-wrap items-center justify-between gap-2 rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">
                            <span>
                                {erreurImpression
                                    ? t('Ce navigateur a refusé d’ouvrir l’impression. Téléchargez le PDF depuis la fiche.')
                                    : t('Le document n’a pas pu être chargé. Vérifiez la connexion, puis réessayez.')}
                            </span>
                            {erreur && (
                                <button
                                    type="button"
                                    onClick={() => {
                                        piece.refetch();
                                        document_.refetch();
                                    }}
                                    className="rounded-md border border-red-200 bg-white px-3 py-1.5 font-medium text-red-700 hover:bg-red-50"
                                >
                                    {t('Réessayer')}
                                </button>
                            )}
                        </div>
                    )}
                </div>

                {/* La feuille est en français et se lit de gauche à droite,
                    même sous une interface arabe. */}
                <div ref={zone} dir="ltr" lang="fr">
                    {document_.isPending && !erreur && (
                        <div
                            aria-hidden="true"
                            className="mx-auto bg-white shadow-xl"
                            style={{ width: LARGEUR_A4 * echelle, height: HAUTEUR_A4 * echelle }}
                        />
                    )}
                    {document_.data !== undefined && (
                        <div
                            className="relative mx-auto bg-white shadow-xl print:shadow-none"
                            style={{ width: LARGEUR_A4 * echelle, height: hauteur * echelle }}
                        >
                            <iframe
                                ref={iframe}
                                title={t('Aperçu avant impression : {titre}', { titre })}
                                srcDoc={document_.data}
                                sandbox="allow-same-origin allow-modals"
                                onLoad={auChargement}
                                className="absolute top-0 left-0 block border-0 bg-white"
                                style={{
                                    width: LARGEUR_A4,
                                    height: hauteur,
                                    transform: echelle < 1 ? `scale(${echelle})` : undefined,
                                    transformOrigin: 'top left',
                                }}
                            />
                        </div>
                    )}
                </div>
            </main>
        </div>
    );
}
