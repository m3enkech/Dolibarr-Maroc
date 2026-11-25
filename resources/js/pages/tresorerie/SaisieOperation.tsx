import { useState, type ReactNode } from 'react';
import { useQuery } from '@tanstack/react-query';
import SelecteurTiers from '@/components/SelecteurTiers';
import { api } from '@/lib/api';
import { formatMAD } from '@/lib/format';
import { EN_FRANCAIS, MODES_OPERATION, TAUX_TVA, ventiler } from '@/pages/tresorerie/commun';
import SelecteurContrepartie, { type CompteContrepartie } from '@/pages/tresorerie/SelecteurContrepartie';
import { CHAMP, LIBELLE } from '@/pages/tresorerie/useErreursFormulaire';
import type { CategorieOperation, CompteTresorerie, TypeTresorerie } from '@/types';

/**
 * Les morceaux d'une dépense ou d'une recette que plusieurs panneaux partagent :
 * l'IMPUTATION (catégorie rapide ou compte du plan), la TVA et le MODE, le
 * COMPTE de trésorerie, le TIERS — avec les règles qui les lient (la TVA suit
 * la contrepartie, le compte suit le mode, une recette par chèque attend en
 * 5111). Extraits de FormulaireOperation (lot 2), à l'identique, pour que la
 * dépense hors facture, la CHARGE RÉCURRENTE qui la prévoit et le PAIEMENT de
 * son échéance appliquent une seule fois les mêmes règles : ce que le serveur
 * refuserait n'est proposé nulle part.
 *
 * L'état vit dans `useSaisieOperation` ; les champs (`ChampImputation`,
 * `ChampsTvaMode`, `ChampCompteTresorerie`, `ChampTiers`) le lisent et le
 * modifient, chacun posé où son formulaire le veut. Les erreurs restent celles
 * du formulaire (useErreursFormulaire), sous les mêmes noms de champs.
 */

/** Les champs de la saisie partagée, sous leur nom de l'API. */
export type ChampSaisie = 'categorie' | 'compte_contrepartie_id' | 'taux_tva' | 'mode' | 'compte_tresorerie_id' | 'tiers_id';

/** Ce que les champs partagés lisent des erreurs du formulaire qui les porte. */
export interface ErreursSaisie {
    erreurs: Partial<Record<ChampSaisie, string>>;
    idChamp: (champ: ChampSaisie) => string;
    aria: (
        champ: ChampSaisie,
        ...aides: (string | false | null | undefined)[]
    ) => { id: string; 'aria-invalid': boolean; 'aria-describedby': string | undefined };
    message: (champ: ChampSaisie) => ReactNode;
    bordure: (champ: ChampSaisie) => string;
    effacer: (champ: ChampSaisie) => void;
}

/** L'option « autre compte du plan » de la liste des catégories. */
export const AUTRE = '__compte';

/**
 * Le chargement des banques et caisses actives, partagé par les panneaux de
 * trésorerie : même clé que la page de trésorerie, qui l'a déjà en mémoire.
 */
export function useComptesTresorerie() {
    const fiches = useQuery({
        queryKey: ['tresorerie', 'comptes'],
        queryFn: async () => (await api.get<{ data: CompteTresorerie[] }>('/tresorerie/comptes', EN_FRANCAIS)).data.data,
    });

    return { ...fiches, actives: (fiches.data ?? []).filter((c) => c.actif) };
}

/** Le compte par défaut d'un type (mapping banque ou caisse), sinon le premier. */
export const parDefaut = (comptes: CompteTresorerie[], type: TypeTresorerie) =>
    comptes.find((c) => c.type === type && c.est_defaut) ?? comptes.find((c) => c.type === type) ?? null;

/** Une liste de comptes groupée par nature, le défaut signalé. */
export function OptionsComptes({ comptes, sauf }: { comptes: CompteTresorerie[]; sauf?: number | null }) {
    return (
        <>
            {(['banque', 'caisse'] as const).map((type) => {
                const duType = comptes.filter((c) => c.type === type && c.id !== sauf);

                return duType.length === 0 ? null : (
                    <optgroup key={type} label={type === 'banque' ? 'Banques' : 'Caisses'}>
                        {duType.map((c) => (
                            <option key={c.id} value={c.id}>
                                {c.libelle}
                                {c.est_defaut ? ' (par défaut)' : ''}
                            </option>
                        ))}
                    </optgroup>
                );
            })}
        </>
    );
}

/** Les catégories rapides d'un type, gardées dix minutes (elles ne changent qu'avec le plan). */
export function useCategoriesOperation(type: 'depense' | 'recette') {
    return useQuery({
        queryKey: ['tresorerie', 'categories', type],
        queryFn: async () =>
            (await api.get<{ data: CategorieOperation[] }>('/tresorerie/operations/categories', { ...EN_FRANCAIS, params: { type } })).data
                .data,
        staleTime: 10 * 60_000,
    });
}

/** Les valeurs de départ (une charge en modification, une échéance à payer). */
export interface ValeursSaisie {
    /** Clé de catégorie, `AUTRE` (compte du plan) ou '' (rien de choisi). */
    categorie?: string;
    contrepartie?: CompteContrepartie | null;
    taux?: number | null;
    mode?: string;
    compte?: number | null;
    tiers?: number | null;
}

/**
 * L'état de la saisie partagée et ce qui s'en déduit.
 *
 * `montantLu` : le TTC lu dans le champ montant du formulaire, en centimes
 * (null tant qu'il n'est pas un montant) — pour afficher HT et TVA au centime.
 */
export function useSaisieOperation({
    type,
    base,
    initiales,
    montantLu,
    e,
}: {
    type: 'depense' | 'recette';
    /** Préfixe des identifiants des aides (`${base}-ventilation`…). */
    base: string;
    initiales: ValeursSaisie & { mode: string };
    montantLu: number | null;
    e: Pick<ErreursSaisie, 'effacer'>;
}) {
    const depense = type === 'depense';
    const { actives, isLoading: comptesEnChargement } = useComptesTresorerie();
    const categories = useCategoriesOperation(type);

    const [categorie, setCategorie] = useState(initiales.categorie ?? '');
    const [contrepartie, setContrepartie] = useState<CompteContrepartie | null>(initiales.contrepartie ?? null);
    const [taux, setTaux] = useState<number | null>(initiales.taux ?? null);
    const [mode, setMode] = useState(initiales.mode);
    const [compteChoisi, setCompteChoisi] = useState<number | null>(initiales.compte ?? null);
    const [tiers, setTiers] = useState<number | null>(initiales.tiers ?? null);

    const categorieChoisie = categories.data?.find((c) => c.cle === categorie) ?? null;
    const parCompte = categorie === AUTRE;
    // La classe de la contrepartie, premier chiffre du code CGNC.
    const code = parCompte ? (contrepartie?.code ?? null) : (categorieChoisie?.compte?.code ?? null);
    const classe = code !== null ? Number(code[0]) : null;
    // Immobilisation incorporelle ou corporelle (22, 23) : TVA récupérable 34551.
    // Pas une immobilisation financière (dépôt, prêt) ni en non-valeur.
    const immobilisationTaxable = code !== null && /^2[23]/.test(code);
    const taxable = classe !== null && (depense ? classe === 6 || immobilisationTaxable : classe === 7);
    const tauxEffectif = taxable ? taux : null;

    // Recette par chèque : en 5111, sans compte de trésorerie.
    const chequeEnTransit = !depense && mode === 'cheque';
    const typeTresorerie: TypeTresorerie = mode === 'especes' ? 'caisse' : 'banque';
    // Le compte DÉSIGNÉ (s'il convient au mode), et celui qui sera pris : le
    // désigné, sinon le compte par défaut du mode.
    const compteDesigne = actives.find((c) => c.id === compteChoisi && c.type === typeTresorerie) ?? null;
    const compteAffiche = chequeEnTransit ? null : (compteDesigne ?? parDefaut(actives, typeTresorerie));

    const ventilation = montantLu !== null && tauxEffectif ? ventiler(montantLu, tauxEffectif) : null;

    const choisirMode = (m: string) => {
        setMode(m);
        e.effacer('mode');
        e.effacer('compte_tresorerie_id');
    };

    /** `null` : le compte par défaut du mode (proposé seulement par une charge récurrente). */
    const choisirCompte = (id: number | null) => {
        const choisi = actives.find((c) => c.id === id);
        setCompteChoisi(id);
        e.effacer('compte_tresorerie_id');
        if (choisi?.type === 'caisse' && mode !== 'especes') choisirMode('especes');
        if (choisi?.type === 'banque' && mode === 'especes') choisirMode('virement');
    };

    const choisirCategorie = (cle: string) => {
        setCategorie(cle);
        // Le taux d'usage de la catégorie, comme SUGGESTION : la saisie le change.
        setTaux(categories.data?.find((c) => c.cle === cle)?.taux_tva ?? null);
        e.effacer('categorie');
        e.effacer('compte_contrepartie_id');
        e.effacer('taux_tva');
    };

    return {
        type,
        depense,
        categories,
        actives,
        comptesEnChargement,
        categorie,
        contrepartie,
        taux,
        mode,
        tiers,
        categorieChoisie,
        parCompte,
        code,
        classe,
        immobilisationTaxable,
        taxable,
        tauxEffectif,
        chequeEnTransit,
        compteDesigne,
        compteAffiche,
        ventilation,
        montantLu,
        ids: { ventilation: `${base}-ventilation`, imputation: `${base}-imputation`, aideMode: `${base}-aide-mode` },
        choisirMode,
        choisirCompte,
        choisirCategorie,
        choisirContrepartie: (c: CompteContrepartie | null) => {
            setContrepartie(c);
            e.effacer('compte_contrepartie_id');
            e.effacer('taux_tva');
        },
        choisirTaux: (t: number | null) => {
            setTaux(t);
            e.effacer('taux_tva');
        },
        choisirTiers: (id: number | null) => {
            setTiers(id);
            e.effacer('tiers_id');
        },
        /** Les contrôles de l'imputation avant l'envoi (les mêmes qu'au lot 2). */
        controles: (): Partial<Record<ChampSaisie, string>> => ({
            ...(categorie === '' ? { categorie: 'Choisissez une catégorie, ou « Autre compte du plan ».' } : {}),
            ...(parCompte && !contrepartie ? { compte_contrepartie_id: 'Choisissez le compte de contrepartie dans la liste.' } : {}),
        }),
    };
}

export type SaisieOperation = ReturnType<typeof useSaisieOperation>;

/** Catégorie rapide ou compte du plan, et ce qui en sera imputé. */
export function ChampImputation({ s, e, autofocus = false }: { s: SaisieOperation; e: ErreursSaisie; autofocus?: boolean }) {
    return (
        <>
            <div>
                <label htmlFor={e.idChamp('categorie')} className={LIBELLE}>
                    Catégorie <span aria-hidden className="text-red-600">*</span>
                </label>
                <select
                    {...e.aria('categorie', (s.categorieChoisie?.compte || s.parCompte) && s.ids.imputation)}
                    name="categorie"
                    data-autofocus={autofocus ? true : undefined}
                    required
                    value={s.categorie}
                    onChange={(ev) => s.choisirCategorie(ev.target.value)}
                    className={`${CHAMP} ${e.bordure('categorie')}`}
                >
                    <option value="" disabled>
                        {s.categories.isLoading ? 'Chargement des catégories…' : 'Choisir…'}
                    </option>
                    {(s.categories.data ?? []).map((c) => (
                        <option key={c.cle} value={c.cle} disabled={c.compte === null}>
                            {c.label}
                        </option>
                    ))}
                    <option value={AUTRE}>Autre compte du plan…</option>
                </select>
                {s.categorieChoisie?.compte && (
                    <p id={s.ids.imputation} className="mt-1 text-xs text-slate-500">
                        Imputée au compte <span className="font-mono">{s.categorieChoisie.compte.code}</span> — {s.categorieChoisie.compte.label}
                    </p>
                )}
                {s.parCompte && (
                    <p id={s.ids.imputation} className="mt-1 text-xs text-slate-500">
                        {s.depense
                            ? 'Charge (classe 6), immobilisation (2), dette ou compte courant (1, 4).'
                            : 'Produit (classe 7), capital, emprunt ou compte courant (1, 4).'}
                    </p>
                )}
                {e.message('categorie')}
            </div>

            {s.parCompte && (
                <div>
                    <label htmlFor={e.idChamp('compte_contrepartie_id')} className={LIBELLE}>
                        Compte de contrepartie <span aria-hidden className="text-red-600">*</span>
                    </label>
                    <SelecteurContrepartie
                        id={e.idChamp('compte_contrepartie_id')}
                        value={s.contrepartie?.id ?? null}
                        connu={s.contrepartie}
                        onChange={(_, c) => s.choisirContrepartie(c)}
                        invalide={Boolean(e.erreurs.compte_contrepartie_id)}
                        decritPar={e.erreurs.compte_contrepartie_id ? `${e.idChamp('compte_contrepartie_id')}-erreur` : undefined}
                    />
                    {e.message('compte_contrepartie_id')}
                </div>
            )}
        </>
    );
}

/** TVA et mode de paiement, puis ce que l'écriture portera (HT et TVA, ou la raison de l'absence de TVA). */
export function ChampsTvaMode({ s, e, compteVerrouille = false }: { s: SaisieOperation; e: ErreursSaisie; compteVerrouille?: boolean }) {
    const { depense, mode } = s;
    // Depuis un relevé, les modes qui quitteraient la banque (espèces ; chèque
    // reçu, qui attend en 5111) ne sont pas proposés.
    const modes = Object.entries(MODES_OPERATION).filter(
        ([valeur]) => !compteVerrouille || (valeur !== 'especes' && (depense || valeur !== 'cheque')),
    );
    const aideMode =
        mode === 'cheque'
            ? depense
                ? "Chèque émis : l'argent sort de la banque (créditée) dès l'émission, sans attendre son encaissement."
                : 'Chèque reçu hors facture : il attend au compte 5111 « Chèques à encaisser » jusqu\'à sa remise en banque, par un bordereau de remise de chèques.'
            : null;

    return (
        <>
            <div className="grid gap-4 sm:grid-cols-2">
                <div className="min-w-0">
                    <label htmlFor={e.idChamp('taux_tva')} className={LIBELLE}>
                        TVA
                    </label>
                    <select
                        {...e.aria('taux_tva', s.ids.ventilation)}
                        name="taux_tva"
                        value={s.tauxEffectif ?? ''}
                        // Une contrepartie qui ne porte pas de TVA : le champ se grise,
                        // la raison se lit juste dessous.
                        disabled={!s.taxable}
                        onChange={(ev) => s.choisirTaux(ev.target.value === '' ? null : Number(ev.target.value))}
                        className={`${CHAMP} ${e.bordure('taux_tva')}`}
                    >
                        <option value="">Sans TVA</option>
                        {TAUX_TVA.map((t) => (
                            <option key={t} value={t}>
                                {t} %
                            </option>
                        ))}
                    </select>
                    {e.message('taux_tva')}
                </div>
                <div className="min-w-0">
                    <label htmlFor={e.idChamp('mode')} className={LIBELLE}>
                        Mode de paiement
                    </label>
                    <select
                        {...e.aria('mode', aideMode && s.ids.aideMode)}
                        name="mode"
                        value={mode}
                        onChange={(ev) => s.choisirMode(ev.target.value)}
                        className={`${CHAMP} ${e.bordure('mode')}`}
                    >
                        {modes.map(([valeur, texte]) => (
                            <option key={valeur} value={valeur}>
                                {texte}
                            </option>
                        ))}
                    </select>
                    {e.message('mode')}
                </div>
            </div>

            {/* Ce que l'écriture portera : HT et TVA du TTC saisi, ou la
                raison de l'absence de TVA. */}
            <p id={s.ids.ventilation} className="rounded-lg bg-slate-50 px-3 py-2 text-xs leading-relaxed text-slate-600">
                {s.ventilation ? (
                    <>
                        HT <span className="font-medium tabular-nums text-slate-800">{formatMAD(s.ventilation.ht / 100)}</span> + TVA{' '}
                        {s.tauxEffectif} % <span className="font-medium tabular-nums text-slate-800">{formatMAD(s.ventilation.tva / 100)}</span>
                        {' = '}
                        <span className="tabular-nums">{formatMAD(s.montantLu! / 100)}</span> TTC
                        <span className="block text-slate-500">
                            TVA {depense ? (s.immobilisationTaxable ? 'récupérable sur immobilisations (34551)' : 'récupérable sur charges (34552)') : 'facturée (4455)'}.
                        </span>
                    </>
                ) : s.classe !== null && !s.taxable ? (
                    depense ? (
                        s.classe === 2 ? (
                            `Pas de TVA : le compte ${s.code} n'est pas une immobilisation incorporelle ou corporelle (22, 23) — un dépôt, un prêt ou des titres n'en portent pas.`
                        ) : (
                            `Pas de TVA : le compte de contrepartie (classe ${s.classe}) n'est ni une charge ni une immobilisation.`
                        )
                    ) : (
                        `Pas de TVA : le compte de contrepartie (classe ${s.classe}) n'est pas un produit.`
                    )
                ) : (
                    "Montant TTC : le HT et la TVA se calculent ici, au centime, comme dans l'écriture."
                )}
            </p>
            {aideMode && (
                <p id={s.ids.aideMode} className="-mt-2 text-xs text-slate-500">
                    {aideMode}
                </p>
            )}
        </>
    );
}

/**
 * Le compte de trésorerie : la liste, la banque verrouillée d'un relevé, ou —
 * recette par chèque — le transit 5111.
 *
 * `defautExplicite` (charge récurrente) : « le compte par défaut du mode » est
 * un CHOIX de la liste, gardé tel quel et résolu au paiement — si la banque
 * par défaut change, l'échéance suivante la suit. Ailleurs, le compte affiché
 * est celui qui part au serveur.
 */
export function ChampCompteTresorerie({
    s,
    e,
    compteVerrouille = false,
    defautExplicite = false,
    libelle,
}: {
    s: SaisieOperation;
    e: ErreursSaisie;
    compteVerrouille?: boolean;
    defautExplicite?: boolean;
    /** « Payée depuis » / « Reçue sur » par défaut. */
    libelle?: string;
}) {
    const texte = libelle ?? (s.depense ? 'Payée depuis' : 'Reçue sur');
    const typeMode: TypeTresorerie = s.mode === 'especes' ? 'caisse' : 'banque';
    const defaut = parDefaut(s.actives, typeMode);

    if (s.chequeEnTransit) {
        // Pas de liste : la banque se choisira au bordereau de remise.
        return (
            <div>
                <p className={LIBELLE}>{texte}</p>
                <p className="rounded-md border border-slate-200 bg-slate-50 px-3 py-2 text-sm text-slate-700">
                    Chèques à encaisser <span className="font-mono text-xs text-slate-500">(5111)</span>
                    <span className="block text-xs text-slate-500">La banque se choisit sur le bordereau de remise.</span>
                </p>
            </div>
        );
    }

    if (compteVerrouille && s.compteAffiche) {
        // Le compte du relevé, affiché sans choix : l'écriture doit tomber sur
        // ce compte pour se rapprocher de la ligne.
        return (
            <div>
                <p className={LIBELLE}>{texte}</p>
                <p className="rounded-md border border-slate-200 bg-slate-50 px-3 py-2 text-sm text-slate-700">
                    {s.compteAffiche.libelle}
                    <span className="block text-xs text-slate-500">La banque du relevé : l'écriture s'y rapprochera de la ligne.</span>
                </p>
            </div>
        );
    }

    return (
        <div>
            <label htmlFor={e.idChamp('compte_tresorerie_id')} className={LIBELLE}>
                {texte}
            </label>
            <select
                {...e.aria('compte_tresorerie_id')}
                name="compte_tresorerie_id"
                value={defautExplicite ? (s.compteDesigne?.id ?? '') : (s.compteAffiche?.id ?? '')}
                disabled={s.comptesEnChargement}
                onChange={(ev) => s.choisirCompte(ev.target.value === '' ? null : Number(ev.target.value))}
                className={`${CHAMP} ${e.bordure('compte_tresorerie_id')}`}
            >
                {s.comptesEnChargement && <option value="">Chargement…</option>}
                {!s.comptesEnChargement && defautExplicite && (
                    <option value="">
                        {typeMode === 'caisse' ? 'La caisse par défaut' : 'La banque par défaut'}
                        {defaut ? ` (aujourd'hui : ${defaut.libelle})` : ''}
                    </option>
                )}
                {!s.comptesEnChargement && !defautExplicite && !s.compteAffiche && <option value="">Le compte par défaut</option>}
                <OptionsComptes comptes={s.actives} />
            </select>
            {e.message('compte_tresorerie_id')}
        </div>
    );
}

/** Le tiers, facultatif. */
export function ChampTiers({ s, e, tiersConnu }: { s: SaisieOperation; e: ErreursSaisie; tiersConnu?: { id: number; name: string; code?: string | null } | null }) {
    return (
        <div>
            <label htmlFor={e.idChamp('tiers_id')} className={LIBELLE}>
                Tiers <span className="font-normal text-slate-500">(facultatif)</span>
            </label>
            <SelecteurTiers
                id={e.idChamp('tiers_id')}
                value={s.tiers}
                onChange={(id) => s.choisirTiers(id)}
                traduire={false}
                tiersConnu={tiersConnu ?? null}
                placeholder={s.depense ? 'Bailleur, fournisseur, associé…' : 'Associé, banque, client…'}
                aria-invalid={Boolean(e.erreurs.tiers_id)}
                aria-describedby={e.erreurs.tiers_id ? `${e.idChamp('tiers_id')}-erreur` : undefined}
            />
            {e.message('tiers_id')}
        </div>
    );
}
