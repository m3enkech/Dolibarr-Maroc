/**
 * RIB marocain côté écran : la même règle que le serveur (app/Modules/Tresorerie/Rib.php),
 * pour dire « clé fausse » dès la sortie du champ au lieu d'attendre l'envoi.
 * Le serveur reste juge : il revalide tout, et refuse aussi les doublons, que
 * l'écran ne peut pas voir.
 *
 * 24 chiffres = banque (3) + localité (3) + compte (16) + clé (2), la clé
 * valant 97 − (22 premiers chiffres × 100) mod 97.
 */

/** Retire espaces (y compris insécables), tirets et points : la banque imprime par blocs, on colle tel quel. */
export function normaliserRib(saisie: string): string {
    return saisie.replace(/[\s  .-]+/g, '');
}

/** Message d'erreur en français, ou null si le RIB est bon (ou vide : il est facultatif). */
export function erreurRib(saisie: string): string | null {
    const rib = normaliserRib(saisie);
    if (rib === '') return null;

    if (!/^\d{24}$/.test(rib)) {
        return `Un RIB marocain compte 24 chiffres : banque (3), localité (3), compte (16), clé (2). Vous en avez saisi ${rib.replace(/\D/g, '').length}${/\D/.test(rib) ? ', et des caractères qui ne sont pas des chiffres' : ''}.`;
    }

    // BigInt : 24 chiffres dépassent la précision d'un nombre JavaScript.
    const cle = 97n - (BigInt(`${rib.slice(0, 22)}00`) % 97n);

    return BigInt(rib.slice(22)) === cle ? null : 'La clé de ce RIB ne correspond pas : vérifiez les 24 chiffres.';
}

/** « 011 519 0000012050005349 21 » : la lecture par blocs de la banque. */
export function formaterRib(saisie: string): string {
    const rib = normaliserRib(saisie);

    return /^\d{24}$/.test(rib) ? `${rib.slice(0, 3)} ${rib.slice(3, 6)} ${rib.slice(6, 22)} ${rib.slice(22)}` : saisie;
}
