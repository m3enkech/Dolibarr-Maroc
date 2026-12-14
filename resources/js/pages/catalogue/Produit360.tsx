import { useQuery } from '@tanstack/react-query';
import { isAxiosError } from 'axios';
import { Link, useNavigate, useParams } from 'react-router-dom';
import GraphiqueSeries, { COULEURS, type PointGraphique } from '@/components/GraphiqueSeries';
import MiniatureProduit from '@/components/MiniatureProduit';
import { Carte, Chargement, Erreur, horodatage, Indicateur, pourcentage, quantite, Vide } from '@/components/Vue360';
import { api } from '@/lib/api';
import { useAuth } from '@/lib/auth';
import { formatDate, formatTva, origineMouvement } from '@/lib/format';
import { useFormats } from '@/lib/formats-langue';
import { useT } from '@/lib/langue';
import type { PreRemplissageAchat } from '@/types';

/* Réponse de GET /produits/{id}/vue-360 — un bloc absent est un bloc que le rôle ne voit pas. */

type Marge = { ht: string; cout: string | null; marge: string | null; taux: number | null; calculable: boolean; lignes_sans_cout: number };
type Origine = 'factures' | 'receptions' | 'saisi' | 'composants' | null;

type Vue = {
    produit: {
        id: number;
        code: string;
        name: string;
        description: string | null;
        type: 'product' | 'service' | 'kit';
        unit: string | null;
        barcode: string | null;
        is_active: boolean;
        categorie: { id: number; name: string } | null;
        stock_min: string | null;
        stock_reappro: string | null;
        image_url: string | null;
        image_mini_url: string | null;
        composants: { produit_id: number; code: string | null; name: string | null; unit: string | null; quantite: string }[];
    };
    prix: {
        vente_ht: string;
        vente_ttc: string;
        tva_rate: string;
        // Les trois suivants : seulement avec le droit achats (coûts d'achat).
        achat_saisi?: string | null;
        cout_moyen_pondere?: string | null;
        origine_cout?: Origine;
        tarifs: { id: number; categorie: string | null; client: string | null; tiers_id: number | null; quantite_min: string; prix: string }[];
    };
    indicateurs: {
        stock?: { physique: string; reserve: string; disponible: string; en_commande: string };
        valeur_stock?: { montant: string | null; cout_unitaire: string | null; origine: Origine };
        couverture?: { jours: number | null; conso_jour: string; seuil: string | null; sous_seuil: boolean };
        ventes_90j?: { quantite: string; ca_ht: string };
        marge_12m?: Marge;
    };
    stock_par_depot?: {
        depots: { entrepot_id: number; code: string; name: string; is_default: boolean; physique: string; reserve: string; disponible: string; en_commande: string }[];
        en_commande_sans_depot: string;
    };
    mouvements?: {
        id: number;
        date: string;
        type: string;
        quantite: string;
        quantite_apres: string | null;
        entrepot: { id: number; name: string } | null;
        piece: { id: number; type: string; code: string } | null;
        reference: string | null;
        note: string | null;
        utilisateur: { id: number; name: string | null } | null;
    }[];
    reappro?: {
        suggestion: string | null;
        origine: 'ventes' | 'ventes_court' | 'seuil' | 'sans_historique';
        conso_jour: string;
        couverture_restante: number | null;
        jours_rupture: number | null;
        // Fournisseur et dernier prix : seulement avec le droit achats.
        fournisseur_id?: number | null;
        fournisseur_nom?: string | null;
        dernier_prix_achat?: string | null;
        hypotheses: { fenetre_jours: number; couverture_jours: number; delai_appro_jours: number; securite_jours: number };
    };
    serie_12m: { mois: string; qte_vendue?: string; qte_achetee?: string }[];
    top_clients?: { tiers_id: number; code: string | null; name: string | null; quantite: string; ca_ht: string; dernier_achat: string | null }[];
    fournisseurs?: {
        tiers_id: number;
        code: string | null;
        name: string | null;
        dernier_prix: string | null;
        derniere_date: string;
        quantite_facturee: string;
        nb_factures: number;
    }[];
};

type Reponse = { data: Vue; capacites: { stock: boolean; ventes: boolean; achats: boolean; suivi_stock: boolean } };

/**
 * La fiche « 360 » d'un article, EN LECTURE : ce qu'il vaut, où il est, comment
 * il se vend, quand le recommander et chez qui. L'édition reste le formulaire
 * (/catalogue/:id/modifier), atteint par « Modifier ».
 */
export default function Produit360() {
    const t = useT();
    const { id } = useParams<{ id: string }>();
    const navigate = useNavigate();
    const { can } = useAuth();
    const { montant, moisCourt, moisLong } = useFormats();

    const requete = useQuery({
        queryKey: ['produit-360', id],
        queryFn: async () => (await api.get<Reponse>(`/produits/${id}/vue-360`)).data,
        retry: (n, err) => !(isAxiosError(err) && [403, 404].includes(err.response?.status ?? 0)) && n < 2,
    });

    const retour = (
        <Link to="/catalogue" className="text-sm text-emerald-700 hover:underline">
            <span aria-hidden className="inline-block rtl:rotate-180">
                ←
            </span>{' '}
            {t('Catalogue')}
        </Link>
    );

    if (requete.isError && !requete.data) {
        const statut = isAxiosError(requete.error) ? requete.error.response?.status : undefined;
        return (
            <div className="space-y-4">
                {retour}
                {statut === 404 ? (
                    <p role="alert" className="rounded-xl bg-white p-5 text-sm text-slate-600 shadow-sm">
                        {t('Cet article n’existe pas, ou plus.')}
                    </p>
                ) : (
                    <Erreur message={t('La fiche de l’article n’a pas pu être chargée.')} libelleReessayer={t('Réessayer')} onReessayer={() => requete.refetch()} />
                )}
            </div>
        );
    }

    if (!requete.data) {
        return (
            <div className="space-y-4">
                {retour}
                <Chargement libelle={t('Chargement…')} blocs={5} />
            </div>
        );
    }

    const { data: v, capacites } = requete.data;
    const p = v.produit;
    const k = v.indicateurs;
    const stockable = p.type === 'product';

    const TYPES = {
        product: { libelle: t('Stocké'), classe: 'bg-emerald-100 text-emerald-800' },
        service: { libelle: t('Service'), classe: 'bg-sky-100 text-sky-800' },
        kit: { libelle: t('Kit'), classe: 'bg-violet-100 text-violet-800' },
    } as const;
    const ORIGINES_COUT: Record<string, string> = {
        factures: t('moyenne pondérée des factures d’achat'),
        receptions: t('moyenne pondérée des réceptions'),
        saisi: t('prix d’achat saisi'),
        composants: t('somme des composants'),
    };

    const preparerCommande = () => {
        const r = v.reappro;
        const suggestion = r?.suggestion !== null && r?.suggestion !== undefined ? parseFloat(r.suggestion) : 0;
        const etat: PreRemplissageAchat = {
            fournisseur_id: r?.fournisseur_id ?? null,
            entrepot_id: null,
            lignes: [
                {
                    produit_id: p.id,
                    designation: p.name,
                    code: p.code,
                    quantite: suggestion > 0 ? suggestion : 1,
                    prix_unitaire: r?.dernier_prix_achat ?? v.prix.achat_saisi ?? null,
                },
            ],
        };
        navigate('/achats/nouveau?type=commande', { state: etat });
    };

    const points: PointGraphique[] = v.serie_12m.map((m) => ({
        cle: m.mois,
        court: moisCourt(m.mois),
        long: moisLong(m.mois),
        valeurs: {
            ...(m.qte_vendue !== undefined ? { vendu: parseFloat(m.qte_vendue) } : {}),
            ...(m.qte_achetee !== undefined ? { achete: parseFloat(m.qte_achetee) } : {}),
        },
    }));
    const seriesGraphique = [
        ...(capacites.ventes ? [{ cle: 'vendu', libelle: t('Quantité vendue'), genre: 'barre' as const, couleur: COULEURS.principale }] : []),
        ...(capacites.achats ? [{ cle: 'achete', libelle: t('Quantité achetée'), genre: 'barre' as const, couleur: COULEURS.secondaire }] : []),
    ];

    const BOUTON = 'rounded-md border border-slate-300 bg-white px-3 py-2 text-sm text-slate-700 transition hover:bg-slate-50';
    const unite = p.unit ? ` ${p.unit}` : '';

    return (
        <div className="space-y-4">
            {retour}

            {/* ------------------------------ en-tête ------------------------------ */}
            <header className="rounded-xl bg-white p-4 shadow-sm sm:p-5">
                <div className="flex flex-wrap items-start gap-4">
                    <MiniatureProduit url={p.image_url ?? p.image_mini_url} nom={p.name} taille={88} paresseuse={false} />
                    <div className="min-w-0 flex-1">
                        <h1 className="break-words text-xl font-semibold text-slate-900">
                            <bdi>{p.name}</bdi>
                        </h1>
                        <div className="mt-1 flex flex-wrap items-center gap-2 text-sm">
                            <span className={`rounded px-2 py-0.5 text-xs font-medium ${TYPES[p.type].classe}`}>{TYPES[p.type].libelle}</span>
                            {!p.is_active && <span className="rounded bg-slate-200 px-2 py-0.5 text-xs text-slate-700">{t('Inactif')}</span>}
                        </div>
                        <dl className="mt-2 flex flex-wrap gap-x-5 gap-y-1 text-sm text-slate-600">
                            <div className="flex gap-1">
                                <dt className="text-slate-500">{t('Code')} :</dt>
                                <dd className="font-mono">{p.code}</dd>
                            </div>
                            <div className="flex gap-1">
                                <dt className="text-slate-500">{t('Catégorie')} :</dt>
                                <dd>{p.categorie?.name ?? '—'}</dd>
                            </div>
                            <div className="flex gap-1">
                                <dt className="text-slate-500">{t('Code-barres')} :</dt>
                                <dd className="font-mono">{p.barcode ?? '—'}</dd>
                            </div>
                            {p.unit && (
                                <div className="flex gap-1">
                                    <dt className="text-slate-500">{t('Unité')} :</dt>
                                    <dd>{p.unit}</dd>
                                </div>
                            )}
                        </dl>
                    </div>
                    <div className="flex w-full flex-wrap gap-2 sm:w-auto">
                        {can('catalogue', 'write') && (
                            <Link to={`/catalogue/${p.id}/modifier`} className={BOUTON}>
                                {t('Modifier')}
                            </Link>
                        )}
                        {stockable && can('stock', 'write') && (
                            <Link to={`/stock?ajuster=${p.id}`} className={BOUTON}>
                                {t('Ajuster le stock')}
                            </Link>
                        )}
                        {stockable && can('achats', 'write') && (
                            <button
                                type="button"
                                onClick={preparerCommande}
                                className="rounded-md bg-emerald-600 px-3 py-2 text-sm font-medium text-white transition hover:bg-emerald-700"
                            >
                                {t('Commander au fournisseur')}
                            </button>
                        )}
                    </div>
                </div>
                {p.description && <p className="mt-3 whitespace-pre-line text-sm text-slate-600">{p.description}</p>}
            </header>

            {/* ---------------------------- indicateurs ---------------------------- */}
            {(k.stock || k.ventes_90j || k.marge_12m) && (
                <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-5">
                    {k.stock && (
                        <Indicateur
                            libelle={t('Stock disponible')}
                            valeur={`${quantite(k.stock.disponible)}${unite}`}
                            ton={parseFloat(k.stock.disponible) <= 0 ? 'alerte' : 'neutre'}
                            detail={t('physique {p} · dont réservé {r}', { p: quantite(k.stock.physique), r: quantite(k.stock.reserve) })}
                        />
                    )}
                    {k.valeur_stock && (
                        <Indicateur
                            libelle={t('Valeur du stock')}
                            valeur={k.valeur_stock.montant === null ? t('non calculable') : montant(k.valeur_stock.montant)}
                            detail={
                                k.valeur_stock.cout_unitaire === null
                                    ? t('aucun coût d’achat connu')
                                    : t('au coût moyen de {c}', { c: montant(k.valeur_stock.cout_unitaire) })
                            }
                        />
                    )}
                    {k.ventes_90j && (
                        <Indicateur
                            libelle={t('Ventes 90 jours')}
                            valeur={`${quantite(k.ventes_90j.quantite)}${unite}`}
                            detail={t('{m} HT', { m: montant(k.ventes_90j.ca_ht) })}
                        />
                    )}
                    {k.marge_12m && (
                        <Indicateur
                            libelle={t('Marge brute (12 mois)')}
                            valeur={k.marge_12m.calculable && k.marge_12m.taux !== null ? pourcentage(k.marge_12m.taux) : t('non calculable')}
                            ton={k.marge_12m.taux !== null && k.marge_12m.taux < 0 ? 'alerte' : 'neutre'}
                            detail={
                                k.marge_12m.marge !== null
                                    ? t('{m} sur {ht} HT', { m: montant(k.marge_12m.marge), ht: montant(k.marge_12m.ht) })
                                    : t('coût d’achat inconnu')
                            }
                        />
                    )}
                    {k.couverture && (
                        <Indicateur
                            libelle={t('Couverture')}
                            valeur={k.couverture.jours === null ? t('non calculable') : t('{n} jours', { n: k.couverture.jours })}
                            ton={k.couverture.sous_seuil ? 'alerte' : 'neutre'}
                            detail={
                                k.couverture.seuil === null
                                    ? t('aucun seuil saisi')
                                    : k.couverture.sous_seuil
                                      ? t('sous le seuil de {s}', { s: quantite(k.couverture.seuil) })
                                      : t('seuil {s}', { s: quantite(k.couverture.seuil) })
                            }
                        />
                    )}
                </div>
            )}

            <div className="grid gap-4 lg:grid-cols-[minmax(0,1fr)_22rem]">
                {/* ------------------------------ principale ------------------------------ */}
                <div className="min-w-0 space-y-4">
                    {v.stock_par_depot && (
                        <Carte titre={t('Stock par dépôt')} sansMarge>
                            {v.stock_par_depot.depots.length === 0 ? (
                                <Vide>{t('Aucun dépôt.')}</Vide>
                            ) : (
                                <TableauDepots depots={v.stock_par_depot.depots} sansDepot={v.stock_par_depot.en_commande_sans_depot} />
                            )}
                        </Carte>
                    )}

                    {p.type === 'kit' && p.composants.length > 0 && (
                        <Carte titre={t('Composants du kit')}>
                            <ul className="divide-y divide-slate-100 text-sm">
                                {p.composants.map((c) => (
                                    <li key={c.produit_id} className="flex justify-between gap-3 py-2">
                                        <Link to={`/catalogue/${c.produit_id}`} className="min-w-0 text-slate-800 hover:text-emerald-700 hover:underline">
                                            <bdi>{c.name}</bdi> <span className="font-mono text-xs text-slate-500">{c.code}</span>
                                        </Link>
                                        <span className="shrink-0 tabular-nums">
                                            × {quantite(c.quantite)}
                                            {c.unit ? ` ${c.unit}` : ''}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        </Carte>
                    )}

                    {seriesGraphique.length > 0 && (
                        <Carte titre={t('Quantités vendues et achetées — 12 mois')}>
                            <GraphiqueSeries
                                titre={t('Quantités vendues et achetées — 12 mois')}
                                description={t('Quantité facturée aux clients (avoirs déduits) et quantité achetée, par mois.')}
                                libelleAbscisse={t('Mois')}
                                format={(n) => `${quantite(n)}${unite}`}
                                points={points}
                                series={seriesGraphique}
                            />
                        </Carte>
                    )}

                    {v.mouvements && (
                        <Carte titre={t('Derniers mouvements')} sansMarge>
                            {v.mouvements.length === 0 ? (
                                <Vide>{t('Aucun mouvement de stock.')}</Vide>
                            ) : (
                                <ul className="divide-y divide-slate-100">
                                    {v.mouvements.map((m) => {
                                        const q = parseFloat(m.quantite);
                                        return (
                                            <li key={m.id} className="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5 px-4 py-2.5 text-sm sm:px-5">
                                                <div className="min-w-0 flex-1">
                                                    <span className="text-slate-500 tabular-nums">{horodatage(m.date)}</span>
                                                    <span className="ms-2 rounded bg-slate-100 px-1.5 py-0.5 text-xs text-slate-700">{t(LIBELLES_MOUVEMENT[m.type] ?? m.type)}</span>
                                                    <div className="mt-0.5 text-xs text-slate-500">
                                                        {m.piece ? (
                                                            <Link to={`/ventes/${m.piece.id}`} className="font-mono text-emerald-700 hover:underline">
                                                                {m.piece.code}
                                                            </Link>
                                                        ) : (
                                                            origineMouvement(m.reference, m.note, t).join(' · ')
                                                        )}
                                                        {m.entrepot && ` · ${m.entrepot.name}`}
                                                        {m.utilisateur?.name && ` · ${m.utilisateur.name}`}
                                                    </div>
                                                </div>
                                                <span className={`shrink-0 font-medium tabular-nums ${q < 0 ? 'text-amber-700' : 'text-emerald-700'}`}>
                                                    {q > 0 ? '+' : ''}
                                                    {quantite(m.quantite)}
                                                    {m.quantite_apres !== null && (
                                                        <span className="ms-1 text-xs font-normal text-slate-500">→ {quantite(m.quantite_apres)}</span>
                                                    )}
                                                </span>
                                            </li>
                                        );
                                    })}
                                </ul>
                            )}
                        </Carte>
                    )}
                </div>

                {/* ------------------------------- latérale ------------------------------- */}
                <div className="min-w-0 space-y-4">
                    <Carte titre={t('Prix')}>
                        <dl className="grid grid-cols-[1fr_auto] gap-x-3 gap-y-1.5 text-sm">
                            <dt className="text-slate-500">{t('Vente HT')}</dt>
                            <dd className="text-end font-medium tabular-nums">{montant(v.prix.vente_ht)}</dd>
                            <dt className="text-slate-500">{t('Vente TTC')}</dt>
                            <dd className="text-end tabular-nums">{montant(v.prix.vente_ttc)}</dd>
                            <dt className="text-slate-500">{t('TVA')}</dt>
                            <dd className="text-end tabular-nums">{formatTva(v.prix.tva_rate)}</dd>
                            {/* Coûts d'achat : rendus par le serveur au seul droit achats. */}
                            {v.prix.cout_moyen_pondere !== undefined && (
                                <>
                                    <dt className="text-slate-500">{t('Coût moyen pondéré')}</dt>
                                    <dd className="text-end tabular-nums">{v.prix.cout_moyen_pondere === null ? t('non calculable') : montant(v.prix.cout_moyen_pondere)}</dd>
                                    {v.prix.origine_cout && <dd className="col-span-2 -mt-1 text-end text-xs text-slate-500">{ORIGINES_COUT[v.prix.origine_cout]}</dd>}
                                </>
                            )}
                            {v.prix.achat_saisi !== undefined && (
                                <>
                                    <dt className="text-slate-500">{t('Prix d’achat saisi')}</dt>
                                    <dd className="text-end tabular-nums">{montant(v.prix.achat_saisi)}</dd>
                                </>
                            )}
                        </dl>
                        {v.prix.tarifs.length > 0 && (
                            <>
                                <h3 className="mt-4 text-xs font-medium uppercase tracking-wide text-slate-500">{t('Tarifs clients et dégressifs')}</h3>
                                <ul className="mt-1 divide-y divide-slate-100 text-sm">
                                    {v.prix.tarifs.map((tf) => (
                                        <li key={tf.id} className="flex justify-between gap-3 py-1.5">
                                            <span className="min-w-0">
                                                {tf.client ? (
                                                    <Link to={`/tiers/${tf.tiers_id}`} className="text-slate-800 hover:text-emerald-700 hover:underline">
                                                        <bdi>{tf.client}</bdi>
                                                    </Link>
                                                ) : (
                                                    <bdi className="text-slate-800">{tf.categorie ?? t('Tous les clients')}</bdi>
                                                )}
                                                {parseFloat(tf.quantite_min) > 1 && (
                                                    <span className="block text-xs text-slate-500">{t('dès {q}', { q: quantite(tf.quantite_min) })}</span>
                                                )}
                                            </span>
                                            <span className="shrink-0 tabular-nums">{montant(tf.prix)}</span>
                                        </li>
                                    ))}
                                </ul>
                            </>
                        )}
                        {can('catalogue') && (
                            <Link to="/catalogue/tarifs" className="mt-3 inline-block text-xs font-medium text-emerald-700 hover:underline">
                                {t('Gérer les tarifs')}
                            </Link>
                        )}
                    </Carte>

                    {v.reappro && stockable && <CarteReappro r={v.reappro} unite={unite} peutCommander={can('achats', 'write')} onCommander={preparerCommande} />}

                    {v.top_clients && (
                        <Carte titre={t('Meilleurs clients (12 mois)')}>
                            {v.top_clients.length === 0 ? (
                                <Vide>{t('Aucune vente sur 12 mois.')}</Vide>
                            ) : (
                                <ul className="divide-y divide-slate-100 text-sm">
                                    {v.top_clients.map((c) => (
                                        <li key={c.tiers_id} className="flex justify-between gap-3 py-2">
                                            <span className="min-w-0">
                                                <Link to={`/tiers/${c.tiers_id}`} className="text-slate-800 hover:text-emerald-700 hover:underline">
                                                    <bdi>{c.name ?? c.code}</bdi>
                                                </Link>
                                                <span className="block text-xs text-slate-500">
                                                    {quantite(c.quantite)}
                                                    {unite} · {t('dernier achat {date}', { date: formatDate(c.dernier_achat) })}
                                                </span>
                                            </span>
                                            <span className="shrink-0 tabular-nums">{montant(c.ca_ht)}</span>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </Carte>
                    )}

                    {v.fournisseurs && (
                        <Carte titre={t('Fournisseurs')}>
                            {v.fournisseurs.length === 0 ? (
                                <Vide>{t('Jamais acheté.')}</Vide>
                            ) : (
                                <ul className="divide-y divide-slate-100 text-sm">
                                    {v.fournisseurs.map((f) => (
                                        <li key={f.tiers_id} className="flex justify-between gap-3 py-2">
                                            <span className="min-w-0">
                                                <Link to={`/tiers/${f.tiers_id}`} className="text-slate-800 hover:text-emerald-700 hover:underline">
                                                    <bdi>{f.name ?? f.code}</bdi>
                                                </Link>
                                                <span className="block text-xs text-slate-500">
                                                    {t('le {date} · {n} facture(s)', { date: formatDate(f.derniere_date), n: f.nb_factures })}
                                                </span>
                                            </span>
                                            <span className="shrink-0 text-end tabular-nums">
                                                {montant(f.dernier_prix)}
                                                <span className="block text-xs text-slate-500">{t('dernier prix')}</span>
                                            </span>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </Carte>
                    )}
                </div>
            </div>
        </div>
    );
}

/** Les types de mouvement (StockMouvements), traduits au rendu. */
const LIBELLES_MOUVEMENT: Record<string, string> = {
    entree: 'Entrée',
    sortie: 'Sortie',
    ajustement: 'Ajustement',
    vente: 'Vente',
    achat: 'Achat',
    transfert: 'Transfert',
    retour: 'Retour',
};

function TableauDepots({ depots, sansDepot }: { depots: NonNullable<Vue['stock_par_depot']>['depots']; sansDepot: string }) {
    const t = useT();
    const colonnes = [t('Physique'), t('Réservé'), t('Disponible'), t('En commande')];

    return (
        <>
            {/* Téléphone : une carte par dépôt. */}
            <ul className="divide-y divide-slate-100 sm:hidden">
                {depots.map((d) => (
                    <li key={d.entrepot_id} className="px-4 py-3 text-sm">
                        <p className="font-medium text-slate-900">
                            {d.name} {d.is_default && <span className="text-xs font-normal text-slate-500">({t('par défaut')})</span>}
                        </p>
                        <dl className="mt-1 grid grid-cols-2 gap-x-3 gap-y-0.5 text-xs">
                            {[d.physique, d.reserve, d.disponible, d.en_commande].map((q, i) => (
                                <div key={i} className="flex justify-between gap-2">
                                    <dt className="text-slate-500">{colonnes[i]}</dt>
                                    <dd className={`tabular-nums ${i === 2 && parseFloat(q) <= 0 ? 'font-medium text-red-700' : 'text-slate-800'}`}>{quantite(q)}</dd>
                                </div>
                            ))}
                        </dl>
                    </li>
                ))}
            </ul>
            <div className="hidden overflow-x-auto sm:block" role="region" tabIndex={0} aria-label={t('Stock par dépôt')}>
                <table className="w-full text-sm">
                    <thead className="border-y border-slate-200 bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                        <tr>
                            <th scope="col" className="px-4 py-2 text-start sm:px-5">
                                {t('Dépôt')}
                            </th>
                            {colonnes.map((c) => (
                                <th key={c} scope="col" className="px-3 py-2 text-end">
                                    {c}
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100">
                        {depots.map((d) => (
                            <tr key={d.entrepot_id}>
                                <th scope="row" className="px-4 py-2 text-start font-medium text-slate-900 sm:px-5">
                                    {d.name} {d.is_default && <span className="text-xs font-normal text-slate-500">({t('par défaut')})</span>}
                                </th>
                                <td className="px-3 py-2 text-end tabular-nums">{quantite(d.physique)}</td>
                                <td className="px-3 py-2 text-end tabular-nums text-slate-600">{quantite(d.reserve)}</td>
                                <td className={`px-3 py-2 text-end font-medium tabular-nums ${parseFloat(d.disponible) <= 0 ? 'text-red-700' : 'text-slate-900'}`}>
                                    {quantite(d.disponible)}
                                </td>
                                <td className="px-3 py-2 text-end tabular-nums text-slate-600">{quantite(d.en_commande)}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
            {parseFloat(sansDepot) > 0 && (
                <p className="px-4 pb-3 pt-2 text-xs text-slate-500 sm:px-5">{t('{q} en commande sans dépôt précisé.', { q: quantite(sansDepot) })}</p>
            )}
        </>
    );
}

function CarteReappro({
    r,
    unite,
    peutCommander,
    onCommander,
}: {
    r: NonNullable<Vue['reappro']>;
    unite: string;
    peutCommander: boolean;
    onCommander: () => void;
}) {
    const t = useT();
    const { montant } = useFormats();
    const ORIGINES: Record<string, string> = {
        ventes: t('calculé sur les ventes observées'),
        ventes_court: t('calculé sur peu d’historique : à vérifier'),
        seuil: t('d’après le seuil saisi (pas assez de ventes)'),
        sans_historique: t('ni ventes ni seuil : aucun chiffre proposé'),
    };
    const suggestion = r.suggestion !== null ? parseFloat(r.suggestion) : null;

    return (
        <Carte titre={t('Réappro conseillé')}>
            <p className="text-2xl font-semibold tabular-nums text-slate-900">
                {suggestion === null ? t('non calculable') : suggestion > 0 ? `${quantite(suggestion)}${unite}` : t('Rien à commander')}
            </p>
            <p className="mt-1 text-xs text-slate-500">{ORIGINES[r.origine] ?? r.origine}</p>
            <dl className="mt-3 grid grid-cols-[1fr_auto] gap-x-3 gap-y-1 text-sm">
                <dt className="text-slate-500">{t('Consommation par jour')}</dt>
                <dd className="text-end tabular-nums">{quantite(r.conso_jour)}</dd>
                <dt className="text-slate-500">{t('Rupture dans')}</dt>
                <dd className="text-end tabular-nums">{/* Sans consommation, pas de date de rupture : « 0 jour » mentirait. */}
                    {r.jours_rupture === null || parseFloat(r.conso_jour) <= 0 ? '—' : t('{n} jours', { n: r.jours_rupture })}</dd>
                {r.fournisseur_id !== undefined && (
                    <>
                        <dt className="text-slate-500">{t('Fournisseur')}</dt>
                        <dd className="text-end">
                            {r.fournisseur_id ? (
                                <Link to={`/tiers/${r.fournisseur_id}`} className="text-emerald-700 hover:underline">
                                    <bdi>{r.fournisseur_nom}</bdi>
                                </Link>
                            ) : (
                                '—'
                            )}
                        </dd>
                        <dt className="text-slate-500">{t('Dernier prix d’achat')}</dt>
                        <dd className="text-end tabular-nums">{montant(r.dernier_prix_achat ?? null)}</dd>
                    </>
                )}
            </dl>
            <p className="mt-2 text-xs text-slate-400">
                {t('Ventes des {f} derniers jours, {c} jours de couverture, {d} jours de délai, {s} jours de sécurité.', {
                    f: r.hypotheses.fenetre_jours,
                    c: r.hypotheses.couverture_jours,
                    d: r.hypotheses.delai_appro_jours,
                    s: r.hypotheses.securite_jours,
                })}
            </p>
            {peutCommander && suggestion !== null && suggestion > 0 && (
                <button
                    type="button"
                    onClick={onCommander}
                    className="mt-3 w-full rounded-md bg-emerald-600 px-3 py-2 text-sm font-medium text-white transition hover:bg-emerald-700"
                >
                    {t('Préparer la commande')}
                </button>
            )}
        </Carte>
    );
}
