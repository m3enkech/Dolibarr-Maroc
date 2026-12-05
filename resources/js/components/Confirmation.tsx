import { createContext, useCallback, useContext, useEffect, useId, useRef, useState, type ReactNode } from 'react';
import Surcouche from '@/components/Surcouche';
import { interpoler, useT } from '@/lib/langue';

/**
 * Ce que l'appelant passe à `confirmer`. Les textes arrivent DÉJÀ traduits
 * (t() sur un écran bilingue, français en dur sur la comptabilité ou la
 * facturation) : la fenêtre ne traduit que ses propres mots par défaut.
 */
export interface OptionsConfirmation {
    /** La question, qui nomme la fenêtre : « Supprimer « Dépôt Nord » ? ». */
    titre: string;
    /** Ce qu'il faut savoir avant de répondre (conséquence, irréversibilité) ; lu avec le titre. */
    message?: ReactNode;
    /** Le bouton d'action, un verbe qui dit ce qui va se passer : « Supprimer », « Valider ». Défaut : « Confirmer ». */
    action?: string;
    /** Le bouton d'annulation. Défaut : « Annuler ». `null` : pas d'annulation, un simple avis (Échap répond quand même `false`). */
    annuler?: string | null;
    /** Action destructrice : bouton rouge, et focus initial sur ANNULER — une Entrée de trop ne détruit rien. */
    danger?: boolean;
    /**
     * `false` sur un écran resté en français par décision : les mots par
     * défaut restent français et la fenêtre s'écrit de gauche à droite, même
     * quand l'interface est en arabe.
     */
    traduire?: boolean;
    /** Habillage sombre de la caisse. */
    sombre?: boolean;
}

/** Vrai si l'utilisateur a choisi l'action ; faux pour Annuler, Échap, le voile ou le geste retour. */
export type Confirmer = (options: OptionsConfirmation) => Promise<boolean>;

interface Demande extends OptionsConfirmation {
    numero: number;
    repondre: (oui: boolean) => void;
}

const ContexteConfirmation = createContext<Confirmer | null>(null);

/**
 * Remplace window.confirm (et window.alert, avec `annuler: null`) par une
 * fenêtre <dialog> de l'application : dans sa langue, à ses couleurs, et sans
 * geler la page — un window.confirm bloque tout, jusqu'aux requêtes en cours.
 *
 * Monté UNE fois, dans app.tsx, sous LangueProvider (t() pour les mots par
 * défaut) et au-dessus des routes : l'ERP et le portail acheteur s'en servent.
 *
 *     const confirmer = useConfirmer();
 *     if (await confirmer({ titre: t('Supprimer ce contact ?'), action: t('Supprimer'), danger: true })) supprimer.mutate(id);
 *
 * UNE SEULE À LA FOIS : une demande qui arrive pendant qu'une autre attend la
 * remplace, et l'ancienne répond `false` — aucune promesse ne reste pendue.
 *
 * EMPILABLE : demandée depuis une Surcouche ouverte (« abandonner le message
 * retouché ? »), elle s'ouvre par-dessus ; à sa fermeture, le navigateur rend
 * le focus au bouton qui l'a demandée, DANS le panneau d'en dessous.
 *
 * UNE RÉPONSE, UNE SEULE : la fenêtre se ferme au premier choix et la
 * promesse est réglée une fois pour toutes ; un second clic, une fermeture
 * tardive ne répondent plus rien.
 */
export function ConfirmationProvider({ children }: { children: ReactNode }) {
    const [demande, setDemande] = useState<Demande | null>(null);
    const enCours = useRef<Demande | null>(null);
    const numero = useRef(0);

    const confirmer = useCallback<Confirmer>(
        (options) =>
            new Promise<boolean>((resolve) => {
                enCours.current?.repondre(false);
                const nouvelle: Demande = {
                    ...options,
                    numero: ++numero.current,
                    repondre: (oui) => {
                        if (enCours.current !== nouvelle) return;
                        enCours.current = null;
                        setDemande(null);
                        resolve(oui);
                    },
                };
                enCours.current = nouvelle;
                setDemande(nouvelle);
            }),
        [],
    );

    // Démonté avec une question en suspens : elle vaut « non », l'appelant
    // n'attend pas pour rien.
    useEffect(() => () => enCours.current?.repondre(false), []);

    return (
        <ContexteConfirmation.Provider value={confirmer}>
            {children}
            {/* Une clé par demande : une question qui en remplace une autre
                rouvre une fenêtre neuve, focus initial compris. */}
            {demande && <FenetreConfirmation key={demande.numero} demande={demande} />}
        </ContexteConfirmation.Provider>
    );
}

/** `confirmer(options)` : une promesse, vraie si l'utilisateur a choisi l'action. */
export function useConfirmer(): Confirmer {
    const confirmer = useContext(ContexteConfirmation);

    if (confirmer === null) {
        throw new Error('useConfirmer doit être utilisé dans un ConfirmationProvider.');
    }

    return confirmer;
}

/**
 * La fenêtre : une Surcouche centrée dont les deux boutons sont ceux d'un
 * <form method="dialog"> — le navigateur ferme sur le clic et transmet la
 * `value` du bouton (voir Surcouche, `onChoix`). Échap, le voile et le geste
 * retour répondent `false`.
 */
function FenetreConfirmation({ demande }: { demande: Demande }) {
    const tEcran = useT();
    const francais = demande.traduire === false;
    const t = francais ? interpoler : tEcran;
    const base = useId();
    const titre = `${base}-titre`;
    const message = `${base}-message`;
    const sombre = demande.sombre === true;

    const action = demande.action ?? t('Confirmer');
    const annuler = demande.annuler === undefined ? t('Annuler') : demande.annuler;
    const focusSurAnnuler = demande.danger === true && annuler !== null;

    const classeAction = demande.danger
        ? 'bg-red-600 text-white hover:bg-red-700'
        : sombre
          ? 'bg-emerald-500 text-slate-950 hover:bg-emerald-400'
          : 'bg-emerald-600 text-white hover:bg-emerald-700';
    const classeAnnuler = sombre
        ? 'border-white/15 text-slate-200 hover:bg-white/5'
        : 'border-slate-300 text-slate-700 hover:bg-slate-50';

    return (
        <Surcouche
            forme="centre"
            sombre={sombre}
            etiquettePar={titre}
            decritPar={demande.message ? message : undefined}
            onFermer={() => demande.repondre(false)}
            onChoix={(valeur) => demande.repondre(valeur === 'confirmer')}
        >
            <form
                method="dialog"
                dir={francais ? 'ltr' : undefined}
                lang={francais ? 'fr' : undefined}
                // Entrée MAINTENUE sur le bouton qui a ouvert la fenêtre : la
                // répétition arriverait ici, sur le bouton qui a le focus, et
                // répondrait à la place de l'utilisateur.
                onKeyDown={(e) => {
                    if (e.repeat && e.key === 'Enter') e.preventDefault();
                }}
            >
                {/* `wrap-anywhere` sur le titre et le message : une adresse
                    e-mail n'offre aucune coupure ; sans lui, elle dépasserait la
                    fenêtre de 343 px d'un téléphone (défilement horizontal, fin
                    masquée). Contrairement à break-words, la largeur minimale du
                    contenu en tient compte aussi. */}
                <h2 id={titre} className={`text-base font-semibold wrap-anywhere ${sombre ? 'text-white' : 'text-slate-900'}`}>
                    {demande.titre}
                </h2>
                {demande.message && (
                    <div id={message} className={`mt-2 text-sm wrap-anywhere ${sombre ? 'text-slate-300' : 'text-slate-600'}`}>
                        {demande.message}
                    </div>
                )}

                <div className="mt-5 flex flex-wrap justify-end gap-3">
                    {annuler !== null && (
                        <button
                            value="annuler"
                            data-autofocus={focusSurAnnuler || undefined}
                            className={`rounded-md border px-4 py-2 text-sm transition ${classeAnnuler}`}
                        >
                            {annuler}
                        </button>
                    )}
                    <button
                        value="confirmer"
                        data-autofocus={!focusSurAnnuler || undefined}
                        className={`rounded-md px-4 py-2 text-sm font-medium transition ${classeAction}`}
                    >
                        {action}
                    </button>
                </div>
            </form>
        </Surcouche>
    );
}
