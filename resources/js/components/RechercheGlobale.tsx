import { useEffect, useId, useState, type KeyboardEvent } from 'react';
import { useQuery } from '@tanstack/react-query';
import { useNavigate } from 'react-router-dom';
import Icone, { type NomIcone } from '@/components/Icones';
import Surcouche from '@/components/Surcouche';
import { api } from '@/lib/api';
import { useAuth } from '@/lib/auth';
import { useT } from '@/lib/langue';
import { filtrerGroupes, ONGLETS_REGLAGES, pagesAccessibles, TOUS_LES_GROUPES, useVisibilite } from '@/lib/navigation';
import { useDebounce } from '@/lib/useDebounce';
import { TYPE_LABELS } from '@/pages/ventes/common';
import type { DocumentVente, Paginated, Produit, Tiers } from '@/types';

/** Résultats demandés au serveur par catégorie : de quoi reconnaître, pas de quoi parcourir. */
const PAR_CATEGORIE = 5;
/** En deçà, une recherche serveur ramènerait la moitié de la base. */
const LONGUEUR_MIN = 2;

interface Option {
    id: string;
    label: string;
    /** Déjà traduit (ou laissé tel quel : un nom de client, un code de pièce). */
    detail: string | null;
    icone: NomIcone;
    vers: string;
}

interface Groupe {
    cle: string;
    titre: string;
    options: Option[];
}

/** Minuscules sans accents : « ecr » trouve « Écritures », « tresor » trouve « Trésorerie ». */
function normaliser(texte: string): string {
    return texte.normalize('NFD').replace(/\p{M}/gu, '').toLocaleLowerCase();
}

/**
 * Une recherche serveur : seulement si le terme est assez long et que le
 * rôle LIT ce domaine (pas de 403 à afficher pour ce qu'on n'a pas le droit de
 * voir). Pas de résultats gardés d'une frappe à l'autre : Entrée ouvrirait
 * sinon un résultat de la recherche précédente.
 */
function useResultats<T>(cle: string, url: string, terme: string, permis: boolean) {
    return useQuery({
        queryKey: ['recherche-globale', cle, terme],
        queryFn: async () => (await api.get<Paginated<T>>(url, { params: { search: terme, per_page: PAR_CATEGORIE } })).data.data,
        enabled: permis && terme.length >= LONGUEUR_MIN,
        staleTime: 30_000,
        retry: false,
    });
}

/**
 * Recherche « aller à… » (Ctrl K, ⌘ K, ou le bouton du menu).
 *
 * Un <dialog> modal (Surcouche, forme `centre`) : le navigateur fournit page
 * inerte, Échap, et focus rendu à ce qui l'a ouverte. Dedans, le motif
 * COMBOBOX à liste de l'ARIA : le focus reste dans le champ — on continue de
 * taper — et l'option active est désignée par `aria-activedescendant` ; ↑ ↓
 * la déplacent (en boucle), Entrée l'ouvre, Échap ferme.
 *
 * D'abord les PAGES du menu que l'utilisateur peut ouvrir (mêmes droits que
 * le menu : lib/navigation), filtrées sur place sans attendre ; puis, dès deux
 * caractères, les tiers, articles et pièces de vente trouvés par le serveur
 * (les `?search=` des listes existantes), chacun sous son titre. Le nombre de
 * résultats est annoncé dans une région polie, retardée : un lecteur d'écran
 * ne doit pas l'entendre à chaque frappe.
 */
export default function RechercheGlobale({ onFermer, retourFocus }: { onFermer: () => void; retourFocus?: () => HTMLElement | null }) {
    const t = useT();
    const navigate = useNavigate();
    const { can } = useAuth();
    const visible = useVisibilite();
    const base = useId();
    const idTitre = `${base}-titre`;
    const idListe = `${base}-liste`;

    const [texte, setTexte] = useState('');
    const [actifId, setActifId] = useState<string | null>(null);
    const terme = useDebounce(texte.trim(), 250);

    const tiers = useResultats<Tiers>('tiers', '/tiers', terme, can('tiers'));
    const produits = useResultats<Produit>('produits', '/produits', terme, can('catalogue'));
    const ventes = useResultats<DocumentVente>('ventes', '/ventes/documents', terme, can('ventes'));

    // Les pages : celles du menu, plus les onglets de Réglages (on cherche
    // « équipe », pas « réglages »).
    const pages = [
        ...pagesAccessibles(filtrerGroupes(TOUS_LES_GROUPES, visible)),
        ...ONGLETS_REGLAGES.filter(visible).map((o) => ({
            to: `/reglages?onglet=${o.cle}`,
            label: o.label,
            icone: 'reglages' as const,
            contexte: 'Réglages',
        })),
    ];
    const mots = normaliser(texte).split(/\s+/).filter(Boolean);
    const pagesTrouvees = pages.filter((p) => {
        // Le français ET la langue affichée : un arabophone tape en arabe, et
        // la clé française reste un repère commun.
        const foin = normaliser([p.label, t(p.label), p.contexte ?? '', p.contexte ? t(p.contexte) : ''].join(' '));

        return mots.every((m) => foin.includes(m));
    });

    // Une recherche serveur ne vaut que pour le terme affiché : tant que la
    // frappe n'est pas posée, ses résultats ne sont pas montrés.
    const termeAJour = terme === texte.trim() && terme.length >= LONGUEUR_MIN;

    const groupes: Groupe[] = [
        {
            cle: 'pages',
            titre: t('Pages'),
            options: pagesTrouvees.map((p) => ({
                id: `${base}-page-${p.to}`,
                label: t(p.label),
                detail: p.contexte ? t(p.contexte) : null,
                icone: p.icone,
                vers: p.to,
            })),
        },
        {
            cle: 'tiers',
            titre: t('Tiers'),
            options: termeAJour
                ? (tiers.data ?? []).map((x) => ({
                      id: `${base}-tiers-${x.id}`,
                      label: x.name,
                      detail: [x.code, x.city].filter(Boolean).join(' · ') || null,
                      icone: 'tiers' as const,
                      vers: `/tiers/${x.id}`,
                  }))
                : [],
        },
        {
            cle: 'produits',
            titre: t('Produits'),
            options: termeAJour
                ? (produits.data ?? []).map((x) => ({
                      id: `${base}-produit-${x.id}`,
                      label: x.name,
                      detail: x.code,
                      icone: 'catalogue' as const,
                      vers: `/catalogue/${x.id}`,
                  }))
                : [],
        },
        {
            cle: 'ventes',
            titre: t('Pièces de vente'),
            options: termeAJour
                ? (ventes.data ?? []).map((x) => ({
                      id: `${base}-vente-${x.id}`,
                      label: x.code,
                      detail: [t(TYPE_LABELS[x.type]), x.tiers?.name].filter(Boolean).join(' · '),
                      icone: 'ventes' as const,
                      vers: `/ventes/${x.id}`,
                  }))
                : [],
        },
    ].filter((g) => g.options.length > 0);

    const options = groupes.flatMap((g) => g.options);
    // L'option active est suivie par son IDENTIFIANT, pas sa position : des
    // résultats serveur qui arrivent dans un autre ordre ne la déplacent pas.
    const actif = options.find((o) => o.id === actifId) ?? options[0] ?? null;

    const enCours =
        terme.length >= LONGUEUR_MIN && (tiers.isFetching || produits.isFetching || ventes.isFetching || terme !== texte.trim());

    // L'annonce : le nombre de résultats, une fois la frappe posée.
    const annonce = useDebounce(
        enCours
            ? ''
            : options.length === 0
              ? t('Aucun résultat')
              : options.length === 1
                ? t('1 résultat')
                : t('{n} résultats', { n: options.length }),
        500,
    );

    // L'option active reste visible quand on la déplace au clavier.
    useEffect(() => {
        if (!actif) return;
        document.getElementById(actif.id)?.scrollIntoView({ block: 'nearest' });
    }, [actif?.id]);

    // Après une navigation, le focus que la fenêtre rend à son ouvreur
    // tomberait souvent dans le vide (un bouton de la page quittée) : il est
    // posé sur le contenu de la nouvelle page, d'où Tab repart.
    const ouvrir = (option: Option) => {
        onFermer();
        navigate(option.vers);
        setTimeout(() => document.getElementById('contenu')?.focus({ preventScroll: true }));
    };

    const auClavier = (e: KeyboardEvent<HTMLInputElement>) => {
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();
            if (options.length === 0) return;
            const position = actif ? options.indexOf(actif) : -1;
            const pas = e.key === 'ArrowDown' ? 1 : -1;
            setActifId(options[(position + pas + options.length) % options.length].id);
        } else if (e.key === 'Enter') {
            // Une saisie en cours de composition (clavier arabe phonétique,
            // IME) se valide par Entrée : ce n'est pas un choix.
            if (e.nativeEvent.isComposing) return;
            e.preventDefault();
            if (actif) ouvrir(actif);
        }
    };

    return (
        <Surcouche forme="centre" largeur="max-w-xl" onFermer={onFermer} etiquettePar={idTitre} retourFocus={retourFocus}>
            <h2 id={idTitre} className="sr-only">
                {t('Rechercher, aller à…')}
            </h2>
            <div className="flex items-center gap-2 rounded-lg border border-slate-300 px-3 focus-within:border-emerald-600 focus-within:ring-2 focus-within:ring-emerald-600/20">
                <Icone nom="recherche" className="size-5 text-slate-400" />
                <input
                    type="text"
                    data-autofocus
                    role="combobox"
                    aria-labelledby={idTitre}
                    aria-autocomplete="list"
                    aria-expanded={options.length > 0}
                    aria-controls={idListe}
                    aria-activedescendant={actif?.id}
                    autoComplete="off"
                    spellCheck={false}
                    enterKeyHint="go"
                    value={texte}
                    onChange={(e) => {
                        setTexte(e.target.value);
                        setActifId(null);
                    }}
                    onKeyDown={auClavier}
                    placeholder={t('Une page, un tiers, un article, une pièce…')}
                    className="min-h-11 min-w-0 flex-1 bg-transparent py-2 text-base outline-none placeholder:text-slate-500"
                />
                {/* Échap et le voile ferment déjà ; au doigt, sans clavier
                    physique, un bouton visible reste le geste attendu. */}
                <button
                    type="button"
                    onClick={onFermer}
                    aria-label={t('Fermer')}
                    className="-me-1.5 grid size-9 shrink-0 place-items-center rounded-md text-slate-500 hover:bg-slate-100 hover:text-slate-800 pointer-coarse:size-11"
                >
                    <Icone nom="fermer" />
                </button>
            </div>

            {/* Hauteur FIXE : la boîte, centrée, ne saute pas à chaque frappe
                selon le nombre de résultats. */}
            <div className="mt-3 h-[min(24rem,calc(100dvh-14rem))] overflow-y-auto overscroll-contain">
                {/* La souris ne prend pas le focus au champ : on peut cliquer
                    une option puis reprendre la frappe. */}
                <div id={idListe} role="listbox" aria-labelledby={idTitre} onMouseDown={(e) => e.preventDefault()}>
                    {groupes.map((g) => (
                        <div key={g.cle} role="group" aria-labelledby={`${base}-groupe-${g.cle}`} className="pb-2">
                            <div
                                id={`${base}-groupe-${g.cle}`}
                                role="presentation"
                                className="px-2 pb-1 pt-2 text-xs font-semibold text-slate-500"
                            >
                                {g.titre}
                            </div>
                            {g.options.map((o) => {
                                const estActif = o.id === actif?.id;

                                return (
                                    <div
                                        key={o.id}
                                        id={o.id}
                                        role="option"
                                        aria-selected={estActif}
                                        onClick={() => ouvrir(o)}
                                        onMouseMove={() => !estActif && setActifId(o.id)}
                                        className={`relative flex min-h-10 cursor-pointer items-center gap-3 rounded-md px-2 py-1.5 text-sm pointer-coarse:min-h-11! ${
                                            estActif
                                                ? 'bg-emerald-50 text-emerald-900 before:absolute before:inset-y-1.5 before:start-0 before:w-0.75 before:rounded-full before:bg-emerald-600 forced-colors:outline-2 forced-colors:outline-[Highlight]'
                                                : 'text-slate-700'
                                        }`}
                                    >
                                        <Icone nom={o.icone} className={`size-4.5 ${estActif ? 'text-emerald-700' : 'text-slate-400'}`} />
                                        <span className="min-w-0 flex-1 truncate">{o.label}</span>
                                        {o.detail && <span className="max-w-[45%] shrink-0 truncate text-xs text-slate-500">{o.detail}</span>}
                                    </div>
                                );
                            })}
                        </div>
                    ))}
                </div>

                {!enCours && options.length === 0 && (
                    <p className="px-2 py-6 text-center text-sm text-slate-500">{t('Aucun résultat')}</p>
                )}
                {/* slate-500 et non 400, ici comme pour le texte indicatif du
                    champ : sur blanc, 400 n'atteint que 2.6:1 (4.5:1 exigés). */}
                {enCours && <p className="px-2 py-2 text-xs text-slate-500">{t('Recherche…')}</p>}
            </div>

            <div className="mt-3 flex flex-wrap items-center justify-between gap-2 border-t border-slate-100 pt-3 text-xs text-slate-500">
                {/* L'aide clavier n'a de sens qu'avec un clavier. */}
                <span className="pointer-coarse:hidden" aria-hidden="true">
                    {t('↑ ↓ pour choisir · Entrée pour ouvrir · Échap pour fermer')}
                </span>
                <span role="status" className="ms-auto">
                    {annonce}
                </span>
            </div>
        </Surcouche>
    );
}
