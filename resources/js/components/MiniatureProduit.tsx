import { useState } from 'react';

/**
 * La miniature d'un produit, partout où il s'affiche en liste (catalogue,
 * caisse, portail acheteur, sélecteur d'article).
 *
 * - L'adresse est un LIEN SIGNÉ relatif rendu par l'API (`image_mini_url`) :
 *   une <img> n'envoie pas le jeton Bearer, la signature en tient lieu.
 * - Les dimensions sont FIXÉES (attributs width/height + carré en CSS) : la
 *   ligne ne saute pas quand l'image arrive (pas de décalage de mise en page),
 *   et l'image, quelle que soit sa forme, tient dans le carré (`object-contain`).
 * - Sans image, ou si le lien a expiré (caisse restée ouverte hors ligne), un
 *   carré neutre prend la place : jamais d'icône d'image cassée.
 * - Le texte alternatif est le nom du produit, sauf quand ce nom est déjà écrit
 *   juste à côté (`decorative`) : un lecteur d'écran le lirait deux fois.
 */
export default function MiniatureProduit({
    url,
    nom,
    taille = 40,
    paresseuse = true,
    decorative = false,
    sombre = false,
    className = '',
}: {
    url: string | null | undefined;
    nom: string;
    /** Côté en pixels CSS (attributs width/height). */
    taille?: number;
    /** `loading="lazy"` : hors du premier écran (listes, grilles). */
    paresseuse?: boolean;
    decorative?: boolean;
    /** Fond sombre (caisse). */
    sombre?: boolean;
    className?: string;
}) {
    const [enEchec, setEnEchec] = useState<string | null>(null);
    const fond = sombre ? 'bg-white/[0.06]' : 'bg-slate-100';
    const style = { inlineSize: `${taille / 16}rem`, blockSize: `${taille / 16}rem` };

    if (!url || enEchec === url) {
        return <span aria-hidden="true" style={style} className={`block shrink-0 rounded-md ${fond} ${className}`} />;
    }

    return (
        <img
            src={url}
            alt={decorative ? '' : nom}
            width={taille}
            height={taille}
            loading={paresseuse ? 'lazy' : undefined}
            decoding="async"
            onError={() => setEnEchec(url)}
            style={style}
            className={`block shrink-0 rounded-md object-contain ${fond} ${className}`}
        />
    );
}
