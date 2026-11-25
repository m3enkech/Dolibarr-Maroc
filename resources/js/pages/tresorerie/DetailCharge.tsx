import { useEffect, useId, useRef, useState, type FormEvent, type ReactNode } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { isAxiosError } from 'axios';
import Surcouche from '@/components/Surcouche';
import { api } from '@/lib/api';
import { formatMAD } from '@/lib/format';
import {
    aujourdHui,
    dateFr,
    EN_FRANCAIS,
    invaliderPrevisionnel,
    messageDeRefus,
    MODES_OPERATION,
    periodiciteLisible,
    relireApresRefus,
    ventiler,
} from '@/pages/tresorerie/commun';
import EcheancesCharges, { useCharge } from '@/pages/tresorerie/EcheancesCharges';
import FormulaireCharge from '@/pages/tresorerie/FormulaireCharge';
import { useCategoriesOperation } from '@/pages/tresorerie/SaisieOperation';
import { CHAMP, EntetePanneau, LIBELLE, useErreursFormulaire } from '@/pages/tresorerie/useErreursFormulaire';
import type { ChargeRecurrente, ChargeRecurrenteDetail } from '@/types';

type Geste = 'suspendre' | 'reprendre' | 'terminer' | 'supprimer';

/** Une ligne de la fiche. */
function Ligne({ terme, children, large = false }: { terme: string; children: ReactNode; large?: boolean }) {
    return (
        <div className={`min-w-0 ${large ? 'sm:col-span-2' : ''}`}>
            <dt className="text-xs text-slate-500">{terme}</dt>
            <dd className="mt-0.5 break-words text-sm text-slate-800">{children}</dd>
        </div>
    );
}

/**
 * La fiche d'une charge (ou recette) récurrente : ce qu'elle prévoit, son
 * échéancier — payées, ignorées, en retard, à venir —, et ce qu'on fait d'elle.
 *
 * SUSPENDRE : plus rien n'est dû à partir d'une date, jusqu'à la reprise ; les
 * échéances tombées pendant la suspension ne reviennent pas « en retard ».
 * TERMINER : une date de fin ; plus aucune échéance après. SUPPRIMER : seulement
 * si aucune échéance n'a été payée (son historique est au grand livre sinon) —
 * la confirmation se pose dans le panneau, le bouton SÛR focalisé.
 *
 * Après chaque geste, l'avis (role="status") le dit et prend le focus : le
 * bouton qui a servi a souvent disparu (« Suspendre… » devient « Reprendre… »).
 */
export default function DetailCharge({
    id,
    gestion,
    lienOperation,
    onFermer,
    onSupprimee,
}: {
    id: number;
    gestion: boolean;
    lienOperation: (id: number) => string;
    onFermer: () => void;
    onSupprimee: (libelle: string) => void;
}) {
    const base = useId();
    const titre = `${base}-titre`;
    const charge = useCharge(id);
    const c = charge.data;
    const [edition, setEdition] = useState(false);
    const [geste, setGeste] = useState<Geste | null>(null);
    const [avis, setAvis] = useState<{ texte: string } | null>(null);
    const messageAvis = useRef<HTMLParagraphElement>(null);
    const boutons = useRef<Partial<Record<Geste, HTMLButtonElement | null>>>({});
    const boutonModifier = useRef<HTMLButtonElement>(null);

    // Un geste abouti : l'avis prend le focus. Un geste abandonné : le focus
    // revient au bouton qui l'a ouvert, une fois rendu de nouveau (un effet,
    // pas une image d'animation : celles-ci ne viennent pas dans un onglet
    // en arrière-plan) — ou à « Modifier » si la fiche relue après un refus
    // ne l'a plus (« Suspendre… » devenu « Reprendre… »).
    // La demande est CONSOMMÉE : restée posée, elle reprenait le focus à
    // l'avis du geste suivant, au retour de `geste` à null.
    const [retourVers, setRetourVers] = useState<{ geste: Geste } | null>(null);
    useEffect(() => {
        if (avis) messageAvis.current?.focus();
    }, [avis]);
    useEffect(() => {
        if (retourVers && geste === null) {
            (boutons.current[retourVers.geste] ?? boutonModifier.current)?.focus();
            setRetourVers(null);
        }
    }, [retourVers, geste]);
    const abandonner = () => {
        if (geste) setRetourVers({ geste });
        setGeste(null);
    };
    const ouvrirGeste = (g: Geste) => {
        setAvis(null);
        setGeste(g);
    };
    const reussi = (texte: string) => {
        setGeste(null);
        setAvis({ texte });
    };

    const introuvable = isAxiosError(charge.error) && charge.error.response?.status === 404;
    const repli = () => messageAvis.current ?? document.getElementById(titre);

    return (
        <Surcouche onFermer={onFermer} etiquettePar={titre}>
            <div lang="fr" className="relative">
                <EntetePanneau
                    id={titre}
                    titre={c ? c.libelle : 'Charge récurrente'}
                    sousTitre={
                        c ? (
                            <>
                                {c.type === 'depense' ? 'Dépense' : 'Recette'} récurrente · {periodiciteLisible(c)}
                                <Statut charge={c} />
                            </>
                        ) : undefined
                    }
                    onFermer={onFermer}
                />

                {charge.isError ? (
                    <p className="mt-4 rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">
                        {introuvable ? "Cette charge n'existe pas (ou plus)." : "La charge n'a pas pu être chargée."}
                    </p>
                ) : !c ? (
                    <p className="mt-4 text-sm text-slate-400">Chargement…</p>
                ) : (
                    <div className="mt-4 space-y-5">
                        <div role="status" className="empty:mb-0">
                            {avis && (
                                <p
                                    ref={messageAvis}
                                    tabIndex={-1}
                                    className="rounded-md bg-emerald-50 px-3 py-2 text-sm text-emerald-800 focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-500"
                                >
                                    {avis.texte}
                                </p>
                            )}
                        </div>

                        <Fiche charge={c} />

                        {gestion && (
                            <section aria-labelledby={`${base}-gestes`} className="border-t border-slate-100 pt-4">
                                <h3 id={`${base}-gestes`} className="sr-only">
                                    Gérer la charge
                                </h3>
                                {geste === null ? (
                                    <div className="flex flex-wrap gap-2">
                                        <button
                                            ref={boutonModifier}
                                            type="button"
                                            onClick={() => {
                                                setAvis(null);
                                                setEdition(true);
                                            }}
                                            className="rounded-md border border-slate-300 px-3 py-1.5 text-sm text-slate-700 transition hover:bg-slate-50"
                                        >
                                            Modifier
                                        </button>
                                        {!c.terminee &&
                                            (c.statut === 'suspendue' ? (
                                                <button
                                                    ref={(b) => {
                                                        boutons.current.reprendre = b;
                                                    }}
                                                    type="button"
                                                    onClick={() => ouvrirGeste('reprendre')}
                                                    className="rounded-md border border-slate-300 px-3 py-1.5 text-sm text-slate-700 transition hover:bg-slate-50"
                                                >
                                                    Reprendre…
                                                </button>
                                            ) : (
                                                <button
                                                    ref={(b) => {
                                                        boutons.current.suspendre = b;
                                                    }}
                                                    type="button"
                                                    onClick={() => ouvrirGeste('suspendre')}
                                                    className="rounded-md border border-slate-300 px-3 py-1.5 text-sm text-slate-700 transition hover:bg-slate-50"
                                                >
                                                    Suspendre…
                                                </button>
                                            ))}
                                        {!c.terminee && (
                                            <button
                                                ref={(b) => {
                                                    boutons.current.terminer = b;
                                                }}
                                                type="button"
                                                onClick={() => ouvrirGeste('terminer')}
                                                className="rounded-md border border-slate-300 px-3 py-1.5 text-sm text-slate-700 transition hover:bg-slate-50"
                                            >
                                                Terminer…
                                            </button>
                                        )}
                                        {c.supprimable && (
                                            <button
                                                ref={(b) => {
                                                    boutons.current.supprimer = b;
                                                }}
                                                type="button"
                                                onClick={() => ouvrirGeste('supprimer')}
                                                className="rounded-md border border-red-200 px-3 py-1.5 text-sm text-red-600 transition hover:bg-red-50"
                                            >
                                                Supprimer…
                                            </button>
                                        )}
                                    </div>
                                ) : geste === 'supprimer' ? (
                                    <ConfirmerSuppression
                                        charge={c}
                                        onAbandon={abandonner}
                                        onSupprimee={() => onSupprimee(c.libelle)}
                                    />
                                ) : (
                                    <GesteDate
                                        key={geste}
                                        geste={geste}
                                        charge={c}
                                        onAbandon={abandonner}
                                        onReussi={reussi}
                                    />
                                )}
                                {!c.supprimable && geste === null && (
                                    <p className="mt-2 text-xs text-slate-500">
                                        {c.nombre_paiements} échéance{c.nombre_paiements > 1 ? 's' : ''} payée{c.nombre_paiements > 1 ? 's' : ''} : la
                                        charge ne se supprime pas, elle se termine par une date de fin.
                                    </p>
                                )}
                            </section>
                        )}

                        <section aria-labelledby={`${base}-echeancier`} className="space-y-2">
                            <h3 id={`${base}-echeancier`} tabIndex={-1} className="text-sm font-medium text-slate-900 focus:outline-none">
                                Échéancier
                            </h3>
                            <p className="text-xs text-slate-500">
                                Du {dateFr(c.echeancier.du)} au {dateFr(c.echeancier.au)} — retards des 12 derniers mois au plus, à venir sur les 13
                                semaines du prévisionnel.
                            </p>
                            <EcheancesCharges
                                echeances={c.echeancier.data}
                                gestion={gestion}
                                legende={`Échéances de « ${c.libelle} »`}
                                vide="Aucune échéance sur cette période."
                                lienOperation={lienOperation}
                                titreRepli={() => document.getElementById(`${base}-echeancier`)}
                            />
                        </section>
                    </div>
                )}
            </div>

            {edition && c && (
                <FormulaireCharge
                    charge={c}
                    retourFocus={repli}
                    onFermer={() => setEdition(false)}
                    onEnregistree={(m) => {
                        setEdition(false);
                        setAvis({ texte: `Charge « ${m.libelle} » modifiée — ${periodiciteLisible(m)}, ${formatMAD(m.montant)}.` });
                    }}
                />
            )}
        </Surcouche>
    );
}

/** Active, suspendue, terminée : en mots. */
function Statut({ charge }: { charge: ChargeRecurrente }) {
    if (charge.terminee) {
        return <span className="ms-1.5 rounded bg-slate-100 px-1.5 py-0.5 text-xs font-medium text-slate-600">Terminée</span>;
    }
    if (charge.statut === 'suspendue') {
        return <span className="ms-1.5 rounded bg-amber-50 px-1.5 py-0.5 text-xs font-medium text-amber-800">Suspendue</span>;
    }

    return null;
}

/** Ce que la charge prévoit. */
function Fiche({ charge: c }: { charge: ChargeRecurrenteDetail }) {
    const categories = useCategoriesOperation(c.type);
    const categorie = categories.data?.find((x) => x.cle === c.categorie) ?? null;
    const montant = Math.round(parseFloat(c.montant) * 100);
    const ventilation = c.taux_tva ? ventiler(montant, c.taux_tva) : null;
    const suspensionEnCours = c.suspensions.find((s) => s.au === null);

    return (
        <dl className="grid gap-x-4 gap-y-3 sm:grid-cols-2">
            <Ligne terme="Montant prévu (TTC)">
                <span className="font-semibold tabular-nums">{formatMAD(c.montant)}</span>
                {ventilation && (
                    <span className="block text-xs text-slate-500">
                        HT {formatMAD(ventilation.ht / 100)} + TVA {c.taux_tva} % {formatMAD(ventilation.tva / 100)}
                    </span>
                )}
            </Ligne>
            <Ligne terme="Prochaine échéance">
                {c.prochaine_echeance ? (
                    <>
                        {dateFr(c.prochaine_echeance.date)} <span className="text-slate-500">· {c.prochaine_echeance.libelle_periode}</span>
                    </>
                ) : (
                    <span className="text-slate-500">aucune</span>
                )}
                {c.en_retard.nombre > 0 && (
                    <span className="block text-xs font-medium text-red-700">
                        {c.en_retard.nombre} en retard · {formatMAD(c.en_retard.montant)}
                    </span>
                )}
            </Ligne>
            <Ligne terme="Imputation">
                {c.compte_contrepartie ? (
                    <>
                        <span className="font-mono text-xs">{c.compte_contrepartie.code}</span> {c.compte_contrepartie.label}
                    </>
                ) : (
                    <>
                        {categorie?.label ?? c.categorie}
                        {categorie?.compte && <span className="block font-mono text-xs text-slate-500">{categorie.compte.code}</span>}
                    </>
                )}
            </Ligne>
            <Ligne terme={c.type === 'depense' ? 'Payée par' : 'Reçue par'}>
                {MODES_OPERATION[c.mode] ?? c.mode}
                <span className="block text-xs text-slate-500">
                    {c.type === 'recette' && c.mode === 'cheque'
                        ? 'chèques à encaisser (5111), puis remise en banque'
                        : c.compte_tresorerie
                          ? c.compte_tresorerie.libelle
                          : c.mode === 'especes'
                            ? 'la caisse par défaut'
                            : 'la banque par défaut'}
                </span>
            </Ligne>
            {c.tiers && <Ligne terme="Tiers">{c.tiers.name}</Ligne>}
            <Ligne terme="Période">
                {c.date_fin ? `Du ${dateFr(c.date_debut)} au ${dateFr(c.date_fin)}` : `Depuis le ${dateFr(c.date_debut)}, sans fin`}
            </Ligne>
            {c.suspensions.length > 0 && (
                <Ligne terme="Suspensions" large>
                    <ul className="space-y-0.5">
                        {c.suspensions.map((s) => (
                            <li key={s.du}>
                                {s.au ? `Du ${dateFr(s.du)} au ${dateFr(s.au)}` : `Depuis le ${dateFr(s.du)}`}
                                {s === suspensionEnCours && <span className="text-amber-700"> (en cours)</span>}
                            </li>
                        ))}
                    </ul>
                </Ligne>
            )}
            {c.notes && (
                <Ligne terme="Notes" large>
                    <span className="whitespace-pre-line">{c.notes}</span>
                </Ligne>
            )}
            <Ligne terme="Paiements" large>
                {c.nombre_paiements === 0 ? 'Aucun pour le moment' : `${c.nombre_paiements} échéance${c.nombre_paiements > 1 ? 's' : ''} réglée${c.nombre_paiements > 1 ? 's' : ''}`}
                {c.cree_par && <span className="block text-xs text-slate-500">Créée par {c.cree_par.name}{c.created_at && ` le ${dateFr(c.created_at.slice(0, 10))}`}</span>}
            </Ligne>
        </dl>
    );
}

/** Suspendre, reprendre ou terminer : une date, et le geste. */
function GesteDate({
    geste,
    charge,
    onAbandon,
    onReussi,
}: {
    geste: Exclude<Geste, 'supprimer'>;
    charge: ChargeRecurrente;
    onAbandon: () => void;
    onReussi: (texte: string) => void;
}) {
    const queryClient = useQueryClient();
    const base = useId();
    const e = useErreursFormulaire<'date'>(base, ['date']);
    const suspension = charge.suspensions.find((s) => s.au === null);
    const [date, setDate] = useState(aujourdHui());
    const champ = useRef<HTMLInputElement>(null);

    // Le champ prend le focus à l'ouverture : c'est la seule chose à décider.
    useEffect(() => champ.current?.focus(), []);

    const textes = {
        suspendre: {
            libelle: 'Suspendre à partir du',
            aide: 'Plus aucune échéance due à partir de ce jour, jusqu\'à la reprise. Celles d\'avant restent dues ; celles de la suspension ne reviendront pas en retard.',
            bouton: 'Suspendre la charge',
        },
        reprendre: {
            libelle: 'Reprendre à partir du',
            aide: `Suspendue depuis le ${dateFr(suspension?.du ?? null)}. Les échéances à partir de ce jour redeviennent dues ; celles de la suspension restent sans objet.`,
            bouton: 'Reprendre la charge',
        },
        terminer: {
            libelle: 'Dernier jour de la charge',
            aide: "Plus aucune échéance après cette date. Celles d'avant restent dues ou payées ; « Modifier » la prolonge.",
            bouton: 'Terminer la charge',
        },
    }[geste];

    const agir = useMutation({
        mutationFn: async () => {
            const url = `/tresorerie/charges/${charge.id}`;

            return geste === 'terminer'
                ? (await api.put<{ data: ChargeRecurrente }>(url, { date_fin: date }, EN_FRANCAIS)).data.data
                : (await api.post<{ data: ChargeRecurrente }>(`${url}/${geste}`, { date }, EN_FRANCAIS)).data.data;
        },
        onSuccess: (c) => {
            invaliderPrevisionnel(queryClient);
            onReussi(
                geste === 'suspendre'
                    ? `Charge suspendue à partir du ${dateFr(date)}.`
                    : geste === 'reprendre'
                      ? `Charge reprise à partir du ${dateFr(date)}${c.prochaine_echeance ? ` — prochaine échéance le ${dateFr(c.prochaine_echeance.date)}` : ''}.`
                      : `Charge terminée : dernière échéance possible le ${dateFr(date)}.`,
            );
        },
        // « date_fin » (terminer) s'affiche sous le seul champ de date. Un refus
        // qui dit que la charge a changé ailleurs (« déjà suspendue ») : la
        // fiche se relit derrière le message.
        onError: (err) => {
            e.refus(err, "Le geste n'a pas pu être enregistré.", { date_fin: 'date' });
            relireApresRefus(queryClient, err);
        },
    });

    const envoyer = (ev: FormEvent) => {
        ev.preventDefault();
        if (agir.isPending) return;
        if (!/^\d{4}-\d{2}-\d{2}$/.test(date)) {
            e.bloquer({ date: 'Saisissez une date.' });
            return;
        }
        if (geste === 'terminer' && date < charge.date_debut) {
            e.bloquer({ date: `La charge commence le ${dateFr(charge.date_debut)} : elle se termine au plus tôt ce jour-là.` });
            return;
        }
        e.vider();
        agir.mutate();
    };

    return (
        <form onSubmit={envoyer} noValidate className="relative space-y-3 rounded-lg border border-slate-200 p-3">
            <p aria-live="polite" className="sr-only">
                {e.annonce}
            </p>
            <div>
                <label htmlFor={e.idChamp('date')} className={LIBELLE}>
                    {textes.libelle}
                </label>
                <p id={`${base}-aide`} className="mb-1.5 text-xs text-slate-500">
                    {textes.aide}
                </p>
                <input
                    ref={champ}
                    {...e.aria('date', `${base}-aide`)}
                    type="date"
                    name="date"
                    min={geste === 'reprendre' ? suspension?.du : geste === 'terminer' ? charge.date_debut : undefined}
                    value={date}
                    onChange={(ev) => {
                        setDate(ev.target.value);
                        e.effacer('date');
                    }}
                    className={`${CHAMP} ${e.bordure('date')} sm:w-auto`}
                />
                {e.message('date')}
            </div>
            {e.erreurGenerale && (
                <p role="alert" className="rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">
                    {e.erreurGenerale}
                </p>
            )}
            <div className="flex flex-wrap gap-2">
                <button
                    type="submit"
                    disabled={agir.isPending}
                    className="rounded-md bg-emerald-600 px-3 py-1.5 text-sm font-medium text-white transition hover:bg-emerald-700 disabled:opacity-60"
                >
                    {agir.isPending ? 'Enregistrement…' : textes.bouton}
                </button>
                <button
                    type="button"
                    onClick={onAbandon}
                    className="rounded-md border border-slate-300 px-3 py-1.5 text-sm text-slate-600 transition hover:bg-slate-50"
                >
                    Annuler
                </button>
            </div>
        </form>
    );
}

/** Supprimer une charge jamais payée : la question ici, le bouton SÛR focalisé. */
function ConfirmerSuppression({ charge, onAbandon, onSupprimee }: { charge: ChargeRecurrente; onAbandon: () => void; onSupprimee: () => void }) {
    const queryClient = useQueryClient();
    const base = useId();
    const garder = useRef<HTMLButtonElement>(null);
    const [erreur, setErreur] = useState<string | null>(null);

    useEffect(() => garder.current?.focus(), []);

    const supprimer = useMutation({
        mutationFn: async () => api.delete(`/tresorerie/charges/${charge.id}`, EN_FRANCAIS),
        onSuccess: () => {
            // Tout ce que la charge nourrissait se relit, sauf sa propre fiche,
            // qui se ferme : relue, elle répondrait 404.
            queryClient.invalidateQueries({
                predicate: (q) =>
                    q.queryKey[0] === 'dashboard' ||
                    (q.queryKey[0] === 'tresorerie' && !(q.queryKey[1] === 'charge' && q.queryKey[2] === charge.id)),
            });
            onSupprimee();
        },
        // Refusée parce qu'un paiement est arrivé entre-temps : la fiche se
        // relit (« Paiements », « Supprimer… ») derrière le message.
        onError: (err) => {
            setErreur(messageDeRefus(err, "La charge n'a pas pu être supprimée."));
            relireApresRefus(queryClient, err);
        },
    });

    return (
        <div className="space-y-3 rounded-lg border border-red-200 bg-red-50/40 p-3">
            <div id={`${base}-question`} className="space-y-1 text-sm text-slate-700">
                <p className="font-medium text-slate-900">Supprimer « {charge.libelle} » ?</p>
                <p>
                    Aucune échéance n'a été payée : rien n'est au grand livre. La charge, son échéancier
                    {charge.en_retard.nombre > 0 ? ` (dont ${charge.en_retard.nombre} en retard)` : ''} et ses échéances ignorées disparaissent du
                    prévisionnel. C'est définitif.
                </p>
            </div>
            {erreur && (
                <p role="alert" className="rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">
                    {erreur}
                </p>
            )}
            <div className="flex flex-wrap gap-2">
                <button
                    ref={garder}
                    type="button"
                    aria-describedby={`${base}-question`}
                    onClick={onAbandon}
                    className="rounded-md bg-emerald-600 px-3 py-1.5 text-sm font-medium text-white transition hover:bg-emerald-700"
                >
                    Garder la charge
                </button>
                <button
                    type="button"
                    disabled={supprimer.isPending}
                    onClick={() => supprimer.mutate()}
                    className="rounded-md border border-red-300 bg-white px-3 py-1.5 text-sm font-medium text-red-700 transition hover:bg-red-50 disabled:opacity-60"
                >
                    {supprimer.isPending ? 'Suppression…' : 'Supprimer définitivement'}
                </button>
            </div>
        </div>
    );
}
