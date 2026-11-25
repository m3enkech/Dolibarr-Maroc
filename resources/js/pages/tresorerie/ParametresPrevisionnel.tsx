import { useId, useState, type FormEvent } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import Surcouche from '@/components/Surcouche';
import { api } from '@/lib/api';
import { centimesVersMontant, EN_FRANCAIS, invaliderPrevisionnel, lireCentimes } from '@/pages/tresorerie/commun';
import { CHAMP, EntetePanneau, LIBELLE, useErreursFormulaire } from '@/pages/tresorerie/useErreursFormulaire';
import type { ParametresPrevisionnel as Parametres } from '@/types';

type Champ = 'seuil_alerte' | 'tva_previsionnel' | 'tva_periodicite';
const ORDRE: Champ[] = ['seuil_alerte', 'tva_previsionnel', 'tva_periodicite'];

/** « 20000.00 » → « 20 000,00 » à l'écran, « -5000.00 » → « -5 000,00 ». */
const versSaisie = (montant: string) => {
    const n = parseFloat(montant);

    return `${n < 0 ? '-' : ''}${new Intl.NumberFormat('fr-FR', { minimumFractionDigits: 2, maximumFractionDigits: 2, useGrouping: false }).format(Math.abs(n))}`;
};

/**
 * Un seuil TAPÉ, en centimes SIGNÉS : un seuil négatif est une autorisation de
 * découvert (« -50 000 » : l'alerte ne sonne que sous −50 000 MAD).
 */
function lireSeuil(saisie: string): number | null | 'decimales' {
    const net = saisie.trim();
    const negatif = /^[-−]/.test(net);
    const centimes = lireCentimes(negatif ? net.slice(1) : net);

    return typeof centimes === 'number' ? (negatif ? -centimes : centimes) : centimes;
}

function erreurSeuil(saisie: string): string | null {
    const lu = lireSeuil(saisie);
    if (saisie.trim() === '') return 'Saisissez le seuil, 0 pour être alerté dès que le solde prévu devient négatif.';
    if (lu === 'decimales') return 'Le seuil se saisit au centime près : deux décimales au plus.';
    if (lu === null) return 'Saisissez un nombre, par exemple 20 000 ou -50 000.';
    if (Math.abs(lu) > 999_999_999_999) return 'Ce seuil est hors de portée.';

    return null;
}

/**
 * Les réglages du prévisionnel — réservés à qui écrit en comptabilité (la
 * route est en `compta` écriture) :
 *
 * - le SEUIL D'ALERTE : le prévisionnel signale la première semaine dont le
 *   solde de fin passe dessous, et le tableau de bord le répète. Négatif, c'est
 *   un découvert autorisé ;
 * - la TVA ESTIMÉE : projetée ou non, et selon le régime de déclaration
 *   (mensuel dès 1 000 000 MAD de chiffre d'affaires, trimestriel en deçà).
 *
 * Deux choix exclusifs : des boutons radio, tous visibles (guide « forms »).
 */
export default function ParametresPrevisionnel({
    initiales,
    onFermer,
    onEnregistres,
}: {
    initiales: Parametres;
    onFermer: () => void;
    onEnregistres: (parametres: Parametres) => void;
}) {
    const queryClient = useQueryClient();
    const base = useId();
    const titre = `${base}-titre`;
    const e = useErreursFormulaire<Champ>(base, ORDRE);

    const [seuil, setSeuil] = useState(versSaisie(initiales.seuil_alerte));
    const [tva, setTva] = useState(initiales.tva_previsionnel);
    const [periodicite, setPeriodicite] = useState(initiales.tva_periodicite);
    const idAideSeuil = `${base}-aide-seuil`;
    const idAidePeriodicite = `${base}-aide-periodicite`;

    const enregistrer = useMutation({
        mutationFn: async (corps: Record<string, unknown>) =>
            (await api.put<{ data: Parametres }>('/tresorerie/parametres', corps, EN_FRANCAIS)).data.data,
        onSuccess: (parametres) => {
            invaliderPrevisionnel(queryClient);
            onEnregistres(parametres);
        },
        onError: (err) => e.refus(err, "Les réglages n'ont pas pu être enregistrés."),
    });

    const envoyer = (ev: FormEvent) => {
        ev.preventDefault();
        const m = erreurSeuil(seuil);
        if (e.bloquer(m ? { seuil_alerte: m } : {})) return;
        const centimes = lireSeuil(seuil) as number;

        e.vider();
        enregistrer.mutate({
            seuil_alerte: `${centimes < 0 ? '-' : ''}${centimesVersMontant(Math.abs(centimes))}`,
            tva_previsionnel: tva,
            tva_periodicite: periodicite,
        });
    };

    return (
        <Surcouche onFermer={onFermer} etiquettePar={titre}>
            <div lang="fr" className="relative">
                <p aria-live="polite" className="sr-only">
                    {e.annonce}
                </p>
                <EntetePanneau id={titre} titre="Réglages du prévisionnel" sousTitre="Pour toute l'entreprise" onFermer={onFermer} />

                <form onSubmit={envoyer} noValidate className="mt-4 space-y-5">
                    <div>
                        <label htmlFor={e.idChamp('seuil_alerte')} className={LIBELLE}>
                            Seuil d'alerte (MAD) <span aria-hidden className="text-red-600">*</span>
                        </label>
                        <p id={idAideSeuil} className="mb-1.5 text-xs text-slate-500">
                            Alerte dès qu'une semaine finit sous ce solde. 0 : dès que la trésorerie prévue devient négative ; un
                            montant négatif (« -50 000 ») : votre découvert autorisé.
                        </p>
                        <input
                            {...e.aria('seuil_alerte', idAideSeuil)}
                            name="seuil_alerte"
                            data-autofocus
                            required
                            inputMode="decimal"
                            autoComplete="off"
                            dir="ltr"
                            value={seuil}
                            onChange={(ev) => {
                                setSeuil(ev.target.value);
                                e.effacer('seuil_alerte');
                            }}
                            onBlur={() => e.controler('seuil_alerte', "Seuil d'alerte", erreurSeuil(seuil))}
                            className={`${CHAMP} ${e.bordure('seuil_alerte')} text-end tabular-nums`}
                        />
                        {e.message('seuil_alerte')}
                    </div>

                    <div>
                        <div className="flex items-start gap-2">
                            <input
                                {...e.aria('tva_previsionnel')}
                                type="checkbox"
                                name="tva_previsionnel"
                                checked={tva}
                                onChange={(ev) => setTva(ev.target.checked)}
                                className="mt-0.5 size-4 shrink-0 accent-emerald-600"
                            />
                            <label htmlFor={e.idChamp('tva_previsionnel')} className="text-sm text-slate-700">
                                Projeter la TVA à payer (estimation)
                                <span className="block text-xs text-slate-500">
                                    Collectée moins déductible de chaque période, lues au grand livre, à l'échéance de la déclaration.
                                </span>
                            </label>
                        </div>
                        {e.message('tva_previsionnel')}
                    </div>

                    <fieldset disabled={!tva} aria-describedby={idAidePeriodicite} className="min-w-0 disabled:opacity-60">
                        <legend className={LIBELLE}>Déclaration de la TVA</legend>
                        <p id={idAidePeriodicite} className="mb-2 text-xs text-slate-500">
                            Mensuelle dès 1 000 000 MAD de chiffre d'affaires, trimestrielle en deçà. Paiement avant la fin du mois qui suit la
                            période.
                        </p>
                        <div className="flex flex-wrap gap-x-6 gap-y-2">
                            {(
                                [
                                    ['mensuelle', 'Mensuelle'],
                                    ['trimestrielle', 'Trimestrielle'],
                                ] as const
                            ).map(([valeur, texte]) => (
                                <div key={valeur} className="flex items-center gap-2">
                                    <input
                                        id={`${base}-periodicite-${valeur}`}
                                        type="radio"
                                        name="tva_periodicite"
                                        value={valeur}
                                        checked={periodicite === valeur}
                                        onChange={() => setPeriodicite(valeur)}
                                        className="size-4 accent-emerald-600"
                                    />
                                    <label htmlFor={`${base}-periodicite-${valeur}`} className="text-sm text-slate-700">
                                        {texte}
                                    </label>
                                </div>
                            ))}
                        </div>
                    </fieldset>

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
                            {enregistrer.isPending ? 'Enregistrement…' : 'Enregistrer les réglages'}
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
