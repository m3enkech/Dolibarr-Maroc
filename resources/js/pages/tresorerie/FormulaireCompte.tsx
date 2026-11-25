import { useEffect, useId, useRef, useState, type FormEvent } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { isAxiosError } from 'axios';
import Surcouche from '@/components/Surcouche';
import { api } from '@/lib/api';
import { erreurRib, formaterRib, normaliserRib } from '@/lib/rib';
import { EN_FRANCAIS, invaliderTresorerie, TYPES_TRESORERIE } from '@/pages/tresorerie/commun';
import type { CompteTresorerie, TypeTresorerie } from '@/types';

type Champ = 'type' | 'libelle' | 'etablissement' | 'rib' | 'swift' | 'est_defaut' | 'actif';

/** Ordre des champs à l'écran : le focus va au PREMIER en erreur. */
const ORDRE: Champ[] = ['type', 'libelle', 'etablissement', 'rib', 'swift', 'est_defaut', 'actif'];

/** BIC : banque (4 lettres), pays (2), localité (2), agence facultative (3) — la règle du serveur. */
const SWIFT = /^[A-Z]{4}[A-Z]{2}[A-Z0-9]{2}([A-Z0-9]{3})?$/;
const normaliserSwift = (saisie: string) => saisie.replace(/\s+/g, '').toUpperCase();

function erreurSwift(saisie: string): string | null {
    const swift = normaliserSwift(saisie);

    return swift === '' || SWIFT.test(swift) ? null : 'Un code SWIFT (BIC) compte 8 ou 11 caractères, par exemple BCMAMAMC.';
}

/**
 * Ajouter ou modifier une banque ou une caisse.
 *
 * CE QUE L'ÉCRAN VÉRIFIE, ET CE QU'IL LAISSE AU SERVEUR. Le RIB et le SWIFT
 * sont contrôlés à la sortie du champ — la même règle que le serveur (clé
 * modulo 97, format BIC) — pour dire « clé fausse » tout de suite plutôt
 * qu'après l'envoi. Le serveur reste juge de tout : il revalide, refuse un
 * RIB déjà pris, et garde les règles du compte par défaut. Ses refus (422)
 * s'affichent sous le champ qu'ils visent, et le focus y va.
 *
 * LE COMPTE PAR DÉFAUT NE SE RETIRE PAS, il se DÉPLACE : il en faut toujours
 * un par type (c'est lui qui reçoit la caisse, les abonnements, les
 * règlements sans choix). La case est donc figée sur le défaut actuel, avec
 * l'explication ; on change de défaut en le désignant ailleurs.
 *
 * MODIFICATION PARTIELLE : seuls les champs changés partent — renvoyer
 * `est_defaut: false` sur le défaut, même inchangé, serait refusé.
 */
export default function FormulaireCompte({
    compte,
    onFermer,
    onOuverture,
}: {
    /** Absent : création. */
    compte: CompteTresorerie | null;
    onFermer: () => void;
    /**
     * Passer au solde d'ouverture du compte : proposé d'office juste après
     * une création (`nouveau`), et depuis la fiche d'un compte existant.
     */
    onOuverture?: (compte: CompteTresorerie, nouveau: boolean) => void;
}) {
    const queryClient = useQueryClient();
    const id = useId();
    const titre = `${id}-titre`;
    const creation = compte === null;
    const formulaire = useRef<HTMLFormElement>(null);

    const [type, setType] = useState<TypeTresorerie>(compte?.type ?? 'banque');
    const [libelle, setLibelle] = useState(compte?.libelle ?? '');
    const [etablissement, setEtablissement] = useState(compte?.etablissement ?? '');
    const [rib, setRib] = useState(compte?.rib_formate ?? compte?.rib ?? '');
    const [swift, setSwift] = useState(compte?.swift ?? '');
    const [estDefaut, setEstDefaut] = useState(compte?.est_defaut ?? false);
    const [actif, setActif] = useState(compte?.actif ?? true);
    // La fiche telle qu'ouverte : « Solde d'ouverture » quitte ce panneau, il
    // ne doit pas emporter sans rien dire des changements non enregistrés.
    const [depart] = useState(() => JSON.stringify([type, libelle, etablissement, rib, swift, estDefaut, actif]));
    const modifiee = JSON.stringify([type, libelle, etablissement, rib, swift, estDefaut, actif]) !== depart;
    const [ouvertureRetenue, setOuvertureRetenue] = useState(false);
    const [erreurs, setErreurs] = useState<Partial<Record<Champ, string>>>({});
    const [erreurGenerale, setErreurGenerale] = useState<string | null>(null);
    const [confirmerSuppression, setConfirmerSuppression] = useState(false);

    const banque = type === 'banque';
    const defautActuel = compte?.est_defaut ?? false;

    /**
     * Le focus sur le premier champ en erreur : son message est lu avec lui.
     * Posé APRÈS le rendu (effet), quand le message existe et que le champ le
     * désigne par aria-describedby — et pas dans une image d'animation, qu'un
     * onglet en arrière-plan ne joue jamais.
     */
    const [aFocaliser, setAFocaliser] = useState<{ champ: Champ } | null>(null);
    useEffect(() => {
        if (aFocaliser) formulaire.current?.querySelector<HTMLElement>(`[name="${aFocaliser.champ}"]`)?.focus();
    }, [aFocaliser]);
    const focaliserPremiereErreur = (liste: Partial<Record<Champ, string>>) => {
        const premier = ORDRE.find((c) => liste[c]);
        // Un objet neuf à chaque fois : la même erreur deux fois de suite doit
        // ramener le focus deux fois.
        if (premier) setAFocaliser({ champ: premier });
    };

    /**
     * Une erreur qui apparaît à la SORTIE d'un champ (RIB, SWIFT) : son message
     * est relié au champ, mais le lecteur d'écran est déjà sur le suivant et
     * ne le lit pas. Une seule région polie l'annonce, un instant plus tard
     * pour ne pas couvrir le champ qui reçoit le focus ; elle se vide quand
     * l'erreur est corrigée. Après un envoi refusé, c'est le focus sur le
     * premier champ en erreur qui fait lire le message, pas cette région.
     */
    const [annonce, setAnnonce] = useState('');
    const annonceEnCours = useRef<{ champ: Champ | null; minuterie?: ReturnType<typeof setTimeout> }>({ champ: null });
    useEffect(() => () => clearTimeout(annonceEnCours.current.minuterie), []);
    const annoncer = (champ: Champ, nom: string, message: string) => {
        clearTimeout(annonceEnCours.current.minuterie);
        setAnnonce('');
        annonceEnCours.current = { champ, minuterie: setTimeout(() => setAnnonce(`${nom} : ${message}`), 500) };
    };
    const taire = (champ: Champ) => {
        if (annonceEnCours.current.champ !== champ) return;
        clearTimeout(annonceEnCours.current.minuterie);
        annonceEnCours.current = { champ: null };
        setAnnonce('');
    };
    /** Sortie d'un champ contrôlé : l'erreur s'affiche, et s'annonce si elle est nouvelle. */
    const controler = (champ: Champ, nom: string, message: string | null) => {
        if (message && !erreurs[champ]) annoncer(champ, nom, message);
        poserErreur(champ, message);
    };

    /**
     * Confirmation de suppression : le bouton activé disparaît au profit de la
     * question. Le focus va au bouton SÛR (« Non »), qui fait lire la question ;
     * au retour, il revient sur « Supprimer ». Sans cela, il tombait sur la
     * page, hors de la boîte de dialogue.
     */
    const boutonSupprimer = useRef<HTMLButtonElement>(null);
    const boutonNon = useRef<HTMLButtonElement>(null);
    const confirmationAvant = useRef(false);
    useEffect(() => {
        if (confirmerSuppression) {
            boutonNon.current?.focus();
        } else if (confirmationAvant.current && !formulaire.current?.contains(document.activeElement)) {
            boutonSupprimer.current?.focus();
        }
        confirmationAvant.current = confirmerSuppression;
    }, [confirmerSuppression]);

    const poserErreur = (champ: Champ, message: string | null) =>
        setErreurs((avant) => {
            const apres = { ...avant };
            if (message) apres[champ] = message;
            else delete apres[champ];

            return apres;
        });

    /** Le corps : tout à la création ; seulement ce qui a changé en modification. */
    const corps = (): Record<string, unknown> => {
        const ribNormalise = normaliserRib(rib) || null;
        const swiftNormalise = normaliserSwift(swift) || null;

        if (creation) {
            return {
                type,
                libelle: libelle.trim(),
                // Établissement, RIB, SWIFT : des champs de BANQUE. Saisis avant
                // de basculer sur « Caisse », ils restent dans l'état mais ne
                // partent pas — la caisse les afficherait sans pouvoir les corriger.
                ...(banque ? { etablissement: etablissement.trim() || null, rib: ribNormalise, swift: swiftNormalise } : {}),
                est_defaut: estDefaut,
            };
        }

        const changes: Record<string, unknown> = {};
        if (libelle.trim() !== compte.libelle) changes.libelle = libelle.trim();
        if (banque && (etablissement.trim() || null) !== compte.etablissement) changes.etablissement = etablissement.trim() || null;
        if (banque && ribNormalise !== compte.rib) changes.rib = ribNormalise;
        if (banque && swiftNormalise !== compte.swift) changes.swift = swiftNormalise;
        if (estDefaut && !defautActuel) changes.est_defaut = true;
        if (actif !== compte.actif) changes.actif = actif;

        return changes;
    };

    const refus = (err: unknown, repli: string) => {
        const donnees = isAxiosError(err) ? err.response?.data : null;
        const brutes = (donnees?.errors ?? {}) as Record<string, string[]>;
        const parChamp: Partial<Record<Champ, string>> = {};
        const autres: string[] = [];

        for (const [cle, messages] of Object.entries(brutes)) {
            if ((ORDRE as string[]).includes(cle)) parChamp[cle as Champ] = messages[0];
            else autres.push(...messages);
        }

        setErreurs(parChamp);
        setErreurGenerale(
            autres.length > 0 ? autres.join(' ') : Object.keys(parChamp).length > 0 ? null : (donnees?.message ?? repli),
        );
        focaliserPremiereErreur(parChamp);
    };

    const enregistrer = useMutation({
        mutationFn: (donnees: Record<string, unknown>) =>
            creation
                ? api.post<{ data: CompteTresorerie }>('/tresorerie/comptes', donnees, EN_FRANCAIS)
                : api.put<{ data: CompteTresorerie }>(`/tresorerie/comptes/${compte.id}`, donnees, EN_FRANCAIS),
        onSuccess: (reponse) => {
            invaliderTresorerie(queryClient);
            // Une banque ou une caisse qui vient d'être créée portait souvent
            // déjà de l'argent : son solde d'ouverture est proposé dans la
            // foulée (« Plus tard » referme sans rien écrire).
            if (creation && onOuverture) onOuverture(reponse.data.data, true);
            else onFermer();
        },
        onError: (err) => refus(err, "L'enregistrement a échoué."),
    });

    const supprimer = useMutation({
        mutationFn: () => api.delete(`/tresorerie/comptes/${compte!.id}`, EN_FRANCAIS),
        onSuccess: () => {
            invaliderTresorerie(queryClient);
            onFermer();
        },
        onError: (err) => {
            setConfirmerSuppression(false);
            refus(err, 'La suppression a échoué.');
        },
    });

    const envoyer = (e: FormEvent) => {
        e.preventDefault();
        setErreurGenerale(null);

        // Les mêmes contrôles qu'à la sortie des champs : un RIB jamais
        // quitté (collé puis Entrée) doit être vérifié aussi.
        const locales: Partial<Record<Champ, string>> = {};
        if (libelle.trim() === '') locales.libelle = 'Donnez un nom à ce compte, par exemple « BMCE Casablanca ».';
        if (banque) {
            const r = erreurRib(rib);
            const s = erreurSwift(swift);
            if (r) locales.rib = r;
            if (s) locales.swift = s;
        }

        if (Object.keys(locales).length > 0) {
            setErreurs(locales);
            focaliserPremiereErreur(locales);

            return;
        }

        const donnees = corps();
        if (!creation && Object.keys(donnees).length === 0) {
            onFermer();

            return;
        }

        setErreurs({});
        enregistrer.mutate(donnees);
    };

    const CHAMP =
        'w-full rounded-md border px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500';
    const bordure = (champ: Champ) => (erreurs[champ] ? 'border-red-400' : 'border-slate-300');

    /** Message sous un champ ; relié par aria-describedby tant qu'il est là. */
    const message = (champ: Champ) =>
        erreurs[champ] ? (
            <p id={`${id}-${champ}-erreur`} className="mt-1 text-xs text-red-600">
                {erreurs[champ]}
            </p>
        ) : null;
    const decrit = (champ: Champ, aide?: string) =>
        [erreurs[champ] ? `${id}-${champ}-erreur` : null, aide ?? null].filter(Boolean).join(' ') || undefined;

    const ribLu = banque && erreurRib(rib) === null && normaliserRib(rib) !== '' ? formaterRib(rib) : null;
    const occupe = enregistrer.isPending || supprimer.isPending;

    return (
        <Surcouche onFermer={onFermer} etiquettePar={titre}>
            {/* Positionnée : la région sr-only se place par rapport à elle. */}
            <div lang="fr" className="relative">
                <p aria-live="polite" className="sr-only">
                    {annonce}
                </p>
                <div className="flex items-start justify-between gap-3">
                    <div className="min-w-0">
                        <h2 id={titre} className="text-lg font-semibold text-slate-900">
                            {creation ? 'Ajouter un compte de trésorerie' : 'Modifier le compte'}
                        </h2>
                        {compte && (
                            <p className="mt-0.5 text-sm text-slate-500">
                                {TYPES_TRESORERIE[compte.type]} · compte comptable{' '}
                                <span className="font-mono">{compte.compte.code}</span>
                                {compte.compte_genere && ' (créé avec la fiche)'}
                            </p>
                        )}
                    </div>
                    <button
                        type="button"
                        onClick={onFermer}
                        aria-label="Fermer"
                        className="-me-1 -mt-1 inline-flex size-10 shrink-0 items-center justify-center rounded-md text-2xl leading-none text-slate-500 transition hover:bg-slate-100 hover:text-slate-800"
                    >
                        <span aria-hidden>×</span>
                    </button>
                </div>

                <form ref={formulaire} onSubmit={envoyer} noValidate className="mt-4 space-y-4">
                    {creation && (
                        <fieldset className="min-w-0">
                            <legend className="mb-1 block text-sm font-medium text-slate-700">Nature</legend>
                            <div className="flex flex-wrap gap-x-6 gap-y-2">
                                {(['banque', 'caisse'] as const).map((t) => (
                                    <label key={t} className="flex items-center gap-2 text-sm text-slate-700">
                                        <input
                                            type="radio"
                                            name="type"
                                            value={t}
                                            checked={type === t}
                                            onChange={() => {
                                                setType(t);
                                                poserErreur('rib', null);
                                                poserErreur('swift', null);
                                            }}
                                            className="border-slate-300"
                                        />
                                        {TYPES_TRESORERIE[t]}
                                    </label>
                                ))}
                            </div>
                            {message('type')}
                        </fieldset>
                    )}

                    <div>
                        <label htmlFor={`${id}-libelle`} className="mb-1 block text-sm font-medium text-slate-700">
                            Libellé <span aria-hidden className="text-red-600">*</span>
                        </label>
                        <input
                            id={`${id}-libelle`}
                            name="libelle"
                            // Premier champ à saisir : la Surcouche y pose le focus à l'ouverture.
                            data-autofocus
                            required
                            maxLength={100}
                            value={libelle}
                            onChange={(e) => {
                                setLibelle(e.target.value);
                                poserErreur('libelle', null);
                            }}
                            placeholder={banque ? 'BMCE Casablanca' : 'Caisse magasin'}
                            aria-invalid={erreurs.libelle ? true : false}
                            aria-describedby={decrit('libelle')}
                            className={`${CHAMP} ${bordure('libelle')}`}
                        />
                        {message('libelle')}
                    </div>

                    {banque && (
                        <>
                            <div>
                                <label htmlFor={`${id}-etablissement`} className="mb-1 block text-sm font-medium text-slate-700">
                                    Établissement
                                </label>
                                <input
                                    id={`${id}-etablissement`}
                                    name="etablissement"
                                    maxLength={100}
                                    value={etablissement}
                                    onChange={(e) => setEtablissement(e.target.value)}
                                    placeholder="BMCE Bank of Africa, agence Maârif"
                                    aria-invalid={erreurs.etablissement ? true : false}
                                    aria-describedby={decrit('etablissement')}
                                    className={`${CHAMP} ${bordure('etablissement')}`}
                                />
                                {message('etablissement')}
                            </div>

                            <div>
                                <label htmlFor={`${id}-rib`} className="mb-1 block text-sm font-medium text-slate-700">
                                    RIB
                                </label>
                                <input
                                    id={`${id}-rib`}
                                    name="rib"
                                    inputMode="numeric"
                                    autoComplete="off"
                                    autoCorrect="off"
                                    spellCheck={false}
                                    dir="ltr"
                                    value={rib}
                                    // Effacer l'erreur pendant la frappe, la redire à la sortie :
                                    // pas de « clé fausse » au troisième chiffre.
                                    onChange={(e) => {
                                        setRib(e.target.value);
                                        poserErreur('rib', null);
                                        taire('rib');
                                    }}
                                    onBlur={() => controler('rib', 'RIB', erreurRib(rib))}
                                    placeholder="011 519 0000012050005349 21"
                                    aria-invalid={erreurs.rib ? true : false}
                                    aria-describedby={decrit('rib', `${id}-rib-aide`)}
                                    className={`${CHAMP} ${bordure('rib')} font-mono tabular-nums`}
                                />
                                <p id={`${id}-rib-aide`} className="mt-1 text-xs text-slate-500">
                                    {ribLu ? (
                                        <>
                                            Clé vérifiée : <span className="font-mono">{ribLu}</span>
                                        </>
                                    ) : (
                                        '24 chiffres : banque, localité, compte, clé. Espaces et tirets acceptés.'
                                    )}
                                </p>
                                {message('rib')}
                            </div>

                            <div>
                                <label htmlFor={`${id}-swift`} className="mb-1 block text-sm font-medium text-slate-700">
                                    Code SWIFT (BIC)
                                </label>
                                <input
                                    id={`${id}-swift`}
                                    name="swift"
                                    autoComplete="off"
                                    autoCorrect="off"
                                    autoCapitalize="characters"
                                    spellCheck={false}
                                    dir="ltr"
                                    maxLength={14}
                                    value={swift}
                                    onChange={(e) => {
                                        setSwift(e.target.value);
                                        poserErreur('swift', null);
                                        taire('swift');
                                    }}
                                    onBlur={() => controler('swift', 'Code SWIFT', erreurSwift(swift))}
                                    placeholder="BMCEMAMC"
                                    aria-invalid={erreurs.swift ? true : false}
                                    aria-describedby={decrit('swift')}
                                    className={`${CHAMP} ${bordure('swift')} font-mono uppercase`}
                                />
                                {message('swift')}
                            </div>
                        </>
                    )}

                    <div>
                        <label className="flex items-start gap-2 text-sm text-slate-700">
                            <input
                                type="checkbox"
                                name="est_defaut"
                                checked={estDefaut}
                                // Le défaut actuel ne se décoche pas (il en faut un) ; un
                                // compte qu'on désactive ne peut pas le devenir.
                                disabled={defautActuel || !actif}
                                onChange={(e) => {
                                    setEstDefaut(e.target.checked);
                                    poserErreur('est_defaut', null);
                                }}
                                aria-describedby={`${id}-defaut-aide${erreurs.est_defaut ? ` ${id}-est_defaut-erreur` : ''}`}
                                className="mt-0.5 rounded border-slate-300"
                            />
                            <span>{banque ? 'Banque par défaut' : 'Caisse par défaut'}</span>
                        </label>
                        <p id={`${id}-defaut-aide`} className="ms-6 mt-1 text-xs text-slate-500">
                            {defautActuel
                                ? `C'est le compte par défaut : pour en changer, désignez une autre ${banque ? 'banque' : 'caisse'}.`
                                : banque
                                  ? 'Reçoit les règlements sans banque choisie : virements, cartes, effets, abonnements.'
                                  : 'Reçoit les espèces sans caisse choisie, dont celles de la caisse (POS).'}
                        </p>
                        {message('est_defaut')}
                    </div>

                    {!creation && (
                        <div>
                            <label className="flex items-start gap-2 text-sm text-slate-700">
                                <input
                                    type="checkbox"
                                    name="actif"
                                    checked={actif}
                                    disabled={defautActuel}
                                    onChange={(e) => {
                                        setActif(e.target.checked);
                                        if (!e.target.checked) setEstDefaut(false);
                                        poserErreur('actif', null);
                                    }}
                                    aria-describedby={`${id}-actif-aide${erreurs.actif ? ` ${id}-actif-erreur` : ''}`}
                                    className="mt-0.5 rounded border-slate-300"
                                />
                                <span>Compte actif</span>
                            </label>
                            <p id={`${id}-actif-aide`} className="ms-6 mt-1 text-xs text-slate-500">
                                {defautActuel
                                    ? 'Le compte par défaut reste actif.'
                                    : "Désactivé, il n'est plus proposé aux règlements ; son historique reste consultable."}
                            </p>
                            {message('actif')}
                        </div>
                    )}

                    {/* Le solde d'ouverture a son propre panneau (il écrit au
                        grand livre, la fiche non) : on y passe d'ici. Une fiche
                        désactivée n'en reçoit pas. */}
                    {!creation && onOuverture && compte.actif && (
                        <div className="rounded-lg border border-slate-200 px-3 py-2">
                            <p className="text-sm font-medium text-slate-700">Solde d'ouverture</p>
                            <p id={`${id}-ouverture-aide`} className="mt-0.5 text-xs text-slate-500">
                                Ce que le compte portait le jour où vous avez commencé à le suivre ici.
                            </p>
                            <button
                                type="button"
                                // Des changements en cours : on ne quitte pas, on dit
                                // pourquoi (un bouton grisé ne le dirait pas).
                                onClick={() => (modifiee ? setOuvertureRetenue(true) : onOuverture(compte, false))}
                                aria-describedby={`${id}-ouverture-aide${ouvertureRetenue && modifiee ? ` ${id}-ouverture-retenue` : ''}`}
                                className="mt-2 rounded-md border border-slate-300 px-3 py-1.5 text-sm text-slate-700 transition hover:bg-slate-50"
                            >
                                Saisir ou modifier le solde d'ouverture
                            </button>
                            {/* Toujours présente : le message qui y arrive est annoncé. */}
                            <p id={`${id}-ouverture-retenue`} role="status" className="mt-1 text-xs text-amber-800 empty:mt-0">
                                {ouvertureRetenue && modifiee
                                    ? "La fiche a des modifications non enregistrées : enregistrez-les d'abord (ou fermez sans enregistrer), puis revenez au solde d'ouverture."
                                    : ''}
                            </p>
                        </div>
                    )}

                    {erreurGenerale && (
                        <p role="alert" className="rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">
                            {erreurGenerale}
                        </p>
                    )}

                    <div className="flex flex-wrap items-center gap-2">
                        <button
                            type="submit"
                            disabled={occupe}
                            className="rounded-md bg-emerald-600 px-4 py-2 text-sm font-medium text-white transition hover:bg-emerald-700 disabled:opacity-60"
                        >
                            {enregistrer.isPending ? 'Enregistrement…' : creation ? 'Ajouter' : 'Enregistrer'}
                        </button>
                        <button
                            type="button"
                            onClick={onFermer}
                            className="rounded-md border border-slate-300 px-4 py-2 text-sm text-slate-600 transition hover:bg-slate-50"
                        >
                            Annuler
                        </button>

                        {/* Supprimer : seulement un compte qui n'a jamais servi (le
                            serveur tranche). Celui qui a des mouvements se désactive. */}
                        {compte?.supprimable &&
                            (confirmerSuppression ? (
                                <span className="ms-auto flex flex-wrap items-center gap-2 text-sm">
                                    <span id={`${id}-question-suppression`} className="text-slate-600">
                                        Supprimer ce compte ?
                                    </span>
                                    <button
                                        type="button"
                                        disabled={occupe}
                                        onClick={() => supprimer.mutate()}
                                        className="rounded-md bg-red-600 px-3 py-1.5 text-sm font-medium text-white transition hover:bg-red-700 disabled:opacity-60"
                                    >
                                        {supprimer.isPending ? 'Suppression…' : 'Oui, supprimer'}
                                    </button>
                                    <button
                                        ref={boutonNon}
                                        type="button"
                                        aria-describedby={`${id}-question-suppression`}
                                        onClick={() => setConfirmerSuppression(false)}
                                        className="rounded-md px-2 py-1.5 text-sm text-slate-500 hover:bg-slate-100"
                                    >
                                        Non
                                    </button>
                                </span>
                            ) : (
                                <button
                                    ref={boutonSupprimer}
                                    type="button"
                                    onClick={() => setConfirmerSuppression(true)}
                                    className="ms-auto rounded-md border border-red-200 px-3 py-2 text-sm text-red-600 transition hover:bg-red-50"
                                >
                                    Supprimer
                                </button>
                            ))}
                    </div>
                </form>
            </div>
        </Surcouche>
    );
}
