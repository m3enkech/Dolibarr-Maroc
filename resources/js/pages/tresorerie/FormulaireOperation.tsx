import { useId, useState, type FormEvent, type ReactNode } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import Surcouche from '@/components/Surcouche';
import { api } from '@/lib/api';
import { aujourdHui, centimesVersMontant, EN_FRANCAIS, erreurMontant, invaliderOperations, lireCentimes } from '@/pages/tresorerie/commun';
import {
    ChampCompteTresorerie,
    ChampImputation,
    ChampsTvaMode,
    ChampTiers,
    useSaisieOperation,
} from '@/pages/tresorerie/SaisieOperation';
import { CHAMP, EntetePanneau, LIBELLE, useErreursFormulaire } from '@/pages/tresorerie/useErreursFormulaire';
import type { OperationTresorerieDetail, TypeTresorerie } from '@/types';

type Champ =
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

/** Ordre des champs à l'écran : le focus va au PREMIER en erreur. */
const ORDRE: Champ[] = [
    'montant',
    'date',
    'categorie',
    'compte_contrepartie_id',
    'taux_tva',
    'mode',
    'compte_tresorerie_id',
    'tiers_id',
    'libelle',
    'reference',
];

/** Ce qu'un appelant sait déjà (une ligne de relevé bancaire, par exemple). */
export interface PreRemplissage {
    date?: string;
    /** Saisi tel quel dans le champ (« 45.00 »). */
    montant?: string;
    libelle?: string;
    reference?: string;
    mode?: string;
}

/**
 * Une dépense ou une recette HORS FACTURE : loyer, électricité, frais
 * bancaires, apport d'un associé, intérêts reçus…
 *
 * LE MONTANT SAISI EST LE TTC, celui qui sort de la banque ou de la caisse.
 * Le HT et la TVA s'affichent en direct, AVEC L'ARRONDI DU SERVEUR (la TVA
 * est le reste) : ce qui se lit ici est au centime ce que l'écriture portera.
 *
 * CATÉGORIE RAPIDE OU COMPTE DU PLAN. La catégorie suffit presque toujours
 * (« Loyer » → 6131) et SUGGÈRE un taux de TVA, que la saisie peut changer ;
 * « Autre compte du plan » ouvre la recherche dans le plan, pour un
 * sous-compte ou une immobilisation payée comptant. Le serveur reçoit l'un OU
 * l'autre, jamais les deux.
 *
 * LA TVA SUIT LA CONTREPARTIE. Une dépense n'en porte que sur une charge
 * (classe 6) ou une immobilisation corporelle ou incorporelle (22, 23), une
 * recette que sur un produit (classe 7) ; ailleurs (apport, emprunt, caution,
 * TVA due…) le champ est grisé, avec la raison, plutôt que d'attendre le
 * refus du serveur.
 *
 * MODE ET COMPTE SE SUIVENT : les espèces passent par une caisse, tout le
 * reste par une banque (un chèque émis est tiré sur la banque). Choisir une
 * caisse passe en espèces ; choisir les espèces ramène la caisse par défaut.
 * Le compte AFFICHÉ est celui qui part au serveur : ce n'est pas un
 * règlement, il n'y a aucun comportement historique à préserver.
 *
 * UNE RECETTE PAR CHÈQUE n'a pas de compte : le chèque attend en 5111
 * « Chèques à encaisser » jusqu'à son bordereau de remise, qui choisit la
 * banque. Rien n'est envoyé, l'écran le dit à la place de la liste.
 *
 * DEPUIS UN RELEVÉ (`compteVerrouille`), la banque est celle du relevé, sans
 * choix : l'écriture doit tomber sur ce compte pour se rapprocher de la
 * ligne. Les modes qui la quitteraient (espèces ; chèque reçu, qui attend en
 * 5111) ne sont pas proposés.
 */
export default function FormulaireOperation({
    type,
    compte = null,
    compteVerrouille = false,
    preRemplissage = {},
    contexte,
    onFermer,
    onEnregistree,
}: {
    type: 'depense' | 'recette';
    /** Le compte présélectionné (carte choisie, banque d'un relevé). */
    compte?: { id: number; type: TypeTresorerie } | null;
    /** Le compte ne se change pas (la banque d'un relevé à rapprocher). */
    compteVerrouille?: boolean;
    preRemplissage?: PreRemplissage;
    /** Ce qui a mené ici, affiché en tête (la ligne du relevé). */
    contexte?: ReactNode;
    onFermer: () => void;
    onEnregistree: (operation: OperationTresorerieDetail) => void;
}) {
    const queryClient = useQueryClient();
    const base = useId();
    const titre = `${base}-titre`;
    const depense = type === 'depense';
    const e = useErreursFormulaire<Champ>(base, ORDRE);

    const [montant, setMontant] = useState(preRemplissage.montant ?? '');
    const [date, setDate] = useState(preRemplissage.date ?? aujourdHui());
    const [libelle, setLibelle] = useState(preRemplissage.libelle ?? '');
    const [reference, setReference] = useState(preRemplissage.reference ?? '');

    const centimes = lireCentimes(montant);
    const montantLu = typeof centimes === 'number' && centimes > 0 ? centimes : null;

    // Imputation, TVA, mode, compte, tiers : les règles partagées avec les
    // charges récurrentes (SaisieOperation).
    const s = useSaisieOperation({
        type,
        base,
        montantLu,
        e,
        initiales: {
            // Sans indication : une dépense courante se paie souvent en espèces, une
            // recette hors facture (apport, emprunt) arrive par virement.
            mode:
                preRemplissage.mode ??
                (compte?.type === 'caisse' ? 'especes' : compte?.type === 'banque' ? 'virement' : depense ? 'especes' : 'virement'),
            compte: compte?.id ?? null,
        },
    });

    const enregistrer = useMutation({
        mutationFn: async (corps: Record<string, unknown>) =>
            (await api.post<{ data: OperationTresorerieDetail }>('/tresorerie/operations', corps, EN_FRANCAIS)).data.data,
        onSuccess: (operation) => {
            invaliderOperations(queryClient);
            onEnregistree(operation);
        },
        // Le compte d'une catégorie s'affiche sous la catégorie : c'est là
        // qu'on le change.
        onError: (err) => e.refus(err, "L'opération n'a pas pu être enregistrée.", s.parCompte ? {} : { compte_contrepartie_id: 'categorie' }),
    });

    const envoyer = (ev: FormEvent) => {
        ev.preventDefault();

        const locales: Partial<Record<Champ, string>> = {};
        const m = erreurMontant(montant);
        if (m) locales.montant = m;
        if (!/^\d{4}-\d{2}-\d{2}$/.test(date)) locales.date = "Saisissez la date de l'opération.";
        Object.assign(locales, s.controles());
        if (e.bloquer(locales) || montantLu === null) return;

        e.vider();
        enregistrer.mutate({
            type,
            date,
            montant: centimesVersMontant(montantLu),
            mode: s.mode,
            ...(s.tauxEffectif ? { taux_tva: s.tauxEffectif } : {}),
            ...(s.compteAffiche && !s.chequeEnTransit ? { compte_tresorerie_id: s.compteAffiche.id } : {}),
            ...(s.parCompte ? { compte_contrepartie_id: s.contrepartie!.id } : { categorie: s.categorie }),
            ...(s.tiers !== null ? { tiers_id: s.tiers } : {}),
            ...(libelle.trim() !== '' ? { libelle: libelle.trim() } : {}),
            ...(reference.trim() !== '' ? { reference: reference.trim() } : {}),
        });
    };

    return (
        <Surcouche onFermer={onFermer} etiquettePar={titre}>
            {/* Positionnée : la région sr-only se place par rapport à elle. */}
            <div lang="fr" className="relative">
                <p aria-live="polite" className="sr-only">
                    {e.annonce}
                </p>
                <EntetePanneau
                    id={titre}
                    titre={depense ? 'Nouvelle dépense' : 'Nouvelle recette'}
                    sousTitre={depense ? 'Payée hors facture, depuis une banque ou une caisse' : 'Reçue hors facture, sur une banque ou une caisse'}
                    onFermer={onFermer}
                />

                {contexte && <div className="mt-3 rounded-lg bg-slate-50 px-3 py-2 text-xs text-slate-600">{contexte}</div>}

                <form onSubmit={envoyer} noValidate className="mt-4 space-y-4">
                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="min-w-0">
                            <label htmlFor={e.idChamp('montant')} className={LIBELLE}>
                                {depense ? 'Montant payé (TTC)' : 'Montant reçu (TTC)'} <span aria-hidden className="text-red-600">*</span>
                            </label>
                            <input
                                {...e.aria('montant', s.ventilation && s.ids.ventilation)}
                                name="montant"
                                // Premier champ à remplir, sauf s'il l'est déjà (ligne de relevé).
                                data-autofocus={preRemplissage.montant ? undefined : true}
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

                    <ChampImputation s={s} e={e} autofocus={Boolean(preRemplissage.montant)} />

                    <ChampsTvaMode s={s} e={e} compteVerrouille={compteVerrouille} />

                    <ChampCompteTresorerie s={s} e={e} compteVerrouille={compteVerrouille} />

                    <ChampTiers s={s} e={e} />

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
                                placeholder={s.categorieChoisie?.label ?? s.contrepartie?.name ?? ''}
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
                                placeholder="N° de pièce, de chèque…"
                                className={`${CHAMP} ${e.bordure('reference')}`}
                            />
                            {e.message('reference')}
                        </div>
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
                            {enregistrer.isPending ? 'Enregistrement…' : depense ? 'Enregistrer la dépense' : 'Enregistrer la recette'}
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
