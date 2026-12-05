import { Fragment, useEffect, useId, useRef, useState, type FormEvent } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import Surcouche from '@/components/Surcouche';
import { api } from '@/lib/api';
import { formatMAD } from '@/lib/format';
import { CHAMP, EntetePanneau, LIBELLE, useErreursFormulaire } from '@/lib/useErreursFormulaire';
import { centimesVersMontant, dateFr, lireCentimes, signe } from '@/pages/tresorerie/commun';

interface Immo {
    id: number;
    code: string;
    label: string;
    category: string;
    date_acquisition: string;
    valeur_acquisition: string;
    duree_annees: number;
    compte_immo: string | null;
    compte_amort: string | null;
    statut: 'en_service' | 'cede';
    date_cession: string | null;
    valeur_cession: string | null;
    cumul_amortissement: string;
    vna: string;
    facture_achat?: string | null;
}

interface Categorie {
    cle: string;
    label: string;
    compte_immo: string;
    compte_amort: string;
    duree: number;
}

interface PlanRow {
    annee: number;
    mois: number;
    dotation: string;
    cumul: string;
    vna: string;
}

export default function Immobilisations() {
    const [showForm, setShowForm] = useState(false);
    const [expanded, setExpanded] = useState<number | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [message, setMessage] = useState<string | null>(null);
    // L'immobilisation dont on saisit la cession (la fenêtre remplace les
    // trois window.prompt enchaînés).
    const [aCeder, setACeder] = useState<Immo | null>(null);
    // Cédée, l'immobilisation perd son bouton « Céder » : la fenêtre rend
    // alors le focus au tableau.
    const tableau = useRef<HTMLTableElement>(null);
    const queryClient = useQueryClient();

    const anneeCourante = new Date().getFullYear();

    const [label, setLabel] = useState('');
    const [category, setCategory] = useState('materiel_informatique');
    const [dateAcq, setDateAcq] = useState(`${anneeCourante}-01-01`);
    const [valeur, setValeur] = useState('');
    const [duree, setDuree] = useState('5');

    const { data: categories } = useQuery({
        queryKey: ['immo-categories'],
        queryFn: async () => {
            const { data } = await api.get<{ data: Categorie[] }>('/compta/immobilisations/categories');
            return data.data;
        },
    });

    const { data, isLoading } = useQuery({
        queryKey: ['immobilisations'],
        queryFn: async () => {
            const { data } = await api.get<{ data: Immo[]; meta: { total: number } }>('/compta/immobilisations', {
                params: { per_page: 100 },
            });
            return data.data;
        },
    });

    const { data: detail } = useQuery({
        queryKey: ['immo-detail', expanded],
        queryFn: async () => {
            const { data } = await api.get<{ plan: PlanRow[]; dotations_comptabilisees: { annee: number; montant: string }[] }>(
                `/compta/immobilisations/${expanded}`,
            );
            return data;
        },
        enabled: expanded !== null,
    });

    /** Rend la relecture de la LISTE : la cession attend qu'elle soit faite pour fermer sa fenêtre. */
    const invalidate = () => {
        queryClient.invalidateQueries({ queryKey: ['immo-detail'] });
        queryClient.invalidateQueries({ queryKey: ['compta-ecritures'] });
        queryClient.invalidateQueries({ queryKey: ['compta-balance'] });

        return queryClient.invalidateQueries({ queryKey: ['immobilisations'] });
    };

    const onError = (err: any) => {
        setMessage(null);
        const messages = err?.response?.data?.errors;
        setError(
            messages
                ? (Object.values(messages).flat() as string[]).join(' ')
                : err?.response?.data?.message ?? 'Action impossible.',
        );
    };

    const creer = useMutation({
        mutationFn: () =>
            api.post('/compta/immobilisations', {
                label,
                category,
                date_acquisition: dateAcq,
                valeur_acquisition: parseFloat(valeur),
                duree_annees: parseInt(duree, 10),
            }),
        onSuccess: () => {
            setError(null);
            setLabel('');
            setValeur('');
            setShowForm(false);
            invalidate();
        },
        onError,
    });

    const dotations = useMutation({
        mutationFn: (annee: number) => api.post('/compta/immobilisations/dotations', { annee }),
        onSuccess: ({ data }) => {
            setError(null);
            setMessage(
                data.immobilisations > 0
                    ? `Dotations ${data.ecriture} : ${data.immobilisations} immobilisation(s), ${formatMAD(data.total)} — écriture générée.`
                    : 'Aucune dotation à générer pour cette année (déjà fait ou aucun bien concerné).',
            );
            invalidate();
        },
        onError,
    });

    // La fenêtre reste ouverte (bouton « Enregistrement… ») jusqu'à la liste
    // relue : la ligne perd son « Céder » dans le rendu même qui ferme la
    // fenêtre, et son repli (le tableau) reçoit alors le focus.
    const apresCession = async (immo: Immo, rebut: boolean) => {
        await invalidate();
        setError(null);
        setAAnnoncer(
            rebut
                ? `Immobilisation ${immo.code} mise au rebut — sortie de l'actif générée.`
                : `Immobilisation ${immo.code} cédée — sortie de l'actif + produit avec TVA collectée générés.`,
        );
        setACeder(null);
    };

    // Le compte rendu attend que la fenêtre soit FERMÉE (effet, donc après son
    // retrait) : posé pendant qu'elle est ouverte, il naîtrait dans une page
    // inerte, que les lecteurs d'écran ne lisent pas, et la région polie
    // n'aurait plus rien de neuf à dire à la fermeture.
    const [aAnnoncer, setAAnnoncer] = useState<string | null>(null);
    useEffect(() => {
        if (aCeder !== null || aAnnoncer === null) return;
        setMessage(aAnnoncer);
        setAAnnoncer(null);
    }, [aCeder, aAnnoncer]);

    const onCategory = (cle: string) => {
        setCategory(cle);
        const cat = categories?.find((c) => c.cle === cle);
        if (cat) setDuree(String(cat.duree));
    };

    const handleSubmit = (e: FormEvent) => {
        e.preventDefault();
        creer.mutate();
    };

    const catLabel = (cle: string) => categories?.find((c) => c.cle === cle)?.label ?? cle;

    const input =
        'rounded-md border border-slate-300 bg-white px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500';

    return (
        <div className="space-y-4">
            <div className="flex flex-wrap items-center gap-3">
                <button
                    onClick={() => setShowForm((v) => !v)}
                    className="rounded-md bg-emerald-600 px-4 py-2 text-sm font-medium text-white transition hover:bg-emerald-700"
                >
                    + Immobilisation
                </button>
                <button
                    onClick={() => dotations.mutate(anneeCourante)}
                    disabled={dotations.isPending}
                    className="rounded-md border border-emerald-600 px-4 py-2 text-sm font-medium text-emerald-700 transition hover:bg-emerald-50 disabled:opacity-50"
                >
                    ⚙ Générer les dotations {anneeCourante}
                </button>
                <span className="text-xs text-slate-500">
                    L'acquisition se comptabilise via la facture fournisseur ou une OD ; ce module gère
                    l'amortissement et la cession.
                </span>
            </div>

            {/* Régions vivantes TOUJOURS présentes : le compte rendu d'une
                cession arrive quand sa fenêtre se ferme, et doit être lu. */}
            <div role="status">
                {message && <p className="rounded-md bg-emerald-50 px-3 py-2 text-sm text-emerald-700">{message}</p>}
            </div>
            <div role="alert">{error && <p className="rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">{error}</p>}</div>

            {showForm && (
                <form onSubmit={handleSubmit} className="rounded-xl bg-white p-5 shadow-sm">
                    <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                        <div className="lg:col-span-2">
                            <label className="mb-1 block text-xs font-medium text-slate-600">Désignation</label>
                            <input required value={label} onChange={(e) => setLabel(e.target.value)} className={`${input} w-full`} />
                        </div>
                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-600">Catégorie</label>
                            <select value={category} onChange={(e) => onCategory(e.target.value)} className={`${input} w-full`}>
                                {categories?.map((cat) => (
                                    <option key={cat.cle} value={cat.cle}>
                                        {cat.label} ({cat.compte_immo})
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-600">Date d'acquisition</label>
                            <input type="date" value={dateAcq} onChange={(e) => setDateAcq(e.target.value)} className={`${input} w-full`} />
                        </div>
                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-600">Valeur HT (MAD)</label>
                            <input type="number" step="0.01" min="0" required value={valeur} onChange={(e) => setValeur(e.target.value)} className={`${input} w-full`} />
                        </div>
                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-600">Durée (années)</label>
                            <input type="number" min="1" max="40" required value={duree} onChange={(e) => setDuree(e.target.value)} className={`${input} w-full`} />
                        </div>
                    </div>
                    <div className="mt-4">
                        <button
                            type="submit"
                            disabled={creer.isPending}
                            className="rounded-md bg-emerald-600 px-4 py-2 text-sm font-medium text-white transition hover:bg-emerald-700 disabled:opacity-60"
                        >
                            Enregistrer
                        </button>
                    </div>
                </form>
            )}

            <div className="overflow-x-auto rounded-xl bg-white shadow-sm">
                <table ref={tableau} tabIndex={-1} aria-label="Immobilisations" className="w-full text-left text-sm focus:outline-none">
                    <thead className="border-b border-slate-200 bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                        <tr>
                            <th className="px-4 py-3">Code</th>
                            <th className="px-4 py-3">Désignation</th>
                            <th className="px-4 py-3">Acquisition</th>
                            <th className="px-4 py-3 text-right">Valeur HT</th>
                            <th className="px-4 py-3 text-right">Cumul amort.</th>
                            <th className="px-4 py-3 text-right">VNA</th>
                            <th className="px-4 py-3">Statut</th>
                            <th className="px-4 py-3 text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100">
                        {isLoading && (
                            <tr><td colSpan={8} className="px-4 py-8 text-center text-slate-400">Chargement…</td></tr>
                        )}
                        {!isLoading && data?.length === 0 && (
                            <tr>
                                <td colSpan={8} className="px-4 py-8 text-center text-slate-400">
                                    Aucune immobilisation enregistrée.
                                </td>
                            </tr>
                        )}
                        {data?.map((immo) => (
                            <Fragment key={immo.id}>
                                <tr className="hover:bg-slate-50">
                                    <td className="px-4 py-3 font-mono text-xs text-slate-600">{immo.code}</td>
                                    <td className="px-4 py-3">
                                        <button
                                            onClick={() => setExpanded(expanded === immo.id ? null : immo.id)}
                                            className="font-medium text-slate-900 hover:text-emerald-700"
                                        >
                                            {immo.label}
                                        </button>
                                        <div className="text-xs text-slate-400">
                                            {catLabel(immo.category)} · {immo.duree_annees} ans · {immo.compte_immo}
                                            {immo.facture_achat && (
                                                <span className="ml-1 rounded bg-teal-100 px-1.5 py-0.5 text-teal-700">
                                                    ⇐ {immo.facture_achat}
                                                </span>
                                            )}
                                        </div>
                                    </td>
                                    <td className="px-4 py-3 text-slate-600">{immo.date_acquisition}</td>
                                    <td className="px-4 py-3 text-right tabular-nums text-slate-700">{formatMAD(immo.valeur_acquisition)}</td>
                                    <td className="px-4 py-3 text-right tabular-nums text-slate-600">{formatMAD(immo.cumul_amortissement)}</td>
                                    <td className="px-4 py-3 text-right tabular-nums font-medium text-slate-900">{formatMAD(immo.vna)}</td>
                                    <td className="px-4 py-3">
                                        {immo.statut === 'cede' ? (
                                            <span className="rounded bg-slate-200 px-1.5 py-0.5 text-xs text-slate-700">
                                                Cédée {immo.date_cession}
                                            </span>
                                        ) : (
                                            <span className="rounded bg-emerald-100 px-1.5 py-0.5 text-xs text-emerald-700">
                                                En service
                                            </span>
                                        )}
                                    </td>
                                    <td className="px-4 py-3 text-right">
                                        <button
                                            onClick={() => setExpanded(expanded === immo.id ? null : immo.id)}
                                            className="mr-3 text-emerald-600 hover:underline"
                                        >
                                            Plan
                                        </button>
                                        {immo.statut === 'en_service' && (
                                            <button type="button" onClick={() => setACeder(immo)} className="text-amber-600 hover:underline">
                                                Céder
                                            </button>
                                        )}
                                    </td>
                                </tr>
                                {expanded === immo.id && detail && (
                                    <tr>
                                        <td colSpan={8} className="bg-slate-50 px-8 py-4">
                                            <div className="mb-2 text-xs font-semibold uppercase tracking-wide text-slate-500">
                                                Plan d'amortissement linéaire
                                            </div>
                                            <table className="w-full max-w-2xl text-xs">
                                                <thead className="text-slate-500">
                                                    <tr>
                                                        <th className="pb-1 text-left">Année</th>
                                                        <th className="pb-1 text-right">Mois</th>
                                                        <th className="pb-1 text-right">Dotation</th>
                                                        <th className="pb-1 text-right">Cumul</th>
                                                        <th className="pb-1 text-right">VNA</th>
                                                        <th className="pb-1 text-right">Comptabilisée</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    {detail.plan.map((row) => {
                                                        const posted = detail.dotations_comptabilisees.find((d) => d.annee === row.annee);
                                                        return (
                                                            <tr key={row.annee} className="border-t border-slate-200">
                                                                <td className="py-1">{row.annee}</td>
                                                                <td className="py-1 text-right text-slate-400">{row.mois}</td>
                                                                <td className="py-1 text-right tabular-nums">{formatMAD(row.dotation)}</td>
                                                                <td className="py-1 text-right tabular-nums text-slate-500">{formatMAD(row.cumul)}</td>
                                                                <td className="py-1 text-right tabular-nums">{formatMAD(row.vna)}</td>
                                                                <td className="py-1 text-right">
                                                                    {posted ? (
                                                                        <span className="rounded bg-emerald-100 px-1.5 py-0.5 text-emerald-700">✓</span>
                                                                    ) : (
                                                                        <span className="text-slate-300">—</span>
                                                                    )}
                                                                </td>
                                                            </tr>
                                                        );
                                                    })}
                                                </tbody>
                                            </table>
                                        </td>
                                    </tr>
                                )}
                            </Fragment>
                        ))}
                    </tbody>
                </table>
            </div>

            {aCeder && (
                <FormulaireCession
                    immo={aCeder}
                    onFermer={() => setACeder(null)}
                    onCedee={(rebut) => apresCession(aCeder, rebut)}
                    retourFocus={() => tableau.current}
                />
            )}
        </div>
    );
}

/** Les taux admis par le serveur (Produit::TVA_RATES) : 0 pour une cession exonérée. */
const TAUX_CESSION = [0, 7, 10, 14, 20] as const;

type ChampCession = 'date' | 'prix' | 'taux';
const ORDRE_CESSION: ChampCession[] = ['date', 'prix', 'taux'];

/** Le contrôle du prix : 0 est admis (mise au rebut), le plafond est celui du serveur. */
function erreurPrix(saisie: string): string | null {
    const centimes = lireCentimes(saisie);
    if (saisie.trim() === '') return 'Saisissez le prix de cession HT : 0 pour une mise au rebut.';
    if (centimes === 'decimales') return 'Le prix se saisit au centime près : deux décimales au plus.';
    if (centimes === null) return 'Saisissez un nombre, par exemple 12 500,00.';
    if (centimes > 99_999_999_900) return 'Le prix ne peut pas dépasser 999 999 999 MAD.';

    return null;
}

/**
 * La cession d'une immobilisation, en UN formulaire : date, prix HT, taux de
 * TVA. Il remplace trois window.prompt enchaînés, où l'on tapait la date en
 * texte (« AAAA-MM-JJ »), où un prix illisible devenait 0 — une mise au
 * rebut que personne n'avait demandée — et où chaque Annuler perdait la
 * saisie précédente.
 *
 * CE QUI PART (ImmobilisationService::ceder) : la sortie de l'actif (cumul
 * des amortissements et VNA contre la valeur brute) ; puis, si le prix n'est
 * pas nul, le produit de cession encaissé en banque, TVA collectée comprise.
 * Le récapitulatif le chiffre avant l'envoi.
 *
 * LES DÉFAUTS sont ceux d'avant : 31 décembre de l'année, prix = VNA, TVA
 * 20 %. Le serveur refuse une date antérieure à l'acquisition (on le dit
 * avant) et une date dans un exercice clôturé (son message s'affiche sous la
 * date).
 *
 * Fenêtre centrée que seuls Échap et ses boutons ferment (`fermeture`
 * « echap ») : trois champs, qu'un clic à côté ne doit pas faire perdre.
 * Écran resté en français.
 */
function FormulaireCession({
    immo,
    onFermer,
    onCedee,
    retourFocus,
}: {
    immo: Immo;
    onFermer: () => void;
    /** Appelée après l'enregistrement ; la fenêtre reste ouverte jusqu'à ce qu'elle ait fini. */
    onCedee: (rebut: boolean) => Promise<void>;
    retourFocus: () => HTMLElement | null;
}) {
    const base = useId();
    const titre = `${base}-titre`;
    const idAidePrix = `${base}-aide-prix`;
    const idAideTaux = `${base}-aide-taux`;
    const e = useErreursFormulaire<ChampCession>(base, ORDRE_CESSION);

    const [date, setDate] = useState(() => `${new Date().getFullYear()}-12-31`);
    const [prix, setPrix] = useState(() => immo.vna.replace('.', ','));
    const [taux, setTaux] = useState<number>(20);

    const centimes = lireCentimes(prix);
    const lisible = typeof centimes === 'number' && erreurPrix(prix) === null;
    // Rien à encaisser, donc pas de TVA : le taux n'a plus d'objet.
    const rebut = lisible && centimes === 0;
    const vna = Math.round(parseFloat(immo.vna) * 100);
    const tva = lisible ? Math.round((centimes * taux) / 100) : 0;
    const resultat = lisible ? centimes - vna : 0;

    const ceder = useMutation({
        mutationFn: (corps: { date_cession: string; valeur_cession: string; tva_rate: number }) =>
            api.post(`/compta/immobilisations/${immo.id}/ceder`, corps),
        onSuccess: (_res, corps) => onCedee(Number(corps.valeur_cession) === 0),
        // « date_ecriture » : l'exercice de la date est clôturé — c'est la
        // date qu'il faut changer. « statut » (déjà cédée) n'a pas de champ.
        onError: (err) =>
            e.refus(err, "La cession n'a pas pu être enregistrée.", {
                date_cession: 'date',
                date_ecriture: 'date',
                valeur_cession: 'prix',
                tva_rate: 'taux',
            }),
    });

    const envoyer = (ev: FormEvent) => {
        ev.preventDefault();
        if (ceder.isPending) return;
        const locales: Partial<Record<ChampCession, string>> = {};
        if (!/^\d{4}-\d{2}-\d{2}$/.test(date)) locales.date = 'Saisissez la date de cession.';
        else if (date < immo.date_acquisition) {
            locales.date = `La cession ne peut pas précéder l'acquisition (${dateFr(immo.date_acquisition)}).`;
        }
        const p = erreurPrix(prix);
        if (p) locales.prix = p;
        if (e.bloquer(locales) || typeof centimes !== 'number') return;

        e.vider();
        ceder.mutate({ date_cession: date, valeur_cession: centimesVersMontant(centimes), tva_rate: centimes === 0 ? 0 : taux });
    };

    return (
        <Surcouche forme="centre" largeur="max-w-lg" fermeture="echap" onFermer={onFermer} etiquettePar={titre} retourFocus={retourFocus}>
            <div lang="fr" className="relative">
                <p aria-live="polite" className="sr-only">
                    {e.annonce}
                </p>
                <EntetePanneau
                    id={titre}
                    titre="Céder l'immobilisation"
                    sousTitre={
                        <>
                            <span className="font-mono">{immo.code}</span> · {immo.label}
                        </>
                    }
                    onFermer={onFermer}
                />

                <form onSubmit={envoyer} noValidate className="mt-4 space-y-4">
                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="min-w-0">
                            <label htmlFor={e.idChamp('date')} className={LIBELLE}>
                                Date de cession <span aria-hidden className="text-red-600">*</span>
                            </label>
                            <input
                                {...e.aria('date')}
                                name="date_cession"
                                type="date"
                                required
                                data-autofocus
                                min={immo.date_acquisition}
                                value={date}
                                onChange={(ev) => {
                                    setDate(ev.target.value);
                                    e.effacer('date');
                                }}
                                className={`${CHAMP} ${e.bordure('date')}`}
                            />
                            {e.message('date')}
                        </div>
                        <div className="min-w-0">
                            <label htmlFor={e.idChamp('prix')} className={LIBELLE}>
                                Prix de cession HT (MAD) <span aria-hidden className="text-red-600">*</span>
                            </label>
                            <input
                                {...e.aria('prix', idAidePrix)}
                                name="valeur_cession"
                                required
                                inputMode="decimal"
                                autoComplete="off"
                                dir="ltr"
                                value={prix}
                                onChange={(ev) => {
                                    setPrix(ev.target.value);
                                    e.effacer('prix');
                                }}
                                onBlur={() => prix !== '' && e.controler('prix', 'Prix de cession', erreurPrix(prix))}
                                className={`${CHAMP} ${e.bordure('prix')} text-end tabular-nums`}
                            />
                            {e.message('prix')}
                            <p id={idAidePrix} className="mt-1 text-xs text-slate-500">
                                0 = mise au rebut : le bien sort de l'actif sans produit de cession.
                            </p>
                        </div>
                    </div>

                    {/* Désactivé pour une mise au rebut : sans prix, pas de TVA. */}
                    <fieldset disabled={rebut} aria-describedby={idAideTaux} className="min-w-0 disabled:opacity-60">
                        <legend className={LIBELLE}>TVA collectée sur la cession</legend>
                        <div className="flex flex-wrap gap-x-4 gap-y-2">
                            {TAUX_CESSION.map((valeur, i) => (
                                <label key={valeur} className="flex items-center gap-2 text-sm text-slate-700">
                                    <input
                                        type="radio"
                                        name="tva_rate"
                                        id={i === 0 ? e.idChamp('taux') : undefined}
                                        checked={taux === valeur}
                                        onChange={() => {
                                            setTaux(valeur);
                                            e.effacer('taux');
                                        }}
                                        aria-describedby={e.erreurs.taux ? `${e.idChamp('taux')}-erreur` : undefined}
                                        className="border-slate-300 accent-emerald-600"
                                    />
                                    {valeur} %
                                </label>
                            ))}
                        </div>
                        {e.message('taux')}
                        <p id={idAideTaux} className="mt-1 text-xs text-slate-500">
                            {rebut ? 'Mise au rebut : aucune TVA.' : '0 % si la cession est exonérée (un immeuble, par exemple).'}
                        </p>
                    </fieldset>

                    {/* Ce que les écritures porteront, recalculé à la frappe. */}
                    <dl className="grid grid-cols-[1fr_auto] gap-x-4 gap-y-1 rounded-lg bg-slate-50 px-3 py-2 text-sm">
                        <dt className="text-slate-600">Valeur nette comptable</dt>
                        <dd className="text-end tabular-nums text-slate-900">{formatMAD(immo.vna)}</dd>
                        {lisible && !rebut && (
                            <>
                                <dt className="text-slate-600">TVA collectée</dt>
                                <dd className="text-end tabular-nums text-slate-900">{formatMAD(centimesVersMontant(tva))}</dd>
                                <dt className="text-slate-600">Encaissé en banque (TTC)</dt>
                                <dd className="text-end tabular-nums text-slate-900">{formatMAD(centimesVersMontant(centimes + tva))}</dd>
                            </>
                        )}
                        {lisible && (
                            <>
                                <dt className="text-slate-600">{resultat >= 0 ? 'Plus-value de cession' : 'Moins-value de cession'}</dt>
                                <dd className={`text-end font-medium tabular-nums ${resultat < 0 ? 'text-red-600' : 'text-emerald-700'}`}>
                                    {signe(resultat / 100)}
                                    {formatMAD(resultat / 100)}
                                </dd>
                            </>
                        )}
                    </dl>

                    {/* Présente dès l'ouverture, seul son texte change : un refus
                        sans champ (« déjà cédée ») est lu, le focus restant sur le
                        bouton d'envoi. Vide, `empty:m-0` lui ôte l'écart de space-y. */}
                    <div role="alert" className="empty:m-0">
                        {e.erreurGenerale && <p className="rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">{e.erreurGenerale}</p>}
                    </div>

                    <div className="flex flex-wrap items-center gap-2">
                        {/* `aria-disabled` et non `disabled` : un bouton désactivé
                            perd le focus, qui tomberait sur <body> hors de la
                            fenêtre. Le second envoi est écarté par `envoyer`. */}
                        <button
                            type="submit"
                            aria-disabled={ceder.isPending || undefined}
                            className="rounded-md bg-amber-600 px-4 py-2 text-sm font-medium text-white transition hover:bg-amber-700 aria-disabled:cursor-wait aria-disabled:opacity-60"
                        >
                            {ceder.isPending ? 'Enregistrement…' : rebut ? 'Mettre au rebut' : 'Céder'}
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
