import ComboboxRecherche, {
    TAILLE_PAGE,
    useTraduction,
    type ElementConnu,
    type StyleOption,
    type TextesCombobox,
} from '@/components/ComboboxRecherche';
import MiniatureProduit from '@/components/MiniatureProduit';
import { api } from '@/lib/api';
import { formatMAD } from '@/lib/format';
import type { Paginated, Produit } from '@/types';

/** Types d'article compris par GET /produits (`type`) — voir ProduitsController::index. */
export type TypeProduit = Produit['type'];

/** Le strict nécessaire pour AFFICHER un article choisi, quand l'appelant le connaît déjà. */
export type ProduitChoisi = ElementConnu;

/**
 * La recherche d'articles. Même contrat d'adresse que celle des tiers (voir
 * optionsRechercheTiers) : paramètres dans un ordre fixe, `search` vide omis,
 * `networkMode: 'always'` pour que l'échec hors ligne se voie.
 *
 * Plusieurs types passent en une liste (`product,service`) : le serveur filtre
 * lui-même, sans quoi vingt résultats pourraient n'être que des kits écartés
 * ensuite, et la liste se viderait alors que des articles correspondent.
 *
 * AUCUNE durée de fraîcheur, comme pour les tiers : chaque ouverture relit.
 * Les prix affichés sont ceux que le choix REPORTE sur la ligne, et ils
 * changent hors de tout formulaire — la validation d'une facture fournisseur
 * met à jour le prix d'achat. Une réponse gardée trente secondes faisait
 * partir l'ancien prix sur la commande suivante. La réponse en mémoire reste
 * affichée pendant la relecture (pas de clignotement), comme l'ancien <select>
 * relu à chaque ouverture du formulaire.
 */
export function optionsRechercheProduits(
    types: TypeProduit[] | undefined,
    terme: string,
    extras: { stock?: boolean; tarif?: boolean; tiersId?: number | null; quantite?: number } = {},
) {
    const filtre = types !== undefined && types.length > 0 ? types.join(',') : undefined;
    const { stock = false, tarif = false, tiersId = null } = extras;
    // Quantité de la ligne : un prix dégressif (« dès 10 ») dépend d'elle. 1 à défaut.
    const quantite = extras.quantite !== undefined && Number.isFinite(extras.quantite) && extras.quantite > 0 ? extras.quantite : 1;

    return {
        queryKey: ['selecteur-produit', filtre ?? 'tous', terme, stock, tarif, tarif ? tiersId : null, tarif ? quantite : null],
        queryFn: async () =>
            (
                await api.get<Paginated<Produit>>('/produits', {
                    // `tri=pertinence` : référence ou code-barres exacts, puis
                    // début du nom, puis le reste. `avec_stock` / `avec_tarif` :
                    // stock disponible et prix au tarif du client, calculés par
                    // le serveur (TarifService) — ceux que le choix posera.
                    params: {
                        search: terme === '' ? undefined : terme,
                        type: filtre,
                        tri: terme === '' ? undefined : 'pertinence',
                        avec_stock: stock ? 1 : undefined,
                        avec_tarif: tarif ? 1 : undefined,
                        tiers_id: tarif && tiersId ? tiersId : undefined,
                        quantite: tarif && quantite !== 1 ? quantite : undefined,
                        per_page: TAILLE_PAGE,
                    },
                })
            ).data,
        networkMode: 'always' as const,
    };
}

/** Relecture d'un article venu d'ailleurs, quand l'appelant n'a pas son libellé. */
function optionsFicheProduit(id: number | null) {
    return {
        queryKey: ['selecteur-produit-fiche', id],
        queryFn: async () => (await api.get<{ data: Produit }>(`/produits/${id}`)).data.data,
    };
}

interface Props {
    /** Identifiant de l'article choisi, `null` s'il n'y en a pas. */
    value: number | null;
    /**
     * L'article complet (prix, TVA, unité…) est fourni quand il vient d'être
     * pris dans la liste : c'est lui qui remplit une ligne de document.
     * `null` quand on efface ou qu'on choisit l'option « aucun ».
     */
    onChange: (id: number | null, produit: Produit | null) => void;
    /** Restreint la recherche à un ou plusieurs types (les stocks ne veulent que des produits). */
    type?: TypeProduit | TypeProduit[];
    /** Libellé déjà connu de l'appelant (ligne de document, composant de kit…) : épargne un aller-retour. */
    produitConnu?: ProduitChoisi | null;
    /**
     * Prix montré à côté de chaque article : celui que le choix va reporter
     * (vente sur un devis, achat sur une commande fournisseur), ou aucun.
     * `tarif` : le prix de vente AU TARIF DU CLIENT (`tiersId`), calculé par
     * le serveur — celui que la ligne recevra, et non le prix catalogue.
     */
    prix?: 'vente' | 'achat' | 'tarif' | false;
    /** Client dont le tarif s'applique (`prix="tarif"`) ; `null` : tarif par défaut. */
    tiersId?: number | null;
    /** Quantité de la ligne (`prix="tarif"`) : le prix affiché est celui de CETTE quantité (tarif dégressif). */
    quantite?: number;
    /** Montrer le stock disponible des articles stockés (tous entrepôts). */
    avecStock?: boolean;
    /** Précision propre à l'écran, affichée sur l'option (« déjà dans l'inventaire »). */
    mention?: (produit: Produit) => string | null;
    /** Option « pas d'article » (valeur `null`) en tête de liste — « Ligne libre » sur un document. */
    aucun?: string;
    id?: string;
    required?: boolean;
    disabled?: boolean;
    placeholder?: string;
    className?: string;
    compact?: boolean;
    /** Voir ComboboxRecherche : espacement aligné sur des champs voisins particuliers. */
    classesHauteur?: string;
    /** `false` sur les écrans restés en français par décision (facturation). */
    traduire?: boolean;
    title?: string;
    'aria-label'?: string;
}

/**
 * Choix d'un article par recherche CÔTÉ SERVEUR.
 *
 * Les écrans chargeaient les 200 ou 500 premiers articles dans un <select>.
 * Media Desk en compte 1 698 : au-delà du rang 200, un article n'était pas
 * choisissable sur un devis, une facture ou une commande fournisseur — sans
 * rien qui le signale, la liste avait l'air complète.
 *
 * On interroge donc GET /produits à la frappe : nom, référence ou code-barres
 * (le serveur cherche dans les trois, sans égard à la casse). Le comportement
 * du champ vit dans ComboboxRecherche, partagé avec SelecteurTiers.
 */
export default function SelecteurProduit({
    type,
    produitConnu = null,
    prix = 'vente',
    tiersId = null,
    quantite,
    avecStock = false,
    mention,
    aucun,
    traduire = true,
    ...reste
}: Props) {
    const t = useTraduction(traduire);
    const types = type === undefined ? undefined : Array.isArray(type) ? type : [type];

    const textes: TextesCombobox = {
        placeholder: t('Rechercher un article (nom, référence, code-barres)…'),
        requis: t('Choisissez un article dans la liste.'),
        introuvable: (id) => t('Article introuvable (n° {id})', { id }),
        numero: (id) => t('Article n° {id}', { id }),
        aucunResultat: (terme) => t('Aucun article ne correspond à « {terme} ».', { terme }),
        aucunAProposer: t('Aucun article à proposer.'),
        tropDeResultats: (total) =>
            t('{total} articles trouvés : précisez la recherche pour voir les autres.', { total }),
        nomListe: t('Articles proposés'),
        annonce: (n) => t('{n} articles proposés.', { n }),
    };

    const rendreOption = (option: Produit, s: StyleOption) => {
        const montant =
            prix === 'vente'
                ? option.sell_price
                : prix === 'achat'
                  ? option.buy_price
                  : prix === 'tarif'
                    ? (option.prix_tarif ?? option.sell_price)
                    : null;
        const precision = mention?.(option) ?? null;
        const stock = avecStock && option.stock_disponible != null ? parseFloat(option.stock_disponible) : null;

        return (
            <>
                {/* L'image aide à reconnaître l'article d'un coup d'œil ; le nom
                    est écrit à côté, elle reste décorative pour un lecteur d'écran. */}
                <MiniatureProduit url={option.image_mini_url} nom={option.name} taille={32} decorative />
                {/* Deux lignes : le nom se lit en entier (ou presque) même dans
                    une colonne de document étroite ; dessous, la référence et
                    les précisions (« déjà dans l'inventaire », « Inactif »).
                    Posées sur la ligne du nom, elles ne lui laissaient que
                    quatre ou cinq lettres sur un téléphone — précisément sur
                    l'article qu'il fallait reconnaître. Elles passent à la
                    ligne plutôt que de rogner la référence. */}
                {/* Le nom EN ENTIER (il passe à la ligne) : deux « Toner 217A
                    Adaptable » repris de Zoho se distinguent alors par leur
                    référence, leur stock et leur prix, écrits dessous. */}
                <span className="min-w-0 flex-1">
                    <span dir="auto" className="block break-words font-medium">
                        {option.name}
                    </span>
                    <span className={`flex min-w-0 flex-wrap gap-x-2 text-xs ${s.secondaire}`}>
                        <span className="max-w-full break-all font-mono">{option.code}</span>
                        {stock !== null && (
                            <span className={stock <= 0 ? 'text-amber-700' : undefined}>
                                {t('Stock : {n}', { n: stock.toLocaleString('fr-FR', { maximumFractionDigits: 3 }) })}
                            </span>
                        )}
                        {precision !== null && <span>{precision}</span>}
                        {!option.is_active && <span>{t('Inactif')}</span>}
                    </span>
                </span>
                {/* HT : c'est le prix que reçoit la ligne (colonne « P.U. HT »). */}
                {montant != null && (
                    <span className="shrink-0 text-end text-xs tabular-nums">
                        <span className="block whitespace-nowrap">{t('{montant} HT', { montant: formatMAD(montant) })}</span>
                        {prix === 'tarif' && option.prix_tarif_origine === 'client' && (
                            <span className={`block ${s.secondaire}`}>{t('Prix négocié')}</span>
                        )}
                        {prix === 'tarif' && option.prix_tarif_origine === 'categorie' && (
                            <span className={`block ${s.secondaire}`}>{t('Tarif client')}</span>
                        )}
                    </span>
                )}
            </>
        );
    };

    return (
        <ComboboxRecherche<Produit>
            {...reste}
            aucun={aucun}
            recherche={(terme) =>
                optionsRechercheProduits(types, terme, { stock: avecStock, tarif: prix === 'tarif', tiersId, quantite })
            }
            fiche={optionsFicheProduit}
            rendreOption={rendreOption}
            textes={textes}
            connu={produitConnu}
            traduire={traduire}
            // Ce champ remplace des <select>, dans des formulaires de document
            // où il se répète à chaque ligne : Entrée n'y soumet jamais rien.
            entreeOuvre
            // L'option « aucun » (« Ligne libre ») efface déjà au clavier : le
            // ✕ n'ajoute pas un arrêt de tabulation par ligne entre l'article
            // et la désignation. Sans elle, il reste le seul moyen d'effacer.
            effacerTabulable={aucun === undefined}
        />
    );
}
