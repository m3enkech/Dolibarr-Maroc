import { useId, useState, type FormEvent } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import Surcouche from '@/components/Surcouche';
import { api } from '@/lib/api';
import {
    apercuEcheances,
    aujourdHui,
    centimesVersMontant,
    dateFr,
    EN_FRANCAIS,
    erreurMontant,
    invaliderPrevisionnel,
    JOURS_SEMAINE,
    lireCentimes,
    PERIODICITES,
    periodiciteLisible,
} from '@/pages/tresorerie/commun';
import {
    AUTRE,
    ChampCompteTresorerie,
    ChampImputation,
    ChampsTvaMode,
    ChampTiers,
    useSaisieOperation,
} from '@/pages/tresorerie/SaisieOperation';
import { CHAMP, EntetePanneau, LIBELLE, useErreursFormulaire } from '@/pages/tresorerie/useErreursFormulaire';
import type { ChargeRecurrente, PeriodiciteCharge } from '@/types';

type Champ =
    | 'type'
    | 'libelle'
    | 'montant'
    | 'periodicite'
    | 'jour_echeance'
    | 'date_debut'
    | 'date_fin'
    | 'categorie'
    | 'compte_contrepartie_id'
    | 'taux_tva'
    | 'mode'
    | 'compte_tresorerie_id'
    | 'tiers_id'
    | 'notes';

/** Ordre des champs à l'écran : le focus va au PREMIER en erreur. */
const ORDRE: Champ[] = [
    'type',
    'libelle',
    'montant',
    'periodicite',
    'jour_echeance',
    'date_debut',
    'date_fin',
    'categorie',
    'compte_contrepartie_id',
    'taux_tva',
    'mode',
    'compte_tresorerie_id',
    'tiers_id',
    'notes',
];

function erreurJour(saisie: string, periodicite: PeriodiciteCharge): string | null {
    const jour = Number(saisie);
    if (saisie.trim() === '') return "Saisissez le jour de l'échéance.";
    if (!/^\d+$/.test(saisie.trim()) || jour < 1 || jour > 31) return 'Le jour va de 1 à 31.';
    if (periodicite === 'hebdomadaire' && jour > 7) return 'Choisissez un jour de la semaine.';

    return null;
}

/**
 * Créer ou modifier une charge (ou une recette) récurrente : un loyer, un
 * abonnement, une prime d'assurance, une sous-location…
 *
 * C'EST UN MODÈLE, PAS UNE ÉCRITURE. Rien ne passe au grand livre : les
 * échéances se calculent, le prévisionnel les projette, et chacune se PAIE
 * d'un geste (montant, date et compte modifiables ce jour-là) — ou s'ignore.
 *
 * L'imputation, la TVA, le mode, le compte et le tiers sont les champs de la
 * dépense hors facture (SaisieOperation), avec ses règles : une charge
 * acceptée est toujours payable. Une différence : le compte peut rester « le
 * compte par défaut du mode », résolu au paiement — si la banque par défaut
 * change, les échéances suivantes la suivent.
 *
 * Le JOUR D'ÉCHÉANCE va de 1 à 31 ; un jour absent du mois est ramené à son
 * dernier jour (le 31 : 30 avril, 28 ou 29 février). L'aperçu des prochaines
 * échéances le montre pendant la saisie. En hebdomadaire, c'est le jour de la
 * semaine.
 *
 * Une charge déjà payée (même si le paiement a été annulé depuis : il garde sa
 * période) ou dont une échéance est ignorée garde sa nature et sa
 * périodicité : elles donnent leur sens aux périodes déjà réglées. On la
 * termine (date de fin) et on en crée une autre.
 */
export default function FormulaireCharge({
    charge = null,
    onFermer,
    onEnregistree,
    retourFocus,
}: {
    /** null : création. */
    charge?: ChargeRecurrente | null;
    onFermer: () => void;
    onEnregistree: (charge: ChargeRecurrente) => void;
    retourFocus?: () => HTMLElement | null;
}) {
    const queryClient = useQueryClient();
    const base = useId();
    const titre = `${base}-titre`;
    const e = useErreursFormulaire<Champ>(base, ORDRE);
    // La règle du serveur, qu'il donne lui-même (`structure_figee`) : un
    // paiement — même annulé depuis — ou une échéance ignorée. Déduite de
    // `nombre_paiements` (les paiements VALIDES), elle laissait choisir une
    // périodicité que l'enregistrement refusait.
    const fige = charge !== null && charge.structure_figee;

    const [type, setType] = useState<'depense' | 'recette'>(charge?.type ?? 'depense');
    const [libelle, setLibelle] = useState(charge?.libelle ?? '');
    const [montant, setMontant] = useState(charge ? charge.montant.replace('.', ',') : '');
    const [periodicite, setPeriodicite] = useState<PeriodiciteCharge>(charge?.periodicite ?? 'mensuelle');
    const [jour, setJour] = useState(String(charge?.jour_echeance ?? Number(aujourdHui().slice(8, 10))));
    const [dateDebut, setDateDebut] = useState(charge?.date_debut ?? aujourdHui());
    const [dateFin, setDateFin] = useState(charge?.date_fin ?? '');
    const [notes, setNotes] = useState(charge?.notes ?? '');

    const centimes = lireCentimes(montant);
    const montantLu = typeof centimes === 'number' && centimes > 0 ? centimes : null;

    const s = useSaisieOperation({
        type,
        base,
        montantLu,
        e,
        initiales: {
            categorie: charge?.compte_contrepartie ? AUTRE : (charge?.categorie ?? ''),
            contrepartie: charge?.compte_contrepartie
                ? {
                      id: charge.compte_contrepartie.id,
                      name: charge.compte_contrepartie.label,
                      code: charge.compte_contrepartie.code,
                      classe: Number(charge.compte_contrepartie.code[0]),
                  }
                : null,
            taux: charge?.taux_tva ?? null,
            // Un loyer, un abonnement se règlent le plus souvent par virement ou prélèvement.
            mode: charge?.mode ?? 'virement',
            compte: charge?.compte_tresorerie?.id ?? null,
            tiers: charge?.tiers?.id ?? null,
        },
    });

    const jourValide = erreurJour(jour, periodicite) === null;
    const apercu =
        jourValide && /^\d{4}-\d{2}-\d{2}$/.test(dateDebut)
            ? apercuEcheances({ periodicite, jour_echeance: Number(jour), date_debut: dateDebut, date_fin: dateFin || null }, aujourdHui())
            : [];

    const changerType = (t: 'depense' | 'recette') => {
        setType(t);
        e.effacer('type');
        // Une catégorie de dépense n'est pas une catégorie de recette.
        s.choisirCategorie('');
    };

    const changerPeriodicite = (p: PeriodiciteCharge) => {
        setPeriodicite(p);
        e.effacer('periodicite');
        e.effacer('jour_echeance');
        // Un 15 n'est pas un jour de la semaine : lundi par défaut.
        if (p === 'hebdomadaire' && Number(jour) > 7) setJour('1');
    };

    const enregistrer = useMutation({
        mutationFn: async (corps: Record<string, unknown>) =>
            charge === null
                ? (await api.post<{ data: ChargeRecurrente }>('/tresorerie/charges', corps, EN_FRANCAIS)).data.data
                : (await api.put<{ data: ChargeRecurrente }>(`/tresorerie/charges/${charge.id}`, corps, EN_FRANCAIS)).data.data,
        onSuccess: (resultat) => {
            invaliderPrevisionnel(queryClient);
            onEnregistree(resultat);
        },
        onError: (err) =>
            e.refus(err, "La charge n'a pas pu être enregistrée.", s.parCompte ? {} : { compte_contrepartie_id: 'categorie' }),
    });

    const envoyer = (ev: FormEvent) => {
        ev.preventDefault();
        if (enregistrer.isPending) return;

        const locales: Partial<Record<Champ, string>> = {};
        if (libelle.trim() === '') locales.libelle = 'Donnez un libellé à la charge (« Loyer du dépôt », « Abonnement internet »…).';
        const m = erreurMontant(montant);
        if (m) locales.montant = m;
        const j = erreurJour(jour, periodicite);
        if (j) locales.jour_echeance = j;
        if (!/^\d{4}-\d{2}-\d{2}$/.test(dateDebut)) locales.date_debut = 'Saisissez la date de la première échéance possible.';
        if (dateFin !== '' && dateFin < dateDebut) locales.date_fin = 'La date de fin ne peut pas précéder la date de début.';
        Object.assign(locales, s.controles());
        if (e.bloquer(locales) || montantLu === null) return;

        e.vider();
        // Tous les champs, à la création comme en modification : un champ
        // vidé doit partir à null (une modification est partielle côté serveur).
        enregistrer.mutate({
            type,
            libelle: libelle.trim(),
            montant: centimesVersMontant(montantLu),
            periodicite,
            jour_echeance: Number(jour),
            date_debut: dateDebut,
            date_fin: dateFin === '' ? null : dateFin,
            categorie: s.parCompte ? null : s.categorie,
            compte_contrepartie_id: s.parCompte ? s.contrepartie!.id : null,
            taux_tva: s.tauxEffectif,
            mode: s.mode,
            // null : le compte par défaut du mode, résolu au paiement.
            compte_tresorerie_id: s.chequeEnTransit ? null : (s.compteDesigne?.id ?? null),
            tiers_id: s.tiers,
            notes: notes.trim() === '' ? null : notes.trim(),
        });
    };

    const idAideFige = `${base}-fige`;
    const idApercu = `${base}-apercu`;
    const idAideJour = `${base}-aide-jour`;

    return (
        <Surcouche onFermer={onFermer} etiquettePar={titre} retourFocus={retourFocus}>
            <div lang="fr" className="relative">
                <p aria-live="polite" className="sr-only">
                    {e.annonce}
                </p>
                <EntetePanneau
                    id={titre}
                    titre={charge === null ? 'Nouvelle charge récurrente' : `Modifier « ${charge.libelle} »`}
                    sousTitre="Un modèle : chaque échéance se paie d'un geste, rien n'est écrit d'avance"
                    onFermer={onFermer}
                />

                <form onSubmit={envoyer} noValidate className="mt-4 space-y-4">
                    <fieldset aria-describedby={fige ? idAideFige : undefined} className="min-w-0">
                        <legend className={LIBELLE}>Nature</legend>
                        <div className="flex flex-wrap gap-x-6 gap-y-2">
                            {(
                                [
                                    ['depense', 'Dépense (une sortie)'],
                                    ['recette', 'Recette (une entrée)'],
                                ] as const
                            ).map(([valeur, texte]) => (
                                <div key={valeur} className="flex items-center gap-2">
                                    <input
                                        id={valeur === 'depense' ? e.idChamp('type') : `${e.idChamp('type')}-recette`}
                                        type="radio"
                                        name="type"
                                        value={valeur}
                                        checked={type === valeur}
                                        disabled={fige}
                                        onChange={() => changerType(valeur)}
                                        aria-invalid={e.erreurs.type ? true : false}
                                        className="size-4 accent-emerald-600"
                                    />
                                    <label htmlFor={valeur === 'depense' ? e.idChamp('type') : `${e.idChamp('type')}-recette`} className="text-sm text-slate-700">
                                        {texte}
                                    </label>
                                </div>
                            ))}
                        </div>
                        {e.message('type')}
                    </fieldset>
                    {fige && (
                        <p id={idAideFige} className="-mt-2 text-xs text-slate-500">
                            Une échéance a déjà été payée (même si ce paiement a été annulé depuis) ou ignorée : la nature et la périodicité ne
                            changent plus. Terminez la charge (date de fin) et créez-en une nouvelle.
                        </p>
                    )}

                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="min-w-0">
                            <label htmlFor={e.idChamp('libelle')} className={LIBELLE}>
                                Libellé <span aria-hidden className="text-red-600">*</span>
                            </label>
                            <input
                                {...e.aria('libelle')}
                                name="libelle"
                                data-autofocus
                                required
                                maxLength={255}
                                value={libelle}
                                onChange={(ev) => {
                                    setLibelle(ev.target.value);
                                    e.effacer('libelle');
                                }}
                                placeholder={type === 'depense' ? 'Loyer du dépôt, abonnement…' : 'Sous-location, redevance…'}
                                className={`${CHAMP} ${e.bordure('libelle')}`}
                            />
                            {e.message('libelle')}
                        </div>
                        <div className="min-w-0">
                            <label htmlFor={e.idChamp('montant')} className={LIBELLE}>
                                Montant prévu (TTC) <span aria-hidden className="text-red-600">*</span>
                            </label>
                            <input
                                {...e.aria('montant', s.ventilation && s.ids.ventilation)}
                                name="montant"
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
                    </div>

                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="min-w-0">
                            <label htmlFor={e.idChamp('periodicite')} className={LIBELLE}>
                                Périodicité
                            </label>
                            <select
                                {...e.aria('periodicite', fige && idAideFige)}
                                name="periodicite"
                                value={periodicite}
                                disabled={fige}
                                onChange={(ev) => changerPeriodicite(ev.target.value as PeriodiciteCharge)}
                                className={`${CHAMP} ${e.bordure('periodicite')}`}
                            >
                                {Object.entries(PERIODICITES).map(([valeur, texte]) => (
                                    <option key={valeur} value={valeur}>
                                        {texte}
                                    </option>
                                ))}
                            </select>
                            {e.message('periodicite')}
                        </div>
                        <div className="min-w-0">
                            <label htmlFor={e.idChamp('jour_echeance')} className={LIBELLE}>
                                {periodicite === 'hebdomadaire' ? 'Jour de la semaine' : "Jour d'échéance"}{' '}
                                <span aria-hidden className="text-red-600">*</span>
                            </label>
                            {periodicite === 'hebdomadaire' ? (
                                <select
                                    {...e.aria('jour_echeance')}
                                    name="jour_echeance"
                                    value={jour}
                                    onChange={(ev) => {
                                        setJour(ev.target.value);
                                        e.effacer('jour_echeance');
                                    }}
                                    className={`${CHAMP} ${e.bordure('jour_echeance')}`}
                                >
                                    {JOURS_SEMAINE.map((nom, i) => (
                                        <option key={nom} value={i + 1}>
                                            {nom}
                                        </option>
                                    ))}
                                </select>
                            ) : (
                                <input
                                    {...e.aria('jour_echeance', idAideJour)}
                                    name="jour_echeance"
                                    required
                                    inputMode="numeric"
                                    autoComplete="off"
                                    maxLength={2}
                                    value={jour}
                                    onChange={(ev) => {
                                        setJour(ev.target.value);
                                        e.effacer('jour_echeance');
                                    }}
                                    onBlur={() => jour !== '' && e.controler('jour_echeance', "Jour d'échéance", erreurJour(jour, periodicite))}
                                    className={`${CHAMP} ${e.bordure('jour_echeance')} tabular-nums`}
                                />
                            )}
                            {periodicite !== 'hebdomadaire' && (
                                <p id={idAideJour} className="mt-1 text-xs text-slate-500">
                                    De 1 à 31 ; un jour absent du mois est ramené à son dernier jour.
                                </p>
                            )}
                            {e.message('jour_echeance')}
                        </div>
                    </div>

                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="min-w-0">
                            <label htmlFor={e.idChamp('date_debut')} className={LIBELLE}>
                                À partir du <span aria-hidden className="text-red-600">*</span>
                            </label>
                            <input
                                {...e.aria('date_debut', idApercu)}
                                name="date_debut"
                                type="date"
                                required
                                value={dateDebut}
                                onChange={(ev) => {
                                    setDateDebut(ev.target.value);
                                    e.effacer('date_debut');
                                }}
                                className={`${CHAMP} ${e.bordure('date_debut')}`}
                            />
                            {e.message('date_debut')}
                        </div>
                        <div className="min-w-0">
                            <label htmlFor={e.idChamp('date_fin')} className={LIBELLE}>
                                Jusqu'au <span className="font-normal text-slate-500">(facultatif)</span>
                            </label>
                            <input
                                {...e.aria('date_fin')}
                                name="date_fin"
                                type="date"
                                min={dateDebut || undefined}
                                value={dateFin}
                                onChange={(ev) => {
                                    setDateFin(ev.target.value);
                                    e.effacer('date_fin');
                                }}
                                className={`${CHAMP} ${e.bordure('date_fin')}`}
                            />
                            {e.message('date_fin')}
                        </div>
                    </div>

                    {/* Ce que le calendrier donnera, avec la règle du serveur. */}
                    <p id={idApercu} className="rounded-lg bg-emerald-50 px-3 py-2 text-xs leading-relaxed text-emerald-900">
                        {jourValide ? (
                            <>
                                Échéance {periodiciteLisible({ periodicite, jour_echeance: Number(jour), date_debut: dateDebut || aujourdHui() })}.
                                {apercu.length > 0 ? (
                                    <span className="block">
                                        Prochaines : <span className="tabular-nums">{apercu.map((d) => dateFr(d)).join(' · ')}</span>
                                    </span>
                                ) : (
                                    <span className="block">Aucune échéance à venir avec ces dates.</span>
                                )}
                            </>
                        ) : (
                            "Les prochaines échéances s'afficheront ici."
                        )}
                    </p>

                    <ChampImputation s={s} e={e} />

                    <ChampsTvaMode s={s} e={e} />

                    <ChampCompteTresorerie s={s} e={e} defautExplicite libelle={type === 'depense' ? 'Payée depuis' : 'Reçue sur'} />

                    <ChampTiers s={s} e={e} tiersConnu={charge?.tiers ?? null} />

                    <div>
                        <label htmlFor={e.idChamp('notes')} className={LIBELLE}>
                            Notes <span className="font-normal text-slate-500">(facultatif)</span>
                        </label>
                        <textarea
                            {...e.aria('notes')}
                            name="notes"
                            rows={2}
                            maxLength={2000}
                            value={notes}
                            onChange={(ev) => {
                                setNotes(ev.target.value);
                                e.effacer('notes');
                            }}
                            placeholder="Bail 3-6-9, n° de contrat…"
                            className={`${CHAMP} ${e.bordure('notes')}`}
                        />
                        {e.message('notes')}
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
                            {enregistrer.isPending ? 'Enregistrement…' : charge === null ? 'Créer la charge' : 'Enregistrer les modifications'}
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
