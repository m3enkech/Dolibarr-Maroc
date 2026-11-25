import { useEffect, useId, useRef, useState, type FormEvent } from 'react';
import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import Surcouche from '@/components/Surcouche';
import { api } from '@/lib/api';
import { formatMAD } from '@/lib/format';
import { aujourdHui, centimesVersMontant, cleCheque, dateFr, EN_FRANCAIS, invaliderOperations, lireCentimes } from '@/pages/tresorerie/commun';
import { OptionsComptes, parDefaut, useComptesTresorerie } from '@/pages/tresorerie/FormulaireOperation';
import { CHAMP, EntetePanneau, LIBELLE, useErreursFormulaire } from '@/pages/tresorerie/useErreursFormulaire';
import type { ChequesARemettre, OperationTresorerieDetail } from '@/types';

type Champ = 'compte_tresorerie_id' | 'date' | 'paiement_ids' | 'montant_hors_pieces' | 'libelle' | 'reference';
const ORDRE: Champ[] = ['compte_tresorerie_id', 'date', 'paiement_ids', 'montant_hors_pieces', 'libelle', 'reference'];

/** « 1234.56 » du serveur → centimes (0 pour un montant illisible, qui n'arrive pas). */
const centimesDe = (montant: string): number => {
    const c = lireCentimes(montant);

    return typeof c === 'number' ? c : 0;
};

/** Réponse du constat « déjà remis hors bordereau » : la liste relue, et ce qui a été constaté. */
type ReponseConstat = ChequesARemettre & { constat: { nombre: number; montant: string } };

/**
 * Bordereau de remise de chèques : les chèques REÇUS qui attendent en 5111 —
 * règlements de factures clients et recettes hors facture reçues par chèque
 * (apport d'un associé…) — portés en banque à une date. D banque / C 5111.
 *
 * LA LISTE SUIT LA DATE : seuls les chèques reçus au plus tard ce jour-là
 * sont remettables (le serveur refuserait une remise qui précède un chèque).
 * Ce qui est coché et sort de la liste n'est plus compté.
 *
 * LE TOTAL COCHÉ se lit en direct, et le bouton d'envoi le répète : on
 * compare au total du bordereau papier avant de valider.
 *
 * LE SOLDE HISTORIQUE (reprise, OD manuelles : du 5111 qu'aucun chèque ne
 * désigne) se remet à part, borné à ce que le serveur dit libre.
 *
 * DES CHÈQUES QUE 5111 NE PORTE PLUS (remis à la main, par une OD, avant les
 * bordereaux) : le serveur refuse tout bordereau tant qu'ils sont listés — on
 * ne sait pas lesquels, et remettre le mauvais gonflerait la banque. L'écran
 * le dit AVANT l'envoi et propose le constat : cocher ceux qui sont déjà en
 * banque, « Constater déjà remis ». Sans écriture, ils quittent la liste.
 */
export default function FormulaireRemise({
    compteId = null,
    onFermer,
    onEnregistree,
}: {
    /** La carte choisie, si c'est une banque. */
    compteId?: number | null;
    onFermer: () => void;
    onEnregistree: (operation: OperationTresorerieDetail) => void;
}) {
    const queryClient = useQueryClient();
    const base = useId();
    const titre = `${base}-titre`;
    const e = useErreursFormulaire<Champ>(base, ORDRE);
    const { actives, isLoading: comptesEnChargement } = useComptesTresorerie();
    const banques = actives.filter((c) => c.type === 'banque');

    const [banqueChoisie, setBanqueChoisie] = useState<number | null>(compteId);
    const [date, setDate] = useState(aujourdHui());
    const [coches, setCoches] = useState<Set<string>>(new Set());
    // Ce que le dernier constat a retiré de la liste, dit dans une région
    // toujours présente (elle annonce un changement, pas une apparition).
    const [constatFait, setConstatFait] = useState('');
    const messageConstat = useRef<HTMLParagraphElement>(null);
    const [historique, setHistorique] = useState('');
    const [libelle, setLibelle] = useState('');
    const [reference, setReference] = useState('');

    const banque = banques.find((c) => c.id === banqueChoisie) ?? parDefaut(banques, 'banque');
    const dateValide = /^\d{4}-\d{2}-\d{2}$/.test(date);

    const cheques = useQuery({
        queryKey: ['tresorerie', 'remises', 'cheques', dateValide ? date : null],
        queryFn: async () =>
            (await api.get<ChequesARemettre>('/tresorerie/remises/cheques', { ...EN_FRANCAIS, params: { au: dateValide ? date : undefined } }))
                .data,
        // Changer la date garde la liste affichée le temps de relire.
        placeholderData: keepPreviousData,
        // Toujours relue à l'ouverture : un règlement saisi entre-temps doit y être.
        staleTime: 0,
    });

    const liste = cheques.data?.data ?? [];
    const choisis = liste.filter((c) => coches.has(cleCheque(c)));
    const totalCheques = choisis.reduce((s, c) => s + centimesDe(c.montant), 0);
    const historiqueLibre = centimesDe(cheques.data?.totaux.historique_non_rattache ?? '0');
    const historiqueLu = lireCentimes(historique);
    const historiqueCentimes = historique.trim() === '' ? 0 : typeof historiqueLu === 'number' ? historiqueLu : null;
    const total = totalCheques + (historiqueCentimes ?? 0);
    const nonCouverts = centimesDe(cheques.data?.totaux.cheques_non_couverts ?? '0');

    // « Tout cocher » : mixte quand une partie seulement l'est.
    const toutCocher = useRef<HTMLInputElement>(null);
    const tous = liste.length > 0 && choisis.length === liste.length;
    useEffect(() => {
        if (toutCocher.current) toutCocher.current.indeterminate = choisis.length > 0 && !tous;
    }, [choisis.length, tous]);

    const basculer = (id: string, coche: boolean) => {
        setCoches((avant) => {
            const apres = new Set(avant);
            if (coche) apres.add(id);
            else apres.delete(id);

            return apres;
        });
        e.effacer('paiement_ids');
    };

    const erreurHistorique = (): string | null => {
        if (historique.trim() === '') return null;
        if (historiqueCentimes === null) return 'Saisissez un montant au centime près, par exemple 1 250,00.';
        if (historiqueCentimes > historiqueLibre)
            return `Au plus ${formatMAD(historiqueLibre / 100)} : la part de 5111 qu'aucun chèque ne désigne.`;

        return null;
    };

    const enregistrer = useMutation({
        mutationFn: async (corps: Record<string, unknown>) =>
            (await api.post<{ data: OperationTresorerieDetail }>('/tresorerie/remises', corps, EN_FRANCAIS)).data.data,
        onSuccess: (operation) => {
            invaliderOperations(queryClient);
            onEnregistree(operation);
        },
        onError: (err) => {
            e.refus(err, "La remise n'a pas pu être enregistrée.", { recette_ids: 'paiement_ids' });
            // Un chèque pris entre-temps par un autre bordereau : la liste a changé.
            cheques.refetch();
        },
    });

    /** Les identifiants à envoyer : règlements clients d'un côté, recettes de l'autre. */
    const corpsCheques = () => ({
        paiement_ids: choisis.filter((c) => c.paiement_id !== null).map((c) => c.paiement_id),
        recette_ids: choisis.filter((c) => c.recette_id !== null).map((c) => c.recette_id),
    });

    const constater = useMutation({
        mutationFn: async () => (await api.post<ReponseConstat>('/tresorerie/remises/hors-bordereau', corpsCheques(), EN_FRANCAIS)).data,
        onSuccess: (reponse) => {
            setCoches(new Set());
            invaliderOperations(queryClient);
            const { nombre, montant } = reponse.constat;
            setConstatFait(
                nombre > 1
                    ? `${nombre} chèques constatés déjà remis en banque (${formatMAD(montant)}) : ils quittent la liste, sans écriture.`
                    : `1 chèque constaté déjà remis en banque (${formatMAD(montant)}) : il quitte la liste, sans écriture.`,
            );
            // Le bouton disparaît avec l'encadré : le focus va au message.
            requestAnimationFrame(() => messageConstat.current?.focus());
        },
        onError: (err) => {
            e.refus(err, "Le constat n'a pas pu être enregistré.", { recette_ids: 'paiement_ids' });
            cheques.refetch();
        },
    });

    const envoyerConstat = () => {
        setConstatFait('');
        if (choisis.length === 0) {
            e.bloquer({ paiement_ids: 'Cochez les chèques déjà remis en banque par une écriture manuelle.' });
            return;
        }
        if (totalCheques > nonCouverts) {
            e.bloquer({
                paiement_ids: `Au plus ${formatMAD(nonCouverts / 100)} : le compte 5111 porte encore le reste, ces chèques-là sont toujours à remettre.`,
            });
            return;
        }
        e.vider();
        constater.mutate();
    };

    const envoyer = (ev: FormEvent) => {
        ev.preventDefault();
        const locales: Partial<Record<Champ, string>> = {};
        if (!banque) locales.compte_tresorerie_id = 'Choisissez la banque où les chèques sont remis.';
        if (!dateValide) locales.date = 'Saisissez la date de la remise.';
        const h = erreurHistorique();
        if (h) locales.montant_hors_pieces = h;
        const rien = choisis.length === 0 && (historiqueCentimes ?? 0) === 0;
        if (rien && !h && liste.length > 0 && nonCouverts === 0) locales.paiement_ids = 'Cochez au moins un chèque.';
        if (e.bloquer(locales)) return;
        if (nonCouverts > 0) {
            // Le serveur refuserait : on dit tout de suite quoi faire.
            e.setErreurGenerale(
                `Aucun bordereau tant que ${formatMAD(nonCouverts / 100)} de chèques listés ne sont plus au compte 5111 : ` +
                    'cochez d\'abord ceux qui ont été remis à la main, puis « Constater déjà remis ».',
            );
            return;
        }
        if (rien) {
            // Aucune case à désigner : le message général dit pourquoi.
            e.setErreurGenerale(
                historiqueLibre > 0
                    ? 'Saisissez le montant des chèques reçus antérieurs à remettre.'
                    : `Aucun chèque reçu n'attend de remise au ${dateFr(date)}.`,
            );
            return;
        }

        e.vider();
        enregistrer.mutate({
            compte_tresorerie_id: banque!.id,
            date,
            ...corpsCheques(),
            ...(historiqueCentimes ? { montant_hors_pieces: centimesVersMontant(historiqueCentimes) } : {}),
            ...(libelle.trim() !== '' ? { libelle: libelle.trim() } : {}),
            ...(reference.trim() !== '' ? { reference: reference.trim() } : {}),
        });
    };

    const idTotal = `${base}-total`;
    const idAideDate = `${base}-aide-date`;
    const idAideHistorique = `${base}-aide-historique`;
    const nombre = choisis.length;
    const libelleNombre = nombre === 0 ? 'aucun chèque' : nombre === 1 ? '1 chèque' : `${nombre} chèques`;

    return (
        <Surcouche onFermer={onFermer} etiquettePar={titre}>
            <div lang="fr" className="relative">
                <p aria-live="polite" className="sr-only">
                    {e.annonce}
                </p>
                <EntetePanneau
                    id={titre}
                    titre="Remise de chèques"
                    sousTitre="Les chèques reçus (clients, recettes hors facture), portés en banque"
                    onFermer={onFermer}
                />

                <form onSubmit={envoyer} noValidate className="mt-4 space-y-4">
                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="min-w-0">
                            <label htmlFor={e.idChamp('compte_tresorerie_id')} className={LIBELLE}>
                                Banque
                            </label>
                            <select
                                {...e.aria('compte_tresorerie_id')}
                                name="compte_tresorerie_id"
                                // La première décision : où vont les chèques.
                                data-autofocus
                                value={banque?.id ?? ''}
                                disabled={comptesEnChargement}
                                onChange={(ev) => {
                                    setBanqueChoisie(Number(ev.target.value));
                                    e.effacer('compte_tresorerie_id');
                                }}
                                className={`${CHAMP} ${e.bordure('compte_tresorerie_id')}`}
                            >
                                {comptesEnChargement && <option value="">Chargement…</option>}
                                <OptionsComptes comptes={banques} />
                            </select>
                            {e.message('compte_tresorerie_id')}
                        </div>
                        <div className="min-w-0">
                            <label htmlFor={e.idChamp('date')} className={LIBELLE}>
                                Date de la remise
                            </label>
                            <input
                                {...e.aria('date', idAideDate)}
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
                    <p id={idAideDate} className="-mt-2 text-xs text-slate-500">
                        Seuls les chèques reçus au plus tard ce jour-là sont listés.
                    </p>

                    <fieldset className="min-w-0" aria-describedby={e.erreurs.paiement_ids ? `${e.idChamp('paiement_ids')}-erreur` : undefined}>
                        <legend className={LIBELLE}>Chèques reçus en attente de remise</legend>
                        {cheques.isError ? (
                            <p className="text-sm text-red-700">
                                La liste n'a pas pu être chargée.{' '}
                                <button type="button" onClick={() => cheques.refetch()} className="font-medium underline">
                                    Réessayer
                                </button>
                            </p>
                        ) : !cheques.data ? (
                            <p className="text-sm text-slate-400">Chargement des chèques…</p>
                        ) : liste.length === 0 ? (
                            <p className="rounded-md bg-slate-50 px-3 py-2 text-sm text-slate-500">
                                Aucun chèque reçu n'attend de remise au {dateFr(date)}.
                            </p>
                        ) : (
                            <div className={`rounded-lg border border-slate-200 ${cheques.isFetching ? 'opacity-60' : ''}`}>
                                <label className="flex items-center gap-3 border-b border-slate-200 bg-slate-50 px-3 py-2 text-sm font-medium text-slate-700">
                                    <input
                                        ref={toutCocher}
                                        id={e.idChamp('paiement_ids')}
                                        type="checkbox"
                                        checked={tous}
                                        aria-invalid={e.erreurs.paiement_ids ? true : false}
                                        aria-describedby={e.erreurs.paiement_ids ? `${e.idChamp('paiement_ids')}-erreur` : undefined}
                                        onChange={(ev) => {
                                            setCoches(ev.target.checked ? new Set(liste.map(cleCheque)) : new Set());
                                            e.effacer('paiement_ids');
                                        }}
                                        className="size-4 rounded border-slate-400 accent-emerald-600"
                                    />
                                    Tout cocher ({liste.length})
                                </label>
                                <ul className="divide-y divide-slate-100">
                                    {liste.map((c) => (
                                        <li key={cleCheque(c)}>
                                            <label className="flex cursor-pointer items-start gap-3 px-3 py-2 text-sm hover:bg-slate-50">
                                                <input
                                                    type="checkbox"
                                                    name={c.paiement_id !== null ? 'paiement_ids' : 'recette_ids'}
                                                    value={c.paiement_id ?? c.recette_id ?? ''}
                                                    checked={coches.has(cleCheque(c))}
                                                    onChange={(ev) => basculer(cleCheque(c), ev.target.checked)}
                                                    className="mt-0.5 size-4 shrink-0 rounded border-slate-400 accent-emerald-600"
                                                />
                                                <span className="min-w-0 flex-1">
                                                    <span className="block truncate font-medium text-slate-800">
                                                        {c.tiers?.name ?? (c.piece?.type === 'operation' ? c.piece.libelle : null) ?? 'Client'}
                                                    </span>
                                                    <span className="block text-xs text-slate-500">
                                                        {c.reference ? `N° ${c.reference}` : 'Sans n°'} · reçu le {dateFr(c.date)}
                                                        {c.piece && ` · ${c.piece.code}`}
                                                    </span>
                                                </span>
                                                <span className="shrink-0 tabular-nums text-slate-800">{formatMAD(c.montant)}</span>
                                            </label>
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        )}
                        {e.message('paiement_ids')}
                    </fieldset>

                    {nonCouverts > 0 && (
                        <div className="space-y-2 rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900">
                            <p className="leading-relaxed">
                                {formatMAD(nonCouverts / 100)} de ces chèques ne sont plus au compte 5111 : ils ont été remis en banque par une
                                écriture saisie à la main, avant les bordereaux. Cochez ceux-là, puis constatez-les : ils quitteront la liste,
                                sans écriture. Aucun bordereau ne passe avant — on ne remet pas deux fois le même chèque.
                            </p>
                            <button
                                type="button"
                                onClick={envoyerConstat}
                                disabled={constater.isPending}
                                className="rounded-md border border-amber-300 bg-white px-3 py-1.5 text-sm font-medium text-amber-900 transition hover:bg-amber-100 disabled:opacity-60"
                            >
                                {constater.isPending ? 'Constat…' : `Constater déjà remis (${formatMAD(totalCheques / 100)})`}
                            </button>
                        </div>
                    )}
                    <p
                        ref={messageConstat}
                        tabIndex={-1}
                        role="status"
                        className="rounded-md bg-emerald-50 px-3 py-2 text-sm text-emerald-800 empty:-mt-4 empty:p-0 focus:outline-none"
                    >
                        {constatFait}
                    </p>

                    {historiqueLibre > 0 && (
                        <div>
                            <label htmlFor={e.idChamp('montant_hors_pieces')} className={LIBELLE}>
                                Chèques reçus antérieurs <span className="font-normal text-slate-500">(facultatif)</span>
                            </label>
                            <input
                                {...e.aria('montant_hors_pieces', idAideHistorique)}
                                name="montant_hors_pieces"
                                inputMode="decimal"
                                autoComplete="off"
                                dir="ltr"
                                value={historique}
                                onChange={(ev) => {
                                    setHistorique(ev.target.value);
                                    e.effacer('montant_hors_pieces');
                                }}
                                onBlur={() => e.controler('montant_hors_pieces', 'Chèques reçus antérieurs', erreurHistorique())}
                                placeholder="0,00"
                                className={`${CHAMP} ${e.bordure('montant_hors_pieces')} text-end tabular-nums`}
                            />
                            <p id={idAideHistorique} className="mt-1 text-xs text-slate-500">
                                Le compte 5111 porte {formatMAD(historiqueLibre / 100)} de chèques reçus qu'aucune pièce ne désigne (reprise,
                                écritures manuelles) : remettez-en tout ou partie sur une ligne à part.
                            </p>
                            {e.message('montant_hors_pieces')}
                        </div>
                    )}

                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="min-w-0">
                            <label htmlFor={e.idChamp('reference')} className={LIBELLE}>
                                N° du bordereau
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
                                className={`${CHAMP} ${e.bordure('reference')}`}
                            />
                            {e.message('reference')}
                        </div>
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
                                placeholder={banque ? `Remise de chèques sur ${banque.libelle}` : ''}
                                className={`${CHAMP} ${e.bordure('libelle')}`}
                            />
                            {e.message('libelle')}
                        </div>
                    </div>

                    {/* Le total suit chaque case : annoncé poliment, une fois la case cochée. */}
                    <p id={idTotal} role="status" className="flex flex-wrap items-baseline justify-between gap-x-3 rounded-lg bg-emerald-50 px-3 py-2 text-sm text-emerald-900">
                        <span>Total de la remise ({libelleNombre}{historiqueCentimes ? ' et chèques antérieurs' : ''})</span>
                        <span className="text-base font-semibold tabular-nums">{formatMAD(total / 100)}</span>
                    </p>

                    {e.erreurGenerale && (
                        <p role="alert" className="rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">
                            {e.erreurGenerale}
                        </p>
                    )}

                    <div className="flex flex-wrap items-center gap-2">
                        <button
                            type="submit"
                            disabled={enregistrer.isPending}
                            className="rounded-md bg-emerald-600 px-4 py-2 text-sm font-medium text-white transition hover:bg-emerald-700 disabled:opacity-60"
                        >
                            {enregistrer.isPending ? 'Enregistrement…' : `Remettre ${formatMAD(total / 100)}`}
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
