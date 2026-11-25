import { useEffect, useId, useRef, useState, type FormEvent } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Link } from 'react-router-dom';
import Surcouche from '@/components/Surcouche';
import { api } from '@/lib/api';
import { formatMAD } from '@/lib/format';
import {
    aujourdHui,
    centimesVersMontant,
    dateFr,
    EN_FRANCAIS,
    erreurMontant,
    invaliderOperations,
    invaliderPrevisionnel,
    joursDeRetard,
    lireCentimes,
    messageDeRefus,
    relireApresRefus,
    TYPES_OPERATION,
} from '@/pages/tresorerie/commun';
import { AUTRE, ChampCompteTresorerie, ChampsTvaMode, useCategoriesOperation, useSaisieOperation } from '@/pages/tresorerie/SaisieOperation';
import { CHAMP, EntetePanneau, LIBELLE, useErreursFormulaire } from '@/pages/tresorerie/useErreursFormulaire';
import type { ChargeRecurrenteDetail, EcheanceCharge, PaiementEcheance } from '@/types';

/** La clé d'une échéance : une charge et une période. */
export const cleEcheance = (e: Pick<EcheanceCharge, 'charge' | 'periode'>) => `${e.charge.id}|${e.periode}`;

/** « Loyer entrepôt — novembre 2026 ». */
const nomEcheance = (e: EcheanceCharge) => `${e.charge.libelle} — ${e.libelle_periode}`;

/** La charge complète (compte, TVA, contrepartie), partagée avec sa fiche. */
export function useCharge(id: number) {
    return useQuery({
        queryKey: ['tresorerie', 'charge', id],
        queryFn: async () => (await api.get<{ data: ChargeRecurrenteDetail }>(`/tresorerie/charges/${id}`, EN_FRANCAIS)).data.data,
    });
}

/**
 * Des échéances de charges récurrentes et les trois gestes qu'on pose dessus :
 * PAYER (une dépense, ou une recette, du lot 2, pré-remplie et liée à
 * l'échéance), IGNORER (avec confirmation, dans le panneau), RÉTABLIR une
 * échéance ignorée. Aucune écriture sans l'un de ces gestes : rien n'est
 * pré-généré (le serveur de production ne fait tourner aucun planificateur).
 *
 * APRÈS UN GESTE, l'avis (role="status") dit la pièce créée ; le focus y va.
 * La ligne d'où l'on venait disparaît quand la liste se relit (une échéance
 * payée n'est plus « à payer ») : le focus ne doit pas tomber avec elle.
 * Fermer le panneau le rend d'abord à son bouton (le navigateur), puis l'avis
 * le prend (effet passif, APRÈS ce retour) — quel que soit le moment où la
 * liste se relit. Si la ligne a déjà disparu à la fermeture, Surcouche le
 * pose sur `retourFocus`.
 */
export default function EcheancesCharges({
    echeances,
    gestion,
    legende,
    vide,
    lienCharge,
    lienOperation,
    titreRepli,
}: {
    echeances: EcheanceCharge[];
    gestion: boolean;
    /** Légende du tableau, nom de sa région défilante. */
    legende: string;
    vide: string;
    /** Absent : le tableau est celui d'une seule charge (sa fiche), sans colonne « Charge ». */
    lienCharge?: (id: number) => string;
    lienOperation: (id: number) => string;
    /** Où mettre le focus si rien d'autre ne le peut (le titre de la section). */
    titreRepli: () => HTMLElement | null;
}) {
    const queryClient = useQueryClient();
    const ids = useId();
    const aujourdhui = aujourdHui();
    const [paiement, setPaiement] = useState<EcheanceCharge | null>(null);
    const [ignorance, setIgnorance] = useState<EcheanceCharge | null>(null);
    const [avis, setAvis] = useState<{ texte: string; operationId?: number } | null>(null);
    const messageAvis = useRef<HTMLParagraphElement>(null);
    // Un échec de « Rétablir » n'est pas un avis : il se dit en rouge, par
    // role="alert", avec la raison du serveur (« pas ignorée » : un collègue
    // l'a déjà rétablie).
    const [echec, setEchec] = useState<{ texte: string } | null>(null);
    const messageEchec = useRef<HTMLParagraphElement>(null);

    // Un objet neuf à chaque geste : le focus y revient même pour un texte
    // identique. L'échec le prend aussi : relue, la liste peut retirer le
    // bouton « Rétablir » qui l'avait.
    useEffect(() => {
        if (avis) messageAvis.current?.focus();
    }, [avis]);
    useEffect(() => {
        if (echec) messageEchec.current?.focus();
    }, [echec]);

    const retablir = useMutation({
        mutationFn: async (e: EcheanceCharge) =>
            (await api.delete<{ data: EcheanceCharge }>(`/tresorerie/charges/${e.charge.id}/echeances/${e.periode}/ignorer`, EN_FRANCAIS)).data
                .data,
        onSuccess: (e) => {
            invaliderPrevisionnel(queryClient);
            setAvis({ texte: `Échéance ${nomEcheance(e)} rétablie : elle est de nouveau due${e.etat === 'en_retard' ? ' (en retard)' : ''}.` });
        },
        onError: (err) => {
            setEchec({ texte: messageDeRefus(err, "L'échéance n'a pas pu être rétablie. Réessayez.") });
            relireApresRefus(queryClient, err);
        },
    });

    const repli = () => messageAvis.current ?? messageEchec.current ?? titreRepli();
    const avecCharge = lienCharge !== undefined;
    const gestes = {
        onPayer: (e: EcheanceCharge) => {
            setAvis(null);
            setEchec(null);
            setPaiement(e);
        },
        onIgnorer: (e: EcheanceCharge) => {
            setAvis(null);
            setEchec(null);
            setIgnorance(e);
        },
        onRetablir: (e: EcheanceCharge) => {
            setAvis(null);
            setEchec(null);
            retablir.mutate(e);
        },
    };

    return (
        <div className="space-y-2">
            {/* Toujours présente ET affichée (vide, sans marge) : une région d'état n'annonce que ce qui change en elle. */}
            <div role="status" className="empty:mb-0">
                {avis && (
                    <p
                        ref={messageAvis}
                        tabIndex={-1}
                        className="flex flex-wrap items-center gap-x-3 gap-y-1 rounded-md bg-emerald-50 px-3 py-2 text-sm text-emerald-800 focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-500"
                    >
                        <span className="min-w-0">{avis.texte}</span>
                        {avis.operationId !== undefined && (
                            <Link to={lienOperation(avis.operationId)} replace className="font-medium underline">
                                Voir la pièce
                            </Link>
                        )}
                    </p>
                )}
            </div>
            {echec && (
                <p
                    ref={messageEchec}
                    role="alert"
                    tabIndex={-1}
                    className="rounded-md bg-red-50 px-3 py-2 text-sm text-red-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-red-500"
                >
                    {echec.texte}
                </p>
            )}

            {echeances.length === 0 ? (
                <p className="text-sm text-slate-500">{vide}</p>
            ) : (
                // La liste à payer : un tableau quand son conteneur a la place
                // (requête de conteneur, pas d'écran : la même liste vit aussi
                // dans des colonnes étroites), une liste empilée sinon.
                <div className="@container">
                    {avecCharge && (
                        <div
                            tabIndex={0}
                            role="region"
                            aria-labelledby={`${ids}-legende`}
                            className="hidden overflow-x-auto rounded-lg border border-slate-200 focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-500 @2xl:block"
                        >
                            <table className="w-full text-sm">
                                <caption id={`${ids}-legende`} className="sr-only">
                                    {legende}
                                </caption>
                                <thead className="bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                                    <tr>
                                        <th scope="col" className="px-3 py-2 text-start font-medium">
                                            Échéance
                                        </th>
                                        <th scope="col" className="px-3 py-2 text-start font-medium">
                                            Charge ou recette
                                        </th>
                                        <th scope="col" className="px-3 py-2 text-end font-medium">
                                            Montant
                                        </th>
                                        <th scope="col" className="px-3 py-2 text-start font-medium">
                                            État
                                        </th>
                                        {gestion && (
                                            // Positionnée : le texte sr-only reste dans la région défilante.
                                            <th scope="col" className="relative px-3 py-2">
                                                <span className="sr-only">Actions</span>
                                            </th>
                                        )}
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100">
                                    {echeances.map((e) => (
                                        <tr key={cleEcheance(e)} className="align-top">
                                            <td className="whitespace-nowrap px-3 py-2 tabular-nums text-slate-700">{dateFr(e.date)}</td>
                                            <td className="min-w-48 px-3 py-2">
                                                <Link to={lienCharge(e.charge.id)} className="font-medium text-emerald-700 hover:underline">
                                                    {e.charge.libelle}
                                                </Link>
                                                <span className="block text-xs text-slate-500">
                                                    {e.charge.type === 'recette' ? 'Recette' : 'Dépense'} · {e.libelle_periode}
                                                    {e.charge.tiers && ` · ${e.charge.tiers.name}`}
                                                </span>
                                            </td>
                                            <td className="whitespace-nowrap px-3 py-2 text-end tabular-nums text-slate-900">
                                                <Montant e={e} />
                                            </td>
                                            <td className="min-w-32 px-3 py-2 text-xs">
                                                <Etat e={e} aujourdhui={aujourdhui} lienOperation={lienOperation} />
                                            </td>
                                            {gestion && (
                                                <td className="whitespace-nowrap px-3 py-2 text-end">
                                                    <Gestes e={e} retablissement={retablir.isPending} {...gestes} />
                                                </td>
                                            )}
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                    {/* Étroit — l'échéancier d'une charge dans sa fiche (un
                        panneau de 28 rem), ou la liste à payer sur un téléphone :
                        une liste, chaque échéance sur deux ou trois lignes. Le
                        bouton « Payer » reste sous le pouce, sans défilement de
                        côté. */}
                    <ul
                        aria-label={legende}
                        className={`divide-y divide-slate-100 rounded-lg border border-slate-200 text-sm ${avecCharge ? '@2xl:hidden' : ''}`}
                    >
                        {echeances.map((e) => (
                            <li key={cleEcheance(e)} className="px-3 py-2">
                                <div className="flex flex-wrap items-baseline justify-between gap-x-3">
                                    <span className="tabular-nums text-slate-800">
                                        {dateFr(e.date)} <span className="text-xs text-slate-500">· {e.libelle_periode}</span>
                                    </span>
                                    <span className="tabular-nums text-slate-900">
                                        <Montant e={e} />
                                    </span>
                                </div>
                                {avecCharge && (
                                    <p className="mt-0.5 text-sm">
                                        <Link to={lienCharge(e.charge.id)} className="font-medium text-emerald-700 hover:underline">
                                            {e.charge.libelle}
                                        </Link>
                                        <span className="text-xs text-slate-500">
                                            {' '}
                                            · {e.charge.type === 'recette' ? 'recette' : 'dépense'}
                                            {e.charge.tiers && ` · ${e.charge.tiers.name}`}
                                        </span>
                                    </p>
                                )}
                                <div className="mt-1 flex flex-wrap items-center justify-between gap-x-3 gap-y-1.5 text-xs">
                                    <Etat e={e} aujourdhui={aujourdhui} lienOperation={lienOperation} />
                                    {gestion && <Gestes e={e} retablissement={retablir.isPending} {...gestes} />}
                                </div>
                            </li>
                        ))}
                    </ul>
                </div>
            )}

            {paiement && (
                <PayerEcheance
                    key={cleEcheance(paiement)}
                    echeance={paiement}
                    retourFocus={repli}
                    onFermer={() => setPaiement(null)}
                    onPayee={(r) => {
                        setPaiement(null);
                        setAvis({
                            texte: `${TYPES_OPERATION[r.data.type]} ${r.data.code} enregistrée${
                                r.data.ecriture?.numero ? ` (écriture ${r.data.ecriture.numero})` : ''
                            } : échéance ${nomEcheance(r.echeance)} ${r.data.type === 'recette' ? 'encaissée' : 'payée'}.`,
                            operationId: r.data.id,
                        });
                    }}
                />
            )}
            {ignorance && (
                <IgnorerEcheance
                    key={cleEcheance(ignorance)}
                    echeance={ignorance}
                    retourFocus={repli}
                    onFermer={() => setIgnorance(null)}
                    onIgnoree={(e) => {
                        setIgnorance(null);
                        setAvis({ texte: `Échéance ${nomEcheance(e)} ignorée : elle n'est plus due ni projetée. « Rétablir » la rend due.` });
                    }}
                />
            )}
        </div>
    );
}

/** Le montant réglé s'il l'est, sinon le prévu ; signé (une recette entre, une dépense sort). */
function Montant({ e }: { e: EcheanceCharge }) {
    return (
        <>
            {e.charge.type === 'recette' ? '+' : '−'}
            {formatMAD(e.operation ? e.operation.montant : e.montant_prevu)}
            {e.operation && e.operation.montant !== e.montant_prevu && (
                <span className="block text-xs text-slate-500">prévu {formatMAD(e.montant_prevu)}</span>
            )}
        </>
    );
}

/** L'état d'une échéance, en mots : le retard se dit, il ne se colore pas seulement. */
function Etat({ e, aujourdhui, lienOperation }: { e: EcheanceCharge; aujourdhui: string; lienOperation: (id: number) => string }) {
    const retard = joursDeRetard(e.date, aujourdhui);

    if (e.etat === 'en_retard') {
        return (
            <span className="font-medium text-red-700">
                En retard{retard > 0 && ` de ${retard} jour${retard > 1 ? 's' : ''}`}
            </span>
        );
    }
    if (e.etat === 'a_venir') return <span className="text-slate-600">À venir</span>;
    if (e.etat === 'payee' && e.operation) {
        return (
            <span className="text-emerald-700">
                {e.charge.type === 'recette' ? 'Encaissée' : 'Payée'} le {dateFr(e.operation.date)} ·{' '}
                <Link to={lienOperation(e.operation.id)} className="whitespace-nowrap font-mono underline">
                    {e.operation.code}
                </Link>
            </span>
        );
    }

    return (
        <span className="text-slate-500">
            Ignorée{e.ignoree?.motif ? ` (${e.ignoree.motif})` : ''}
            {e.ignoree?.par && ` par ${e.ignoree.par.name}`}
        </span>
    );
}

/** Payer ou ignorer une échéance due ; rétablir une échéance ignorée. Chaque bouton nomme son échéance pour qui ne la voit pas. */
function Gestes({
    e,
    retablissement,
    onPayer,
    onIgnorer,
    onRetablir,
}: {
    e: EcheanceCharge;
    retablissement: boolean;
    onPayer: (e: EcheanceCharge) => void;
    onIgnorer: (e: EcheanceCharge) => void;
    onRetablir: (e: EcheanceCharge) => void;
}) {
    if (e.etat === 'en_retard' || e.etat === 'a_venir') {
        return (
            <div className="flex justify-end gap-1.5">
                <button
                    type="button"
                    onClick={() => onPayer(e)}
                    className="relative rounded-md bg-emerald-600 px-2.5 py-1 text-xs font-medium text-white transition hover:bg-emerald-700"
                >
                    {e.charge.type === 'recette' ? 'Encaisser' : 'Payer'}
                    <span className="sr-only"> {nomEcheance(e)}</span>
                </button>
                <button
                    type="button"
                    onClick={() => onIgnorer(e)}
                    className="relative rounded-md border border-slate-300 px-2.5 py-1 text-xs text-slate-600 transition hover:bg-slate-50"
                >
                    Ignorer…<span className="sr-only"> {nomEcheance(e)}</span>
                </button>
            </div>
        );
    }
    if (e.etat === 'ignoree') {
        return (
            <button
                type="button"
                disabled={retablissement}
                onClick={() => onRetablir(e)}
                className="relative rounded-md border border-slate-300 px-2.5 py-1 text-xs text-slate-600 transition hover:bg-slate-50 disabled:opacity-60"
            >
                Rétablir<span className="sr-only"> {nomEcheance(e)}</span>
            </button>
        );
    }

    return null;
}

type ChampPaiement =
    | 'montant'
    | 'date'
    | 'categorie'
    | 'compte_contrepartie_id'
    | 'taux_tva'
    | 'mode'
    | 'compte_tresorerie_id'
    | 'tiers_id'
    | 'libelle'
    | 'reference';
const ORDRE_PAIEMENT: ChampPaiement[] = ['montant', 'date', 'taux_tva', 'mode', 'compte_tresorerie_id', 'libelle', 'reference'];

/**
 * Payer (ou encaisser) une échéance : la dépense — ou la recette — du lot 2,
 * PRÉ-REMPLIE par la charge (montant prévu, mode, compte, TVA) et LIÉE à
 * l'échéance. Montant, date, mode, compte, TVA, libellé et référence se
 * changent (une facture d'électricité varie) ; l'imputation et le tiers sont
 * ceux de la charge.
 *
 * UN DOUBLE CLIC NE PAIE PAS DEUX FOIS : le bouton est occupé dès le premier
 * envoi, un second envoi est ignoré tant que le premier n'a pas répondu ; et
 * le serveur refuse de toute façon un second paiement de la même échéance
 * (verrou et index unique) — son refus s'affiche ici, en tête des boutons.
 */
function PayerEcheance({
    echeance,
    retourFocus,
    onFermer,
    onPayee,
}: {
    echeance: EcheanceCharge;
    retourFocus: () => HTMLElement | null;
    onFermer: () => void;
    onPayee: (resultat: PaiementEcheance) => void;
}) {
    const base = useId();
    const titre = `${base}-titre`;
    const charge = useCharge(echeance.charge.id);
    const recette = echeance.charge.type === 'recette';

    return (
        <Surcouche onFermer={onFermer} etiquettePar={titre} retourFocus={retourFocus}>
            <div lang="fr" className="relative">
                <EntetePanneau
                    id={titre}
                    titre={recette ? "Encaisser l'échéance" : "Payer l'échéance"}
                    sousTitre={
                        <>
                            {nomEcheance(echeance)} · due le {dateFr(echeance.date)}
                            {echeance.etat === 'en_retard' && <span className="font-medium text-red-700"> (en retard)</span>}
                        </>
                    }
                    onFermer={onFermer}
                />
                {charge.isError ? (
                    <p className="mt-4 rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">La charge n'a pas pu être chargée.</p>
                ) : !charge.data ? (
                    <p className="mt-4 text-sm text-slate-400">Chargement…</p>
                ) : (
                    <FormulairePaiement base={base} echeance={echeance} charge={charge.data} onFermer={onFermer} onPayee={onPayee} />
                )}
            </div>
        </Surcouche>
    );
}

function FormulairePaiement({
    base,
    echeance,
    charge,
    onFermer,
    onPayee,
}: {
    base: string;
    echeance: EcheanceCharge;
    charge: ChargeRecurrenteDetail;
    onFermer: () => void;
    onPayee: (resultat: PaiementEcheance) => void;
}) {
    const queryClient = useQueryClient();
    const e = useErreursFormulaire<ChampPaiement>(base, ORDRE_PAIEMENT);
    const depense = charge.type === 'depense';
    const libelleParDefaut = `${charge.libelle} — ${echeance.libelle_periode}`;

    const [montant, setMontant] = useState(echeance.montant_prevu.replace('.', ','));
    const [date, setDate] = useState(aujourdHui());
    const [libelle, setLibelle] = useState('');
    const [reference, setReference] = useState('');
    const centimes = lireCentimes(montant);
    const montantLu = typeof centimes === 'number' && centimes > 0 ? centimes : null;

    // L'imputation de la charge — fixe ici —, sa TVA, son mode, son compte.
    const s = useSaisieOperation({
        type: charge.type,
        base,
        montantLu,
        e,
        initiales: {
            categorie: charge.compte_contrepartie ? AUTRE : (charge.categorie ?? ''),
            contrepartie: charge.compte_contrepartie
                ? {
                      id: charge.compte_contrepartie.id,
                      name: charge.compte_contrepartie.label,
                      code: charge.compte_contrepartie.code,
                      classe: Number(charge.compte_contrepartie.code[0]),
                  }
                : null,
            taux: charge.taux_tva,
            mode: charge.mode,
            compte: charge.compte_tresorerie?.id ?? null,
            tiers: charge.tiers?.id ?? null,
        },
    });
    const categories = useCategoriesOperation(charge.type);
    const categorie = categories.data?.find((c) => c.cle === charge.categorie) ?? null;

    // Ce formulaire arrive APRÈS l'ouverture du panneau quand la charge
    // n'était pas encore lue (paiement depuis la liste) : Surcouche a déjà
    // cherché [data-autofocus] et, faute de champ, donné le focus au panneau
    // lui-même. Le montant le prend ici — si personne ne l'a déplacé
    // entre-temps (un Tab vers « Fermer » pendant le chargement reste).
    const idMontant = e.idChamp('montant');
    useEffect(() => {
        const champ = document.getElementById(idMontant);
        if (champ && document.activeElement === champ.closest('dialog')) champ.focus();
    }, [idMontant]);

    // Le premier envoi garde la main jusqu'à sa réponse : un second clic
    // arrivé avant le nouveau rendu (bouton pas encore grisé) ne part pas.
    const enCours = useRef(false);
    const payer = useMutation({
        mutationFn: async (corps: Record<string, unknown>) =>
            (
                await api.post<PaiementEcheance>(
                    `/tresorerie/charges/${charge.id}/echeances/${echeance.periode}/payer`,
                    corps,
                    EN_FRANCAIS,
                )
            ).data,
        onSuccess: (resultat) => {
            invaliderOperations(queryClient);
            onPayee(resultat);
        },
        // « periode » (déjà payée, ignorée, suspendue) ne vise aucun champ :
        // le refus devient le message général, lu par role="alert". L'échéance
        // a changé ailleurs (un autre onglet, un collègue) : les listes se
        // relisent derrière le panneau, qui reste ouvert sur le refus.
        onError: (err) => {
            e.refus(err, "Le paiement n'a pas pu être enregistré.");
            relireApresRefus(queryClient, err);
        },
        onSettled: () => {
            enCours.current = false;
        },
    });

    const envoyer = (ev: FormEvent) => {
        ev.preventDefault();
        if (enCours.current) return;

        const locales: Partial<Record<ChampPaiement, string>> = {};
        const m = erreurMontant(montant);
        if (m) locales.montant = m;
        if (!/^\d{4}-\d{2}-\d{2}$/.test(date)) locales.date = 'Saisissez la date du paiement.';
        if (e.bloquer(locales) || montantLu === null) return;

        e.vider();
        enCours.current = true;
        payer.mutate({
            montant: centimesVersMontant(montantLu),
            date,
            mode: s.mode,
            // Tant que l'imputation n'est pas connue (catégories en chargement),
            // la TVA de la charge : rien envoyé, le serveur la reprend.
            ...(s.classe === null ? {} : { taux_tva: s.tauxEffectif }),
            // Comptes pas encore lus : celui de la charge (absent = le sien).
            ...(s.comptesEnChargement ? {} : { compte_tresorerie_id: s.chequeEnTransit ? null : (s.compteAffiche?.id ?? null) }),
            ...(libelle.trim() !== '' ? { libelle: libelle.trim() } : {}),
            ...(reference.trim() !== '' ? { reference: reference.trim() } : {}),
        });
    };

    const idPrevu = `${base}-prevu`;

    return (
        <form onSubmit={envoyer} noValidate className="mt-4 space-y-4">
            <p aria-live="polite" className="sr-only">
                {e.annonce}
            </p>
            <dl className="grid gap-x-4 gap-y-2 rounded-lg bg-slate-50 px-3 py-2 text-xs text-slate-600 sm:grid-cols-2">
                <div className="min-w-0">
                    <dt className="text-slate-500">Prévu</dt>
                    <dd id={idPrevu} className="font-medium tabular-nums text-slate-800">
                        {formatMAD(echeance.montant_prevu)} TTC
                    </dd>
                </div>
                <div className="min-w-0">
                    <dt className="text-slate-500">Imputation</dt>
                    <dd className="break-words text-slate-800">
                        {charge.compte_contrepartie ? (
                            <>
                                <span className="font-mono">{charge.compte_contrepartie.code}</span> {charge.compte_contrepartie.label}
                            </>
                        ) : categorie?.compte ? (
                            <>
                                {categorie.label} — <span className="font-mono">{categorie.compte.code}</span>
                            </>
                        ) : (
                            (categorie?.label ?? charge.categorie ?? '—')
                        )}
                    </dd>
                </div>
                {charge.tiers && (
                    <div className="min-w-0 sm:col-span-2">
                        <dt className="text-slate-500">Tiers</dt>
                        <dd className="text-slate-800">{charge.tiers.name}</dd>
                    </div>
                )}
            </dl>

            <div className="grid gap-4 sm:grid-cols-2">
                <div className="min-w-0">
                    <label htmlFor={e.idChamp('montant')} className={LIBELLE}>
                        {depense ? 'Montant payé (TTC)' : 'Montant reçu (TTC)'} <span aria-hidden className="text-red-600">*</span>
                    </label>
                    <input
                        {...e.aria('montant', idPrevu, s.ventilation && s.ids.ventilation)}
                        name="montant"
                        data-autofocus
                        required
                        inputMode="decimal"
                        autoComplete="off"
                        dir="ltr"
                        value={montant}
                        onChange={(ev) => {
                            setMontant(ev.target.value);
                            e.effacer('montant');
                        }}
                        onBlur={() => montant !== '' && e.controler('montant', 'Montant', erreurMontant(montant))}
                        className={`${CHAMP} ${e.bordure('montant')} text-end tabular-nums`}
                    />
                    {e.message('montant')}
                </div>
                <div className="min-w-0">
                    <label htmlFor={e.idChamp('date')} className={LIBELLE}>
                        Date <span aria-hidden className="text-red-600">*</span>
                    </label>
                    <input
                        {...e.aria('date')}
                        name="date"
                        type="date"
                        required
                        value={date}
                        onChange={(ev) => {
                            setDate(ev.target.value);
                            e.effacer('date');
                        }}
                        className={`${CHAMP} ${e.bordure('date')}`}
                    />
                    {e.message('date')}
                </div>
            </div>

            <ChampsTvaMode s={s} e={e} />

            <ChampCompteTresorerie s={s} e={e} />

            <div className="grid gap-4 sm:grid-cols-2">
                <div className="min-w-0">
                    <label htmlFor={e.idChamp('libelle')} className={LIBELLE}>
                        Libellé
                    </label>
                    <input
                        {...e.aria('libelle')}
                        name="libelle"
                        maxLength={255}
                        value={libelle}
                        onChange={(ev) => {
                            setLibelle(ev.target.value);
                            e.effacer('libelle');
                        }}
                        placeholder={libelleParDefaut}
                        className={`${CHAMP} ${e.bordure('libelle')}`}
                    />
                    {e.message('libelle')}
                </div>
                <div className="min-w-0">
                    <label htmlFor={e.idChamp('reference')} className={LIBELLE}>
                        Référence
                    </label>
                    <input
                        {...e.aria('reference')}
                        name="reference"
                        maxLength={100}
                        autoComplete="off"
                        spellCheck={false}
                        value={reference}
                        onChange={(ev) => {
                            setReference(ev.target.value);
                            e.effacer('reference');
                        }}
                        placeholder="N° de facture, de chèque…"
                        className={`${CHAMP} ${e.bordure('reference')}`}
                    />
                    {e.message('reference')}
                </div>
            </div>

            <p className="text-xs text-slate-500">
                Crée {depense ? 'une dépense' : 'une recette'} liée à cette échéance. L'annuler plus tard rendra l'échéance de nouveau due.
            </p>

            {e.erreurGenerale && (
                <p role="alert" className="rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">
                    {e.erreurGenerale}
                </p>
            )}

            <div className="flex flex-wrap items-center gap-2">
                <button
                    type="submit"
                    disabled={payer.isPending}
                    className="rounded-md bg-emerald-600 px-4 py-2 text-sm font-medium text-white transition hover:bg-emerald-700 disabled:opacity-60"
                >
                    {payer.isPending ? 'Enregistrement…' : depense ? "Payer l'échéance" : "Encaisser l'échéance"}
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
    );
}

/**
 * Ignorer une échéance — elle n'est plus due ni projetée, rien ne s'écrit en
 * comptabilité, « Rétablir » la rend due. La question se pose ICI, dans le
 * panneau (pas par window.confirm) : elle porte un motif. Le bouton SÛR
 * (« Garder l'échéance ») a le focus à l'ouverture, la question est lue avec lui.
 */
function IgnorerEcheance({
    echeance,
    retourFocus,
    onFermer,
    onIgnoree,
}: {
    echeance: EcheanceCharge;
    retourFocus: () => HTMLElement | null;
    onFermer: () => void;
    onIgnoree: (echeance: EcheanceCharge) => void;
}) {
    const queryClient = useQueryClient();
    const base = useId();
    const titre = `${base}-titre`;
    const e = useErreursFormulaire<'motif'>(base, ['motif']);
    const [motif, setMotif] = useState('');
    const recette = echeance.charge.type === 'recette';

    const ignorer = useMutation({
        mutationFn: async () =>
            (
                await api.post<{ data: EcheanceCharge }>(
                    `/tresorerie/charges/${echeance.charge.id}/echeances/${echeance.periode}/ignorer`,
                    motif.trim() !== '' ? { motif: motif.trim() } : {},
                    EN_FRANCAIS,
                )
            ).data.data,
        onSuccess: (resultat) => {
            invaliderPrevisionnel(queryClient);
            onIgnoree(resultat);
        },
        // Déjà payée ou déjà ignorée ailleurs : le refus reste affiché ici, les
        // listes se relisent derrière le panneau.
        onError: (err) => {
            e.refus(err, "L'échéance n'a pas pu être ignorée.");
            relireApresRefus(queryClient, err);
        },
    });

    const envoyer = (ev: FormEvent) => {
        ev.preventDefault();
        if (ignorer.isPending) return;
        e.vider();
        ignorer.mutate();
    };

    return (
        <Surcouche onFermer={onFermer} etiquettePar={titre} retourFocus={retourFocus}>
            <div lang="fr" className="relative">
                <EntetePanneau id={titre} titre="Ignorer l'échéance ?" sousTitre={nomEcheance(echeance)} onFermer={onFermer} />
                <form onSubmit={envoyer} noValidate className="mt-4 space-y-4">
                    <div id={`${base}-question`} className="space-y-1 text-sm text-slate-700">
                        <p>
                            L'échéance du {dateFr(echeance.date)} ({formatMAD(echeance.montant_prevu)}) ne sera plus due ni comptée dans le
                            prévisionnel. Rien n'est écrit en comptabilité.
                        </p>
                        <p className="text-slate-500">
                            {recette
                                ? "Pour une recette qui ne viendra pas cette fois (locataire parti, mois offert…)."
                                : 'Pour une échéance qui ne sera pas payée cette fois (mois offert, facture reçue et réglée par ailleurs…).'}{' '}
                            « Rétablir » la rend de nouveau due.
                        </p>
                    </div>
                    <div>
                        <label htmlFor={e.idChamp('motif')} className={LIBELLE}>
                            Motif <span className="font-normal text-slate-500">(facultatif)</span>
                        </label>
                        <input
                            {...e.aria('motif')}
                            name="motif"
                            maxLength={255}
                            value={motif}
                            onChange={(ev) => {
                                setMotif(ev.target.value);
                                e.effacer('motif');
                            }}
                            placeholder={recette ? 'Locataire parti, mois offert…' : 'Réglée avec la facture du fournisseur, mois offert…'}
                            className={`${CHAMP} ${e.bordure('motif')}`}
                        />
                        {e.message('motif')}
                    </div>

                    {e.erreurGenerale && (
                        <p role="alert" className="rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">
                            {e.erreurGenerale}
                        </p>
                    )}

                    <div className="flex flex-wrap items-center gap-2">
                        <button
                            type="button"
                            data-autofocus
                            aria-describedby={`${base}-question`}
                            onClick={onFermer}
                            className="rounded-md bg-emerald-600 px-4 py-2 text-sm font-medium text-white transition hover:bg-emerald-700"
                        >
                            Garder l'échéance
                        </button>
                        <button
                            type="submit"
                            disabled={ignorer.isPending}
                            className="rounded-md border border-red-300 px-4 py-2 text-sm font-medium text-red-700 transition hover:bg-red-50 disabled:opacity-60"
                        >
                            {ignorer.isPending ? 'Enregistrement…' : "Ignorer l'échéance"}
                        </button>
                    </div>
                </form>
            </div>
        </Surcouche>
    );
}
