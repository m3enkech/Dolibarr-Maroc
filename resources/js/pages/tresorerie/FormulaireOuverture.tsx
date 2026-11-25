import { useEffect, useId, useRef, useState, type FormEvent } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import Surcouche from '@/components/Surcouche';
import { api } from '@/lib/api';
import { formatMAD } from '@/lib/format';
import {
    centimesVersMontant,
    dateFr,
    EN_FRANCAIS,
    erreurMontant,
    invaliderOperations,
    lireCentimes,
    TYPES_TRESORERIE,
} from '@/pages/tresorerie/commun';
import { CHAMP, EntetePanneau, LIBELLE, useErreursFormulaire } from '@/pages/tresorerie/useErreursFormulaire';
import type { CompteTresorerie, ContexteOuvertureTresorerie, OperationTresorerieDetail } from '@/types';

type Champ = 'montant' | 'sens' | 'date';
const ORDRE: Champ[] = ['montant', 'sens', 'date'];

/**
 * Le solde d'ouverture d'une banque ou d'une caisse : ce qu'elle portait le
 * jour où l'on commence à la tenir ici. Proposé juste après la création d'un
 * compte, et depuis sa fiche (« Modifier »).
 *
 * CE QUI PART : une écriture au journal des opérations diverses, contre un
 * compte d'ATTENTE (4497, ou 3497 pour un découvert) que le comptable
 * soldera avec la balance d'ouverture — on le dit, pour qu'il sache où la
 * retrouver.
 *
 * AVANT LE PREMIER MOUVEMENT, jamais après : la date proposée est la veille
 * du premier mouvement (le serveur la calcule), la date maximale ce
 * mouvement lui-même, et jamais dans le futur. Un compte déjà ouvert par une
 * reprise de balance ne peut pas en recevoir un second : l'écran le dit au
 * lieu de proposer une saisie que le serveur refuserait.
 *
 * DÉJÀ SAISI : la saisie le REMPLACE (l'ancien est contre-passé à sa date,
 * le nouveau écrit, tout ou rien). L'annuler simplement se fait depuis son
 * détail dans le journal des opérations.
 */
export default function FormulaireOuverture({
    compte,
    nouveau = false,
    onFermer,
    onEnregistree,
}: {
    compte: CompteTresorerie;
    /** Le compte vient d'être créé : « Plus tard » plutôt qu'« Annuler ». */
    nouveau?: boolean;
    onFermer: () => void;
    onEnregistree: (operation: OperationTresorerieDetail) => void;
}) {
    const queryClient = useQueryClient();
    const base = useId();
    const titre = `${base}-titre`;
    const e = useErreursFormulaire<Champ>(base, ORDRE);
    const banque = compte.type === 'banque';

    const contexte = useQuery({
        queryKey: ['tresorerie', 'ouverture', compte.id],
        queryFn: async () =>
            (await api.get<{ data: ContexteOuvertureTresorerie }>(`/tresorerie/comptes/${compte.id}/ouverture`, EN_FRANCAIS)).data.data,
        // Toujours relu : un mouvement saisi entre-temps déplace la date proposée.
        staleTime: 0,
    });
    const ctx = contexte.data;
    const existante = ctx?.ouverture ?? null;

    // Les valeurs TAPÉES l'emportent ; sinon celles du solde en vigueur, ou
    // la date que propose le serveur.
    const [montantTape, setMontantTape] = useState<string | null>(null);
    const [sensChoisi, setSensChoisi] = useState<'debiteur' | 'crediteur' | null>(null);
    const [dateTapee, setDateTapee] = useState<string | null>(null);
    const montant = montantTape ?? (existante ? existante.montant.replace('.', ',') : '');
    const sens = sensChoisi ?? existante?.sens ?? 'debiteur';
    const date = dateTapee ?? existante?.date ?? ctx?.date_proposee ?? '';

    const enregistrer = useMutation({
        mutationFn: async (corps: Record<string, unknown>) =>
            (
                existante
                    ? await api.put<{ data: OperationTresorerieDetail }>(`/tresorerie/comptes/${compte.id}/ouverture`, corps, EN_FRANCAIS)
                    : await api.post<{ data: OperationTresorerieDetail }>(`/tresorerie/comptes/${compte.id}/ouverture`, corps, EN_FRANCAIS)
            ).data.data,
        onSuccess: (operation) => {
            invaliderOperations(queryClient);
            onEnregistree(operation);
        },
        onError: (err) => e.refus(err, "Le solde d'ouverture n'a pas pu être enregistré."),
    });

    const envoyer = (ev: FormEvent) => {
        ev.preventDefault();
        const locales: Partial<Record<Champ, string>> = {};
        const m = erreurMontant(montant);
        if (m) locales.montant = m;
        if (!/^\d{4}-\d{2}-\d{2}$/.test(date)) locales.date = "Saisissez la date d'ouverture.";
        else if (ctx && date > ctx.date_max) {
            locales.date = ctx.premier_mouvement && ctx.premier_mouvement <= ctx.date_max
                ? `Au plus tard le ${dateFr(ctx.date_max)}, jour du premier mouvement du compte.`
                : `Au plus tard aujourd'hui (${dateFr(ctx.date_max)}).`;
        }
        const centimes = lireCentimes(montant);
        if (e.bloquer(locales) || typeof centimes !== 'number') return;

        e.vider();
        enregistrer.mutate({ date, montant: centimesVersMontant(centimes), sens: banque ? sens : 'debiteur' });
    };

    // Le champ à remplir n'existe qu'une fois le contexte lu : la Surcouche,
    // ouverte avant, a mis le focus sur le panneau. On l'amène au montant —
    // une seule fois, et seulement si personne ne l'a déplacé entre-temps.
    const champMontant = useRef<HTMLInputElement>(null);
    const focalise = useRef(false);
    useEffect(() => {
        if (!ctx || focalise.current) return;
        focalise.current = true;
        const actif = document.activeElement;
        if (champMontant.current && (actif === null || actif === document.body || actif.tagName === 'DIALOG')) champMontant.current.focus();
    }, [ctx]);

    const idAide = `${base}-aide`;
    const idPremier = `${base}-premier`;

    return (
        <Surcouche onFermer={onFermer} etiquettePar={titre}>
            <div lang="fr" className="relative">
                <p aria-live="polite" className="sr-only">
                    {e.annonce}
                </p>
                <EntetePanneau
                    id={titre}
                    titre="Solde d'ouverture"
                    sousTitre={
                        <>
                            {compte.libelle} · {TYPES_TRESORERIE[compte.type]} · <span className="font-mono">{compte.compte.code}</span>
                        </>
                    }
                    onFermer={onFermer}
                />

                {nouveau && (
                    <p className="mt-3 rounded-md bg-emerald-50 px-3 py-2 text-sm text-emerald-800">
                        Compte créé. Portait-il déjà de l'argent ? Saisissez son solde du jour où vous commencez à le suivre ici.
                    </p>
                )}

                {contexte.isError ? (
                    <p className="mt-4 rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">
                        Le solde d'ouverture n'a pas pu être lu.{' '}
                        <button type="button" onClick={() => contexte.refetch()} className="font-medium underline">
                            Réessayer
                        </button>
                    </p>
                ) : !ctx ? (
                    <p className="mt-4 text-sm text-slate-400">Chargement…</p>
                ) : ctx.reprise_de_balance ? (
                    <div className="mt-4 space-y-3">
                        <p className="rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900">
                            Ce compte a déjà été ouvert par la reprise de balance {ctx.reprise_de_balance.numero} du{' '}
                            {dateFr(ctx.reprise_de_balance.date)} : c'est elle qui porte son solde d'ouverture. En saisir un second le compterait deux
                            fois.
                        </p>
                        <button
                            type="button"
                            onClick={onFermer}
                            className="rounded-md border border-slate-300 px-4 py-2 text-sm text-slate-600 transition hover:bg-slate-50"
                        >
                            Fermer
                        </button>
                    </div>
                ) : (
                    <form onSubmit={envoyer} noValidate className="mt-4 space-y-4" aria-describedby={idAide}>
                        {existante && (
                            <p className="rounded-md bg-slate-50 px-3 py-2 text-sm text-slate-700">
                                Solde en vigueur : <span className="font-medium tabular-nums">{formatMAD(existante.montant)}</span>
                                {existante.sens === 'crediteur' && ' (découvert)'} au {dateFr(existante.date)} — {existante.code}. L'enregistrer de
                                nouveau le remplace : l'ancien est contre-passé à sa date.
                            </p>
                        )}

                        {banque && (
                            <fieldset className="min-w-0">
                                <legend className={LIBELLE}>À la date d'ouverture, le compte était</legend>
                                <div className="space-y-2">
                                    {(
                                        [
                                            ['debiteur', "Positif : de l'argent sur le compte (cas courant)"],
                                            ['crediteur', "À découvert : la banque nous avançait de l'argent"],
                                        ] as const
                                    ).map(([valeur, texte], i) => (
                                        <label key={valeur} className="flex items-start gap-2 text-sm text-slate-700">
                                            <input
                                                type="radio"
                                                name="sens"
                                                id={i === 0 ? e.idChamp('sens') : undefined}
                                                checked={sens === valeur}
                                                onChange={() => {
                                                    setSensChoisi(valeur);
                                                    e.effacer('sens');
                                                }}
                                                aria-describedby={e.erreurs.sens ? `${e.idChamp('sens')}-erreur` : undefined}
                                                className="mt-0.5 border-slate-300 accent-emerald-600"
                                            />
                                            <span className="min-w-0">{texte}</span>
                                        </label>
                                    ))}
                                </div>
                                {e.message('sens')}
                            </fieldset>
                        )}

                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="min-w-0">
                                <label htmlFor={e.idChamp('montant')} className={LIBELLE}>
                                    Montant (MAD) <span aria-hidden className="text-red-600">*</span>
                                </label>
                                <input
                                    {...e.aria('montant')}
                                    ref={champMontant}
                                    name="montant"
                                    data-autofocus
                                    required
                                    inputMode="decimal"
                                    autoComplete="off"
                                    dir="ltr"
                                    value={montant}
                                    onChange={(ev) => {
                                        setMontantTape(ev.target.value);
                                        e.effacer('montant');
                                    }}
                                    onBlur={() => montant !== '' && e.controler('montant', 'Montant', erreurMontant(montant))}
                                    placeholder="0,00"
                                    className={`${CHAMP} ${e.bordure('montant')} text-end tabular-nums`}
                                />
                                {e.message('montant')}
                            </div>
                            <div className="min-w-0">
                                <label htmlFor={e.idChamp('date')} className={LIBELLE}>
                                    Date d'ouverture <span aria-hidden className="text-red-600">*</span>
                                </label>
                                <input
                                    {...e.aria('date', ctx.premier_mouvement && idPremier)}
                                    name="date"
                                    type="date"
                                    required
                                    max={ctx.date_max}
                                    value={date}
                                    onChange={(ev) => {
                                        setDateTapee(ev.target.value);
                                        e.effacer('date');
                                    }}
                                    className={`${CHAMP} ${e.bordure('date')}`}
                                />
                                {e.message('date')}
                            </div>
                        </div>

                        {ctx.premier_mouvement && (
                            <p id={idPremier} className="rounded-lg bg-amber-50 px-3 py-2 text-xs leading-relaxed text-amber-900">
                                Premier mouvement du compte le {dateFr(ctx.premier_mouvement)} : le solde d'ouverture est ce que portait le compte
                                AVANT lui, pas son solde actuel. Il se date au plus tard ce jour-là.
                            </p>
                        )}

                        <p id={idAide} className="rounded-lg bg-slate-50 px-3 py-2 text-xs leading-relaxed text-slate-600">
                            Une écriture au journal des opérations diverses, contre le compte d'attente{' '}
                            {sens === 'crediteur' && banque ? '3497' : '4497'}, que le comptable soldera avec la balance d'ouverture. Un seul solde
                            d'ouverture par compte.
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
                                {enregistrer.isPending ? 'Enregistrement…' : existante ? 'Remplacer le solde' : 'Enregistrer le solde'}
                            </button>
                            <button
                                type="button"
                                onClick={onFermer}
                                className="rounded-md border border-slate-300 px-4 py-2 text-sm text-slate-600 transition hover:bg-slate-50"
                            >
                                {nouveau ? 'Plus tard' : 'Annuler'}
                            </button>
                        </div>
                    </form>
                )}
            </div>
        </Surcouche>
    );
}
