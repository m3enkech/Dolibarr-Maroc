import { useEffect, useId, useRef, useState, type FormEvent, type ReactNode } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { isAxiosError } from 'axios';
import { Link } from 'react-router-dom';
import Surcouche from '@/components/Surcouche';
import { api } from '@/lib/api';
import { useAuth } from '@/lib/auth';
import { formatMAD } from '@/lib/format';
import {
    aujourdHui,
    cleCheque,
    dateFr,
    EN_FRANCAIS,
    estChequeEnTransit,
    invaliderOperations,
    libellePeriode,
    MODES_OPERATION,
    NATURES_VIREMENT,
    TYPES_OPERATION,
} from '@/pages/tresorerie/commun';
import { CHAMP, EntetePanneau, LIBELLE, useErreursFormulaire } from '@/pages/tresorerie/useErreursFormulaire';
import type { OperationTresorerieDetail } from '@/types';

type Champ = 'date' | 'motif';
const ORDRE: Champ[] = ['date', 'motif'];

/** Une ligne de la fiche : rien n'est affiché pour une valeur absente. */
function Ligne({ terme, children }: { terme: string; children: ReactNode }) {
    return (
        <div className="min-w-0">
            <dt className="text-xs text-slate-500">{terme}</dt>
            <dd className="mt-0.5 break-words text-sm text-slate-800">{children}</dd>
        </div>
    );
}

/**
 * Le détail d'une opération de trésorerie — sa pièce, ses écritures, les
 * chèques d'une remise — et son ANNULATION.
 *
 * ANNULER, C'EST CONTRE-PASSER. Rien ne se supprime : une seconde écriture,
 * au même journal, aux mêmes comptes, débit et crédit inversés, annule
 * l'effet de la première, qui reste au grand livre. La confirmation le dit
 * avant le geste, et le bouton SÛR (« Garder ») a le focus — la question est
 * lue avec lui. Elle se pose ici, dans le panneau, pas par window.confirm :
 * elle porte une date et un motif.
 *
 * CE QUI EMPÊCHE D'ANNULER vient du serveur (`raison_non_annulable` : déjà
 * annulée, pointée sur un relevé, lettrée, exercice clôturé) et s'affiche à
 * la place du bouton, avec ce qu'il faut faire.
 */
export default function DetailOperation({
    id,
    confirmerDAbord = false,
    lienOperation,
    lienCharge,
    onFermer,
    onAnnulee,
    retourFocus,
}: {
    id: number;
    /** Ouvert par « Annuler » d'une ligne du journal : la confirmation d'emblée. */
    confirmerDAbord?: boolean;
    /** Le lien vers une autre opération (le bordereau qui porte un chèque aujourd'hui). */
    lienOperation: (id: number) => string;
    /** La fiche de la charge récurrente dont cette dépense (ou recette) a payé une échéance. */
    lienCharge?: (id: number) => string;
    onFermer: () => void;
    onAnnulee?: (operation: OperationTresorerieDetail) => void;
    /** Repère où rendre le focus si l'ouvreur a disparu (voir Surcouche). */
    retourFocus?: () => HTMLElement | null;
}) {
    const { can } = useAuth();
    const gestion = can('compta', 'write');
    const queryClient = useQueryClient();
    const base = useId();
    const titre = `${base}-titre`;
    const e = useErreursFormulaire<Champ>(base, ORDRE);

    const detail = useQuery({
        queryKey: ['tresorerie', 'operation', id],
        queryFn: async () => (await api.get<{ data: OperationTresorerieDetail }>(`/tresorerie/operations/${id}`, EN_FRANCAIS)).data.data,
        retry: (echecs, err) => (isAxiosError(err) && err.response !== undefined ? false : echecs < 1),
    });
    const op = detail.data;

    const [confirmer, setConfirmer] = useState(confirmerDAbord && gestion);
    const [date, setDate] = useState<string | null>(null);
    const [motif, setMotif] = useState('');
    const [annulee, setAnnulee] = useState<string | null>(null);

    // Sans date tapée : aujourd'hui, ou le jour de l'opération si elle est
    // datée d'avance — la règle du serveur, affichée telle quelle.
    const dateParDefaut = op ? (op.date > aujourdHui() ? op.date : aujourdHui()) : aujourdHui();
    const dateAnnulation = op?.type === 'ouverture' ? op.date : (date ?? dateParDefaut);

    // La confirmation ouverte : focus sur « Garder » (la question est lue
    // avec lui). Refermée sans annuler : retour sur le bouton qui l'a ouverte.
    const boutonGarder = useRef<HTMLButtonElement>(null);
    const boutonAnnuler = useRef<HTMLButtonElement>(null);
    const messageAnnulee = useRef<HTMLParagraphElement>(null);
    const confirmationAvant = useRef(false);
    const peutAnnuler = Boolean(op?.annulable && gestion);
    useEffect(() => {
        if (confirmer && peutAnnuler) {
            boutonGarder.current?.focus();
        } else if (!confirmer && confirmationAvant.current) {
            (annulee ? messageAnnulee.current : boutonAnnuler.current)?.focus();
        }
        confirmationAvant.current = confirmer && peutAnnuler;
    }, [confirmer, peutAnnuler, annulee]);

    const annuler = useMutation({
        mutationFn: async () =>
            (
                await api.post<{ data: OperationTresorerieDetail }>(
                    `/tresorerie/operations/${id}/annuler`,
                    {
                        ...(op?.type !== 'ouverture' ? { date: dateAnnulation } : {}),
                        ...(motif.trim() !== '' ? { motif: motif.trim() } : {}),
                    },
                    EN_FRANCAIS,
                )
            ).data.data,
        onSuccess: (resultat) => {
            queryClient.setQueryData(['tresorerie', 'operation', id], resultat);
            invaliderOperations(queryClient);
            const contre = resultat.annulation?.ecriture;
            setAnnulee(`Opération annulée : contre-passation ${contre?.numero ?? ''} du ${dateFr(resultat.annulation?.date)}.`);
            setConfirmer(false);
            onAnnulee?.(resultat);
        },
        onError: (err) => e.refus(err, "L'annulation a échoué."),
    });

    const envoyer = (ev: FormEvent) => {
        ev.preventDefault();
        if (op?.type !== 'ouverture' && !/^\d{4}-\d{2}-\d{2}$/.test(dateAnnulation)) {
            e.bloquer({ date: "Saisissez la date de l'annulation." });
            return;
        }
        if (op && op.type !== 'ouverture' && dateAnnulation < op.date) {
            e.bloquer({ date: `L'annulation se date au plus tôt du jour de l'opération (${dateFr(op.date)}).` });
            return;
        }
        // Ni dans le futur (règle du serveur) : l'opération serait « annulée »
        // dès aujourd'hui, le grand livre la porterait encore jusque-là.
        if (op && op.type !== 'ouverture' && dateAnnulation > dateParDefaut) {
            e.bloquer({ date: `L'annulation se date au plus tard du ${dateFr(dateParDefaut)} : une contre-passation ne s'anticipe pas.` });
            return;
        }
        e.vider();
        annuler.mutate();
    };

    const introuvable = isAxiosError(detail.error) && detail.error.response?.status === 404;
    const lienTiers = (t: { id: number; name: string }) =>
        can('tiers') ? (
            <Link to={`/tiers/${t.id}`} className="text-emerald-700 hover:underline">
                {t.name}
            </Link>
        ) : (
            t.name
        );

    return (
        <Surcouche onFermer={onFermer} etiquettePar={titre} retourFocus={retourFocus}>
            <div lang="fr" className="relative">
                <p aria-live="polite" className="sr-only">
                    {e.annonce}
                </p>
                <EntetePanneau
                    id={titre}
                    titre={op ? `${TYPES_OPERATION[op.type]} ${op.code}` : 'Opération de trésorerie'}
                    sousTitre={
                        op ? (
                            <>
                                {dateFr(op.date)}
                                {op.statut === 'annulee' && (
                                    <>
                                        {' '}
                                        <span className="ms-1.5 rounded bg-red-50 px-1.5 py-0.5 text-xs font-medium text-red-700">Annulée</span>
                                    </>
                                )}
                            </>
                        ) : undefined
                    }
                    onFermer={onFermer}
                />

                {detail.isError ? (
                    <p className="mt-4 rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">
                        {introuvable ? "Cette opération n'existe pas (ou plus)." : "L'opération n'a pas pu être chargée."}
                    </p>
                ) : !op ? (
                    <p className="mt-4 text-sm text-slate-400">Chargement…</p>
                ) : (
                    <div className="mt-4 space-y-5">
                        {annulee && (
                            <p ref={messageAnnulee} tabIndex={-1} role="status" className="rounded-md bg-emerald-50 px-3 py-2 text-sm text-emerald-800 focus:outline-none">
                                {annulee}
                            </p>
                        )}

                        <dl className="grid gap-x-4 gap-y-3 sm:grid-cols-2">
                            <Ligne terme={op.type === 'remise' ? 'Total remis' : 'Montant'}>
                                <span className="font-semibold tabular-nums">{formatMAD(op.montant)}</span>
                                {op.taux_tva ? (
                                    <span className="block text-xs text-slate-500">
                                        HT {formatMAD(op.montant_ht)} + TVA {op.taux_tva} % {formatMAD(op.montant_tva)}
                                    </span>
                                ) : null}
                            </Ligne>
                            {op.type === 'virement' ? (
                                <Ligne terme={op.nature_virement ? NATURES_VIREMENT[op.nature_virement] : 'Virement'}>
                                    {/* La flèche est muette ; « vers » est lu (positionné : sr-only sous la ligne). */}
                                    <span className="relative">
                                        {op.compte_tresorerie?.libelle ?? '—'} <span aria-hidden="true">→</span>
                                        <span className="sr-only"> vers </span> {op.compte_tresorerie_destination?.libelle ?? '—'}
                                    </span>
                                </Ligne>
                            ) : estChequeEnTransit(op) ? (
                                // Recette reçue par chèque : pas de banque avant le bordereau.
                                <Ligne terme="Chèque reçu">
                                    {op.remise ? (
                                        <>
                                            Remis en banque par{' '}
                                            <Link to={lienOperation(op.remise.id)} replace className="text-emerald-700 hover:underline">
                                                {op.remise.code}
                                            </Link>
                                        </>
                                    ) : op.remis_hors_bordereau ? (
                                        'Remis en banque par une écriture manuelle'
                                    ) : op.statut === 'annulee' ? (
                                        'Chèques à encaisser (5111)'
                                    ) : (
                                        <span className="text-amber-700">En attente de remise — chèques à encaisser (5111)</span>
                                    )}
                                </Ligne>
                            ) : (
                                <Ligne
                                    terme={
                                        op.type === 'depense'
                                            ? 'Payée depuis'
                                            : op.type === 'ouverture'
                                              ? 'Compte'
                                              : op.type === 'remise'
                                                ? 'Remise sur'
                                                : 'Reçue sur'
                                    }
                                >
                                    {op.compte_tresorerie?.libelle ?? '—'}
                                </Ligne>
                            )}
                            {op.compte_contrepartie && (
                                <Ligne terme={op.type === 'ouverture' ? "Compte d'attente" : 'Contrepartie'}>
                                    <span className="font-mono text-xs">{op.compte_contrepartie.code}</span> {op.compte_contrepartie.label}
                                </Ligne>
                            )}
                            {op.type === 'ouverture' && op.sens && (
                                <Ligne terme="Sens">{op.sens === 'crediteur' ? 'Créditeur (découvert)' : "Débiteur (de l'argent sur le compte)"}</Ligne>
                            )}
                            {op.mode && op.type !== 'ouverture' && <Ligne terme="Mode">{MODES_OPERATION[op.mode] ?? op.mode}</Ligne>}
                            {op.tiers && <Ligne terme="Tiers">{lienTiers(op.tiers)}</Ligne>}
                            {op.charge_recurrente && (
                                <Ligne terme={op.charge_recurrente.type === 'recette' ? 'Recette récurrente' : 'Charge récurrente'}>
                                    {lienCharge ? (
                                        <Link to={lienCharge(op.charge_recurrente.id)} className="text-emerald-700 hover:underline">
                                            {op.charge_recurrente.libelle}
                                        </Link>
                                    ) : (
                                        op.charge_recurrente.libelle
                                    )}
                                    {op.periode && <span className="block text-xs text-slate-500">échéance : {libellePeriode(op.periode)}</span>}
                                    {/* Annulée, l'opération ne paie plus rien : l'échéance est de nouveau due. */}
                                    {op.statut === 'annulee' && <span className="block text-xs text-amber-700">échéance de nouveau due</span>}
                                </Ligne>
                            )}
                            {op.reference && <Ligne terme="Référence">{op.reference}</Ligne>}
                            {op.type === 'remise' && (
                                <Ligne terme="Chèques">
                                    {op.nombre_cheques ?? 0} chèque{(op.nombre_cheques ?? 0) > 1 ? 's' : ''}
                                    {op.montant_hors_pieces && <span className="block text-xs text-slate-500">+ antérieurs : {formatMAD(op.montant_hors_pieces)}</span>}
                                </Ligne>
                            )}
                            {op.libelle && (
                                <div className="min-w-0 sm:col-span-2">
                                    <dt className="text-xs text-slate-500">Libellé</dt>
                                    <dd className="mt-0.5 break-words text-sm text-slate-800">{op.libelle}</dd>
                                </div>
                            )}
                            <div className="min-w-0 sm:col-span-2">
                                <dt className="text-xs text-slate-500">Saisie</dt>
                                <dd className="mt-0.5 text-sm text-slate-600">
                                    {op.cree_par ? `par ${op.cree_par.name}` : 'automatiquement'}
                                    {op.created_at && ` le ${dateFr(op.created_at.slice(0, 10))}`}
                                </dd>
                            </div>
                            {op.annulation && (
                                <div className="min-w-0 sm:col-span-2">
                                    <dt className="text-xs text-slate-500">Annulation</dt>
                                    <dd className="mt-0.5 text-sm text-slate-800">
                                        Le {dateFr(op.annulation.date)}
                                        {op.annulation.par && ` par ${op.annulation.par.name}`}
                                        {op.annulation.ecriture?.numero && ` — contre-passation ${op.annulation.ecriture.numero}`}
                                        {op.annulation.motif && <span className="block text-slate-600">Motif : {op.annulation.motif}</span>}
                                    </dd>
                                </div>
                            )}
                        </dl>

                        {op.type === 'remise' && op.cheques.length > 0 && <ChequesRemise op={op} lienOperation={lienOperation} />}

                        {op.ecritures.map((ecriture) => (
                            <EcritureDetaillee key={ecriture.id} ecriture={ecriture} />
                        ))}

                        {/* L'annulation : la raison qui l'empêche, ou le bouton, ou la confirmation. */}
                        {gestion && op.statut === 'valide' && (
                            <section aria-labelledby={`${base}-annulation`} className="border-t border-slate-100 pt-4">
                                <h3 id={`${base}-annulation`} className="sr-only">
                                    Annulation
                                </h3>
                                {!op.annulable ? (
                                    <p className="rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900">{op.raison_non_annulable}</p>
                                ) : !confirmer ? (
                                    <button
                                        ref={boutonAnnuler}
                                        type="button"
                                        onClick={() => setConfirmer(true)}
                                        className="rounded-md border border-red-200 px-3 py-2 text-sm text-red-600 transition hover:bg-red-50"
                                    >
                                        Annuler l'opération…
                                    </button>
                                ) : (
                                    <form onSubmit={envoyer} noValidate className="space-y-3">
                                        <div id={`${base}-question`} className="space-y-1 text-sm text-slate-700">
                                            <p className="font-medium text-slate-900">Annuler {op.code} ?</p>
                                            <p>
                                                Rien n'est supprimé : une écriture de <strong>contre-passation</strong> est passée au journal{' '}
                                                {op.ecriture?.journal ?? 'BQ'} — mêmes comptes, débit et crédit inversés. L'écriture d'origine{' '}
                                                {op.ecriture?.numero} reste au grand livre ; les deux s'annulent dans les soldes.
                                            </p>
                                            {op.type === 'remise' && <p>Les chèques du bordereau redeviennent à remettre (compte 5111).</p>}
                                            {op.charge_recurrente && (
                                                <p>
                                                    L'échéance qu'elle payait — « {op.charge_recurrente.libelle} »
                                                    {op.periode ? `, ${libellePeriode(op.periode)}` : ''} — redevient due.
                                                </p>
                                            )}
                                            {op.type === 'ouverture' && <p>Un solde d'ouverture se contre-passe à sa propre date, le {dateFr(op.date)}.</p>}
                                        </div>

                                        {op.type !== 'ouverture' && (
                                            <div className="grid gap-3 sm:grid-cols-2">
                                                <div className="min-w-0">
                                                    <label htmlFor={e.idChamp('date')} className={LIBELLE}>
                                                        Date de l'annulation
                                                    </label>
                                                    <input
                                                        {...e.aria('date')}
                                                        name="date"
                                                        type="date"
                                                        min={op.date}
                                                        max={dateParDefaut}
                                                        value={dateAnnulation}
                                                        onChange={(ev) => {
                                                            setDate(ev.target.value);
                                                            e.effacer('date');
                                                        }}
                                                        className={`${CHAMP} ${e.bordure('date')}`}
                                                    />
                                                    {e.message('date')}
                                                </div>
                                                <div className="min-w-0">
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
                                                        placeholder="Saisie en double, erreur de montant…"
                                                        className={`${CHAMP} ${e.bordure('motif')}`}
                                                    />
                                                    {e.message('motif')}
                                                </div>
                                            </div>
                                        )}
                                        {op.type === 'ouverture' && (
                                            <div>
                                                <label htmlFor={e.idChamp('motif')} className={LIBELLE}>
                                                    Motif <span className="font-normal text-slate-500">(facultatif)</span>
                                                </label>
                                                <input
                                                    {...e.aria('motif')}
                                                    name="motif"
                                                    maxLength={255}
                                                    value={motif}
                                                    onChange={(ev) => setMotif(ev.target.value)}
                                                    className={`${CHAMP} ${e.bordure('motif')}`}
                                                />
                                                {e.message('motif')}
                                            </div>
                                        )}

                                        {e.erreurGenerale && (
                                            <p role="alert" className="rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">
                                                {e.erreurGenerale}
                                            </p>
                                        )}

                                        <div className="flex flex-wrap items-center gap-2">
                                            <button
                                                ref={boutonGarder}
                                                type="button"
                                                aria-describedby={`${base}-question`}
                                                onClick={() => {
                                                    e.vider();
                                                    setConfirmer(false);
                                                }}
                                                className="rounded-md bg-emerald-600 px-4 py-2 text-sm font-medium text-white transition hover:bg-emerald-700"
                                            >
                                                Garder l'opération
                                            </button>
                                            <button
                                                type="submit"
                                                disabled={annuler.isPending}
                                                className="rounded-md border border-red-300 px-4 py-2 text-sm font-medium text-red-700 transition hover:bg-red-50 disabled:opacity-60"
                                            >
                                                {annuler.isPending ? 'Contre-passation…' : 'Contre-passer'}
                                            </button>
                                        </div>
                                    </form>
                                )}
                            </section>
                        )}
                    </div>
                )}
            </div>
        </Surcouche>
    );
}

/** Une écriture de l'opération : ses lignes, dans un tableau qui défile s'il le faut. */
function EcritureDetaillee({ ecriture }: { ecriture: OperationTresorerieDetail['ecritures'][number] }) {
    const id = useId();

    return (
        <div
            tabIndex={0}
            role="region"
            aria-labelledby={id}
            className="overflow-x-auto rounded-lg border border-slate-200 focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-500"
        >
            <table className="w-full text-sm">
                <caption id={id} className="border-b border-slate-200 bg-slate-50 px-3 py-2 text-start text-xs text-slate-600">
                    <span className="font-medium text-slate-800">
                        {ecriture.role === 'annulation' ? 'Contre-passation' : 'Écriture'} {ecriture.numero}
                    </span>{' '}
                    · journal {ecriture.journal} · {dateFr(ecriture.date)}
                </caption>
                <thead className="text-xs text-slate-500">
                    <tr>
                        <th scope="col" className="px-3 py-1.5 text-start font-medium">
                            Compte
                        </th>
                        <th scope="col" className="px-3 py-1.5 text-end font-medium">
                            Débit
                        </th>
                        <th scope="col" className="px-3 py-1.5 text-end font-medium">
                            Crédit
                        </th>
                    </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                    {ecriture.lignes.map((l) => (
                        <tr key={l.id} className="align-top">
                            <td className="min-w-40 px-3 py-1.5">
                                <span className="font-mono text-xs text-slate-700">{l.compte.code}</span>{' '}
                                <span className="text-slate-700">{l.compte.label}</span>
                                {l.libelle && <span className="block text-xs text-slate-500">{l.libelle}</span>}
                            </td>
                            <td className="whitespace-nowrap px-3 py-1.5 text-end tabular-nums">{parseFloat(l.debit) !== 0 ? formatMAD(l.debit) : ''}</td>
                            <td className="whitespace-nowrap px-3 py-1.5 text-end tabular-nums">{parseFloat(l.credit) !== 0 ? formatMAD(l.credit) : ''}</td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

/** Les chèques d'un bordereau tel qu'il a été saisi, et où chacun en est aujourd'hui. */
function ChequesRemise({ op, lienOperation }: { op: OperationTresorerieDetail; lienOperation: (id: number) => string }) {
    const { can } = useAuth();
    const id = useId();

    return (
        <section aria-labelledby={id}>
            <h3 id={id} className="mb-2 text-sm font-medium text-slate-900">
                Chèques du bordereau
            </h3>
            <ul className="divide-y divide-slate-100 rounded-lg border border-slate-200 text-sm">
                {op.cheques.map((c) => (
                    <li key={cleCheque(c)} className="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5 px-3 py-2">
                        <span className="min-w-0">
                            <span className="font-medium text-slate-800">
                                {c.tiers?.name ?? (c.piece?.type === 'operation' ? c.piece.libelle : null) ?? 'Client'}
                            </span>
                            <span className="block text-xs text-slate-500">
                                {c.reference ? `N° ${c.reference}` : 'Sans n°'} · reçu le {dateFr(c.date)}
                                {c.piece?.type === 'operation' ? (
                                    // Une recette hors facture : sa pièce est une opération de trésorerie.
                                    <>
                                        {' · '}
                                        <Link to={lienOperation(c.piece.id)} replace className="text-emerald-700 hover:underline">
                                            {c.piece.code}
                                        </Link>
                                    </>
                                ) : (
                                    c.piece &&
                                    (can('ventes') ? (
                                        <>
                                            {' · '}
                                            <Link to={`/ventes/${c.piece.id}`} className="text-emerald-700 hover:underline">
                                                {c.piece.code}
                                            </Link>
                                        </>
                                    ) : (
                                        ` · ${c.piece.code}`
                                    ))
                                )}
                            </span>
                            <span className="block text-xs">
                                {c.remise_id === op.id ? (
                                    <span className="text-emerald-700">porté par ce bordereau</span>
                                ) : c.remis_hors_bordereau ? (
                                    <span className="text-slate-600">remis depuis par une écriture manuelle</span>
                                ) : c.remise_id === null ? (
                                    <span className="text-amber-700">en attente de remise (5111)</span>
                                ) : (
                                    <Link to={lienOperation(c.remise_id)} replace className="text-emerald-700 hover:underline">
                                        remis depuis par un autre bordereau
                                    </Link>
                                )}
                            </span>
                        </span>
                        <span className="tabular-nums text-slate-800">{formatMAD(c.montant)}</span>
                    </li>
                ))}
            </ul>
        </section>
    );
}
