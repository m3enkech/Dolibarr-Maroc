import { useId, useState } from 'react';
import { Link } from 'react-router-dom';
import Surcouche from '@/components/Surcouche';
import { Numpad, dh, useGardeDouchette } from '@/pages/pos/ui';
import type { Entrepot, PosRapport, PosSession } from '@/types';
import { useT } from '@/lib/langue';

/*
 * Les trois fenêtres de session sont des <dialog> modaux (Surcouche, forme
 * `plein` : la carte de chaque écran reste telle quelle, le voile sombre
 * l'entoure). Ouvertes, elles rendent la caisse derrière inerte : un scan ne
 * peut plus y ajouter d'article. Le focus revient à la zone de scan quand la
 * dernière se ferme (PosPage).
 */

const MODE_LABELS: Record<string, string> = {
    especes: 'Espèces',
    carte: 'Carte',
    cheque: 'Chèque',
    virement: 'Virement',
    autre: 'Autre',
};

/* ------------------------------------------------------------------ */
/* Ouverture de caisse                                                 */
/* ------------------------------------------------------------------ */

interface OuvrirCaisseProps {
    pending: boolean;
    error: string | null;
    entrepots: Entrepot[];
    onOuvrir: (fondCaisse: number, entrepotId: number | null) => void;
}

/**
 * BLOQUANTE : pas de vente sans session. On n'en sort qu'en démarrant la
 * session ou par « Retour au tableau de bord » ; ni Échap, ni le geste
 * retour, ni un appui à côté ne la ferment.
 *
 * Focus initial sur la fenêtre elle-même (son titre et sa consigne sont lus),
 * pas sur un contrôle : le fond se saisit au pavé, sans champ ; « Démarrer »
 * ouvrirait sur une Entrée de trop avec un fond à zéro, qui fausserait l'écart
 * du Z ; et la liste des entrepôts changerait de choix sous les caractères
 * d'un scan (recherche par frappe).
 */
export function OuvrirCaisse({ pending, error, entrepots, onOuvrir }: OuvrirCaisseProps) {
    const t = useT();
    const id = useId();
    const gardeDouchette = useGardeDouchette();
    const [fond, setFond] = useState('');
    const defaut = entrepots.find((e) => e.is_default) ?? entrepots[0] ?? null;
    const [entrepotId, setEntrepotId] = useState<number | null>(defaut?.id ?? null);

    return (
        <Surcouche forme="plein" sombre fermeture="bloquee" etiquettePar={`${id}-titre`} decritPar={`${id}-consigne`}>
            <div
                className="my-auto w-full max-w-md rounded-3xl border border-white/10 bg-slate-900/90 p-6 text-center shadow-2xl shadow-emerald-500/10 sm:p-8"
                style={{ animation: 'pos-pop 0.3s ease-out' }}
                onKeyDownCapture={gardeDouchette}
            >
                <div className="mx-auto flex h-16 w-16 items-center justify-center rounded-2xl bg-emerald-400/10 text-3xl shadow-[0_0_40px_rgba(52,211,153,0.2)]">
                    🔓
                </div>
                <h2 id={`${id}-titre`} className="mt-4 text-2xl font-bold text-white">
                    {t('Ouvrir la caisse')}
                </h2>
                <p id={`${id}-consigne`} className="mt-1 text-sm text-slate-400">
                    Saisissez le fond de caisse (espèces présentes dans le tiroir).
                </p>

                {/* Présente dès l'ouverture, seul son texte change : une région
                    qui naît avec son message n'est pas lue partout (VoiceOver).
                    Le focus est resté sur « Démarrer la session », qui ne se
                    désactive plus pendant l'envoi. */}
                <div role="alert">
                    {error && (
                        <p className="mt-4 rounded-xl border border-red-400/30 bg-red-500/10 px-4 py-2 text-sm text-red-300">{error}</p>
                    )}
                </div>

                {entrepots.length > 1 && (
                    <div className="mt-6 text-start">
                        <label
                            htmlFor={`${id}-entrepot`}
                            className="mb-1 block text-xs uppercase tracking-widest text-slate-500"
                        >
                            {t('Entrepôt de la caisse')}
                        </label>
                        <select
                            id={`${id}-entrepot`}
                            value={entrepotId ?? ''}
                            onChange={(e) => setEntrepotId(e.target.value ? Number(e.target.value) : null)}
                            className="h-12 w-full rounded-2xl border border-white/10 bg-black/40 px-4 text-sm text-white outline-none focus:border-emerald-400/50"
                        >
                            {entrepots.map((e) => (
                                <option key={e.id} value={e.id} className="bg-slate-900">
                                    {e.name}
                                    {e.is_default ? ' (défaut)' : ''}
                                </option>
                            ))}
                        </select>
                    </div>
                )}

                <div className="mt-6 flex h-16 items-center justify-between rounded-2xl border border-white/10 bg-black/40 px-5">
                    <span className="text-xs uppercase tracking-widest text-slate-500">{t('Fond de caisse')}</span>
                    <span className="text-3xl font-bold tabular-nums text-white">{fond === '' ? '0' : fond}</span>
                </div>

                <div className="mt-4">
                    <Numpad value={fond} onChange={setFond} />
                </div>

                {/* `aria-disabled` et non `disabled` pendant l'envoi : un bouton
                    désactivé perd le focus (<body>, et le refus n'est plus lu
                    depuis là). Le second appui est écarté ici. */}
                <button
                    type="button"
                    onClick={() => !pending && onOuvrir(fond === '' ? 0 : parseFloat(fond), entrepotId)}
                    aria-disabled={pending || undefined}
                    className="mt-5 h-14 w-full rounded-2xl bg-gradient-to-r from-emerald-500 to-teal-500 text-base font-bold uppercase tracking-widest text-slate-950 shadow-[0_0_40px_rgba(16,185,129,0.35)] transition active:scale-[0.98] aria-disabled:cursor-wait aria-disabled:opacity-40"
                >
                    {pending ? 'Ouverture…' : 'Démarrer la session'}
                </button>

                <Link
                    to="/dashboard"
                    className="mt-4 inline-block text-sm text-slate-500 transition hover:text-slate-300"
                >
                    {t('← Retour au tableau de bord')}
                </Link>
            </div>
        </Surcouche>
    );
}

/* ------------------------------------------------------------------ */
/* Clôture de caisse (Z)                                               */
/* ------------------------------------------------------------------ */

interface FermerCaisseProps {
    session: PosSession;
    rapport: PosRapport;
    pending: boolean;
    error: string | null;
    onFermer: (montantCompte: number) => void;
    onCancel: () => void;
}

/**
 * Annulable : « Continuer la vente », Échap et le geste retour ramènent à la
 * caisse ; un appui à côté de la carte ne fait rien (le comptage saisi au pavé
 * serait perdu). Focus initial sur « Continuer la vente », le choix sûr :
 * clôturer met fin à la session.
 */
export function FermerCaisse({ session, rapport, pending, error, onFermer, onCancel }: FermerCaisseProps) {
    const t = useT();
    const id = useId();
    const gardeDouchette = useGardeDouchette();
    const [compte, setCompte] = useState('');

    const theorique = parseFloat(rapport.especes_theorique);
    const compteNum = compte === '' ? null : parseFloat(compte);
    const ecart = compteNum === null ? null : Math.round((compteNum - theorique) * 100) / 100;

    return (
        <Surcouche
            forme="plein"
            sombre
            fermeture="echap"
            onFermer={onCancel}
            // « Clôture de caisse — Z » suivi du code de la session.
            etiquettePar={`${id}-titre ${id}-code`}
        >
            <div
                className="my-auto w-full max-w-2xl rounded-3xl border border-white/10 bg-slate-900/90 p-4 shadow-2xl shadow-emerald-500/10 sm:p-6"
                style={{ animation: 'pos-pop 0.25s ease-out' }}
                onKeyDownCapture={gardeDouchette}
            >
                <div className="flex items-start justify-between">
                    <div>
                        <div id={`${id}-titre`} className="text-xs font-semibold uppercase tracking-[0.3em] text-emerald-400">
                            {t('Clôture de caisse — Z')}
                        </div>
                        <h2 id={`${id}-code`} className="mt-1 text-2xl font-bold text-white">
                            {session.code}
                        </h2>
                    </div>
                    <button
                        type="button"
                        data-autofocus
                        onClick={onCancel}
                        className="rounded-xl border border-white/10 px-4 py-2 text-sm text-slate-300 transition hover:bg-white/[0.06]"
                    >
                        {t('✕ Continuer la vente')}
                    </button>
                </div>

                {/* Présente dès l'ouverture, seul son texte change : une région
                    qui naît avec son message n'est pas lue partout (VoiceOver).
                    Le focus est resté sur « Clôturer la session », qui ne se
                    désactive plus pendant l'envoi. */}
                <div role="alert">
                    {error && (
                        <p className="mt-4 rounded-xl border border-red-400/30 bg-red-500/10 px-4 py-2 text-sm text-red-300">{error}</p>
                    )}
                </div>

                <div className="mt-5 grid gap-6 md:grid-cols-2">
                    {/* Récap Z */}
                    <div className="space-y-2 tabular-nums">
                        <div className="rounded-2xl border border-white/10 bg-white/[0.03] p-4">
                            <div className="flex justify-between text-sm text-slate-400">
                                <span>{t('Tickets émis')}</span>
                                <span className="font-bold text-white">{rapport.tickets}</span>
                            </div>
                            <div className="mt-2 flex justify-between text-sm text-slate-400">
                                <span>Chiffre d'affaires TTC</span>
                                <span className="font-bold text-white">{dh(rapport.total_ttc)} DH</span>
                            </div>
                            <div className="mt-1 flex justify-between text-xs text-slate-500">
                                <span>{t('dont TVA')}</span>
                                <span>{dh(rapport.total_tva)} DH</span>
                            </div>
                            {parseFloat(rapport.total_remises) > 0 && (
                                <div className="mt-1 flex justify-between text-xs text-amber-300/80">
                                    <span>{t('Remises accordées')}</span>
                                    <span>−{dh(rapport.total_remises)} DH</span>
                                </div>
                            )}
                        </div>

                        <div className="rounded-2xl border border-white/10 bg-white/[0.03] p-4">
                            <div className="mb-2 text-xs uppercase tracking-widest text-slate-500">
                                {t('Encaissements par mode')}
                            </div>
                            {Object.keys(rapport.par_mode).length === 0 && (
                                <div className="text-sm text-slate-500">{t('Aucun encaissement.')}</div>
                            )}
                            {Object.entries(rapport.par_mode).map(([mode, montant]) => (
                                <div key={mode} className="flex justify-between text-sm text-slate-300">
                                    <span>{MODE_LABELS[mode] ?? mode}</span>
                                    <span>{dh(montant)} DH</span>
                                </div>
                            ))}
                        </div>

                        <div className="rounded-2xl border border-emerald-400/20 bg-emerald-400/[0.06] p-4">
                            <div className="flex justify-between text-sm text-slate-300">
                                <span>{t('Fond de caisse')}</span>
                                <span>{dh(rapport.fond_caisse)} DH</span>
                            </div>
                            <div className="mt-1 flex justify-between font-bold text-emerald-300">
                                <span>{t('Espèces théoriques')}</span>
                                <span>{dh(rapport.especes_theorique)} DH</span>
                            </div>
                        </div>
                    </div>

                    {/* Comptage */}
                    <div>
                        <div className="flex h-16 items-center justify-between rounded-2xl border border-white/10 bg-black/40 px-5">
                            <span className="text-xs uppercase tracking-widest text-slate-500">{t('Espèces comptées')}</span>
                            <span className="text-3xl font-bold tabular-nums text-white">
                                {compte === '' ? '—' : compte}
                            </span>
                        </div>

                        {ecart !== null && (
                            <div
                                className={`mt-3 flex items-center justify-between rounded-2xl border px-5 py-3 tabular-nums ${
                                    Math.abs(ecart) < 0.005
                                        ? 'border-emerald-400/30 bg-emerald-400/10 text-emerald-300'
                                        : 'border-amber-400/30 bg-amber-400/10 text-amber-300'
                                }`}
                            >
                                <span className="text-xs font-semibold uppercase tracking-widest">{t('Écart')}</span>
                                <span className="text-2xl font-bold">
                                    {ecart > 0 ? '+' : ''}
                                    {dh(ecart)} DH
                                </span>
                            </div>
                        )}

                        <div className="mt-3">
                            <Numpad value={compte} onChange={setCompte} />
                        </div>

                        {/* Pendant l'envoi : `aria-disabled`, pour garder le focus
                            (voir « Démarrer la session ») ; `disabled` reste tant
                            que rien n'est compté. */}
                        <button
                            type="button"
                            onClick={() => !pending && compteNum !== null && onFermer(compteNum)}
                            disabled={compteNum === null}
                            aria-disabled={pending || undefined}
                            className="mt-4 h-14 w-full rounded-2xl bg-gradient-to-r from-emerald-500 to-teal-500 text-base font-bold uppercase tracking-widest text-slate-950 shadow-[0_0_40px_rgba(16,185,129,0.35)] transition active:scale-[0.98] disabled:opacity-30 aria-disabled:cursor-wait aria-disabled:opacity-30"
                        >
                            {pending ? 'Clôture…' : 'Clôturer la session'}
                        </button>
                    </div>
                </div>
            </div>
        </Surcouche>
    );
}

/* ------------------------------------------------------------------ */
/* Session clôturée : récapitulatif final                              */
/* ------------------------------------------------------------------ */

interface SessionFermeeProps {
    session: PosSession;
    rapport: PosRapport;
    onNouvelleSession: () => void;
}

/**
 * BLOQUANTE jusqu'à « Nouvelle session » (ou le retour au tableau de bord) :
 * le rapport du Z ne disparaît pas sur un Échap ou un appui à côté. Focus
 * initial sur « Nouvelle session ».
 */
export function SessionFermee({ session, rapport, onNouvelleSession }: SessionFermeeProps) {
    const t = useT();
    const id = useId();
    const gardeDouchette = useGardeDouchette();
    const ecart = session.ecart === null ? 0 : parseFloat(session.ecart);

    return (
        <Surcouche forme="plein" sombre fermeture="bloquee" etiquettePar={`${id}-titre`} decritPar={`${id}-code`}>
            <div
                className="my-auto w-full max-w-md rounded-3xl border border-white/10 bg-slate-900/90 p-6 text-center shadow-2xl sm:p-8"
                style={{ animation: 'pos-pop 0.3s ease-out' }}
                onKeyDownCapture={gardeDouchette}
            >
                <div className="mx-auto flex h-16 w-16 items-center justify-center rounded-2xl bg-emerald-400/10 text-3xl">
                    🔒
                </div>
                <h2 id={`${id}-titre`} className="mt-4 text-2xl font-bold text-white">
                    {t('Caisse clôturée')}
                </h2>
                <p id={`${id}-code`} className="mt-1 text-sm text-slate-400">
                    {session.code}
                </p>

                <div className="mt-6 space-y-2 rounded-2xl border border-white/10 bg-black/30 p-4 text-start tabular-nums">
                    <div className="flex justify-between text-sm text-slate-400">
                        <span>Tickets</span>
                        <span className="text-white">{rapport.tickets}</span>
                    </div>
                    <div className="flex justify-between text-sm text-slate-400">
                        <span>CA TTC</span>
                        <span className="text-white">{dh(rapport.total_ttc)} DH</span>
                    </div>
                    {parseFloat(rapport.total_remises) > 0 && (
                        <div className="flex justify-between text-sm text-amber-300/80">
                            <span>{t('Remises accordées')}</span>
                            <span>−{dh(rapport.total_remises)} DH</span>
                        </div>
                    )}
                    <div className="flex justify-between text-sm text-slate-400">
                        <span>{t('Espèces comptées')}</span>
                        <span className="text-white">{dh(session.montant_compte)} DH</span>
                    </div>
                    <div
                        className={`flex justify-between border-t border-white/10 pt-2 font-bold ${
                            Math.abs(ecart) < 0.005 ? 'text-emerald-400' : 'text-amber-300'
                        }`}
                    >
                        <span>{t('Écart')}</span>
                        <span>
                            {ecart > 0 ? '+' : ''}
                            {dh(ecart)} DH
                        </span>
                    </div>
                </div>

                <div className="mt-6 flex flex-col gap-2">
                    <button
                        type="button"
                        data-autofocus
                        onClick={onNouvelleSession}
                        className="h-12 rounded-2xl bg-gradient-to-r from-emerald-500 to-teal-500 font-bold uppercase tracking-widest text-slate-950 transition active:scale-[0.98]"
                    >
                        {t('Nouvelle session')}
                    </button>
                    <Link
                        to="/dashboard"
                        className="h-12 rounded-2xl border border-white/10 leading-[3rem] text-sm text-slate-300 transition hover:bg-white/[0.05]"
                    >
                        {t('Retour au tableau de bord')}
                    </Link>
                </div>
            </div>
        </Surcouche>
    );
}
