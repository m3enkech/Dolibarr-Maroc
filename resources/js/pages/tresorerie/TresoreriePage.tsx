import { useEffect, useRef, useState } from 'react';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { Link, useSearchParams } from 'react-router-dom';
import { api } from '@/lib/api';
import { useAuth } from '@/lib/auth';
import { formatMAD } from '@/lib/format';
import ChargesRecurrentes from '@/pages/tresorerie/ChargesRecurrentes';
import { dateFr, EN_FRANCAIS, signe, TYPES_OPERATION, TYPES_TRESORERIE } from '@/pages/tresorerie/commun';
import DetailOperation from '@/pages/tresorerie/DetailOperation';
import FormulaireCompte from '@/pages/tresorerie/FormulaireCompte';
import FormulaireOperation from '@/pages/tresorerie/FormulaireOperation';
import FormulaireOuverture from '@/pages/tresorerie/FormulaireOuverture';
import FormulaireRemise from '@/pages/tresorerie/FormulaireRemise';
import FormulaireVirement from '@/pages/tresorerie/FormulaireVirement';
import GraphiqueSolde from '@/pages/tresorerie/GraphiqueSolde';
import JournalOperations, { type FiltresOperations } from '@/pages/tresorerie/JournalOperations';
import MouvementsCompte from '@/pages/tresorerie/MouvementsCompte';
import Previsionnel from '@/pages/tresorerie/Previsionnel';
import type {
    CompteTresorerie,
    LignePosition,
    OperationTresorerieDetail,
    PositionTresorerie,
    SerieTresorerie,
    TypeOperation,
} from '@/types';

/** « Dépense … enregistrée », « Virement … enregistré » : l'accord du message. */
const ENREGISTRE: Record<TypeOperation, string> = {
    depense: 'enregistrée',
    recette: 'enregistrée',
    virement: 'enregistré',
    remise: 'enregistrée',
    ouverture: 'enregistré',
};

/**
 * Les filtres du journal des opérations et leur paramètre d'URL, préfixé :
 * `du`, `au` et `page` sont déjà ceux des mouvements du compte choisi.
 */
const PARAMS_JOURNAL: Record<keyof FiltresOperations, string> = {
    compte: 'op_compte',
    type: 'op_type',
    statut: 'op_statut',
    du: 'op_du',
    au: 'op_au',
    q: 'op_q',
    page: 'op_page',
};

/** Les trois vues de la page ; la position est celle sans paramètre `vue`. */
const VUES = [
    ['position', 'Position'],
    ['previsionnel', 'Prévisionnel'],
    ['charges', 'Charges récurrentes'],
] as const;
type Vue = (typeof VUES)[number][0];

/**
 * Trésorerie : la position de chaque banque et caisse, son évolution, ses
 * mouvements ; le PRÉVISIONNEL sur 13 semaines ; les CHARGES RÉCURRENTES et
 * leurs échéances à payer. Trois vues d'une même page, choisies par l'URL
 * (`?vue=previsionnel`, `?vue=charges`) : des LIENS, pas des onglets ARIA — on
 * change d'adresse, un lien copié ou le tableau de bord y mènent directement
 * (guide « tabs » : pas de tablist pour une navigation).
 *
 * Écran resté en FRANÇAIS, comme la comptabilité dont il lit le grand livre
 * (décision de l'utilisateur : comptabilité, facturation et documents ne se
 * traduisent pas) ; seule l'entrée du menu suit la langue. Les classes restent
 * logiques (ms/me, text-start/end) : en arabe, la page se retourne avec le
 * reste de l'application.
 *
 * L'ÉTAT EST DANS L'URL — compte choisi, pas du graphique, page et période des
 * mouvements : un lien copié, un retour arrière ou un rechargement rouvrent
 * exactement le même relevé.
 *
 * DEUX LECTURES, UNE CARTE. La position (soldes, relevé, non pointées) et la
 * fiche (RIB, SWIFT, de quoi la modifier) viennent de deux routes : la carte
 * les réunit par l'identifiant de la fiche. Une fiche désactivée à solde nul
 * n'est plus dans la position ; elle reste listée à part, pour la réactiver.
 *
 * LES OPÉRATIONS (dépense, recette, virement, remise de chèques) se saisissent
 * d'ici, chacune dans son panneau, la carte choisie présélectionnée. Leur
 * journal suit les cartes. Le détail d'une opération s'ouvre par l'URL
 * (`?operation=12`) — depuis le journal, les mouvements d'un compte ou la
 * facture d'un chèque remis — et c'est dans ce détail qu'on l'annule.
 */
export default function TresoreriePage() {
    const { can } = useAuth();
    const gestion = can('compta', 'write');
    const [params, setParams] = useSearchParams();
    const [edition, setEdition] = useState<CompteTresorerie | 'nouveau' | null>(null);
    const [saisie, setSaisie] = useState<'depense' | 'recette' | 'virement' | 'remise' | null>(null);
    const [ouverture, setOuverture] = useState<{ compte: CompteTresorerie; nouveau: boolean } | null>(null);
    // « Annuler » d'une ligne du journal : le détail s'ouvre sur la confirmation.
    const [confirmerAnnulation, setConfirmerAnnulation] = useState<number | null>(null);
    // Ce qui vient d'être enregistré, dit (role="status") une fois le panneau refermé.
    const [avis, setAvis] = useState<{ texte: string; operationId: number } | null>(null);

    const compteId = Number(params.get('compte')) || null;
    const pas: 'jour' | 'mois' = params.get('pas') === 'mois' ? 'mois' : 'jour';
    const page = Math.max(1, Number(params.get('page')) || 1);
    const du = params.get('du') ?? '';
    const au = params.get('au') ?? '';
    const operationId = Number(params.get('operation')) || null;
    const vueDemandee = params.get('vue');
    const vue: Vue = vueDemandee === 'previsionnel' || vueDemandee === 'charges' ? vueDemandee : 'position';
    // La fiche d'une charge récurrente (vue des charges) ; les créances en
    // retard comptées dans le prévisionnel (vue du prévisionnel).
    const chargeId = Number(params.get('charge')) || null;
    const retards = params.get('retards') === 'inclure' ? 'inclure' : 'exclure';
    const statutJournal = params.get('op_statut');
    const filtresJournal: FiltresOperations = {
        compte: Number(params.get('op_compte')) || null,
        type: params.get('op_type') ?? '',
        statut: statutJournal === 'valide' || statutJournal === 'annulee' ? statutJournal : '',
        du: params.get('op_du') ?? '',
        au: params.get('op_au') ?? '',
        q: params.get('op_q') ?? '',
        page: Math.max(1, Number(params.get('op_page')) || 1),
    };

    /** Le lien qui change quelques paramètres et garde les autres ; `null` retire. */
    const avec = (changes: Record<string, string | number | null>, base: URLSearchParams = params) => {
        const suivants = new URLSearchParams(base);
        for (const [cle, valeur] of Object.entries(changes)) {
            if (valeur === null || valeur === '') suivants.delete(cle);
            else suivants.set(cle, String(valeur));
        }
        const chaine = suivants.toString();

        return chaine ? `?${chaine}` : '?';
    };
    // Pagination et période : remplacer l'entrée d'historique, pas en empiler
    // une par clic — « retour » ramène à la page précédente de l'application.
    // Partir de l'URL COURANTE, pas des paramètres du dernier rendu : deux
    // clics rapprochés (« 12 mois » puis « page 2 ») perdaient sinon le premier,
    // le second partant d'un rendu qui ne l'avait pas encore vu.
    const remplacer = (changes: Record<string, string | number | null>) =>
        setParams(new URLSearchParams(avec(changes, new URLSearchParams(window.location.search)).slice(1)), {
            replace: true,
        });

    /** Le lien qui ouvre le détail d'une opération, le reste de la page inchangé. */
    const lienOperation = (id: number) => avec({ operation: id });
    const fermerOperation = () => {
        setConfirmerAnnulation(null);
        remplacer({ operation: null });
    };

    /** La fiche d'une charge récurrente, dans la vue des charges (depuis le détail d'une case du prévisionnel aussi). */
    const lienCharge = (id: number) => avec({ vue: 'charges', charge: id, operation: null });

    /** Un filtre du journal changé : retour à sa page 1, sauf changement de page. */
    const filtrerJournal = (changes: Partial<Record<keyof FiltresOperations, string | number | null>>) => {
        const versUrl: Record<string, string | number | null> = 'page' in changes ? {} : { op_page: null };
        for (const [cle, valeur] of Object.entries(changes)) versUrl[PARAMS_JOURNAL[cle as keyof FiltresOperations]] = valeur ?? null;
        remplacer(versUrl);
    };

    /** Une opération enregistrée : le panneau se ferme, l'avis dit sa pièce et son écriture. */
    const enregistree = (op: OperationTresorerieDetail) => {
        setSaisie(null);
        setOuverture(null);
        setAvis({
            texte: `${TYPES_OPERATION[op.type]} ${op.code} ${ENREGISTRE[op.type]}${op.ecriture?.numero ? ` — écriture ${op.ecriture.numero}` : ''}.`,
            operationId: op.id,
        });
    };

    // « Créer › Nouvelle dépense » (barre du haut) arrive ici avec
    // `?nouvelle=depense` : le panneau de saisie s'ouvre, comme par le bouton
    // « Dépense ». Le paramètre est aussitôt retiré (remplacé, pas empilé) —
    // resté dans l'adresse, un rechargement ou un retour arrière rouvrirait
    // une saisie qu'on a peut-être déjà enregistrée ou abandonnée. Sans le
    // droit d'écrire, rien ne s'ouvre : la page reste en lecture.
    const nouvelle = params.get('nouvelle');
    useEffect(() => {
        if (nouvelle === null) return;
        if (nouvelle === 'depense' && gestion) {
            setAvis(null);
            setSaisie('depense');
        }
        remplacer({ nouvelle: null });
        // eslint-disable-next-line react-hooks/exhaustive-deps -- une fois par arrivée du paramètre
    }, [nouvelle]);

    const position = useQuery({
        queryKey: ['tresorerie', 'position'],
        queryFn: async () => (await api.get<{ data: PositionTresorerie }>('/tresorerie/position', EN_FRANCAIS)).data.data,
    });

    const fiches = useQuery({
        queryKey: ['tresorerie', 'comptes'],
        queryFn: async () => (await api.get<{ data: CompteTresorerie[] }>('/tresorerie/comptes', EN_FRANCAIS)).data.data,
    });

    const lignes = position.data?.comptes ?? [];
    const parId = new Map((fiches.data ?? []).map((f) => [f.id, f]));
    const fiche = compteId !== null ? (parId.get(compteId) ?? null) : null;
    const ligne = compteId !== null ? (lignes.find((l) => l.id === compteId) ?? null) : null;
    // Un compte de l'URL qui n'existe pas (supprimé, autre entreprise) : on
    // revient à la vue d'ensemble plutôt que d'afficher un graphique vide.
    const choisi = fiche ?? (ligne ? { id: ligne.id, libelle: ligne.libelle, type: ligne.type } : null);
    const desactivees = (fiches.data ?? []).filter((f) => !f.actif && !lignes.some((l) => l.id === f.id));

    const evolution = useQuery({
        queryKey: ['tresorerie', 'evolution', choisi?.id ?? 'tous', pas],
        queryFn: async () =>
            (
                await api.get<{ data: SerieTresorerie }>(
                    choisi ? `/tresorerie/comptes/${choisi.id}/evolution` : '/tresorerie/evolution',
                    { ...EN_FRANCAIS, params: { pas } },
                )
            ).data.data,
        // Attendre de savoir si le compte de l'URL existe : sinon une requête
        // part pour un identifiant qu'on va écarter.
        enabled: compteId === null || fiches.isSuccess,
        placeholderData: keepPreviousData,
    });

    // Choisir un compte change le graphique et ouvre ses mouvements, SOUS les
    // cartes : sur un téléphone, hors de l'écran. On y amène la vue — au
    // changement de compte seulement (pas au premier affichage d'un lien
    // partagé), et seulement si le graphique n'est pas déjà en vue : au
    // bureau, il l'est, et la page ne doit pas sauter sous la souris.
    const detail = useRef<HTMLElement>(null);
    const precedent = useRef(compteId);
    useEffect(() => {
        const section = detail.current;
        const horsDeVue = section !== null && section.getBoundingClientRect().top > window.innerHeight - 80;
        if (compteId !== null && compteId !== precedent.current && horsDeVue) {
            section.scrollIntoView({ block: 'start' });
        }
        precedent.current = compteId;
    }, [compteId]);

    const totaux = position.data?.totaux;
    const enRouge = (montant: string | undefined) => (montant !== undefined && parseFloat(montant) < 0 ? 'text-red-600' : 'text-slate-900');

    return (
        <div lang="fr" className="space-y-6">
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div className="min-w-0">
                    <h1 className="text-xl font-semibold text-slate-900">Trésorerie</h1>
                    <p className="mt-1 text-sm text-slate-500">
                        Banques et caisses
                        {position.data && ` — position au ${dateFr(position.data.au)}, lue au grand livre`}
                    </p>
                </div>
                {gestion && (
                    <div className="flex flex-wrap items-center gap-2">
                        {/* Les opérations : la carte choisie y est présélectionnée. */}
                        <div role="group" aria-label="Nouvelle opération" className="flex flex-wrap gap-2">
                            {(
                                [
                                    ['depense', 'Dépense'],
                                    ['recette', 'Recette'],
                                    ['virement', 'Virement'],
                                    ['remise', 'Remise de chèques'],
                                ] as const
                            ).map(([genre, texte]) => (
                                <button
                                    key={genre}
                                    type="button"
                                    onClick={() => {
                                        setAvis(null);
                                        setSaisie(genre);
                                    }}
                                    className="rounded-md bg-emerald-600 px-3 py-2 text-sm font-medium text-white transition hover:bg-emerald-700"
                                >
                                    {texte}
                                </button>
                            ))}
                        </div>
                        <button
                            type="button"
                            onClick={() => setEdition('nouveau')}
                            className="rounded-md border border-slate-300 bg-white px-3 py-2 text-sm font-medium text-slate-700 transition hover:bg-slate-50"
                        >
                            Ajouter un compte
                        </button>
                    </div>
                )}
            </div>

            {/* Les vues : des liens (l'adresse change), la vue en cours dite par
                aria-current et marquée d'un trait, pas seulement d'une couleur. */}
            <nav aria-label="Vues de la trésorerie" className="border-b border-slate-200">
                {/* Défile seul sur un écran étroit, sans élargir la page. */}
                <ul className="flex gap-1 overflow-x-auto">
                    {VUES.map(([cle, texte]) => (
                        <li key={cle} className="shrink-0">
                            <Link
                                to={avec({ vue: cle === 'position' ? null : cle, charge: null, operation: null })}
                                aria-current={vue === cle ? 'page' : undefined}
                                className={`block border-b-2 px-3 py-2 text-sm font-medium transition ${
                                    vue === cle
                                        ? 'border-emerald-600 text-emerald-700'
                                        : 'border-transparent text-slate-600 hover:border-slate-300 hover:text-slate-900'
                                }`}
                            >
                                {texte}
                            </Link>
                        </li>
                    ))}
                </ul>
            </nav>

            {/* Toujours présente ET affichée : une région d'état n'annonce que ce
                qui change en elle, pas ce qui apparaît avec elle. Vide, elle ne
                prend aucune place (pas de marge à elle). */}
            <div role="status" className="empty:mb-0">
                {avis && (
                    <p className="flex flex-wrap items-center gap-x-3 gap-y-1 rounded-md bg-emerald-50 px-4 py-2 text-sm text-emerald-800">
                        <span className="min-w-0">{avis.texte}</span>
                        <Link to={lienOperation(avis.operationId)} replace className="font-medium underline">
                            Voir le détail
                        </Link>
                        <button
                            type="button"
                            onClick={() => setAvis(null)}
                            aria-label="Masquer ce message"
                            className="ms-auto rounded px-1.5 text-lg leading-none text-emerald-700 hover:bg-emerald-100"
                        >
                            <span aria-hidden>×</span>
                        </button>
                    </p>
                )}
            </div>

            {vue === 'previsionnel' && (
                <Previsionnel
                    retards={retards}
                    onRetards={(choix) => remplacer({ retards: choix === 'inclure' ? choix : null })}
                    gestion={gestion}
                    lienOperation={lienOperation}
                    lienCharge={lienCharge}
                />
            )}

            {vue === 'charges' && (
                <ChargesRecurrentes
                    gestion={gestion}
                    chargeId={chargeId}
                    lienCharge={lienCharge}
                    fermerCharge={() => remplacer({ charge: null, operation: null })}
                    lienOperation={lienOperation}
                />
            )}

            {vue !== 'position' ? null : position.isError ? (
                <div className="flex flex-wrap items-center gap-3 rounded-md bg-red-50 px-4 py-3 text-sm text-red-700">
                    La position de trésorerie n'a pas pu être chargée.
                    <button type="button" onClick={() => position.refetch()} className="font-medium underline">
                        Réessayer
                    </button>
                </div>
            ) : !position.data ? (
                <PositionEnChargement />
            ) : (
                <>
                    {/* Les totaux. Un découvert se voit en rouge et se chiffre. */}
                    <section aria-labelledby="tresorerie-totaux" className="rounded-xl bg-white p-5 shadow-sm">
                        <h2 id="tresorerie-totaux" className="sr-only">
                            Totaux
                        </h2>
                        <dl className="grid gap-4 sm:grid-cols-3">
                            <div>
                                <dt className="text-sm text-slate-500">Banques</dt>
                                <dd className={`mt-1 text-xl font-semibold tabular-nums ${enRouge(totaux?.banques)}`}>
                                    {formatMAD(totaux?.banques ?? null)}
                                </dd>
                            </div>
                            <div>
                                <dt className="text-sm text-slate-500">Caisses</dt>
                                <dd className={`mt-1 text-xl font-semibold tabular-nums ${enRouge(totaux?.caisses)}`}>
                                    {formatMAD(totaux?.caisses ?? null)}
                                </dd>
                            </div>
                            <div className="sm:border-s sm:border-slate-100 sm:ps-4">
                                <dt className="text-sm font-medium text-slate-700">Trésorerie disponible</dt>
                                <dd className={`mt-1 text-2xl font-bold tabular-nums ${enRouge(totaux?.general)}`}>
                                    {formatMAD(totaux?.general ?? null)}
                                </dd>
                            </div>
                        </dl>

                        {totaux && totaux.decouverts > 0 && (
                            <p className="mt-4 rounded-md bg-red-50 px-3 py-2 text-sm font-medium text-red-700">
                                {totaux.decouverts === 1 ? '1 compte à découvert' : `${totaux.decouverts} comptes à découvert`} :{' '}
                                <span className="tabular-nums">{formatMAD(totaux.montant_decouverts)}</span>
                            </p>
                        )}

                        {/* Hors totaux : le transit des chèques (5111) et tout compte
                            de classe 5 sans fiche. Dits, pas additionnés. */}
                        {position.data.hors_comptes.length > 0 && (
                            <ul className="mt-4 space-y-1 border-t border-slate-100 pt-3 text-sm text-slate-600">
                                {position.data.hors_comptes.map((h) =>
                                    h.cheques ? (
                                        <TransitCheques key={h.compte.id} code={h.compte.code} solde={h.solde} {...h.cheques} />
                                    ) : (
                                        <li key={h.compte.id} className="flex flex-wrap items-baseline justify-between gap-x-3">
                                            <span>
                                                {h.compte.label} <span className="font-mono text-xs text-slate-400">({h.compte.code})</span>
                                                <span className="text-xs text-slate-400"> — hors totaux</span>
                                            </span>
                                            <span className="tabular-nums">{formatMAD(h.solde)}</span>
                                        </li>
                                    ),
                                )}
                                <li className="flex flex-wrap items-baseline justify-between gap-x-3 text-xs text-slate-400">
                                    <span>Total de la classe 5 (net de trésorerie du bilan)</span>
                                    <span className="tabular-nums">{formatMAD(position.data.total_classe_5)}</span>
                                </li>
                            </ul>
                        )}
                    </section>

                    {/* Une carte par banque et par caisse. */}
                    <section aria-labelledby="tresorerie-comptes">
                        <h2 id="tresorerie-comptes" className="mb-3 font-medium text-slate-900">
                            Comptes
                        </h2>
                        {lignes.length === 0 ? (
                            <p className="rounded-xl bg-white p-6 text-center text-sm text-slate-500 shadow-sm">
                                Aucune banque ni caisse pour le moment.
                                {gestion && ' Ajoutez-en une avec « Ajouter un compte ».'}
                            </p>
                        ) : (
                            <ul className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                                {lignes.map((l) => (
                                    <li key={l.id} className="min-w-0">
                                        <CarteCompte
                                            ligne={l}
                                            fiche={parId.get(l.id) ?? null}
                                            choisi={choisi?.id === l.id}
                                            lien={avec({ compte: choisi?.id === l.id ? null : l.id, page: null })}
                                            onModifier={gestion && parId.get(l.id) ? () => setEdition(parId.get(l.id)!) : null}
                                        />
                                    </li>
                                ))}
                            </ul>
                        )}

                        {desactivees.length > 0 && (
                            <div className="mt-4 rounded-xl bg-white px-5 py-3 text-sm shadow-sm">
                                <h3 className="text-xs font-medium uppercase tracking-wide text-slate-500">Comptes désactivés (solde nul)</h3>
                                <ul className="mt-2 divide-y divide-slate-100">
                                    {desactivees.map((f) => (
                                        <li key={f.id} className="flex flex-wrap items-center justify-between gap-2 py-2">
                                            <span className="min-w-0 text-slate-600">
                                                <Link to={avec({ compte: f.id, page: null })} className="hover:text-emerald-700 hover:underline">
                                                    {f.libelle}
                                                </Link>{' '}
                                                <span className="text-xs text-slate-400">
                                                    {TYPES_TRESORERIE[f.type]} · <span className="font-mono">{f.compte.code}</span>
                                                </span>
                                            </span>
                                            {gestion && (
                                                <button
                                                    type="button"
                                                    onClick={() => setEdition(f)}
                                                    className="rounded-md border border-slate-300 px-2.5 py-1 text-xs text-slate-600 transition hover:bg-slate-50"
                                                >
                                                    Modifier<span className="sr-only"> {f.libelle}</span>
                                                </button>
                                            )}
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        )}
                    </section>

                    {/* Évolution : le compte choisi, ou toute la trésorerie. */}
                    <section
                        ref={detail}
                        aria-labelledby="tresorerie-evolution"
                        className="min-w-0 scroll-mt-4 rounded-xl bg-white p-5 shadow-sm"
                    >
                        <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
                            <h2 id="tresorerie-evolution" className="min-w-0 font-medium text-slate-900">
                                Évolution du solde — {choisi ? choisi.libelle : 'toutes les banques et caisses'}
                            </h2>
                            <div role="group" aria-label="Période du graphique" className="flex rounded-lg border border-slate-200 p-0.5">
                                {(
                                    [
                                        ['jour', '90 jours'],
                                        ['mois', '12 mois'],
                                    ] as const
                                ).map(([valeur, texte]) => (
                                    <button
                                        key={valeur}
                                        type="button"
                                        aria-pressed={pas === valeur}
                                        onClick={() => remplacer({ pas: valeur === 'jour' ? null : valeur })}
                                        className={`rounded-md px-3 py-1 text-sm font-medium transition ${
                                            pas === valeur ? 'bg-emerald-600 text-white' : 'text-slate-600 hover:bg-slate-100'
                                        }`}
                                    >
                                        {texte}
                                    </button>
                                ))}
                            </div>
                        </div>
                        {evolution.isError ? (
                            <p className="text-sm text-red-700">L'évolution n'a pas pu être chargée.</p>
                        ) : !evolution.data ? (
                            <div className="h-[200px] animate-pulse rounded-lg bg-slate-100" aria-hidden />
                        ) : (
                            <div className={evolution.isFetching ? 'opacity-60 transition-opacity' : undefined}>
                                <GraphiqueSolde
                                    points={evolution.data.points}
                                    pas={pas}
                                    titre={`Solde ${pas === 'mois' ? 'des 12 derniers mois' : 'des 90 derniers jours'} — ${
                                        choisi ? choisi.libelle : 'toutes les banques et caisses'
                                    }`}
                                />
                            </div>
                        )}
                    </section>

                    {/* Mouvements du compte choisi. */}
                    {choisi ? (
                        <section aria-labelledby="tresorerie-mouvements" className="min-w-0 rounded-xl bg-white shadow-sm">
                            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 px-4 py-3 sm:px-5">
                                <h2 id="tresorerie-mouvements" className="min-w-0 font-medium text-slate-900">
                                    Mouvements — {choisi.libelle}
                                </h2>
                                <Link
                                    to={avec({ compte: null, page: null, du: null, au: null })}
                                    className="rounded-md px-2 py-1 text-sm text-slate-500 hover:bg-slate-100 hover:text-slate-800"
                                >
                                    Fermer<span className="sr-only"> les mouvements</span>
                                </Link>
                            </div>
                            <MouvementsCompte
                                compteId={choisi.id}
                                du={du}
                                au={au}
                                page={page}
                                onPage={(p) => remplacer({ page: p === 1 ? null : p })}
                                onPeriode={(d, a) => remplacer({ du: d, au: a, page: null })}
                                lienOperation={lienOperation}
                            />
                        </section>
                    ) : (
                        lignes.length > 0 && (
                            <p className="text-sm text-slate-500">Choisissez un compte pour voir ses mouvements.</p>
                        )
                    )}

                    {/* Journal des opérations de trésorerie : dépenses, recettes, virements, remises. */}
                    <section aria-labelledby="tresorerie-operations" className="min-w-0 rounded-xl bg-white shadow-sm">
                        <div className="border-b border-slate-100 px-4 py-3 sm:px-5">
                            <h2 id="tresorerie-operations" tabIndex={-1} className="font-medium text-slate-900">
                                Opérations de trésorerie
                            </h2>
                            <p className="text-xs text-slate-500">
                                Dépenses et recettes hors facture, virements, remises de chèques, soldes d'ouverture.
                            </p>
                        </div>
                        <JournalOperations
                            filtres={filtresJournal}
                            comptes={fiches.data ?? []}
                            gestion={gestion}
                            onFiltres={filtrerJournal}
                            lienOperation={lienOperation}
                            lienCharge={lienCharge}
                            onAnnuler={(id) => {
                                setConfirmerAnnulation(id);
                                remplacer({ operation: id });
                            }}
                        />
                    </section>
                </>
            )}

            {edition !== null && (
                <FormulaireCompte
                    compte={edition === 'nouveau' ? null : edition}
                    onFermer={() => setEdition(null)}
                    onOuverture={(compte, nouveau) => {
                        setEdition(null);
                        setOuverture({ compte, nouveau });
                    }}
                />
            )}

            {ouverture && (
                <FormulaireOuverture
                    compte={ouverture.compte}
                    nouveau={ouverture.nouveau}
                    onFermer={() => setOuverture(null)}
                    onEnregistree={enregistree}
                />
            )}

            {(saisie === 'depense' || saisie === 'recette') && (
                <FormulaireOperation
                    key={saisie}
                    type={saisie}
                    compte={choisi ? { id: choisi.id, type: choisi.type } : null}
                    onFermer={() => setSaisie(null)}
                    onEnregistree={enregistree}
                />
            )}
            {saisie === 'virement' && (
                <FormulaireVirement
                    compte={choisi ? { id: choisi.id, type: choisi.type } : null}
                    onFermer={() => setSaisie(null)}
                    onEnregistre={enregistree}
                />
            )}
            {saisie === 'remise' && (
                <FormulaireRemise
                    compteId={choisi?.type === 'banque' ? choisi.id : null}
                    onFermer={() => setSaisie(null)}
                    onEnregistree={enregistree}
                />
            )}

            {operationId !== null && (
                <DetailOperation
                    // Une autre opération (lien vers un autre bordereau) : un panneau neuf.
                    key={operationId}
                    id={operationId}
                    confirmerDAbord={confirmerAnnulation === operationId}
                    lienOperation={lienOperation}
                    lienCharge={lienCharge}
                    onFermer={fermerOperation}
                    // Annulée depuis le journal, la ligne perd son bouton
                    // « Annuler » (l'ouvreur) : le focus revient sur la pièce de
                    // la ligne, ou sur le titre du journal si un filtre l'a ôtée.
                    // Ouverte depuis la fiche d'une charge (un paiement annulé
                    // y redevient « à payer », son lien disparaît) : le focus
                    // reste dans ce panneau, toujours ouvert dessous.
                    retourFocus={() =>
                        document.querySelector<HTMLElement>(`[data-journal-operation="${operationId}"]`) ??
                        [...document.querySelectorAll<HTMLDialogElement>('dialog[open]')].pop() ??
                        document.getElementById(
                            vue === 'previsionnel' ? 'tresorerie-previsionnel' : vue === 'charges' ? 'tresorerie-echeances' : 'tresorerie-operations',
                        )
                    }
                />
            )}
        </div>
    );
}

/**
 * Le transit des chèques (5111), chaque part sous son vrai nom. Jusqu'au
 * 24/11/2026, un chèque ÉMIS sans banque choisie y était crédité ; depuis, il
 * part sur la banque, mais ces écritures-là restent : le solde net mêle alors
 * des chèques reçus à remettre et des chèques émis qu'aucune banque n'a
 * encore supportés — les appeler tous « reçus » mentait sur les deux. Sans
 * chèque émis, une seule ligne, comme avant.
 */
function TransitCheques({ code, solde, recus, emis }: { code: string; solde: string; recus: string; emis: string }) {
    const avecEmis = Math.abs(parseFloat(emis)) >= 0.005;
    const libelle = (texte: string) => (
        <>
            {texte} <span className="font-mono text-xs text-slate-400">({code})</span>
            <span className="text-xs text-slate-400"> — hors totaux</span>
        </>
    );

    if (!avecEmis) {
        return (
            <li className="flex flex-wrap items-baseline justify-between gap-x-3">
                <span>{libelle('Chèques reçus en attente de remise')}</span>
                <span className="tabular-nums">{formatMAD(solde)}</span>
            </li>
        );
    }

    return (
        <li>
            <div className="flex flex-wrap items-baseline justify-between gap-x-3">
                <span>{libelle('Chèques en transit')}</span>
                <span className="tabular-nums">{formatMAD(solde)}</span>
            </div>
            <dl className="ms-4 mt-0.5 space-y-0.5 text-xs text-slate-500">
                <div className="flex flex-wrap items-baseline justify-between gap-x-3">
                    <dt>reçus, en attente de remise</dt>
                    <dd className="tabular-nums">{formatMAD(recus)}</dd>
                </div>
                <div className="flex flex-wrap items-baseline justify-between gap-x-3">
                    <dt>émis sans banque choisie, pas encore déduits des banques</dt>
                    <dd className="tabular-nums text-amber-700">
                        {/* Une sortie à venir : signée comme telle. */}
                        {parseFloat(emis) > 0 ? '−' : '+'}
                        {formatMAD(Math.abs(parseFloat(emis)))}
                    </dd>
                </div>
            </dl>
        </li>
    );
}

/** La place des totaux et de deux cartes, le temps de la première lecture. */
function PositionEnChargement() {
    return (
        <div className="space-y-4" aria-busy="true">
            <p className="sr-only">Chargement de la position…</p>
            <div className="h-28 animate-pulse rounded-xl bg-white shadow-sm" aria-hidden />
            <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3" aria-hidden>
                <div className="h-48 animate-pulse rounded-xl bg-white shadow-sm" />
                <div className="h-48 animate-pulse rounded-xl bg-white shadow-sm" />
            </div>
        </div>
    );
}

/**
 * Une banque ou une caisse. Toute la carte ouvre ses mouvements (lien étiré
 * sur le titre) ; « Modifier » et le lien vers le rapprochement restent des
 * commandes à part, posées au-dessus du lien étiré.
 *
 * Choisie et focalisée se distinguent : la sélection est un anneau (ombre),
 * le focus clavier un contour DÉTACHÉ de la carte. Deux anneaux de même
 * épaisseur, d'un vert à peine différent, ne laissaient pas voir le focus
 * sur la carte déjà choisie.
 */
function CarteCompte({
    ligne,
    fiche,
    choisi,
    lien,
    onModifier,
}: {
    ligne: LignePosition;
    fiche: CompteTresorerie | null;
    choisi: boolean;
    lien: string;
    onModifier: (() => void) | null;
}) {
    const solde = parseFloat(ligne.solde);
    const variation = parseFloat(ligne.variation_30_jours);
    const releve = ligne.dernier_releve;
    const banque = ligne.type === 'banque';

    // Le rapprochement de CE compte : son dernier relevé s'il en a un (on y
    // voit les écritures restant à pointer), sinon l'import, compte présélectionné.
    const versRapprochement = releve
        ? `/compta?section=rapprochement&releve=${releve.id}`
        : `/compta?section=rapprochement&compte=${ligne.compte.id}`;

    return (
        <article
            className={`relative flex h-full flex-col rounded-xl bg-white p-4 shadow-sm transition has-[.lien-carte:focus-visible]:outline-2 has-[.lien-carte:focus-visible]:outline-offset-2 has-[.lien-carte:focus-visible]:outline-emerald-700 ${
                choisi ? 'ring-2 ring-emerald-500' : 'ring-1 ring-slate-200 has-[.lien-carte:hover]:ring-emerald-300'
            } ${ligne.actif ? '' : 'opacity-80'}`}
        >
            <header className="flex items-start justify-between gap-2">
                <div className="min-w-0">
                    <h3 className="truncate font-medium text-slate-900">
                        <Link
                            to={lien}
                            aria-current={choisi ? 'true' : undefined}
                            className="lien-carte after:absolute after:inset-0 after:rounded-xl focus:outline-none"
                        >
                            {ligne.libelle}
                        </Link>
                    </h3>
                    <p className="truncate text-xs text-slate-500">
                        {TYPES_TRESORERIE[ligne.type]}
                        {ligne.etablissement && ` · ${ligne.etablissement}`} · <span className="font-mono">{ligne.compte.code}</span>
                    </p>
                </div>
                <div className="flex shrink-0 flex-wrap items-center justify-end gap-1">
                    {ligne.est_defaut && (
                        <span className="rounded bg-emerald-50 px-1.5 py-0.5 text-[0.6875rem] font-medium text-emerald-700">Par défaut</span>
                    )}
                    {!ligne.actif && (
                        <span className="rounded bg-slate-100 px-1.5 py-0.5 text-[0.6875rem] font-medium text-slate-600">Désactivé</span>
                    )}
                    {onModifier && (
                        <button
                            type="button"
                            onClick={onModifier}
                            className="relative z-10 rounded-md border border-slate-200 px-2 py-0.5 text-xs text-slate-600 transition hover:bg-slate-50"
                        >
                            Modifier<span className="sr-only"> {ligne.libelle}</span>
                        </button>
                    )}
                </div>
            </header>

            <p className={`mt-3 text-2xl font-semibold tabular-nums ${solde < 0 ? 'text-red-600' : 'text-slate-900'}`}>
                {formatMAD(ligne.solde)}
            </p>
            {ligne.alerte === 'decouvert' && <p className="text-xs font-medium text-red-600">Découvert</p>}
            {ligne.alerte === 'caisse_negative' && (
                <p className="text-xs font-medium text-amber-700">Caisse négative : une sortie a été saisie sans l'entrée correspondante.</p>
            )}

            <dl className="mt-3 space-y-1.5 text-xs text-slate-600">
                <div className="flex flex-wrap justify-between gap-x-2">
                    <dt className="text-slate-500">Sur 30 jours</dt>
                    <dd className={`tabular-nums ${variation > 0.004 ? 'text-emerald-700' : variation < -0.004 ? 'text-red-600' : ''}`}>
                        <span aria-hidden>{variation > 0.004 ? '▲ ' : variation < -0.004 ? '▼ ' : ''}</span>
                        {signe(variation)}
                        {formatMAD(variation)}
                    </dd>
                </div>
                {/* Masqué par le serveur : le RIB complet ne part qu'à qui peut
                    modifier la fiche, et ne se lit que dans « Modifier ». */}
                {banque && fiche?.rib_masque && (
                    <div className="flex flex-wrap justify-between gap-x-2">
                        <dt className="text-slate-500">RIB</dt>
                        <dd className="font-mono" dir="ltr">
                            {fiche.rib_masque}
                        </dd>
                    </div>
                )}
                {banque && (
                    <div className="flex flex-wrap justify-between gap-x-2">
                        <dt className="text-slate-500">Dernier relevé</dt>
                        <dd>
                            {releve ? (
                                <>
                                    {dateFr(releve.date)} ·{' '}
                                    {releve.complet ? (
                                        <span className="text-emerald-700">rapproché ✓</span>
                                    ) : (
                                        <span className="text-amber-700">
                                            {releve.lignes_rapprochees}/{releve.lignes} lignes rapprochées
                                        </span>
                                    )}
                                </>
                            ) : (
                                <span className="text-slate-400">aucun importé</span>
                            )}
                        </dd>
                    </div>
                )}
            </dl>

            {banque && ligne.lignes_non_pointees > 0 && (
                <p className="mt-3 border-t border-slate-100 pt-2 text-xs">
                    <Link to={versRapprochement} className="relative z-10 text-emerald-700 hover:underline">
                        {ligne.lignes_non_pointees === 1
                            ? '1 écriture non pointée'
                            : `${ligne.lignes_non_pointees.toLocaleString('fr-MA')} écritures non pointées`}
                        <span className="sr-only"> sur {ligne.libelle}</span> — rapprocher
                    </Link>
                </p>
            )}
        </article>
    );
}
