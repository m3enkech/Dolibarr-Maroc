import { useId, useState, type FormEvent } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import Surcouche from '@/components/Surcouche';
import { api } from '@/lib/api';
import {
    aujourdHui,
    centimesVersMontant,
    EN_FRANCAIS,
    erreurMontant,
    invaliderOperations,
    lireCentimes,
    NATURES_VIREMENT,
    natureVirement,
} from '@/pages/tresorerie/commun';
import { OptionsComptes, parDefaut, useComptesTresorerie } from '@/pages/tresorerie/FormulaireOperation';
import { CHAMP, EntetePanneau, LIBELLE, useErreursFormulaire } from '@/pages/tresorerie/useErreursFormulaire';
import type { CompteTresorerie, OperationTresorerieDetail, TypeTresorerie } from '@/types';

type Champ = 'compte_source_id' | 'compte_destination_id' | 'montant' | 'date' | 'libelle' | 'reference';
const ORDRE: Champ[] = ['compte_source_id', 'compte_destination_id', 'montant', 'date', 'libelle', 'reference'];

/** Ce que l'écriture dit, en mots, pour chaque nature. */
const EFFETS = {
    virement: "Virement interne : l'argent sort de la première banque (créditée) et entre dans la seconde (débitée).",
    retrait: "Retrait d'espèces : l'argent sort de la banque (créditée) et entre dans la caisse (débitée).",
    versement: "Versement d'espèces : l'argent sort de la caisse (créditée) et entre à la banque (débitée).",
    transfert: "Transfert de fonds : l'argent sort de la première caisse (créditée) et entre dans la seconde (débitée).",
} as const;

/**
 * Un virement entre deux comptes de l'entreprise : banque → banque, retrait
 * d'espèces (banque → caisse), versement (caisse → banque), transfert entre
 * caisses. Une seule écriture au journal BQ, D destination / C source.
 *
 * LES DEUX COMPTES SONT PROPOSÉS D'AVANCE — la carte choisie (ou la banque
 * par défaut) en source, l'autre nature par défaut en destination : le cas
 * courant, un retrait d'espèces, n'a plus que le montant à saisir. La
 * destination ne propose jamais la source.
 *
 * LE LIBELLÉ SUIT LES COMPTES tant qu'on n'y a pas touché (« Retrait
 * d'espèces BMCE → Caisse principale »), puis garde ce qui a été tapé. Le
 * libellé AFFICHÉ est celui qui part.
 */
export default function FormulaireVirement({
    compte = null,
    onFermer,
    onEnregistre,
}: {
    /** La carte choisie, proposée comme source. */
    compte?: { id: number; type: TypeTresorerie } | null;
    onFermer: () => void;
    onEnregistre: (operation: OperationTresorerieDetail) => void;
}) {
    const queryClient = useQueryClient();
    const base = useId();
    const titre = `${base}-titre`;
    const e = useErreursFormulaire<Champ>(base, ORDRE);
    const { actives, isLoading } = useComptesTresorerie();

    const [sourceChoisie, setSourceChoisie] = useState<number | null>(compte?.id ?? null);
    const [destinationChoisie, setDestinationChoisie] = useState<number | null>(null);
    const [montant, setMontant] = useState('');
    const [date, setDate] = useState(aujourdHui());
    const [libelleTape, setLibelleTape] = useState<string | null>(null);
    const [reference, setReference] = useState('');

    // Source : le choix, sinon la banque par défaut (sinon une caisse).
    const source: CompteTresorerie | null =
        actives.find((c) => c.id === sourceChoisie) ?? parDefaut(actives, 'banque') ?? parDefaut(actives, 'caisse');
    // Destination : le choix s'il n'est pas la source, sinon le défaut de
    // l'AUTRE nature (banque → caisse), sinon un autre compte de même nature.
    const autres = actives.filter((c) => c.id !== source?.id);
    const destination: CompteTresorerie | null =
        autres.find((c) => c.id === destinationChoisie) ??
        (source ? parDefaut(autres, source.type === 'banque' ? 'caisse' : 'banque') : null) ??
        autres[0] ??
        null;

    const nature = source && destination ? natureVirement(source.type, destination.type) : null;
    const libellePropose = nature && source && destination ? `${NATURES_VIREMENT[nature]} ${source.libelle} → ${destination.libelle}` : '';
    const libelle = libelleTape ?? libellePropose;

    const inverser = () => {
        if (!source || !destination) return;
        setSourceChoisie(destination.id);
        setDestinationChoisie(source.id);
        e.effacer('compte_source_id');
        e.effacer('compte_destination_id');
    };

    const enregistrer = useMutation({
        mutationFn: async (corps: Record<string, unknown>) =>
            (await api.post<{ data: OperationTresorerieDetail }>('/tresorerie/virements', corps, EN_FRANCAIS)).data.data,
        onSuccess: (operation) => {
            invaliderOperations(queryClient);
            onEnregistre(operation);
        },
        onError: (err) => e.refus(err, "Le virement n'a pas pu être enregistré."),
    });

    const envoyer = (ev: FormEvent) => {
        ev.preventDefault();
        const locales: Partial<Record<Champ, string>> = {};
        if (!source) locales.compte_source_id = 'Choisissez le compte à débiter.';
        if (!destination) locales.compte_destination_id = 'Il faut un second compte : ajoutez une banque ou une caisse.';
        const m = erreurMontant(montant);
        if (m) locales.montant = m;
        if (!/^\d{4}-\d{2}-\d{2}$/.test(date)) locales.date = 'Saisissez la date du virement.';
        const centimes = lireCentimes(montant);
        if (e.bloquer(locales) || typeof centimes !== 'number') return;

        e.vider();
        enregistrer.mutate({
            compte_source_id: source!.id,
            compte_destination_id: destination!.id,
            date,
            montant: centimesVersMontant(centimes),
            ...(libelle.trim() !== '' ? { libelle: libelle.trim() } : {}),
            ...(reference.trim() !== '' ? { reference: reference.trim() } : {}),
        });
    };

    const idEffet = `${base}-effet`;

    return (
        <Surcouche onFermer={onFermer} etiquettePar={titre}>
            <div lang="fr" className="relative">
                <p aria-live="polite" className="sr-only">
                    {e.annonce}
                </p>
                <EntetePanneau id={titre} titre="Virement entre comptes" sousTitre="Banque, caisse : retrait, versement, virement interne" onFermer={onFermer} />

                {!isLoading && actives.length < 2 ? (
                    <p className="mt-4 rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900">
                        Un virement va d'un compte vers un autre : ajoutez d'abord une seconde banque ou caisse.
                    </p>
                ) : (
                    <form onSubmit={envoyer} noValidate className="mt-4 space-y-4">
                        <div className="flex items-end gap-2">
                            <div className="min-w-0 flex-1 space-y-4">
                                <div>
                                    <label htmlFor={e.idChamp('compte_source_id')} className={LIBELLE}>
                                        De (compte d'où sort l'argent)
                                    </label>
                                    <select
                                        {...e.aria('compte_source_id')}
                                        name="compte_source_id"
                                        value={source?.id ?? ''}
                                        disabled={isLoading}
                                        onChange={(ev) => {
                                            setSourceChoisie(Number(ev.target.value));
                                            e.effacer('compte_source_id');
                                        }}
                                        className={`${CHAMP} ${e.bordure('compte_source_id')}`}
                                    >
                                        {isLoading && <option value="">Chargement…</option>}
                                        <OptionsComptes comptes={actives} />
                                    </select>
                                    {e.message('compte_source_id')}
                                </div>
                                <div>
                                    <label htmlFor={e.idChamp('compte_destination_id')} className={LIBELLE}>
                                        Vers (compte qui reçoit)
                                    </label>
                                    <select
                                        {...e.aria('compte_destination_id', nature && idEffet)}
                                        name="compte_destination_id"
                                        value={destination?.id ?? ''}
                                        disabled={isLoading}
                                        onChange={(ev) => {
                                            setDestinationChoisie(Number(ev.target.value));
                                            e.effacer('compte_destination_id');
                                        }}
                                        className={`${CHAMP} ${e.bordure('compte_destination_id')}`}
                                    >
                                        {isLoading && <option value="">Chargement…</option>}
                                        <OptionsComptes comptes={actives} sauf={source?.id} />
                                    </select>
                                    {e.message('compte_destination_id')}
                                </div>
                            </div>
                            <button
                                type="button"
                                onClick={inverser}
                                disabled={!source || !destination}
                                title="Inverser les deux comptes"
                                className="relative mb-0.5 inline-flex size-10 shrink-0 items-center justify-center rounded-md border border-slate-300 text-lg text-slate-600 transition hover:bg-slate-50 disabled:opacity-40"
                            >
                                <span aria-hidden>⇅</span>
                                <span className="sr-only">Inverser les deux comptes</span>
                            </button>
                        </div>

                        {nature && (
                            <p id={idEffet} className="rounded-lg bg-slate-50 px-3 py-2 text-xs text-slate-600">
                                {EFFETS[nature]}
                            </p>
                        )}

                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="min-w-0">
                                <label htmlFor={e.idChamp('montant')} className={LIBELLE}>
                                    Montant <span aria-hidden className="text-red-600">*</span>
                                </label>
                                <input
                                    {...e.aria('montant')}
                                    name="montant"
                                    // Les deux comptes sont proposés : il ne reste que lui à saisir.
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
                                    placeholder="0,00"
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

                        <div>
                            <label htmlFor={e.idChamp('libelle')} className={LIBELLE}>
                                Libellé
                            </label>
                            <input
                                {...e.aria('libelle')}
                                name="libelle"
                                maxLength={255}
                                value={libelle}
                                onChange={(ev) => {
                                    setLibelleTape(ev.target.value);
                                    e.effacer('libelle');
                                }}
                                className={`${CHAMP} ${e.bordure('libelle')}`}
                            />
                            {e.message('libelle')}
                        </div>
                        <div>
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
                                placeholder="N° d'ordre de virement, de bordereau…"
                                className={`${CHAMP} ${e.bordure('reference')}`}
                            />
                            {e.message('reference')}
                        </div>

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
                                {enregistrer.isPending ? 'Enregistrement…' : 'Enregistrer le virement'}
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
                )}
            </div>
        </Surcouche>
    );
}
