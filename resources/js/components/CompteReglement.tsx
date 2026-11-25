import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { api } from '@/lib/api';
import type { ChoixComptesReglement, CompteTresorerieResume, SensReglement } from '@/types';

/**
 * La banque ou la caisse d'un règlement : encaissement d'une facture,
 * remboursement d'un avoir, règlement fournisseur, effet à l'échéance.
 *
 * INVISIBLE TANT QU'IL N'Y A PAS DE CHOIX. Avec une seule banque et une seule
 * caisse — le cas de toutes les entreprises avant ce module — chaque mode n'a
 * qu'un compte possible : le champ n'apparaît pas et rien n'est envoyé, le
 * serveur prend le compte par défaut comme il l'a toujours fait. L'écran
 * d'aujourd'hui ne change donc pour personne.
 *
 * UNE SEULE REQUÊTE PAR SENS. La liste arrive avec ses règles (types admis par
 * mode et par sens) : changer de mode refiltre sur place, sans redemander.
 * Elle ne contient ni solde ni RIB — elle s'ouvre à quiconque règle (ventes,
 * achats, effets), pas seulement à la compta.
 *
 * LE CHOIX SUIT LE MODE. Le compte retenu est celui que l'utilisateur a
 * choisi s'il reste compatible avec le mode, sinon le défaut du nouveau
 * mode : passer de « Virement » à « Espèces » ne peut pas laisser une banque
 * sélectionnée, que le serveur refuserait.
 *
 * SEUL UN CHOIX EXPLICITE PART AU SERVEUR. Sans geste de l'utilisateur, rien
 * n'est envoyé et le serveur applique le défaut du mode et du sens TEL QU'IL
 * EST à l'enregistrement : il suit le plan comptable même quand celui-ci
 * vient de déplacer le défaut, et un chèque reçu reste au transit 5111 —
 * présélectionner une banque et l'envoyer l'aurait porté en banque avant
 * même sa remise.
 *
 * LE DÉFAUT AFFICHÉ EST CELUI DU SERVEUR (`sans_choix_par_sens`), POUR LE
 * SENS DU RÈGLEMENT. Un chèque REÇU attend en 5111, aucune banque : la liste
 * s'ouvrirait sur cette option (encaissement, où le champ ne s'affiche
 * d'ailleurs pas — `chequeRecu`). Un chèque ÉMIS — règlement fournisseur,
 * remboursement d'avoir, effet à payer — part depuis le 24/11/2026 sur la
 * banque par défaut (CGNC : la banque est créditée à l'émission) : en
 * décaissement, le transit n'est plus proposé et la banque par défaut est
 * marquée comme telle. Les chèques émis AVANT restent en 5111 ; la position
 * de trésorerie les montre à part.
 */
export function useCompteReglement(sens: SensReglement, mode: string, actif = true) {
    const { data } = useQuery({
        queryKey: ['tresorerie-choix', sens],
        queryFn: async () =>
            (
                await api.get<ChoixComptesReglement>('/tresorerie/comptes/choix', {
                    params: { sens },
                    headers: { 'Accept-Language': 'fr' },
                })
            ).data,
        // La liste bouge rarement : l'écran de trésorerie l'invalide quand il
        // crée, modifie ou supprime un compte.
        staleTime: 5 * 60_000,
        // Rien à demander tant que l'écran ne propose pas de règlement (devis,
        // brouillon, pièce soldée).
        enabled: actif,
    });
    const [choix, setChoix] = useState<number | null>(null);

    const types = data?.regles[mode]?.[sens];
    const compatibles = types ? (data?.data ?? []).filter((c) => types.includes(c.type)) : [];
    // Sans choix, le serveur vise-t-il une fiche de la liste (banque, caisse)
    // ou le transit des chèques, qui n'en est pas une ? Lu pour CE sens : un
    // chèque reçu va au transit, un chèque émis à la banque. (`sans_choix`
    // seul répond déjà pour le sens demandé ; la table par sens rend la
    // lecture explicite.)
    const cleSansChoix = data?.sans_choix_par_sens?.[sens]?.[mode] ?? data?.sans_choix?.[mode];
    const transit = cleSansChoix !== undefined && cleSansChoix !== 'banque' && cleSansChoix !== 'caisse';
    const choisi = compatibles.find((c) => c.id === choix) ?? null;
    const parDefaut = transit ? null : (compatibles.find((c) => c.est_defaut) ?? null);
    const visible = compatibles.length > 1;

    return {
        compatibles,
        visible,
        /** Le transit 5111 est l'option par défaut : la liste la propose en tête. */
        transit,
        /** Ce que la liste montre : le choix, sinon ce que fera le serveur ('' = transit). */
        valeur: choisi?.id ?? parDefaut?.id ?? null,
        /** Le compte marqué « par défaut » dans la liste ; aucun quand c'est le transit. */
        defautId: parDefaut?.id ?? null,
        choisir: setChoix,
        /**
         * Ce qui part au serveur : l'id d'un compte CHOISI (et encore compatible
         * avec le mode), rien sinon — le serveur applique le défaut du mode, y
         * compris le 5111 d'un chèque.
         */
        corps: visible && choisi ? { compte_tresorerie_id: choisi.id } : {},
        /**
         * Chèque reçu d'un client : aucun compte (il transite par 5111 jusqu'à
         * sa remise). Dit seulement s'il y a plusieurs banques — sinon il n'y
         * aurait de toute façon rien eu à choisir.
         */
        chequeRecu: types !== undefined && types.length === 0 && (data?.data ?? []).filter((c) => c.type === 'banque').length > 1,
    };
}

export type EtatCompteReglement = ReturnType<typeof useCompteReglement>;

/**
 * Le champ, à poser dans la rangée du formulaire de règlement. Écran resté en
 * français (facturation) : libellés en dur, comme ses voisins.
 */
export function ChampCompteReglement({
    etat,
    id,
    libelle = 'Compte',
    focusALOuverture = false,
}: {
    etat: EtatCompteReglement;
    id: string;
    libelle?: string;
    /** Dans une Surcouche dont c'est le champ principal : le focus y va à l'ouverture. */
    focusALOuverture?: boolean;
}) {
    if (etat.chequeRecu) {
        return (
            <p className="max-w-56 self-center text-xs text-slate-500">
                Chèque reçu : il attend sa remise en banque (compte 5111), la banque se choisira à la remise.
            </p>
        );
    }

    if (!etat.visible) return null;

    return (
        <div>
            <label htmlFor={id} className="mb-1 block text-xs font-medium text-slate-600">
                {libelle}
            </label>
            <select
                id={id}
                data-autofocus={focusALOuverture || undefined}
                value={etat.valeur ?? ''}
                // '' : l'option du transit, c'est-à-dire aucun choix.
                onChange={(e) => etat.choisir(e.target.value === '' ? null : Number(e.target.value))}
                // Assez large pour « Banque principale (par défaut) » : à 14 rem,
                // la mention du défaut était coupée.
                className="max-w-72 rounded-md border border-slate-300 px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none"
            >
                {etat.transit && <option value="">Chèques en transit (5111) — par défaut</option>}
                {etat.compatibles.map((c) => (
                    <option key={c.id} value={c.id}>
                        {c.libelle}
                        {c.id === etat.defautId ? ' (par défaut)' : ''}
                    </option>
                ))}
            </select>
        </div>
    );
}

/** « Banque principale », ou « Par défaut » quand le règlement n'a rien choisi. */
export function LibelleCompteReglement({ compte }: { compte: CompteTresorerieResume | null | undefined }) {
    return compte ? (
        <span>{compte.libelle}</span>
    ) : (
        <span className="text-slate-400" title="Compte par défaut du mode au moment du règlement">
            Par défaut
        </span>
    );
}
