import { useEffect, useId, useMemo, useRef, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Link } from 'react-router-dom';
import MiniatureProduit from '@/components/MiniatureProduit';
import SelecteurTiers, { prechargerTiers } from '@/components/SelecteurTiers';
import Surcouche, { dialogueOuvert } from '@/components/Surcouche';
import { api } from '@/lib/api';
import { useAuth } from '@/lib/auth';
import PosPaiement, { type PaiementSaisi } from '@/pages/pos/PosPaiement';
import { FermerCaisse, OuvrirCaisse, SessionFermee } from '@/pages/pos/PosSessionOverlays';
import PosTicket from '@/pages/pos/PosTicket';
import { chargerParPages } from '@/pages/pos/chargerParPages';
import { buildLocalDoc, enqueueSale, queueCount, syncQueue } from '@/pages/pos/offlineQueue';
import { construireGrille, prixApplicable, type TarifProduit } from '@/pages/pos/tarifs';
import { RemiseChips, calcLigne, calcTotaux, dh, remiseEffective, useGardeDouchette, type CartLine } from '@/pages/pos/ui';
import type { DocumentVente, Entrepot, PosRapport, PosSession, Produit, StockNiveau, Tiers } from '@/types';
import { useT } from '@/lib/langue';

/*
 * Annuaire client de la caisse (repli hors ligne du sélecteur) : 500 par page,
 * dix pages au plus. Au-delà de 5 000 clients, les derniers ne seraient plus
 * vendables HORS LIGNE sur leur compte — en ligne, la recherche les trouve tous.
 */
const ANNUAIRE_PAR_PAGE = 500;
const ANNUAIRE_PAGES_MAX = 10;

/*
 * Catalogue et niveaux de stock : 500 par page, jusqu'à quarante pages. La
 * borne est plus large que pour l'annuaire : ici il n'y a PAS de recherche
 * serveur derrière — un article hors de la liste ne se trouve ni à la saisie
 * ni à la douchette, en ligne comme hors ligne. Si elle est atteinte, la
 * caisse le dit (voir `catalogue.complet`).
 */
const CATALOGUE_PAR_PAGE = 500;
const CATALOGUE_PAGES_MAX = 40;

/*
 * Tuiles affichées dans la grille. Le catalogue entier (1 698 articles chez
 * Media Desk) y ferait des milliers de boutons, recalculés à chaque lettre
 * tapée : on en montre autant qu'avant (une page de 500), la recherche et la
 * douchette portent, elles, sur TOUT le catalogue.
 */
const GRILLE_MAX = 500;

interface SessionResponse {
    data: PosSession | null;
    rapport: PosRapport | null;
}

interface VenteResponse {
    data: DocumentVente;
    rendu: string | null;
    rapport: PosRapport;
}

const extraireErreur = (err: any): string => {
    const messages = err?.response?.data?.errors;
    if (messages) return (Object.values(messages).flat() as string[]).join(' ');
    // Erreur levée côté caisse (ex. crédit refusé hors ligne) : garder son texte.
    return err?.message ?? 'Action impossible.';
};

export default function PosPage() {
    const t = useT();
    const { user, tenant } = useAuth();
    const queryClient = useQueryClient();

    const [cart, setCart] = useState<CartLine[]>([]);
    const [client, setClient] = useState<{ id: number; name: string } | null>(null);
    const [remiseTicket, setRemiseTicket] = useState(0); // remise globale ticket (%)
    const [remiseEditKey, setRemiseEditKey] = useState<string | null>(null); // ligne en édition de remise
    const [remiseTicketOpen, setRemiseTicketOpen] = useState(false);
    const [search, setSearch] = useState('');
    const [now, setNow] = useState(new Date());
    const [payOpen, setPayOpen] = useState(false);
    const [closing, setClosing] = useState(false);
    const [success, setSuccess] = useState<{ doc: DocumentVente; rendu: string | null; donne: number | null; offline?: boolean } | null>(null);
    const [closed, setClosed] = useState<{ session: PosSession; rapport: PosRapport } | null>(null);
    const [venteError, setVenteError] = useState<string | null>(null);
    const [sessionError, setSessionError] = useState<string | null>(null);
    const [online, setOnline] = useState(typeof navigator === 'undefined' ? true : navigator.onLine);
    const [pending, setPending] = useState(queueCount());
    /** La zone de scan : le champ où la douchette et le clavier tapent. */
    const recherche = useRef<HTMLInputElement>(null);
    const idSucces = useId();
    const gardeDouchette = useGardeDouchette();

    /* Horloge temps réel. */
    useEffect(() => {
        const timer = setInterval(() => setNow(new Date()), 1000);
        return () => clearInterval(timer);
    }, []);

    /* État de connexion (pour la caisse hors-ligne). */
    useEffect(() => {
        const up = () => setOnline(true);
        const down = () => setOnline(false);
        window.addEventListener('online', up);
        window.addEventListener('offline', down);
        return () => {
            window.removeEventListener('online', up);
            window.removeEventListener('offline', down);
        };
    }, []);

    /*
     * Raccourci clavier : F9 = encaisser. Une fenêtre ouverte rend la page
     * inerte, mais les touches frappées DEDANS remontent jusqu'à `window` :
     * sans ce garde, F9 ouvrirait l'encaissement par-dessus la clôture de
     * caisse, qu'on peut demander panier plein. Échap n'est plus traité ici :
     * chaque fenêtre le reçoit elle-même (Surcouche) et décide.
     */
    useEffect(() => {
        const handler = (e: KeyboardEvent) => {
            if (e.key !== 'F9' || cart.length === 0) return;
            // Retenu même fenêtre ouverte, comme avant : F9 a un usage propre
            // dans certains navigateurs (lecteur immersif d'Edge).
            e.preventDefault();
            if (!dialogueOuvert()) setPayOpen(true);
        };
        window.addEventListener('keydown', handler);
        return () => window.removeEventListener('keydown', handler);
    }, [cart.length]);

    /* ------------------------------------------------------------------ */
    /* Données                                                             */
    /* ------------------------------------------------------------------ */

    const { data: sessionData } = useQuery({
        queryKey: ['pos-session'],
        queryFn: async () => {
            const { data } = await api.get<SessionResponse>('/pos/session');
            return data;
        },
    });
    const session = sessionData?.data ?? null;
    const rapport = sessionData?.rapport ?? null;

    /*
     * Catalogue COMPLET, cherché sur place (saisie, douchette, grille). Il
     * s'arrêtait à la première page de 500 : chez Media Desk, plus d'un
     * article sur deux n'était ni affiché ni trouvé au scan. Lu page à page
     * par adresses fixes (voir chargerParPages) pour que le service worker le
     * resserve hors ligne ; `offlineFirst` fait partir la lecture même quand
     * le navigateur se dit hors ligne, pour atteindre ce cache — en mode
     * `online`, elle restait en pause et la caisse rechargée n'avait rien.
     */
    const { data: catalogue } = useQuery({
        queryKey: ['pos-produits'],
        queryFn: async () => {
            const lecture = await chargerParPages<Produit>(
                '/produits',
                {},
                CATALOGUE_PAR_PAGE,
                CATALOGUE_PAGES_MAX,
                (p) => p.id,
            );
            return { produits: lecture.elements.filter((p) => p.is_active), complet: lecture.complet };
        },
        networkMode: 'offlineFirst',
        /*
         * Les images passent par des liens signés qui vivent 6 à 12 h. Une
         * caisse ouverte toute la journée relit donc son catalogue toutes les
         * trois heures, même en arrière-plan : sans cela, les miniatures pas
         * encore affichées (recherche, catégorie, bas de grille) tomberaient
         * sur le carré neutre en fin de service, jusqu'à un rechargement. Entre
         * deux relectures les adresses ne changent pas (échéance arrondie) :
         * le cache du navigateur sert, et la grille ne bouge pas.
         */
        refetchInterval: 3 * 60 * 60 * 1000,
        refetchIntervalInBackground: true,
    });
    const produits = catalogue?.produits;

    const { data: entrepots } = useQuery({
        queryKey: ['pos-entrepots'],
        queryFn: async () => (await api.get<{ data: Entrepot[] }>('/stock/entrepots')).data.data,
    });

    /*
     * Clients : la caisse d'un grossiste vend à des comptes identifiés. Ils se
     * CHERCHENT désormais (SelecteurTiers) au lieu d'être chargés d'avance : la
     * liste de 300 s'arrêtait en route, les suivants n'étaient pas vendables.
     *
     * Hors ligne, le service worker ne sert que des URL déjà vues. On précharge
     * donc la liste d'ouverture (les vingt premiers clients) pendant qu'il y a
     * du réseau, pour qu'elle reste consultable après une coupure. Le client
     * déjà choisi, lui, reste affiché sans requête (voir `tiersConnu`), et
     * « Client comptoir » ne dépend d'aucune.
     */
    useEffect(() => {
        prechargerTiers(queryClient, 'client');
    }, [queryClient]);

    /*
     * Annuaire client COMPLET, gardé toute la session : c'est le repli du
     * sélecteur quand le réseau tombe. L'ancienne liste de 300 le faisait sans
     * le dire — hors ligne, n'importe lequel des 300 premiers clients restait
     * vendable sur son compte (la vente part en file avec son tiers_id, le
     * serveur applique son tarif à la synchronisation). Sans cet annuaire, seuls
     * les vingt de la liste d'ouverture l'auraient été : les autres partaient
     * en « Client comptoir », au prix catalogue et hors compte.
     *
     * Par pages d'adresses FIXES (type, per_page, page) : le service worker les
     * met en cache une à une et les ressert après un rechargement hors ligne.
     * Une page manquante hors ligne n'annule pas les précédentes : un annuaire
     * partiel vaut mieux que pas d'annuaire. `offlineFirst` : la première
     * tentative part même si le navigateur se dit hors ligne, pour atteindre
     * ce cache.
     */
    const { data: annuaireClients } = useQuery({
        queryKey: ['pos-annuaire-clients'],
        queryFn: async () =>
            (
                await chargerParPages<Tiers>(
                    '/tiers',
                    { type: 'client' },
                    ANNUAIRE_PAR_PAGE,
                    ANNUAIRE_PAGES_MAX,
                    (x) => x.id,
                )
            ).elements,
        networkMode: 'offlineFirst',
        staleTime: 5 * 60_000,
    });

    /* Grille tarifaire applicable : dépend du client sélectionné. */
    const { data: grille } = useQuery({
        queryKey: ['pos-tarifs', client?.id ?? null],
        queryFn: async () => {
            const { data } = await api.get<{ data: TarifProduit[] }>('/tarifs/grille', {
                params: { tiers_id: client?.id },
            });
            return construireGrille(data.data);
        },
    });

    /* Encours du client : borne le crédit qu'on peut lui accorder. */
    const { data: encours } = useQuery({
        queryKey: ['pos-encours', client?.id ?? null],
        queryFn: async () =>
            (await api.get<{ data: { encours: string; plafond: string | null; disponible: string | null } }>(
                `/tiers/${client!.id}/encours`,
            )).data.data,
        enabled: client !== null,
    });

    const creditDisponible = encours?.disponible != null ? parseFloat(encours.disponible) : null;

    /* Changement de client : tout le panier repasse au tarif du nouveau compte. */
    useEffect(() => {
        setCart((lines) =>
            lines.map((line) =>
                line.prixManuel
                    ? line
                    : { ...line, prix: prixApplicable(grille, line.produit_id, line.quantite, line.prixCatalogue) },
            ),
        );
    }, [grille]);

    /*
     * Stock de chaque tuile. Même troncature que le catalogue, plus sournoise :
     * un article au-delà des 500 premiers affichait « 0 » en rouge, comme en
     * rupture. Lu en entier, page à page, pour la même raison hors ligne.
     *
     * Pas avant la session : sa clé en dépend (dépôt de la caisse). Partie
     * plus tôt, la lecture se faisait deux fois — tous dépôts, puis le bon —
     * et, rechargée hors ligne (session en pause), la caisse affichait le
     * stock CUMULÉ de tous les dépôts comme celui de son comptoir.
     */
    const { data: niveaux } = useQuery({
        queryKey: ['pos-niveaux', session?.entrepot_id ?? null],
        queryFn: async () => {
            const lecture = await chargerParPages<StockNiveau>(
                '/stock/niveaux',
                { entrepot_id: session?.entrepot_id ?? undefined },
                CATALOGUE_PAR_PAGE,
                CATALOGUE_PAGES_MAX,
                (n) => n.produit_id,
            );
            return {
                carte: new Map(lecture.elements.map((n) => [n.produit_id, parseFloat(n.quantite)])),
                complet: lecture.complet,
            };
        },
        enabled: sessionData !== undefined,
        networkMode: 'offlineFirst',
    });

    /**
     * Stock d'une tuile, ou `null` s'il est INCONNU : niveaux pas encore lus,
     * ou lus en partie et l'article dans une page manquante. Un inconnu
     * s'affiche « — », jamais « 0 » en rouge : il passerait pour une rupture.
     * Absent d'une lecture COMPLÈTE, l'article a été créé depuis : 0.
     */
    const stockDe = (produitId: number): number | null => {
        if (niveaux === undefined) return null;

        return niveaux.carte.get(produitId) ?? (niveaux.complet ? 0 : null);
    };

    /* ------------------------------------------------------------------ */
    /* Mutations                                                           */
    /* ------------------------------------------------------------------ */

    const invalidatePos = () => {
        queryClient.invalidateQueries({ queryKey: ['pos-session'] });
        queryClient.invalidateQueries({ queryKey: ['pos-niveaux'] });
    };

    /* Rejoue la file des ventes hors-ligne : au montage, au retour en ligne, et toutes les 15 s. */
    useEffect(() => {
        if (!online) return;
        let alive = true;
        const run = async () => {
            const n = await syncQueue();
            if (!alive) return;
            setPending(queueCount());
            if (n > 0) invalidatePos();
        };
        run();
        const id = setInterval(run, 15000);
        return () => {
            alive = false;
            clearInterval(id);
        };
    }, [online]); // eslint-disable-line react-hooks/exhaustive-deps

    /**
     * Vide le panier et remet tout à zéro. Le compte client est réinitialisé
     * volontairement : le ticket suivant ne doit jamais partir sur le compte du
     * client précédent.
     */
    const viderPanier = () => {
        setCart([]);
        setRemiseTicket(0);
        setRemiseEditKey(null);
        setRemiseTicketOpen(false);
        setClient(null);
    };

    const ouvrir = useMutation({
        mutationFn: (vars: { fond: number; entrepotId: number | null }) =>
            api.post('/pos/session/ouvrir', { fond_caisse: vars.fond, entrepot_id: vars.entrepotId }),
        onSuccess: () => {
            setSessionError(null);
            setClosed(null);
            invalidatePos();
        },
        onError: (err: any) => setSessionError(extraireErreur(err)),
    });

    const fermer = useMutation({
        mutationFn: (montantCompte: number) =>
            api.post<{ data: PosSession; rapport: PosRapport }>('/pos/session/fermer', {
                montant_compte: montantCompte,
            }),
        onSuccess: ({ data }) => {
            setSessionError(null);
            setClosing(false);
            setClosed({ session: data.data, rapport: data.rapport });
            viderPanier();
            invalidatePos();
        },
        onError: (err: any) => setSessionError(extraireErreur(err)),
    });

    const vendre = useMutation({
        mutationFn: async (payload: { paiements: PaiementSaisi[]; montantDonne: number | null; venteCredit: boolean }) => {
            const clientUuid = crypto.randomUUID();
            const body = {
                tiers_id: client?.id,
                lignes: cart.map((line) => ({
                    produit_id: line.produit_id,
                    designation: line.designation,
                    quantite: line.quantite,
                    // Prix envoyé UNIQUEMENT s'il a été forcé : sinon le serveur
                    // applique lui-même le tarif du client (source de vérité).
                    prix_unitaire: line.prixManuel ? line.prix : undefined,
                    remise_percent: remiseEffective(line, remiseTicket),
                    tva_rate: line.tva,
                })),
                paiements: payload.paiements,
                montant_donne: payload.montantDonne ?? undefined,
                client_uuid: clientUuid,
                vente_credit: payload.venteCredit,
            };

            try {
                const { data } = await api.post<VenteResponse>('/pos/ventes', body);
                return { ...data, donne: payload.montantDonne, offline: false };
            } catch (err: any) {
                // Une vente à crédit ne part JAMAIS en file : le plafond ne peut
                // être vérifié que par le serveur, et un rejet à la
                // synchronisation ferait disparaître la vente en silence.
                if (!err?.response && payload.venteCredit) {
                    throw new Error(
                        'Réseau indisponible : une vente à crédit ne peut pas être enregistrée hors ligne. '
                        + 'Encaissez le ticket en totalité, ou réessayez une fois la connexion revenue.',
                    );
                }

                // Pas de réponse serveur = coupure réseau → on encaisse hors-ligne :
                // la vente est mise en file et rejouée (idempotente) au retour du réseau.
                if (!err?.response) {
                    enqueueSale({ client_uuid: clientUuid, body, created_at: new Date().toISOString() });
                    const cash = payload.paiements
                        .filter((p) => p.mode === 'especes')
                        .reduce((s, p) => s + p.montant, 0);
                    const rendu =
                        payload.montantDonne !== null
                            ? Math.max(0, Math.round((payload.montantDonne - cash) * 100) / 100).toFixed(2)
                            : null;
                    return {
                        data: buildLocalDoc(cart, payload.paiements, remiseTicket, clientUuid, client),
                        rendu,
                        donne: payload.montantDonne,
                        offline: true,
                    };
                }
                throw err;
            }
        },
        onSuccess: (data) => {
            setVenteError(null);
            setPending(queueCount());
            setPayOpen(false);
            setSuccess({ doc: data.data, rendu: data.rendu, donne: data.donne, offline: data.offline });
            viderPanier();
            invalidatePos();
        },
        onError: (err: any) => setVenteError(extraireErreur(err)),
    });

    /* ------------------------------------------------------------------ */
    /* Panier                                                              */
    /* ------------------------------------------------------------------ */

    /** Réapplique le tarif du client à une ligne (sauf prix forcé à la main). */
    const applique = (line: CartLine): CartLine =>
        line.prixManuel
            ? line
            : { ...line, prix: prixApplicable(grille, line.produit_id, line.quantite, line.prixCatalogue) };

    const addProduit = (produit: Produit) => ajouterQuantite(produit, 1);

    /** Ajoute N unités d'un article (1 au toucher, le contenu d'un colis au scan). */
    const ajouterQuantite = (produit: Produit, quantite: number) => {
        setCart((lines) => {
            const existing = lines.find((line) => line.produit_id === produit.id);
            if (existing) {
                return lines.map((line) =>
                    line.produit_id === produit.id ? applique({ ...line, quantite: line.quantite + quantite }) : line,
                );
            }

            const catalogue = parseFloat(produit.sell_price);
            return [
                ...lines,
                applique({
                    key: `${produit.id}-${Date.now()}`,
                    produit_id: produit.id,
                    designation: produit.name,
                    prix: catalogue,
                    prixCatalogue: catalogue,
                    prixManuel: false,
                    tva: parseFloat(produit.tva_rate),
                    quantite,
                    remise: 0,
                    unit: produit.unit,
                }),
            ];
        });
    };

    const changerQuantite = (key: string, delta: number) => {
        setCart((lines) =>
            lines
                .map((line) =>
                    line.key === key
                        ? applique({ ...line, quantite: Math.round((line.quantite + delta) * 1000) / 1000 })
                        : line,
                )
                .filter((line) => line.quantite > 0),
        );
    };

    const changerRemise = (key: string, percent: number) => {
        setCart((lines) => lines.map((line) => (line.key === key ? { ...line, remise: percent } : line)));
        setRemiseEditKey(null);
    };

    const filtres = useMemo(() => {
        const q = search.trim().toLowerCase();
        if (!q) return produits ?? [];
        return (produits ?? []).filter(
            (p) =>
                p.name.toLowerCase().includes(q) ||
                p.code.toLowerCase().includes(q) ||
                (p.barcode ?? '').toLowerCase() === q,
        );
    }, [produits, search]);

    /**
     * Douchette : code-barres article exact, puis code-barres de COLIS (scanner
     * un carton ajoute son contenu), sinon résultat unique de la recherche.
     */
    const onSearchEnter = async () => {
        const q = search.trim().toLowerCase();
        if (!q) return;

        const exact = (produits ?? []).find((p) => (p.barcode ?? '').toLowerCase() === q);
        if (exact) {
            addProduit(exact);
            setSearch('');
            return;
        }

        // Code-barres de conditionnement (requête GET, donc servie par le cache
        // du service worker quand la caisse est hors ligne).
        try {
            const { data } = await api.get<{ data: { produit_id: number; quantite_base: number } | null }>(
                '/conditionnements/barcode',
                { params: { barcode: search.trim() } },
            );
            if (data.data) {
                const produit = (produits ?? []).find((p) => p.id === data.data!.produit_id);
                if (produit) {
                    ajouterQuantite(produit, data.data.quantite_base);
                    setSearch('');
                    return;
                }
            }
        } catch {
            // Hors ligne sans cache : on retombe sur la recherche classique.
        }

        if (filtres.length === 1) {
            addProduit(filtres[0]);
            setSearch('');
        }
    };

    // La grille montre les premières tuiles ; `filtres` reste entier pour la
    // douchette et l'Entrée (résultat unique), qui doivent tout voir.
    const tuiles = filtres.slice(0, GRILLE_MAX);

    const totaux = calcTotaux(cart, remiseTicket);

    /*
     * Les fenêtres de la caisse (des <dialog> modaux), calculées une fois : le
     * rendu les affiche, l'effet suivant surveille qu'il en reste une.
     */
    const ouvertureRequise = sessionData !== undefined && !session && !closed;
    const clotureDemandee = closing && session !== null && rapport !== null;
    const fenetreOuverte = ouvertureRequise || clotureDemandee || closed !== null || payOpen || success !== null;

    /*
     * La dernière fenêtre fermée, le focus revient à la zone de scan. Le
     * navigateur, lui, le rend à ce qui avait ouvert la fenêtre : le bouton
     * « Encaisser » — désactivé une fois le panier vidé, le focus tombait sur
     * <body> et la douchette tapait dans le vide — ou « Clôturer (Z) ». Effet
     * passif : il passe APRÈS la fermeture du <dialog>, faite dans l'effet de
     * mise en page de Surcouche. Au premier rendu, il tient lieu d'autoFocus.
     */
    useEffect(() => {
        if (!fenetreOuverte) recherche.current?.focus();
    }, [fenetreOuverte]);

    /* ------------------------------------------------------------------ */

    return (
        <div className="relative min-h-screen overflow-hidden bg-slate-950 text-white">
            {/* Styles : animations + impression ticket 80 mm */}
            <style>{`
                @keyframes pos-pop { from { opacity: 0; transform: scale(0.96) translateY(8px); } to { opacity: 1; transform: none; } }
                @keyframes pos-fade { from { opacity: 0; } to { opacity: 1; } }
                @keyframes pos-draw { to { stroke-dashoffset: 0; } }
                @media print {
                    body * { visibility: hidden; }
                    #pos-ticket, #pos-ticket * { visibility: visible; }
                    #pos-ticket { position: fixed; left: 0; top: 0; width: 72mm; }
                    /* Le ticket s'imprime depuis la fenêtre « Vente encaissée »,
                       un <dialog> : son voile sombre (::backdrop, que « body * »
                       n'atteint pas) noircirait le rouleau. Hors couche, cette
                       règle l'emporte sur les classes backdrop: de Tailwind. */
                    ::backdrop { background: none; backdrop-filter: none; }
                    @page { size: 80mm auto; margin: 0; }
                }
            `}</style>

            {/* Fond futuriste : halos + grille */}
            <div
                className="pointer-events-none absolute inset-0"
                style={{
                    background:
                        'radial-gradient(900px 500px at 85% -10%, rgba(16,185,129,0.12), transparent 60%), radial-gradient(700px 400px at -10% 110%, rgba(20,184,166,0.10), transparent 60%)',
                }}
            />
            <div
                className="pointer-events-none absolute inset-0 opacity-40"
                style={{
                    backgroundImage:
                        'linear-gradient(rgba(148,163,184,0.05) 1px, transparent 1px), linear-gradient(90deg, rgba(148,163,184,0.05) 1px, transparent 1px)',
                    backgroundSize: '42px 42px',
                }}
            />

            {/* ---------------------------------------------------------- */}
            {/* Barre supérieure                                            */}
            {/* ---------------------------------------------------------- */}
            <header className="relative z-10 flex flex-wrap items-center justify-between gap-3 border-b border-white/[0.06] bg-white/[0.02] px-3 py-3 backdrop-blur sm:px-5">
                <div className="flex items-center gap-3">
                    <span className="flex h-10 w-10 items-center justify-center rounded-xl bg-gradient-to-br from-emerald-400 to-teal-500 text-lg font-black text-slate-950 shadow-[0_0_24px_rgba(16,185,129,0.45)]">
                        ⌁
                    </span>
                    <div>
                        <div className="text-sm font-bold uppercase tracking-[0.35em] text-white">{t('Caisse')}</div>
                        <div className="text-xs text-slate-400">{tenant?.name}</div>
                    </div>
                </div>

                <div className="hidden items-center gap-3 md:flex">
                    {session && (
                        <div className="flex items-center gap-2 rounded-full border border-emerald-400/25 bg-emerald-400/10 px-4 py-1.5 text-xs">
                            <span className="h-2 w-2 animate-pulse rounded-full bg-emerald-400 shadow-[0_0_10px_rgba(52,211,153,0.9)]" />
                            <span className="font-semibold text-emerald-300">{session.code}</span>
                            <span className="text-slate-400">· {user?.name}</span>
                            {session.entrepot_nom && (
                                <span className="text-slate-400">· 🏬 {session.entrepot_nom}</span>
                            )}
                            {rapport && (
                                <span className="text-slate-400">
                                    · {rapport.tickets} ticket{rapport.tickets > 1 ? 's' : ''} ·{' '}
                                    <span className="font-semibold text-white">{dh(rapport.total_ttc)} DH</span>
                                </span>
                            )}
                        </div>
                    )}
                    <div className="text-right">
                        <div className="font-mono text-xl font-bold tabular-nums tracking-widest text-emerald-300">
                            {now.toLocaleTimeString('fr-FR')}
                        </div>
                        <div className="text-[10px] uppercase tracking-widest text-slate-500">
                            {now.toLocaleDateString('fr-FR', { weekday: 'long', day: 'numeric', month: 'long' })}
                        </div>
                    </div>
                </div>

                <div className="flex items-center gap-2">
                    {!online && (
                        <span className="flex items-center gap-1.5 rounded-full border border-amber-400/30 bg-amber-400/10 px-3 py-1.5 text-xs font-semibold text-amber-300">
                            <span className="h-2 w-2 rounded-full bg-amber-400" />
                            {t('Hors ligne')}
                        </span>
                    )}
                    {pending > 0 && (
                        <span
                            className="flex items-center gap-1.5 rounded-full border border-sky-400/30 bg-sky-400/10 px-3 py-1.5 text-xs font-semibold text-sky-300"
                            title={t('Ventes enregistrées hors-ligne, en attente de synchronisation')}
                        >
                            ⟳ {pending} en attente
                        </span>
                    )}
                    {session && (
                        <button
                            onClick={() => setClosing(true)}
                            className="rounded-xl border border-white/10 px-4 py-2 text-sm text-slate-300 transition hover:border-amber-400/40 hover:text-amber-300"
                        >
                            Clôturer (Z)
                        </button>
                    )}
                    <Link
                        to="/dashboard"
                        className="rounded-xl border border-white/10 px-4 py-2 text-sm text-slate-300 transition hover:bg-white/[0.06]"
                    >
                        {t('← Quitter')}
                    </Link>
                </div>
            </header>

            {/* ---------------------------------------------------------- */}
            {/* Corps : produits + panier                                   */}
            {/* ---------------------------------------------------------- */}
            {/*
             * Deux panneaux côte à côte à partir de la tablette. En dessous ils
             * s'empilent : le ticket fait 360 px et refuse de rétrécir
             * (`shrink-0`), ce qui écrasait la grille des produits à ZÉRO — la
             * caisse n'affichait plus un seul article sur un téléphone.
             */}
            <main className="relative z-10 flex h-[calc(100vh-65px)] flex-col gap-3 p-3 lg:flex-row lg:gap-4 lg:p-4">
                {/* Produits */}
                <section className="flex min-h-0 min-w-0 flex-1 flex-col">
                    <input
                        ref={recherche}
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                        onKeyDown={(e) => e.key === 'Enter' && onSearchEnter()}
                        placeholder={t('🔍  Rechercher un produit ou scanner un code-barres…')}
                        className="h-14 w-full rounded-2xl border border-white/10 bg-white/[0.04] px-5 text-base text-white placeholder-slate-500 outline-none backdrop-blur transition focus:border-emerald-400/50 focus:shadow-[0_0_30px_rgba(16,185,129,0.15)]"
                    />

                    {/* Catalogue ou stock lus en partie (page manquante hors
                        ligne, borne atteinte, catalogue modifié pendant la
                        lecture) : le dire, sans quoi un article absent
                        passerait pour inexistant, un stock inconnu pour nul. */}
                    {((catalogue && !catalogue.complet) || (niveaux && !niveaux.complet)) && (
                        <div className="mt-3 space-y-1 rounded-xl border border-amber-400/30 bg-amber-400/10 px-4 py-2 text-xs text-amber-300">
                            {catalogue && !catalogue.complet && (
                                <p>
                                    {t('Catalogue incomplet sur ce poste ({n} articles chargés) : certains articles ne seront pas trouvés.', {
                                        n: produits?.length ?? 0,
                                    })}
                                </p>
                            )}
                            {niveaux && !niveaux.complet && (
                                <p>{t("Stock incomplet sur ce poste : « — » signale un article dont le stock n'a pas pu être lu.")}</p>
                            )}
                        </div>
                    )}

                    <div className="mt-4 grid flex-1 auto-rows-min grid-cols-2 gap-3 overflow-y-auto pb-4 sm:grid-cols-3 xl:grid-cols-4">
                        {tuiles.map((produit) => {
                            const stock = produit.type === 'product' ? stockDe(produit.id) : null;
                            return (
                                <button
                                    key={produit.id}
                                    onClick={() => addProduit(produit)}
                                    className="group flex h-36 flex-col justify-between rounded-2xl border border-white/[0.08] bg-white/[0.04] p-4 text-left backdrop-blur transition active:scale-95 hover:border-emerald-400/40 hover:bg-white/[0.07] hover:shadow-[0_0_30px_rgba(16,185,129,0.12)]"
                                    style={{ animation: 'pos-fade 0.3s ease-out' }}
                                >
                                    {/* La miniature aide à trouver l'article d'un coup d'œil ; le
                                        nom, écrit à côté, nomme déjà le bouton. */}
                                    <div className="flex min-w-0 items-start gap-2">
                                        <MiniatureProduit url={produit.image_mini_url} nom={produit.name} taille={44} decorative sombre />
                                        <div className="min-w-0">
                                            <div className="line-clamp-2 text-sm font-semibold text-white">
                                                {produit.name}
                                            </div>
                                            <div className="mt-0.5 font-mono text-[10px] text-slate-500">{produit.code}</div>
                                        </div>
                                    </div>
                                    <div className="flex items-end justify-between">
                                        <div>
                                            <span className="text-lg font-bold tabular-nums text-emerald-300">
                                                {dh(produit.sell_price_ttc)}
                                            </span>
                                            <span className="ml-1 text-[10px] text-slate-500">{t('DH TTC')}</span>
                                        </div>
                                        {produit.type === 'product' ? (
                                            stock === null ? (
                                                <span
                                                    className="rounded-full bg-white/[0.06] px-2 py-0.5 text-[10px] font-semibold text-slate-400"
                                                    title={t('Stock inconnu sur ce poste')}
                                                >
                                                    —
                                                </span>
                                            ) : (
                                                <span
                                                    className={`rounded-full px-2 py-0.5 text-[10px] font-semibold ${
                                                        stock > 0
                                                            ? 'bg-emerald-400/10 text-emerald-300'
                                                            : 'bg-red-400/10 text-red-300'
                                                    }`}
                                                >
                                                    {stock}
                                                </span>
                                            )
                                        ) : produit.type === 'kit' ? (
                                            <span className="rounded-full bg-indigo-400/10 px-2 py-0.5 text-[10px] font-semibold text-indigo-300">
                                                {t('kit')}
                                            </span>
                                        ) : (
                                            <span className="rounded-full bg-sky-400/10 px-2 py-0.5 text-[10px] font-semibold text-sky-300">
                                                {t('service')}
                                            </span>
                                        )}
                                    </div>
                                </button>
                            );
                        })}
                        {filtres.length === 0 && (
                            <div className="col-span-full py-16 text-center text-slate-500">
                                {t('Aucun produit. Ajoutez vos produits dans le Catalogue.')}
                            </div>
                        )}
                        {filtres.length > tuiles.length && (
                            <p className="col-span-full py-4 text-center text-xs text-slate-500">
                                {t('{affiches} articles affichés sur {total} : tapez un nom, une référence ou scannez un code-barres pour trouver les autres.', {
                                    affiches: tuiles.length,
                                    total: filtres.length,
                                })}
                            </p>
                        )}
                    </div>
                </section>

                {/* Panier */}
                {/* Empilé, le ticket est plafonné pour laisser voir les produits ;
                    son total et le bouton d'encaissement restent au bas du
                    panneau, seule la liste des lignes défile. */}
                <aside className="flex max-h-[45vh] w-full shrink-0 flex-col rounded-3xl border border-white/[0.08] bg-white/[0.03] backdrop-blur-xl lg:max-h-none lg:w-[360px]">
                    <div className="flex items-center justify-between gap-2 border-b border-white/[0.06] px-5 py-4">
                        {/* Compte client : applique automatiquement son tarif.
                            Vide = client comptoir, au prix catalogue. */}
                        <SelecteurTiers
                            type="client"
                            sombre
                            className="flex-1 sm:max-w-[16rem]"
                            value={client?.id ?? null}
                            onChange={(_, choisi) => setClient(choisi ? { id: choisi.id, name: choisi.name } : null)}
                            tiersConnu={client}
                            repliLocal={annuaireClients}
                            aucun={`${t('Client comptoir')} ${t('· prix catalogue')}`}
                            placeholder={`👤 ${t('Client comptoir')}`}
                            title={t('Vendre à un compte client (applique son tarif)')}
                            aria-label={t('Compte client')}
                        />

                        {cart.length > 0 && (
                            <button
                                onClick={viderPanier}
                                className="shrink-0 text-xs text-slate-500 transition hover:text-red-400"
                            >
                                {t('Vider')}
                            </button>
                        )}
                    </div>

                    <div className="flex-1 space-y-2 overflow-y-auto p-4">
                        {cart.length === 0 && (
                            <div className="flex h-full flex-col items-center justify-center text-center text-slate-600">
                                <div className="text-4xl opacity-40">🛒</div>
                                <p className="mt-3 text-sm">
                                    {t('Touchez un produit')}
                                    <br />
                                    {t("pour l'ajouter au ticket")}
                                </p>
                            </div>
                        )}
                        {cart.map((line) => {
                            const calc = calcLigne(line, remiseTicket);
                            const remiseLigne = line.remise > 0;
                            const editing = remiseEditKey === line.key;
                            return (
                                <div
                                    key={line.key}
                                    className="rounded-2xl border border-white/[0.07] bg-white/[0.04] p-3"
                                    style={{ animation: 'pos-pop 0.2s ease-out' }}
                                >
                                    <div className="flex items-start justify-between gap-2">
                                        <span className="text-sm font-medium text-white">
                                            {line.designation}
                                            {line.prix !== line.prixCatalogue && (
                                                <span className="ml-1.5 align-middle text-[10px] font-semibold text-emerald-400">
                                                    tarif {dh(line.prix)}
                                                </span>
                                            )}
                                        </span>
                                        <button
                                            onClick={() => changerQuantite(line.key, -line.quantite)}
                                            className="text-slate-600 transition hover:text-red-400"
                                        >
                                            ✕
                                        </button>
                                    </div>
                                    <div className="mt-2 flex items-center justify-between">
                                        <div className="flex items-center gap-1">
                                            <button
                                                onClick={() => changerQuantite(line.key, -1)}
                                                className="h-8 w-8 rounded-lg border border-white/10 bg-white/[0.05] font-bold text-slate-300 transition active:scale-90 hover:bg-white/[0.1]"
                                            >
                                                −
                                            </button>
                                            <span className="w-10 text-center font-bold tabular-nums text-white">
                                                {line.quantite}
                                            </span>
                                            <button
                                                onClick={() => changerQuantite(line.key, 1)}
                                                className="h-8 w-8 rounded-lg border border-emerald-400/30 bg-emerald-400/10 font-bold text-emerald-300 transition active:scale-90 hover:bg-emerald-400/20"
                                            >
                                                +
                                            </button>
                                        </div>
                                        <div className="flex items-center gap-2">
                                            <button
                                                onClick={() => setRemiseEditKey(editing ? null : line.key)}
                                                className={`rounded-lg border px-2 py-1 text-xs font-semibold tabular-nums transition active:scale-95 ${
                                                    remiseLigne
                                                        ? 'border-amber-400/40 bg-amber-400/15 text-amber-200'
                                                        : 'border-white/10 bg-white/[0.05] text-slate-400 hover:text-slate-200'
                                                }`}
                                            >
                                                {remiseLigne ? `−${line.remise}%` : '% remise'}
                                            </button>
                                            <div className="text-right">
                                                {remiseLigne && (
                                                    <div className="text-[10px] tabular-nums text-slate-500 line-through">
                                                        {dh(Math.round(line.quantite * line.prix * (1 + line.tva / 100) * 100) / 100)}
                                                    </div>
                                                )}
                                                <span className="font-bold tabular-nums text-emerald-300">{dh(calc.ttc)} DH</span>
                                            </div>
                                        </div>
                                    </div>
                                    {editing && (
                                        <div className="mt-2 border-t border-white/[0.06] pt-2">
                                            <RemiseChips value={line.remise} onChange={(pct) => changerRemise(line.key, pct)} />
                                        </div>
                                    )}
                                </div>
                            );
                        })}
                    </div>

                    <div className="space-y-1 border-t border-white/[0.06] p-5 tabular-nums">
                        {/* Remise globale sur le ticket */}
                        <div className="mb-2">
                            <button
                                onClick={() => setRemiseTicketOpen((v) => !v)}
                                disabled={cart.length === 0}
                                className={`flex w-full items-center justify-between rounded-xl border px-3 py-2 text-xs font-semibold transition disabled:opacity-40 ${
                                    remiseTicket > 0
                                        ? 'border-amber-400/40 bg-amber-400/10 text-amber-200'
                                        : 'border-white/10 bg-white/[0.03] text-slate-400 hover:bg-white/[0.06]'
                                }`}
                            >
                                <span className="uppercase tracking-widest">{t('Remise ticket')}</span>
                                <span>{remiseTicket > 0 ? `−${remiseTicket}%` : '—'}</span>
                            </button>
                            {remiseTicketOpen && cart.length > 0 && (
                                <div className="mt-2">
                                    <RemiseChips
                                        value={remiseTicket}
                                        onChange={(pct) => {
                                            setRemiseTicket(pct);
                                            setRemiseTicketOpen(false);
                                        }}
                                    />
                                </div>
                            )}
                        </div>
                        <div className="flex justify-between text-xs text-slate-500">
                            <span>{t('Total HT')}</span>
                            <span>{dh(totaux.ht)} DH</span>
                        </div>
                        {totaux.remise > 0 && (
                            <div className="flex justify-between text-xs text-amber-300/80">
                                <span>{t('Remise accordée')}</span>
                                <span>−{dh(totaux.remise)} DH</span>
                            </div>
                        )}
                        <div className="flex justify-between text-xs text-slate-500">
                            <span>{t('TVA')}</span>
                            <span>{dh(totaux.tva)} DH</span>
                        </div>
                        <div className="flex items-baseline justify-between pt-1">
                            <span className="text-xs font-bold uppercase tracking-[0.3em] text-slate-400">{t('Total')}</span>
                            <span className="text-4xl font-black text-white">{dh(totaux.ttc)}</span>
                        </div>
                        <button
                            onClick={() => setPayOpen(true)}
                            disabled={cart.length === 0 || !session}
                            className="mt-3 h-16 w-full rounded-2xl bg-gradient-to-r from-emerald-500 to-teal-500 text-lg font-black uppercase tracking-[0.2em] text-slate-950 shadow-[0_0_40px_rgba(16,185,129,0.35)] transition active:scale-[0.98] hover:shadow-[0_0_60px_rgba(16,185,129,0.5)] disabled:opacity-25 disabled:shadow-none"
                        >
                            {t('Encaisser')} <span className="ml-1 text-xs font-semibold opacity-60">{t('F9')}</span>
                        </button>
                    </div>
                </aside>
            </main>

            {/* ---------------------------------------------------------- */}
            {/* Fenêtres (<dialog> modaux, rendus dans <body>)              */}
            {/* ---------------------------------------------------------- */}

            {ouvertureRequise && (
                <OuvrirCaisse
                    pending={ouvrir.isPending}
                    error={sessionError}
                    entrepots={entrepots ?? []}
                    onOuvrir={(fond, entrepotId) => ouvrir.mutate({ fond, entrepotId })}
                />
            )}

            {clotureDemandee && session && rapport && (
                <FermerCaisse
                    session={session}
                    rapport={rapport}
                    pending={fermer.isPending}
                    error={sessionError}
                    onFermer={(compte) => fermer.mutate(compte)}
                    onCancel={() => setClosing(false)}
                />
            )}

            {closed && (
                <SessionFermee
                    session={closed.session}
                    rapport={closed.rapport}
                    onNouvelleSession={() => setClosed(null)}
                />
            )}

            {payOpen && (
                <PosPaiement
                    total={totaux.ttc}
                    pending={vendre.isPending}
                    error={venteError}
                    client={client}
                    creditDisponible={creditDisponible}
                    // Hors ligne, le plafond ne peut pas être vérifié : une vente
                    // à crédit rejetée à la synchronisation serait perdue.
                    creditPossible={online}
                    onCancel={() => {
                        setPayOpen(false);
                        setVenteError(null);
                    }}
                    onSubmit={(paiements, montantDonne, venteCredit) =>
                        vendre.mutate({ paiements, montantDonne, venteCredit })
                    }
                />
            )}

            {/*
             * Vente encaissée. Rien ne la ferme seule : le rendu monnaie doit
             * rester sous les yeux jusqu'à ce qu'on l'ait rendu. « Nouvelle
             * vente » (focus initial), Échap ou le geste retour la ferment ; un
             * appui à côté de la carte, non. Un scan tapé pendant ce temps ne
             * passe ni derrière (page inerte) ni sur « Nouvelle vente » (garde
             * de la douchette).
             */}
            {success && (
                <Surcouche
                    forme="plein"
                    sombre
                    fermeture="echap"
                    onFermer={() => setSuccess(null)}
                    etiquettePar={`${idSucces}-titre`}
                    // Le code, l'avis hors ligne et le rendu monnaie, lus avec le titre.
                    decritPar={[
                        `${idSucces}-code`,
                        success.offline ? `${idSucces}-horsligne` : null,
                        success.rendu !== null && parseFloat(success.rendu) > 0 ? `${idSucces}-rendu` : null,
                    ]
                        .filter(Boolean)
                        .join(' ')}
                >
                    <div
                        className="w-full max-w-lg rounded-3xl border border-white/10 bg-slate-900/90 p-6 text-center shadow-2xl shadow-emerald-500/20"
                        style={{ animation: 'pos-pop 0.3s ease-out' }}
                        onKeyDownCapture={gardeDouchette}
                    >
                        <svg viewBox="0 0 52 52" className="mx-auto h-20 w-20">
                            <circle
                                cx="26"
                                cy="26"
                                r="24"
                                fill="none"
                                stroke="rgba(52,211,153,0.25)"
                                strokeWidth="2"
                            />
                            <path
                                d="M14 27l8 8 16-17"
                                fill="none"
                                stroke="#34d399"
                                strokeWidth="4"
                                strokeLinecap="round"
                                strokeLinejoin="round"
                                style={{
                                    strokeDasharray: 48,
                                    strokeDashoffset: 48,
                                    animation: 'pos-draw 0.5s ease-out 0.15s forwards',
                                    filter: 'drop-shadow(0 0 8px rgba(52,211,153,0.8))',
                                }}
                            />
                        </svg>
                        <h2 id={`${idSucces}-titre`} className="mt-3 text-2xl font-bold text-white">
                            {t('Vente encaissée')}
                        </h2>
                        <p id={`${idSucces}-code`} className="mt-1 font-mono text-sm text-slate-400">
                            {success.doc.code}
                        </p>
                        {success.offline && (
                            <p
                                id={`${idSucces}-horsligne`}
                                className="mx-auto mt-2 max-w-xs rounded-xl border border-amber-400/30 bg-amber-400/10 px-3 py-2 text-xs text-amber-300"
                            >
                                {t('Encaissée hors-ligne. Elle sera synchronisée et numérotée automatiquement au retour du réseau.')}
                            </p>
                        )}

                        {success.rendu !== null && parseFloat(success.rendu) > 0 && (
                            <div id={`${idSucces}-rendu`} className="mt-4 rounded-2xl border border-amber-400/30 bg-amber-400/10 px-6 py-4">
                                <div className="text-xs font-semibold uppercase tracking-[0.3em] text-amber-300">
                                    {t('Rendu monnaie')}
                                </div>
                                <div className="text-5xl font-black tabular-nums text-amber-300">
                                    {dh(success.rendu)} <span className="text-2xl">DH</span>
                                </div>
                            </div>
                        )}

                        <div className="mt-5 max-h-[38vh] overflow-y-auto rounded-2xl bg-white/95 py-2 shadow-inner">
                            <PosTicket
                                doc={success.doc}
                                tenant={tenant}
                                vendeur={user?.name ?? null}
                                rendu={success.rendu}
                                donne={success.donne}
                            />
                        </div>

                        <div className="mt-5 grid grid-cols-2 gap-3">
                            <button
                                type="button"
                                onClick={() => window.print()}
                                className="h-14 rounded-2xl border border-white/10 bg-white/[0.05] font-semibold text-white transition active:scale-[0.98] hover:bg-white/[0.1]"
                            >
                                {t('🖨 Imprimer')}
                            </button>
                            <button
                                type="button"
                                data-autofocus
                                onClick={() => setSuccess(null)}
                                className="h-14 rounded-2xl bg-gradient-to-r from-emerald-500 to-teal-500 font-bold uppercase tracking-widest text-slate-950 shadow-[0_0_30px_rgba(16,185,129,0.35)] transition active:scale-[0.98]"
                            >
                                {t('Nouvelle vente')}
                            </button>
                        </div>
                    </div>
                </Surcouche>
            )}
        </div>
    );
}
