import { useId, useMemo, useState } from 'react';
import Surcouche from '@/components/Surcouche';
import { Numpad, dh, useGardeDouchette } from '@/pages/pos/ui';
import { useT } from '@/lib/langue';

export interface PaiementSaisi {
    mode: string;
    montant: number;
}

const MODES: { key: string; label: string; icon: string }[] = [
    { key: 'especes', label: 'Espèces', icon: '💵' },
    { key: 'carte', label: 'Carte', icon: '💳' },
    { key: 'cheque', label: 'Chèque', icon: '🖊' },
];

interface PosPaiementProps {
    total: number;
    pending: boolean;
    error: string | null;
    /** Client identifié : sans lui, pas de crédit possible. */
    client: { id: number; name: string } | null;
    /** Encours disponible du client, null = pas de plafond. */
    creditDisponible: number | null;
    /** Le crédit exige le réseau : le serveur doit valider le plafond. */
    creditPossible: boolean;
    onCancel: () => void;
    onSubmit: (paiements: PaiementSaisi[], montantDonne: number | null, venteCredit: boolean) => void;
}

/**
 * Fenêtre d'encaissement : le vendeur choisit un mode, saisit le montant reçu
 * au pavé numérique (espèces) et peut mixer plusieurs paiements. Le rendu de
 * monnaie s'affiche en direct dès que les espèces dépassent le reste dû.
 *
 * Un <dialog> modal (Surcouche) : tant qu'elle est ouverte, la caisse derrière
 * est inerte — un scan ne peut plus ajouter d'article au ticket qu'on encaisse.
 */
export default function PosPaiement({
    total, pending, error, client, creditDisponible, creditPossible, onCancel, onSubmit,
}: PosPaiementProps) {
    const t = useT();
    const id = useId();
    const gardeDouchette = useGardeDouchette();
    const [paiements, setPaiements] = useState<PaiementSaisi[]>([]);
    const [donne, setDonne] = useState(0); // espèces réellement remises
    const [input, setInput] = useState('');
    const [mode, setMode] = useState('especes');

    const paye = useMemo(
        () => Math.round(paiements.reduce((sum, paiement) => sum + paiement.montant, 0) * 100) / 100,
        [paiements],
    );
    const reste = Math.max(0, Math.round((total - paye) * 100) / 100);
    const especesPayees = paiements.filter((p) => p.mode === 'especes').reduce((s, p) => s + p.montant, 0);
    const rendu = Math.max(0, Math.round((donne - especesPayees) * 100) / 100);
    const complet = reste <= 0.009;

    // Le crédit exige un client identifié et le réseau (contrôle du plafond
    // côté serveur) ; il doit rester sous l'encours disponible.
    const creditAutorise =
        client !== null && creditPossible && (creditDisponible === null || reste <= creditDisponible + 0.009);

    const encaisser = () => {
        if (reste <= 0.009) return;
        const saisi = input === '' ? reste : Math.round(parseFloat(input) * 100) / 100;
        if (!saisi || saisi <= 0) return;

        // Un paiement ne dépasse jamais le reste dû ; l'excédent en espèces = rendu.
        const montant = Math.min(saisi, reste);
        setPaiements((list) => [...list, { mode, montant }]);
        if (mode === 'especes') {
            setDonne((d) => Math.round((d + saisi) * 100) / 100);
        }
        setInput('');
    };

    const retirer = (index: number) => {
        const paiement = paiements[index];
        setPaiements((list) => list.filter((_, i) => i !== index));
        if (paiement.mode === 'especes') {
            // On ne sait pas quelle part du « donné » correspondait : on retire le montant encaissé.
            setDonne((d) => Math.max(0, Math.round((d - paiement.montant) * 100) / 100));
        }
    };

    // La fenêtre défile (Surcouche `plein`) : sur un écran court, le mode
    // crédit rallonge le contenu et son bouton doit rester atteignable.
    return (
        <Surcouche
            forme="plein"
            sombre
            // Échap et le geste retour annulent l'encaissement, comme le bouton
            // « Annuler ». Un appui à côté de la carte, lui, ne fait rien : sur
            // un écran tactile, il ferait perdre les paiements déjà saisis.
            fermeture="echap"
            onFermer={onCancel}
            // Nommée par son titre ET le montant : « Encaissement 1 234,00 DH ».
            etiquettePar={`${id}-titre ${id}-total`}
        >
            <div
                className="my-auto w-full max-w-3xl rounded-3xl border border-white/10 bg-slate-900/90 p-6 shadow-2xl shadow-emerald-500/10"
                style={{ animation: 'pos-pop 0.25s ease-out' }}
                onKeyDownCapture={gardeDouchette}
            >
                <div className="flex items-start justify-between">
                    <div>
                        <h2 id={`${id}-titre`} className="text-xs font-semibold uppercase tracking-[0.3em] text-emerald-400">
                            {t('Encaissement')}
                        </h2>
                        <div id={`${id}-total`} className="mt-1 flex items-baseline gap-2">
                            <span className="text-5xl font-bold tabular-nums text-white">{dh(total)}</span>
                            <span className="text-lg text-slate-400">DH</span>
                        </div>
                    </div>
                    <button
                        type="button"
                        onClick={onCancel}
                        className="rounded-xl border border-white/10 px-4 py-2 text-sm text-slate-300 transition hover:bg-white/[0.06]"
                    >
                        {t('✕ Annuler')}
                    </button>
                </div>

                {/* Présente dès l'ouverture, seul son texte change : une région
                    qui naît avec son message n'est pas lue partout (VoiceOver).
                    Le focus, lui, est resté sur le bouton de validation, qui ne
                    se désactive plus pendant l'envoi (voir plus bas). */}
                <div role="alert">
                    {error && (
                        <p className="mt-4 rounded-xl border border-red-400/30 bg-red-500/10 px-4 py-2 text-sm text-red-300">{error}</p>
                    )}
                </div>

                <div className="mt-6 grid gap-6 md:grid-cols-2">
                    {/* Colonne gauche : modes + montant + numpad */}
                    <div>
                        {/* Focus initial sur le mode retenu (Espèces à
                            l'ouverture) : le montant se saisit au pavé, il n'a
                            pas de champ. Une Entrée de trop n'y fait que
                            re-choisir ce mode. */}
                        <div className="grid grid-cols-3 gap-2">
                            {MODES.map((m) => (
                                <button
                                    key={m.key}
                                    type="button"
                                    aria-pressed={mode === m.key}
                                    data-autofocus={mode === m.key || undefined}
                                    onClick={() => setMode(m.key)}
                                    className={`h-16 rounded-2xl border text-sm font-semibold transition active:scale-95 ${
                                        mode === m.key
                                            ? 'border-emerald-400/60 bg-emerald-400/15 text-emerald-300 shadow-[0_0_24px_rgba(52,211,153,0.25)]'
                                            : 'border-white/10 bg-white/[0.04] text-slate-300 hover:bg-white/[0.08]'
                                    }`}
                                >
                                    <div className="text-xl">{m.icon}</div>
                                    {t(m.label)}
                                </button>
                            ))}
                        </div>

                        <div className="mt-4 flex h-16 items-center justify-between rounded-2xl border border-white/10 bg-black/40 px-5">
                            <span className="text-xs uppercase tracking-widest text-slate-500">
                                {mode === 'especes' ? 'Montant reçu' : 'Montant'}
                            </span>
                            <span className="text-3xl font-bold tabular-nums text-white">
                                {input === '' ? dh(reste) : input}
                            </span>
                        </div>

                        <div className="mt-3">
                            <Numpad
                                value={input}
                                onChange={setInput}
                                quickAmounts={mode === 'especes' ? [20, 50, 100, 200] : undefined}
                                onQuickAdd={(amount) =>
                                    setInput((v) => {
                                        const current = v === '' ? 0 : parseFloat(v) || 0;
                                        return String(Math.round((current + amount) * 100) / 100);
                                    })
                                }
                            />
                        </div>

                        <button
                            onClick={encaisser}
                            disabled={complet}
                            className="mt-3 h-14 w-full rounded-2xl border border-emerald-400/40 bg-emerald-500/15 text-base font-bold uppercase tracking-widest text-emerald-300 transition active:scale-[0.98] hover:bg-emerald-500/25 disabled:opacity-30"
                        >
                            {t('+ Ajouter ce paiement')}
                        </button>
                    </div>

                    {/* Colonne droite : état de l'encaissement */}
                    <div className="flex flex-col">
                        <div className="flex-1 space-y-2">
                            {paiements.length === 0 && (
                                <div className="rounded-2xl border border-dashed border-white/10 p-6 text-center text-sm text-slate-500">
                                    Aucun paiement saisi.
                                    <br />
                                    Astuce : montant vide = <span className="text-slate-300">{t('exact')}</span>.
                                </div>
                            )}
                            {paiements.map((paiement, index) => (
                                <div
                                    key={index}
                                    className="flex items-center justify-between rounded-2xl border border-white/10 bg-white/[0.04] px-4 py-3"
                                    style={{ animation: 'pos-pop 0.2s ease-out' }}
                                >
                                    <span className="text-sm text-slate-300">
                                        {MODES.find((m) => m.key === paiement.mode)?.icon}{' '}
                                        {MODES.find((m) => m.key === paiement.mode)?.label ?? paiement.mode}
                                    </span>
                                    <div className="flex items-center gap-3">
                                        <span className="font-bold tabular-nums text-white">{dh(paiement.montant)}</span>
                                        <button
                                            onClick={() => retirer(index)}
                                            className="text-slate-500 transition hover:text-red-400"
                                        >
                                            ✕
                                        </button>
                                    </div>
                                </div>
                            ))}
                        </div>

                        <div className="mt-4 space-y-2 rounded-2xl border border-white/10 bg-black/30 p-4 tabular-nums">
                            <div className="flex justify-between text-sm text-slate-400">
                                <span>{t('Encaissé')}</span>
                                <span>{dh(paye)} DH</span>
                            </div>
                            {rendu > 0 ? (
                                <div className="flex items-baseline justify-between">
                                    <span className="text-xs font-semibold uppercase tracking-[0.3em] text-amber-300">
                                        {t('Rendu monnaie')}
                                    </span>
                                    <span className="text-4xl font-bold text-amber-300">{dh(rendu)} DH</span>
                                </div>
                            ) : (
                                <div className="flex items-baseline justify-between">
                                    <span className="text-xs font-semibold uppercase tracking-[0.3em] text-slate-500">
                                        {t('Reste dû')}
                                    </span>
                                    <span
                                        className={`text-4xl font-bold ${complet ? 'text-emerald-400' : 'text-white'}`}
                                    >
                                        {dh(reste)} DH
                                    </span>
                                </div>
                            )}
                        </div>

                        {/* Vente à crédit : le solde reste dû par le client. */}
                        {!complet && (
                            <div className="mt-4">
                                {creditAutorise ? (
                                    <button
                                        type="button"
                                        onClick={() => !pending && onSubmit(paiements, donne > 0 ? donne : null, true)}
                                        aria-disabled={pending || undefined}
                                        className="h-14 w-full rounded-2xl border border-amber-400/40 bg-amber-400/10 text-sm font-bold uppercase tracking-widest text-amber-300 transition active:scale-[0.98] hover:bg-amber-400/20 aria-disabled:cursor-wait aria-disabled:opacity-40"
                                    >
                                        Laisser {dh(reste)} DH à crédit — {client?.name}
                                    </button>
                                ) : (
                                    <div className="rounded-2xl border border-white/10 bg-white/[0.03] px-4 py-3 text-center text-xs text-slate-400">
                                        {client === null
                                            ? 'Sélectionnez un compte client pour vendre à crédit.'
                                            : !creditPossible
                                              ? 'Vente à crédit indisponible hors ligne : le plafond doit être vérifié.'
                                              : `Crédit refusé : il ne reste que ${dh(creditDisponible ?? 0)} DH d'encours autorisé.`}
                                    </div>
                                )}
                            </div>
                        )}

                        {/* Pendant l'envoi : `aria-disabled` et non `disabled`, qui
                            ôterait le focus au bouton (il tomberait sur <body>, et
                            un refus ne serait plus lu depuis là). Le second appui
                            est écarté ici. `disabled` reste pour un paiement
                            incomplet, état où le focus n'y est pas. */}
                        <button
                            type="button"
                            onClick={() => !pending && onSubmit(paiements, donne > 0 ? donne : null, false)}
                            disabled={!complet}
                            aria-disabled={pending || undefined}
                            className={`mt-4 h-16 rounded-2xl text-lg font-bold uppercase tracking-widest transition active:scale-[0.98] disabled:opacity-30 aria-disabled:cursor-wait aria-disabled:opacity-30 ${
                                complet
                                    ? 'bg-gradient-to-r from-emerald-500 to-teal-500 text-slate-950 shadow-[0_0_40px_rgba(16,185,129,0.4)]'
                                    : 'border border-white/10 bg-white/[0.04] text-slate-500'
                            }`}
                        >
                            {pending ? 'Validation…' : '✓ Valider la vente'}
                        </button>
                    </div>
                </div>
            </div>
        </Surcouche>
    );
}
