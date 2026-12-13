import { useEffect, useId, useState, type FormEvent } from 'react';
import { COMPARAISONS, raccourcis, type Comparaison, type Periode } from '@/pages/compta/rapports/periode';

/**
 * Le filtre de période COMMUN aux états, posé sous la barre d'onglets.
 *
 * - Les raccourcis s'appliquent d'un geste ; celui qui correspond à la
 *   période affichée est marqué (aria-pressed ET fond plein, pas que la
 *   couleur). Sans période dans l'adresse, c'est « Exercice en cours ».
 * - Du / au s'appliquent par le bouton (ou Entrée) : un champ date déclenche
 *   un changement à chaque chiffre tapé, on ne recalcule pas un bilan pour
 *   une année à moitié saisie.
 * - La comparaison s'applique tout de suite ; elle ne joue que sur le CPC, le
 *   bilan et l'analyse des ventes, et le dit.
 */
export default function FiltrePeriode({ periode, avecComparaison }: { periode: Periode; avecComparaison: boolean }) {
    const ids = useId();
    const liste = raccourcis();
    const defaut = liste[0];
    const du = periode.du || (periode.au ? '' : defaut.du);
    const au = periode.au || (periode.du ? '' : defaut.au);
    const [saisie, setSaisie] = useState({ du, au });
    const [erreur, setErreur] = useState<string | null>(null);

    // L'adresse change (raccourci, retour arrière) : les champs la suivent.
    useEffect(() => {
        setSaisie({ du, au });
        setErreur(null);
    }, [du, au]);

    const actif = liste.find((r) => r.du === du && r.au === au)?.cle ?? null;

    const appliquer = (e: FormEvent) => {
        e.preventDefault();
        if (!saisie.du || !saisie.au) {
            setErreur('Indiquez les deux dates.');

            return;
        }
        if (saisie.du > saisie.au) {
            setErreur('La date de début doit précéder la date de fin.');

            return;
        }
        setErreur(null);
        periode.changer({ du: saisie.du, au: saisie.au });
    };

    const champ =
        'min-w-0 rounded-md border border-slate-300 bg-white px-2.5 py-1.5 text-sm tabular-nums focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500';

    return (
        <section aria-labelledby={`${ids}-titre`} className="rounded-xl bg-white p-3 shadow-sm sm:p-4">
            <h2 id={`${ids}-titre`} className="sr-only">
                Période des états
            </h2>
            <div className="flex flex-wrap items-center gap-2" role="group" aria-label="Raccourcis de période">
                {liste.map((r) => (
                    <button
                        key={r.cle}
                        type="button"
                        aria-pressed={actif === r.cle}
                        onClick={() => periode.changer({ du: r.du, au: r.au })}
                        // Pas la couleur seule : la coche dit aussi le raccourci choisi, et
                        // reste visible en couleurs forcées (où fond et bordure sont remplacés).
                        className={`min-h-9 rounded-full border px-3 text-sm font-medium transition ${
                            actif === r.cle
                                ? 'border-emerald-700 bg-emerald-700 text-white forced-colors:border-[Highlight] forced-colors:outline-2 forced-colors:outline-[Highlight]'
                                : 'border-slate-300 bg-white text-slate-700 hover:bg-slate-50'
                        }`}
                    >
                        {actif === r.cle && <span aria-hidden>✓ </span>}
                        {r.libelle}
                    </button>
                ))}
            </div>

            <div className="mt-3 flex flex-wrap items-end gap-x-4 gap-y-3 border-t border-slate-100 pt-3">
                <form
                    onSubmit={appliquer}
                    noValidate
                    className="flex flex-wrap items-end gap-2"
                    aria-describedby={erreur ? `${ids}-erreur` : undefined}
                >
                    <div className="flex flex-col">
                        <label htmlFor={`${ids}-du`} className="text-xs font-medium text-slate-600">
                            Du
                        </label>
                        <input
                            id={`${ids}-du`}
                            type="date"
                            value={saisie.du}
                            onChange={(e) => setSaisie((s) => ({ ...s, du: e.target.value }))}
                            aria-invalid={erreur ? true : undefined}
                            className={champ}
                        />
                    </div>
                    <div className="flex flex-col">
                        <label htmlFor={`${ids}-au`} className="text-xs font-medium text-slate-600">
                            Au
                        </label>
                        <input
                            id={`${ids}-au`}
                            type="date"
                            value={saisie.au}
                            onChange={(e) => setSaisie((s) => ({ ...s, au: e.target.value }))}
                            aria-invalid={erreur ? true : undefined}
                            className={champ}
                        />
                    </div>
                    <button
                        type="submit"
                        disabled={saisie.du === du && saisie.au === au}
                        className="min-h-9 rounded-md bg-emerald-600 px-3 text-sm font-medium text-white transition hover:bg-emerald-700 disabled:cursor-default disabled:opacity-50"
                    >
                        Appliquer
                    </button>
                </form>

                {avecComparaison && (
                    <div className="flex flex-col">
                        <label htmlFor={`${ids}-cmp`} className="text-xs font-medium text-slate-600">
                            Comparer à
                        </label>
                        <select
                            id={`${ids}-cmp`}
                            value={periode.comparaison}
                            onChange={(e) =>
                                periode.changer({
                                    comparaison: e.target.value as Comparaison,
                                })
                            }
                            className={`${champ} pe-8`}
                        >
                            {COMPARAISONS.map((c) => (
                                <option key={c.cle} value={c.cle}>
                                    {c.libelle}
                                </option>
                            ))}
                        </select>
                    </div>
                )}
            </div>
            {/* Toujours présente (vide, sans hauteur) : une région d'alerte n'annonce que ce qui change en elle. */}
            <div role="alert">
                {erreur && (
                    <p id={`${ids}-erreur`} className="mt-2 text-sm text-red-700">
                        {erreur}
                    </p>
                )}
            </div>
        </section>
    );
}
