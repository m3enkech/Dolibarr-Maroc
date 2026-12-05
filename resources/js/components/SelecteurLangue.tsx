import { LANGUES, useLangue, useT } from '@/lib/langue';

/**
 * Bascule français / arabe. Deux langues seulement : un menu déroulant serait
 * un clic de trop, deux boutons se lisent d'un coup d'œil.
 *
 * `complet` : « العربية » en toutes lettres plutôt que « ع » — au pied du menu,
 * où la place ne manque pas, le mot se reconnaît mieux que l'initiale.
 *
 * `etiquettePar` : l'id d'un libellé VISIBLE qui nomme déjà le groupe (le
 * « Langue » du pied du menu) — le désigner évite de le dire deux fois. Sans
 * lui, le nom est porté par aria-label, traduit comme le reste : un groupe
 * annoncé « Langue » en français au milieu d'une interface arabe ne se
 * comprend pas.
 */
export default function SelecteurLangue({
    sombre = false,
    complet = false,
    etiquettePar,
}: {
    sombre?: boolean;
    complet?: boolean;
    etiquettePar?: string;
}) {
    const { langue, changer } = useLangue();
    const t = useT();

    const actif = sombre ? 'bg-slate-700 text-white' : 'bg-slate-900 text-white';
    const inactif = sombre
        ? 'text-slate-400 hover:text-white'
        : 'text-slate-500 hover:text-slate-800';

    return (
        <div
            className={`flex items-center gap-0.5 rounded-lg p-0.5 ${sombre ? 'bg-slate-800' : 'bg-slate-100'}`}
            role="group"
            aria-labelledby={etiquettePar}
            aria-label={etiquettePar ? undefined : t('Langue')}
        >
            {LANGUES.map((l) => (
                <button
                    key={l.code}
                    type="button"
                    onClick={() => changer(l.code)}
                    aria-pressed={langue === l.code}
                    // La langue s'écrit toujours dans sa propre graphie : un
                    // arabophone cherche « العربية », pas « Arabe ».
                    lang={l.code}
                    className={`rounded-md px-2 py-1 text-xs font-medium transition pointer-coarse:min-h-11! pointer-coarse:min-w-11 pointer-coarse:px-3 ${
                        langue === l.code ? actif : inactif
                    }`}
                >
                    {l.code === 'fr' ? 'FR' : complet ? l.libelle : 'ع'}
                </button>
            ))}
        </div>
    );
}
