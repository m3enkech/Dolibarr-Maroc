import { useId, useState, type FormEvent, type ReactNode } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import SelecteurTiers from '@/components/SelecteurTiers';
import Surcouche from '@/components/Surcouche';
import { api } from '@/lib/api';
import { formatMAD } from '@/lib/format';
import {
    aujourdHui,
    centimesVersMontant,
    EN_FRANCAIS,
    erreurMontant,
    invaliderOperations,
    lireCentimes,
    MODES_OPERATION,
    TAUX_TVA,
    ventiler,
} from '@/pages/tresorerie/commun';
import SelecteurContrepartie, { type CompteContrepartie } from '@/pages/tresorerie/SelecteurContrepartie';
import { CHAMP, EntetePanneau, LIBELLE, useErreursFormulaire } from '@/pages/tresorerie/useErreursFormulaire';
import type { CategorieOperation, CompteTresorerie, OperationTresorerieDetail, TypeTresorerie } from '@/types';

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

/** L'option « autre compte du plan » de la liste des catégories. */
const AUTRE = '__compte';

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
 * Le chargement des banques et caisses actives, partagé par les panneaux du
 * lot 2 : même clé que la page de trésorerie, qui l'a déjà en mémoire.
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

    const { actives, isLoading: comptesEnChargement } = useComptesTresorerie();
    const categories = useQuery({
        queryKey: ['tresorerie', 'categories', type],
        queryFn: async () =>
            (await api.get<{ data: CategorieOperation[] }>('/tresorerie/operations/categories', { ...EN_FRANCAIS, params: { type } })).data
                .data,
        staleTime: 10 * 60_000,
    });

    const [montant, setMontant] = useState(preRemplissage.montant ?? '');
    const [date, setDate] = useState(preRemplissage.date ?? aujourdHui());
    const [categorie, setCategorie] = useState('');
    const [contrepartie, setContrepartie] = useState<CompteContrepartie | null>(null);
    const [taux, setTaux] = useState<number | null>(null);
    // Sans indication : une dépense courante se paie souvent en espèces, une
    // recette hors facture (apport, emprunt) arrive par virement.
    const [mode, setMode] = useState(
        preRemplissage.mode ?? (compte?.type === 'caisse' ? 'especes' : compte?.type === 'banque' ? 'virement' : depense ? 'especes' : 'virement'),
    );
    const [compteChoisi, setCompteChoisi] = useState<number | null>(compte?.id ?? null);
    const [tiers, setTiers] = useState<number | null>(null);
    const [libelle, setLibelle] = useState(preRemplissage.libelle ?? '');
    const [reference, setReference] = useState(preRemplissage.reference ?? '');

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
    const compteAffiche = chequeEnTransit
        ? null
        : (actives.find((c) => c.id === compteChoisi && c.type === typeTresorerie) ?? parDefaut(actives, typeTresorerie));
    const modes = Object.entries(MODES_OPERATION).filter(
        ([valeur]) => !compteVerrouille || (valeur !== 'especes' && (depense || valeur !== 'cheque')),
    );

    const centimes = lireCentimes(montant);
    const montantLu = typeof centimes === 'number' && centimes > 0 ? centimes : null;
    const ventilation = montantLu !== null && tauxEffectif ? ventiler(montantLu, tauxEffectif) : null;

    const choisirMode = (m: string) => {
        setMode(m);
        e.effacer('mode');
        e.effacer('compte_tresorerie_id');
    };

    const choisirCompte = (id: number) => {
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

    const enregistrer = useMutation({
        mutationFn: async (corps: Record<string, unknown>) =>
            (await api.post<{ data: OperationTresorerieDetail }>('/tresorerie/operations', corps, EN_FRANCAIS)).data.data,
        onSuccess: (operation) => {
            invaliderOperations(queryClient);
            onEnregistree(operation);
        },
        // Le compte d'une catégorie s'affiche sous la catégorie : c'est là
        // qu'on le change.
        onError: (err) => e.refus(err, "L'opération n'a pas pu être enregistrée.", parCompte ? {} : { compte_contrepartie_id: 'categorie' }),
    });

    const envoyer = (ev: FormEvent) => {
        ev.preventDefault();

        const locales: Partial<Record<Champ, string>> = {};
        const m = erreurMontant(montant);
        if (m) locales.montant = m;
        if (!/^\d{4}-\d{2}-\d{2}$/.test(date)) locales.date = "Saisissez la date de l'opération.";
        if (categorie === '') locales.categorie = 'Choisissez une catégorie, ou « Autre compte du plan ».';
        if (parCompte && !contrepartie) locales.compte_contrepartie_id = 'Choisissez le compte de contrepartie dans la liste.';
        if (e.bloquer(locales) || montantLu === null) return;

        e.vider();
        enregistrer.mutate({
            type,
            date,
            montant: centimesVersMontant(montantLu),
            mode,
            ...(tauxEffectif ? { taux_tva: tauxEffectif } : {}),
            ...(compteAffiche && !chequeEnTransit ? { compte_tresorerie_id: compteAffiche.id } : {}),
            ...(parCompte ? { compte_contrepartie_id: contrepartie!.id } : { categorie }),
            ...(tiers !== null ? { tiers_id: tiers } : {}),
            ...(libelle.trim() !== '' ? { libelle: libelle.trim() } : {}),
            ...(reference.trim() !== '' ? { reference: reference.trim() } : {}),
        });
    };

    const idVentilation = `${base}-ventilation`;
    const idImputation = `${base}-imputation`;
    const idAideMode = `${base}-aide-mode`;
    const aideMode =
        mode === 'cheque'
            ? depense
                ? "Chèque émis : l'argent sort de la banque (créditée) dès l'émission, sans attendre son encaissement."
                : 'Chèque reçu hors facture : il attend au compte 5111 « Chèques à encaisser » jusqu\'à sa remise en banque, par un bordereau de remise de chèques.'
            : null;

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
                                {...e.aria('montant', ventilation && idVentilation)}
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

                    <div>
                        <label htmlFor={e.idChamp('categorie')} className={LIBELLE}>
                            Catégorie <span aria-hidden className="text-red-600">*</span>
                        </label>
                        <select
                            {...e.aria('categorie', (categorieChoisie?.compte || parCompte) && idImputation)}
                            name="categorie"
                            data-autofocus={preRemplissage.montant ? true : undefined}
                            required
                            value={categorie}
                            onChange={(ev) => choisirCategorie(ev.target.value)}
                            className={`${CHAMP} ${e.bordure('categorie')}`}
                        >
                            <option value="" disabled>
                                {categories.isLoading ? 'Chargement des catégories…' : 'Choisir…'}
                            </option>
                            {(categories.data ?? []).map((c) => (
                                <option key={c.cle} value={c.cle} disabled={c.compte === null}>
                                    {c.label}
                                </option>
                            ))}
                            <option value={AUTRE}>Autre compte du plan…</option>
                        </select>
                        {categorieChoisie?.compte && (
                            <p id={idImputation} className="mt-1 text-xs text-slate-500">
                                Imputée au compte <span className="font-mono">{categorieChoisie.compte.code}</span> — {categorieChoisie.compte.label}
                            </p>
                        )}
                        {parCompte && (
                            <p id={idImputation} className="mt-1 text-xs text-slate-500">
                                {depense
                                    ? 'Charge (classe 6), immobilisation (2), dette ou compte courant (1, 4).'
                                    : 'Produit (classe 7), capital, emprunt ou compte courant (1, 4).'}
                            </p>
                        )}
                        {e.message('categorie')}
                    </div>

                    {parCompte && (
                        <div>
                            <label htmlFor={e.idChamp('compte_contrepartie_id')} className={LIBELLE}>
                                Compte de contrepartie <span aria-hidden className="text-red-600">*</span>
                            </label>
                            <SelecteurContrepartie
                                id={e.idChamp('compte_contrepartie_id')}
                                value={contrepartie?.id ?? null}
                                connu={contrepartie}
                                onChange={(_, c) => {
                                    setContrepartie(c);
                                    e.effacer('compte_contrepartie_id');
                                    e.effacer('taux_tva');
                                }}
                                invalide={Boolean(e.erreurs.compte_contrepartie_id)}
                                decritPar={e.erreurs.compte_contrepartie_id ? `${e.idChamp('compte_contrepartie_id')}-erreur` : undefined}
                            />
                            {e.message('compte_contrepartie_id')}
                        </div>
                    )}

                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="min-w-0">
                            <label htmlFor={e.idChamp('taux_tva')} className={LIBELLE}>
                                TVA
                            </label>
                            <select
                                {...e.aria('taux_tva', idVentilation)}
                                name="taux_tva"
                                value={tauxEffectif ?? ''}
                                // Une contrepartie qui ne porte pas de TVA : le champ se grise,
                                // la raison se lit juste dessous.
                                disabled={!taxable}
                                onChange={(ev) => {
                                    setTaux(ev.target.value === '' ? null : Number(ev.target.value));
                                    e.effacer('taux_tva');
                                }}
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
                                {...e.aria('mode', aideMode && idAideMode)}
                                name="mode"
                                value={mode}
                                onChange={(ev) => choisirMode(ev.target.value)}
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
                    <p id={idVentilation} className="rounded-lg bg-slate-50 px-3 py-2 text-xs leading-relaxed text-slate-600">
                        {ventilation ? (
                            <>
                                HT <span className="font-medium tabular-nums text-slate-800">{formatMAD(ventilation.ht / 100)}</span> + TVA{' '}
                                {tauxEffectif} % <span className="font-medium tabular-nums text-slate-800">{formatMAD(ventilation.tva / 100)}</span>
                                {' = '}
                                <span className="tabular-nums">{formatMAD(montantLu! / 100)}</span> TTC
                                <span className="block text-slate-500">
                                    TVA {depense ? (immobilisationTaxable ? 'récupérable sur immobilisations (34551)' : 'récupérable sur charges (34552)') : 'facturée (4455)'}.
                                </span>
                            </>
                        ) : classe !== null && !taxable ? (
                            depense ? (
                                classe === 2 ? (
                                    `Pas de TVA : le compte ${code} n'est pas une immobilisation incorporelle ou corporelle (22, 23) — un dépôt, un prêt ou des titres n'en portent pas.`
                                ) : (
                                    `Pas de TVA : le compte de contrepartie (classe ${classe}) n'est ni une charge ni une immobilisation.`
                                )
                            ) : (
                                `Pas de TVA : le compte de contrepartie (classe ${classe}) n'est pas un produit.`
                            )
                        ) : (
                            "Montant TTC : le HT et la TVA se calculent ici, au centime, comme dans l'écriture."
                        )}
                    </p>
                    {aideMode && (
                        <p id={idAideMode} className="-mt-2 text-xs text-slate-500">
                            {aideMode}
                        </p>
                    )}

                    {chequeEnTransit ? (
                        // Pas de liste : la banque se choisira au bordereau de remise.
                        <div>
                            <p className={LIBELLE}>Reçue sur</p>
                            <p className="rounded-md border border-slate-200 bg-slate-50 px-3 py-2 text-sm text-slate-700">
                                Chèques à encaisser <span className="font-mono text-xs text-slate-500">(5111)</span>
                                <span className="block text-xs text-slate-500">La banque se choisit sur le bordereau de remise.</span>
                            </p>
                        </div>
                    ) : compteVerrouille && compteAffiche ? (
                        // Le compte du relevé, affiché sans choix (voir plus haut).
                        <div>
                            <p className={LIBELLE}>{depense ? 'Payée depuis' : 'Reçue sur'}</p>
                            <p className="rounded-md border border-slate-200 bg-slate-50 px-3 py-2 text-sm text-slate-700">
                                {compteAffiche.libelle}
                                <span className="block text-xs text-slate-500">La banque du relevé : l'écriture s'y rapprochera de la ligne.</span>
                            </p>
                        </div>
                    ) : (
                        <div>
                            <label htmlFor={e.idChamp('compte_tresorerie_id')} className={LIBELLE}>
                                {depense ? 'Payée depuis' : 'Reçue sur'}
                            </label>
                            <select
                                {...e.aria('compte_tresorerie_id')}
                                name="compte_tresorerie_id"
                                value={compteAffiche?.id ?? ''}
                                disabled={comptesEnChargement}
                                onChange={(ev) => choisirCompte(Number(ev.target.value))}
                                className={`${CHAMP} ${e.bordure('compte_tresorerie_id')}`}
                            >
                                {comptesEnChargement && <option value="">Chargement…</option>}
                                {!comptesEnChargement && !compteAffiche && <option value="">Le compte par défaut</option>}
                                <OptionsComptes comptes={actives} />
                            </select>
                            {e.message('compte_tresorerie_id')}
                        </div>
                    )}

                    <div>
                        <label htmlFor={e.idChamp('tiers_id')} className={LIBELLE}>
                            Tiers <span className="font-normal text-slate-500">(facultatif)</span>
                        </label>
                        <SelecteurTiers
                            id={e.idChamp('tiers_id')}
                            value={tiers}
                            onChange={(id) => {
                                setTiers(id);
                                e.effacer('tiers_id');
                            }}
                            traduire={false}
                            placeholder={depense ? 'Bailleur, fournisseur, associé…' : 'Associé, banque, client…'}
                            aria-invalid={Boolean(e.erreurs.tiers_id)}
                            aria-describedby={e.erreurs.tiers_id ? `${e.idChamp('tiers_id')}-erreur` : undefined}
                        />
                        {e.message('tiers_id')}
                    </div>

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
                                placeholder={categorieChoisie?.label ?? contrepartie?.name ?? ''}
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
