import { useEffect, useRef, useState, type ReactNode } from 'react';
import { isAxiosError } from 'axios';

/**
 * Les erreurs d'un formulaire en panneau, champ par champ — le comportement
 * de FormulaireCompte (trésorerie), mis en commun pour les panneaux de la
 * trésorerie puis pour les fenêtres de saisie qui remplacent les
 * window.prompt (échéance d'un effet, cession d'une immobilisation) :
 *
 * - le message s'affiche SOUS le champ, qui le désigne par `aria-describedby`
 *   seulement tant qu'il existe, et porte `aria-invalid` (« false » sinon,
 *   jamais absent : Firefox et Safari diraient « invalide » d'un champ requis
 *   vide avant toute saisie) ;
 * - après un envoi refusé — par l'écran ou par le serveur (422) — le focus va
 *   au PREMIER champ en erreur, dans l'ordre de l'écran : son message est lu
 *   avec lui ;
 * - une erreur qui apparaît à la SORTIE d'un champ est annoncée par UNE région
 *   polie, un instant plus tard pour ne pas couvrir le champ suivant ; elle se
 *   tait dès que l'erreur est corrigée ;
 * - un refus qui ne vise aucun champ de l'écran (« operation », « ouverture »)
 *   devient le message général, lu par `role="alert"`.
 *
 * Chaque champ a pour identifiant `${base}-${champ}` : c'est par lui que le
 * focus le retrouve (un champ à recherche n'a pas de `name`).
 */
export function useErreursFormulaire<C extends string>(base: string, ordre: readonly C[]) {
    const [erreurs, setErreurs] = useState<Partial<Record<C, string>>>({});
    const [erreurGenerale, setErreurGenerale] = useState<string | null>(null);

    const idChamp = (champ: C) => `${base}-${champ}`;
    const idErreur = (champ: C) => `${base}-${champ}-erreur`;

    // Posé APRÈS le rendu, quand le message existe et que le champ le désigne.
    // Un objet neuf à chaque fois : la même erreur deux fois de suite ramène
    // le focus deux fois.
    const [aFocaliser, setAFocaliser] = useState<{ champ: C } | null>(null);
    useEffect(() => {
        if (aFocaliser) document.getElementById(`${base}-${aFocaliser.champ}`)?.focus();
    }, [aFocaliser, base]);
    const focaliserPremiere = (liste: Partial<Record<C, string>>) => {
        const premier = ordre.find((c) => liste[c]);
        if (premier) setAFocaliser({ champ: premier });
    };

    const [annonce, setAnnonce] = useState('');
    const enCours = useRef<{ champ: C | null; minuterie?: ReturnType<typeof setTimeout> }>({ champ: null });
    useEffect(() => () => clearTimeout(enCours.current.minuterie), []);
    const taire = (champ: C) => {
        if (enCours.current.champ !== champ) return;
        clearTimeout(enCours.current.minuterie);
        enCours.current = { champ: null };
        setAnnonce('');
    };

    const poser = (champ: C, message: string | null) =>
        setErreurs((avant) => {
            if ((avant[champ] ?? null) === message) return avant;
            const apres = { ...avant };
            if (message) apres[champ] = message;
            else delete apres[champ];

            return apres;
        });

    return {
        erreurs,
        erreurGenerale,
        setErreurGenerale,
        annonce,
        idChamp,
        poser,

        /** Pendant la frappe : l'erreur s'efface (jamais de « faux » au troisième chiffre). */
        effacer: (champ: C) => {
            poser(champ, null);
            taire(champ);
        },

        /** À la sortie d'un champ contrôlé : l'erreur s'affiche, et s'annonce si elle est nouvelle. */
        controler: (champ: C, nom: string, message: string | null) => {
            if (message && !erreurs[champ]) {
                clearTimeout(enCours.current.minuterie);
                setAnnonce('');
                enCours.current = { champ, minuterie: setTimeout(() => setAnnonce(`${nom} : ${message}`), 500) };
            } else if (!message) {
                taire(champ);
            }
            poser(champ, message);
        },

        /** Les contrôles de l'écran avant l'envoi : vrai s'il y en a, et le focus va au premier. */
        bloquer: (locales: Partial<Record<C, string>>): boolean => {
            if (Object.keys(locales).length === 0) return false;
            setErreurs(locales);
            setErreurGenerale(null);
            focaliserPremiere(locales);

            return true;
        },

        /** Avant un envoi : on repart d'une page blanche. */
        vider: () => {
            setErreurs({});
            setErreurGenerale(null);
        },

        /**
         * Un refus du serveur. `renvois` redirige une clé vers le champ qui la
         * porte à l'écran (le compte d'une catégorie s'affiche sous la catégorie).
         */
        refus: (err: unknown, repli: string, renvois: Partial<Record<string, C>> = {}) => {
            const reponse = isAxiosError(err) ? err.response : undefined;
            const donnees = reponse?.data as { message?: string; errors?: Record<string, string[]> } | undefined;
            const parChamp: Partial<Record<C, string>> = {};
            const autres: string[] = [];

            for (const [cle, messages] of Object.entries(donnees?.errors ?? {})) {
                // `paiement_ids.3` : la liste, pas un élément qu'on ne sait pas montrer.
                const racine = cle.split('.')[0];
                const champ = (renvois[racine] ?? racine) as C;
                if (ordre.includes(champ) && document.getElementById(idChamp(champ))) {
                    parChamp[champ] ??= messages[0];
                } else {
                    autres.push(...messages);
                }
            }

            setErreurs(parChamp);
            // 422 et 403 sont écrits pour l'utilisateur ; le reste (500,
            // réseau) garde le texte de l'écran.
            const lisible = reponse && [403, 422].includes(reponse.status) ? donnees?.message : undefined;
            setErreurGenerale(autres.length > 0 ? autres.join(' ') : Object.keys(parChamp).length > 0 ? null : (lisible ?? repli));
            focaliserPremiere(parChamp);
        },

        /**
         * Les attributs d'accessibilité d'un champ : son identifiant, son état
         * et ce qui le décrit — l'aide toujours, l'erreur tant qu'elle existe.
         */
        aria: (champ: C, ...aides: (string | false | null | undefined)[]) => ({
            id: idChamp(champ),
            'aria-invalid': erreurs[champ] ? true : false,
            'aria-describedby': [erreurs[champ] ? idErreur(champ) : null, ...aides].filter(Boolean).join(' ') || undefined,
        }),

        /** Le message sous un champ ; rien tant qu'il n'y a pas d'erreur. */
        message: (champ: C) =>
            erreurs[champ] ? (
                <p id={idErreur(champ)} className="mt-1 text-xs text-red-600">
                    {erreurs[champ]}
                </p>
            ) : null,

        /** La bordure d'un champ, rouge en erreur. */
        bordure: (champ: C) => (erreurs[champ] ? 'border-red-400' : 'border-slate-300'),
    };
}

/** Les classes d'un champ de saisie des panneaux (bordure à part). */
export const CHAMP =
    'w-full min-w-0 rounded-md border bg-white px-3 py-2 text-sm text-slate-900 focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500 disabled:bg-slate-50 disabled:text-slate-500';

/** Libellé au-dessus d'un champ. */
export const LIBELLE = 'mb-1 block text-sm font-medium text-slate-700';

/**
 * L'en-tête d'un panneau : titre, sous-titre et ✕. `libelleFermer` : le nom
 * du ✕, à passer traduit sur un écran bilingue (« Fermer » en français sinon).
 */
export function EntetePanneau({
    id,
    titre,
    sousTitre,
    onFermer,
    libelleFermer = 'Fermer',
}: {
    id: string;
    titre: string;
    sousTitre?: ReactNode;
    onFermer: () => void;
    libelleFermer?: string;
}) {
    return (
        <div className="flex items-start justify-between gap-3">
            <div className="min-w-0">
                <h2 id={id} className="text-lg font-semibold text-slate-900">
                    {titre}
                </h2>
                {sousTitre && <p className="mt-0.5 text-sm text-slate-500">{sousTitre}</p>}
            </div>
            <button
                type="button"
                onClick={onFermer}
                aria-label={libelleFermer}
                className="-me-1 -mt-1 inline-flex size-10 shrink-0 items-center justify-center rounded-md text-2xl leading-none text-slate-500 transition hover:bg-slate-100 hover:text-slate-800"
            >
                <span aria-hidden>×</span>
            </button>
        </div>
    );
}
