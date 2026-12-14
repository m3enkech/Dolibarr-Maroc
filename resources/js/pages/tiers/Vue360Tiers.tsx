import { Link } from 'react-router-dom';
import GraphiqueSeries, { COULEURS, type PointGraphique } from '@/components/GraphiqueSeries';
import MiniatureProduit from '@/components/MiniatureProduit';
import { Carte, Chargement, Erreur, horodatage, Indicateur, pourcentage, quantite, Vide } from '@/components/Vue360';
import { formatDate } from '@/lib/format';
import { useFormats } from '@/lib/formats-langue';
import { useT } from '@/lib/langue';

/* Réponse de GET /tiers/{id}/vue-360. Un bloc absent : le tiers n'a pas ce rôle, ou le rôle de l'utilisateur ne le voit pas. */

type Marge = {
    ht: string;
    cout: string | null;
    marge: string | null;
    taux: number | null;
    calculable: boolean;
    marge_partielle: string;
    taux_partiel: number | null;
    couverture_pct: number | null;
    lignes_sans_cout: number;
};
type Periode12 = { ht: string; precedent_ht: string; evolution_pct: number | null; du: string; au: string };
type FactureOuverte = { id: number; code: string; date_document: string; date_echeance: string | null; total_ttc: string; reste: string; jours_retard: number | null };
type GroupeFactures = { count: number; montant_ttc: string; reste: string; plus_ancienne: string | null; liste: FactureOuverte[] };
type Piece = { famille: 'vente' | 'achat'; id: number; type: string; code: string } | null;

export type Vue360TiersData = {
    tiers: {
        id: number;
        initiales: string;
        categorie_tarifaire: { id: number; name: string } | null;
        delai_paiement_jours: number | null;
        cree_le: string | null;
        converti_le: string | null;
        premiere_piece: string | null;
    };
    roles: { client: boolean; fournisseur: boolean };
    compte?: { solde_du: string; credit_client: string; plafond: string | null; disponible: string | null };
    client?: {
        indicateurs: {
            ca_12m: Periode12;
            /** Seulement avec le droit achats : le coût découle des pièces d'achat. */
            marge_12m?: Marge;
            en_retard: { montant: string; nb_factures: number; plus_ancienne_jours: number | null };
            delai_paiement: { moyen_jours: number | null; nb_factures: number; conditions_jours: number | null };
            derniere_commande: { id: number; code: string; date_document: string; total_ttc: string } | null;
            pieces_annee: number;
        };
        serie_12m: { mois: string; ca_ht: string; encaisse: string }[];
        pieces_ouvertes: {
            factures_en_retard: GroupeFactures;
            factures_a_encaisser: GroupeFactures;
            commandes_a_livrer: { count: number; reliquat_ht: string; liste: { id: number; code: string; date_document: string; total_ttc: string; reliquat_ht: string }[] };
            devis_envoyes: { count: number; montant_ttc: string; liste: { id: number; code: string; date_document: string; validite: string | null; total_ttc: string }[] };
        };
        top_articles: { produit_id: number; code: string | null; name: string | null; unit: string | null; image_mini_url: string | null; quantite: string; ca_ht: string; dernier_achat: string | null }[];
    };
    fournisseur?: {
        indicateurs: { du_fournisseur: string; factures_a_payer: number; achats_12m: Periode12 };
        serie_12m: { mois: string; achats_ht: string; paye: string }[];
        pieces_ouvertes: {
            factures_a_payer: { id: number; code: string; ref_fournisseur: string | null; date_document: string; date_echeance: string | null; total_ttc: string; reste: string }[];
            commandes_a_recevoir: { count: number; reste_ht: string; liste: { id: number; code: string; date_document: string; total_ttc: string; reste_ht: string }[] };
        };
        top_articles: { produit_id: number; code: string | null; name: string | null; unit: string | null; image_mini_url: string | null; quantite: string; montant_ht: string; prix_moyen: string | null; dernier_achat: string | null }[];
    };
    crm?: { opportunites: { id: number; code: string | null; titre: string; montant_estime: string | null; probabilite: number | null; etape: string; date_cloture_prevue: string | null }[] };
    activite_recente: { type: string; date: string | null; piece: Piece; detail: Record<string, unknown>; utilisateur: { id: number | null; name: string | null } | null }[];
};

export type Vue360TiersReponse = { data: Vue360TiersData; capacites: { ventes: boolean; achats: boolean; crm: boolean; relances: boolean } };

const LIEN = 'text-sm font-medium text-emerald-700 hover:underline';

/**
 * Le cœur chiffré de la fiche tiers (onglet « Vue d'ensemble ») : six
 * indicateurs client, le graphique de douze mois, les pièces ouvertes, les
 * articles achetés ; à côté, les opportunités CRM et l'activité récente.
 * Pour un fournisseur, les mêmes blocs côté achats.
 *
 * Deux colonnes dès 42 rem de FICHE (requêtes de conteneur) : à
 * côté de la liste des tiers, la fiche n'a parfois que 800 px.
 */
export default function Vue360Tiers({
    reponse,
    enErreur,
    onReessayer,
    onRelancer,
    onVoirTransactions,
}: {
    reponse?: Vue360TiersReponse;
    enErreur: boolean;
    onReessayer: () => void;
    /** Présent si l'utilisateur peut relancer : ouvre le panneau WhatsApp. */
    onRelancer?: (facture: { id: number; code: string }) => void;
    onVoirTransactions: () => void;
}) {
    const t = useT();
    const { montant, moisCourt, moisLong } = useFormats();

    if (enErreur && !reponse) {
        return <Erreur message={t('Les chiffres de la fiche n’ont pas pu être chargés.')} libelleReessayer={t('Réessayer')} onReessayer={onReessayer} />;
    }
    if (!reponse) return <Chargement libelle={t('Chargement…')} blocs={6} />;

    const v = reponse.data;
    const c = v.client;
    const f = v.fournisseur;
    const k = c?.indicateurs;

    const evolution = (p: Periode12) =>
        p.evolution_pct === null ? t('N-1 : {m}', { m: montant(p.precedent_ht) }) : `${p.evolution_pct >= 0 ? '▲' : '▼'} ${pourcentage(p.evolution_pct, true)} ${t('vs 12 mois précédents')}`;

    const delai = k?.delai_paiement;
    const delaiLent = delai?.moyen_jours != null && delai.conditions_jours != null && delai.moyen_jours > delai.conditions_jours;

    const depuis = v.tiers.premiere_piece ?? v.tiers.converti_le ?? v.tiers.cree_le;

    return (
        <div className="space-y-4">
            {/* ------------------------------ indicateurs ------------------------------ */}
            {(k || v.compte) && (
                <div className="grid gap-3 @md:grid-cols-2 @3xl:grid-cols-3">
                    {k && (
                        <Indicateur libelle={t('CA 12 mois HT')} valeur={montant(k.ca_12m.ht)} detail={evolution(k.ca_12m)} />
                    )}
                    {k?.marge_12m && <IndicateurMarge marge={k.marge_12m} periode={t('sur 12 mois')} />}
                    {v.compte && (
                        <Indicateur
                            libelle={t('Solde dû')}
                            valeur={montant(v.compte.solde_du)}
                            detail={
                                <>
                                    {v.compte.plafond === null
                                        ? t('sans plafond d’encours')
                                        : t('plafond {p} · disponible {d}', { p: montant(v.compte.plafond), d: montant(v.compte.disponible) })}
                                    {parseFloat(v.compte.credit_client) > 0 && (
                                        <span className="block">{t('{m} en faveur du client', { m: montant(v.compte.credit_client) })}</span>
                                    )}
                                </>
                            }
                            ton={v.compte.disponible !== null && parseFloat(v.compte.disponible) < 0 ? 'attention' : 'neutre'}
                        />
                    )}
                    {k && (
                        <Indicateur
                            libelle={t('En retard')}
                            valeur={montant(k.en_retard.montant)}
                            ton={k.en_retard.nb_factures > 0 ? 'alerte' : 'neutre'}
                            detail={
                                k.en_retard.nb_factures > 0
                                    ? t('{n} facture(s) · la plus ancienne depuis {j} j', { n: k.en_retard.nb_factures, j: k.en_retard.plus_ancienne_jours ?? '—' })
                                    : t('aucune facture en retard')
                            }
                        />
                    )}
                    {k && delai && (
                        <Indicateur
                            libelle={t('Délai moyen de paiement')}
                            valeur={delai.moyen_jours === null ? t('non calculable') : t('{n} jours', { n: delai.moyen_jours })}
                            ton={delaiLent ? 'attention' : 'neutre'}
                            detail={
                                <>
                                    {delai.conditions_jours === null ? t('conditions non renseignées') : t('conditions : {n} jours', { n: delai.conditions_jours })}
                                    {delai.nb_factures > 0 && <span className="block">{t('sur {n} facture(s) soldée(s)', { n: delai.nb_factures })}</span>}
                                </>
                            }
                        />
                    )}
                    {k && (
                        <Indicateur
                            libelle={t('Dernière commande')}
                            valeur={k.derniere_commande ? formatDate(k.derniere_commande.date_document) : '—'}
                            detail={
                                <>
                                    {k.derniere_commande && (
                                        <Link to={`/ventes/${k.derniere_commande.id}`} className="font-mono text-emerald-700 hover:underline">
                                            {k.derniere_commande.code}
                                        </Link>
                                    )}
                                    <span className="block">{t('{n} pièce(s) cette année', { n: k.pieces_annee })}</span>
                                    {depuis && <span className="block">{t('client depuis le {date}', { date: formatDate(depuis) })}</span>}
                                </>
                            }
                        />
                    )}
                </div>
            )}

            {f && (
                <div className="grid gap-3 @md:grid-cols-2 @3xl:grid-cols-3">
                    <Indicateur
                        libelle={t('Dû au fournisseur')}
                        valeur={montant(f.indicateurs.du_fournisseur)}
                        detail={t('{n} facture(s) à payer', { n: f.indicateurs.factures_a_payer })}
                    />
                    <Indicateur libelle={t('Achats 12 mois HT')} valeur={montant(f.indicateurs.achats_12m.ht)} detail={evolution(f.indicateurs.achats_12m)} />
                    <Indicateur
                        libelle={t('Commandes à recevoir')}
                        valeur={String(f.pieces_ouvertes.commandes_a_recevoir.count)}
                        detail={t('reste {m} HT', { m: montant(f.pieces_ouvertes.commandes_a_recevoir.reste_ht) })}
                    />
                </div>
            )}

            <div className="grid gap-4 @2xl:grid-cols-[minmax(0,1fr)_18rem]">
                {/* ------------------------------ principale ------------------------------ */}
                <div className="@container min-w-0 space-y-4">
                    {c && (
                        <Carte titre={t('Chiffre d’affaires et encaissements — 12 mois')}>
                            <GraphiqueSeries
                                titre={t('Chiffre d’affaires et encaissements — 12 mois')}
                                description={t('Chiffre d’affaires HT facturé (barres, avoirs déduits) et montants encaissés (ligne), par mois.')}
                                libelleAbscisse={t('Mois')}
                                format={(n) => montant(n)}
                                points={c.serie_12m.map<PointGraphique>((m) => ({
                                    cle: m.mois,
                                    court: moisCourt(m.mois),
                                    long: moisLong(m.mois),
                                    valeurs: { ca: parseFloat(m.ca_ht), enc: parseFloat(m.encaisse) },
                                }))}
                                series={[
                                    { cle: 'ca', libelle: t('CA HT'), genre: 'barre', couleur: COULEURS.principale },
                                    { cle: 'enc', libelle: t('Encaissé'), genre: 'ligne', couleur: COULEURS.secondaire },
                                ]}
                            />
                        </Carte>
                    )}

                    {c && <PiecesOuvertes p={c.pieces_ouvertes} onRelancer={onRelancer} onVoirTout={onVoirTransactions} />}

                    {c && (
                        <Carte titre={t('Articles les plus achetés (12 mois)')} sansMarge>
                            {c.top_articles.length === 0 ? (
                                <Vide>{t('Aucun article facturé sur 12 mois.')}</Vide>
                            ) : (
                                <ListeArticles
                                    articles={c.top_articles.map((a) => ({
                                        ...a,
                                        montant: a.ca_ht,
                                        detail: a.dernier_achat ? t('dernier achat le {date}', { date: formatDate(a.dernier_achat) }) : null,
                                    }))}
                                    libelleMontant={t('CA HT')}
                                />
                            )}
                        </Carte>
                    )}

                    {f && (
                        <Carte titre={t('Achats et paiements — 12 mois')}>
                            <GraphiqueSeries
                                titre={t('Achats et paiements — 12 mois')}
                                description={t('Achats HT facturés (barres) et montants payés au fournisseur (ligne), par mois.')}
                                libelleAbscisse={t('Mois')}
                                format={(n) => montant(n)}
                                points={f.serie_12m.map<PointGraphique>((m) => ({
                                    cle: m.mois,
                                    court: moisCourt(m.mois),
                                    long: moisLong(m.mois),
                                    valeurs: { achats: parseFloat(m.achats_ht), paye: parseFloat(m.paye) },
                                }))}
                                series={[
                                    { cle: 'achats', libelle: t('Achats HT'), genre: 'barre', couleur: COULEURS.principale },
                                    { cle: 'paye', libelle: t('Payé'), genre: 'ligne', couleur: COULEURS.secondaire },
                                ]}
                            />
                        </Carte>
                    )}

                    {f && (
                        <Carte
                            titre={t('Pièces fournisseur ouvertes')}
                            action={
                                <button type="button" onClick={onVoirTransactions} className={LIEN}>
                                    {t('Toutes les pièces')}
                                </button>
                            }
                        >
                            <h3 className="text-sm font-medium text-slate-800">
                                {t('Factures à payer')} <span className="text-slate-500">({f.indicateurs.factures_a_payer})</span>
                            </h3>
                            {f.pieces_ouvertes.factures_a_payer.length === 0 ? (
                                <Vide>{t('Aucune facture à payer.')}</Vide>
                            ) : (
                                <ul className="mt-1 divide-y divide-slate-100 text-sm">
                                    {f.pieces_ouvertes.factures_a_payer.map((fa) => (
                                        <LignePiece
                                            key={fa.id}
                                            vers={`/achats/${fa.id}`}
                                            code={fa.code}
                                            detail={t('échéance {date}', { date: formatDate(fa.date_echeance ?? fa.date_document) })}
                                            montant={montant(fa.reste)}
                                        />
                                    ))}
                                </ul>
                            )}
                            {f.indicateurs.factures_a_payer > f.pieces_ouvertes.factures_a_payer.length && (
                                <p className="mt-1 text-xs text-slate-500">
                                    {t('Les {n} plus anciennes sur {total}.', {
                                        n: f.pieces_ouvertes.factures_a_payer.length,
                                        total: f.indicateurs.factures_a_payer,
                                    })}{' '}
                                    <button type="button" onClick={onVoirTransactions} className="font-medium text-emerald-700 hover:underline">
                                        {t('Voir toutes les factures')}
                                    </button>
                                </p>
                            )}
                            <h3 className="mt-4 text-sm font-medium text-slate-800">
                                {t('Commandes à recevoir')} <span className="text-slate-500">({f.pieces_ouvertes.commandes_a_recevoir.count})</span>
                            </h3>
                            {f.pieces_ouvertes.commandes_a_recevoir.liste.length === 0 ? (
                                <Vide>{t('Aucune commande en attente.')}</Vide>
                            ) : (
                                <ul className="mt-1 divide-y divide-slate-100 text-sm">
                                    {f.pieces_ouvertes.commandes_a_recevoir.liste.map((co) => (
                                        <LignePiece
                                            key={co.id}
                                            vers={`/achats/${co.id}`}
                                            code={co.code}
                                            detail={t('du {date} · reste {m} HT', { date: formatDate(co.date_document), m: montant(co.reste_ht) })}
                                            montant={montant(co.total_ttc)}
                                        />
                                    ))}
                                </ul>
                            )}
                        </Carte>
                    )}

                    {f && (
                        <Carte titre={t('Articles achetés chez ce fournisseur')} sansMarge>
                            {f.top_articles.length === 0 ? (
                                <Vide>{t('Aucun achat facturé.')}</Vide>
                            ) : (
                                <ListeArticles
                                    articles={f.top_articles.map((a) => ({
                                        ...a,
                                        montant: a.montant_ht,
                                        detail: [
                                            a.prix_moyen !== null ? t('prix moyen {m}', { m: montant(a.prix_moyen) }) : null,
                                            a.dernier_achat ? t('dernier achat le {date}', { date: formatDate(a.dernier_achat) }) : null,
                                        ]
                                            .filter(Boolean)
                                            .join(' · '),
                                    }))}
                                    libelleMontant={t('Montant HT')}
                                />
                            )}
                        </Carte>
                    )}
                </div>

                {/* ------------------------------- latérale ------------------------------- */}
                <div className="min-w-0 space-y-4">
                    {v.crm && (
                        <Carte
                            titre={t('Opportunités ouvertes')}
                            action={
                                <Link to="/crm" className={LIEN}>
                                    {t('CRM')}
                                </Link>
                            }
                        >
                            {v.crm.opportunites.length === 0 ? (
                                <Vide>{t('Aucune opportunité ouverte.')}</Vide>
                            ) : (
                                <ul className="divide-y divide-slate-100 text-sm">
                                    {v.crm.opportunites.map((o) => (
                                        <li key={o.id} className="py-2">
                                            <Link to={`/crm/opportunites/${o.id}`} className="font-medium text-slate-900 hover:text-emerald-700 hover:underline">
                                                <bdi>{o.titre}</bdi>
                                            </Link>
                                            <p className="text-xs text-slate-500">
                                                {t(ETAPES_CRM[o.etape] ?? o.etape)}
                                                {o.probabilite !== null && ` · ${o.probabilite} %`}
                                                {o.date_cloture_prevue && ` · ${formatDate(o.date_cloture_prevue)}`}
                                            </p>
                                            {o.montant_estime !== null && <p className="text-xs tabular-nums text-slate-700">{montant(o.montant_estime)}</p>}
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </Carte>
                    )}
                    <ActiviteRecente evenements={v.activite_recente} />
                </div>
            </div>
        </div>
    );
}

/**
 * La marge brute. Non calculable (une ligne sans coût d'achat), elle n'est
 * pas réduite à un mot : la marge des lignes chiffrées est donnée, nommée
 * « partielle », avec la part du chiffre d'affaires qu'elle couvre.
 */
export function IndicateurMarge({ marge: m, periode }: { marge: Marge; periode: string }) {
    const t = useT();
    const { montant } = useFormats();

    if (m.calculable) {
        return (
            <Indicateur
                libelle={t('Marge brute')}
                valeur={m.taux !== null ? pourcentage(m.taux) : '—'}
                ton={m.taux !== null && m.taux < 0 ? 'alerte' : 'neutre'}
                detail={m.marge !== null ? `${montant(m.marge)} ${periode}` : null}
            />
        );
    }

    return (
        <Indicateur
            libelle={t('Marge brute partielle')}
            valeur={m.taux_partiel !== null ? pourcentage(m.taux_partiel) : t('non calculable')}
            ton="attention"
            detail={
                <>
                    {m.couverture_pct !== null &&
                        t('{m} sur {p} du CA chiffré', { m: montant(m.marge_partielle), p: pourcentage(m.couverture_pct) })}
                    <span className="block">{t('{n} ligne(s) sans coût d’achat', { n: m.lignes_sans_cout })}</span>
                </>
            }
        />
    );
}

/** Les étapes du CRM, traduites au rendu (libellés de l'écran CRM). */
const ETAPES_CRM: Record<string, string> = {
    nouveau: 'Nouveau',
    qualifie: 'Qualifié',
    proposition: 'Proposition',
    negociation: 'Négociation',
};

function LignePiece({ vers, code, detail, montant, alerte = false, action }: { vers: string; code: string; detail: string; montant: string; alerte?: boolean; action?: React.ReactNode }) {
    return (
        <li className="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 py-2">
            <div className="min-w-0">
                <Link to={vers} className="font-mono text-sm font-medium text-emerald-700 hover:underline">
                    {code}
                </Link>
                <p className={`text-xs ${alerte ? 'text-red-700' : 'text-slate-500'}`}>
                    {alerte && <span aria-hidden="true">⚠ </span>}
                    {detail}
                </p>
            </div>
            <div className="flex items-center gap-2">
                <span className="tabular-nums font-medium text-slate-900">{montant}</span>
                {action}
            </div>
        </li>
    );
}

function PiecesOuvertes({
    p,
    onRelancer,
    onVoirTout,
}: {
    p: NonNullable<Vue360TiersData['client']>['pieces_ouvertes'];
    onRelancer?: (f: { id: number; code: string }) => void;
    onVoirTout: () => void;
}) {
    const t = useT();
    const { montant } = useFormats();
    const groupes = [
        {
            cle: 'retard',
            titre: t('Factures en retard'),
            compte: p.factures_en_retard.count,
            total: montant(p.factures_en_retard.reste),
            alerte: true,
            lignes: p.factures_en_retard.liste.map((f) => (
                <LignePiece
                    key={f.id}
                    vers={`/ventes/${f.id}`}
                    code={f.code}
                    alerte
                    detail={t('échue le {date} · {n} j de retard', { date: formatDate(f.date_echeance ?? f.date_document), n: f.jours_retard ?? 0 })}
                    montant={montant(f.reste)}
                    action={
                        onRelancer && (
                            <button
                                type="button"
                                onClick={() => onRelancer({ id: f.id, code: f.code })}
                                className="rounded-md border border-slate-300 px-2 py-1 text-xs text-slate-700 hover:bg-slate-50 pointer-coarse:py-2"
                                aria-label={t('Relancer {code} par WhatsApp', { code: f.code })}
                            >
                                {t('Relancer')}
                            </button>
                        )
                    }
                />
            )),
        },
        {
            cle: 'encaisser',
            titre: t('Factures à encaisser'),
            compte: p.factures_a_encaisser.count,
            total: montant(p.factures_a_encaisser.reste),
            lignes: p.factures_a_encaisser.liste.map((f) => (
                <LignePiece
                    key={f.id}
                    vers={`/ventes/${f.id}`}
                    code={f.code}
                    detail={t('échéance {date}', { date: formatDate(f.date_echeance ?? f.date_document) })}
                    montant={montant(f.reste)}
                />
            )),
        },
        {
            cle: 'livrer',
            titre: t('Commandes à livrer'),
            compte: p.commandes_a_livrer.count,
            total: t('reliquat {m} HT', { m: montant(p.commandes_a_livrer.reliquat_ht) }),
            lignes: p.commandes_a_livrer.liste.map((co) => (
                <LignePiece
                    key={co.id}
                    vers={`/ventes/${co.id}`}
                    code={co.code}
                    detail={t('du {date} · reliquat {m} HT', { date: formatDate(co.date_document), m: montant(co.reliquat_ht) })}
                    montant={montant(co.total_ttc)}
                />
            )),
        },
        {
            cle: 'devis',
            titre: t('Devis envoyés'),
            compte: p.devis_envoyes.count,
            total: montant(p.devis_envoyes.montant_ttc),
            lignes: p.devis_envoyes.liste.map((d) => (
                <LignePiece
                    key={d.id}
                    vers={`/ventes/${d.id}`}
                    code={d.code}
                    detail={d.validite ? t('valable jusqu’au {date}', { date: formatDate(d.validite) }) : t('du {date}', { date: formatDate(d.date_document) })}
                    montant={montant(d.total_ttc)}
                />
            )),
        },
    ];
    const rien = groupes.every((g) => g.compte === 0);

    return (
        <Carte
            titre={t('Pièces ouvertes')}
            action={
                <button type="button" onClick={onVoirTout} className={LIEN}>
                    {t('Toutes les pièces')}
                </button>
            }
        >
            {rien ? (
                <Vide>{t('Aucune pièce en attente : tout est livré, facturé et encaissé.')}</Vide>
            ) : (
                <div className="grid gap-x-6 gap-y-4 @2xl:grid-cols-2">
                    {groupes
                        .filter((g) => g.compte > 0)
                        .map((g) => (
                            <div key={g.cle} className="min-w-0">
                                <h3 className={`flex flex-wrap items-baseline justify-between gap-2 text-sm font-medium ${g.alerte ? 'text-red-800' : 'text-slate-800'}`}>
                                    <span>
                                        {g.titre} <span className="tabular-nums text-slate-500">({g.compte})</span>
                                    </span>
                                    <span className="text-xs font-normal tabular-nums text-slate-500">{g.total}</span>
                                </h3>
                                <ul className="divide-y divide-slate-100 text-sm">{g.lignes}</ul>
                            </div>
                        ))}
                </div>
            )}
        </Carte>
    );
}

function ListeArticles({
    articles,
    libelleMontant,
}: {
    articles: { produit_id: number; code: string | null; name: string | null; unit: string | null; image_mini_url: string | null; quantite: string; montant: string; detail: string | null }[];
    libelleMontant: string;
}) {
    const t = useT();
    const { montant } = useFormats();

    return (
        <ul className="divide-y divide-slate-100">
            {articles.map((a) => (
                <li key={a.produit_id} className="flex items-center gap-3 px-4 py-2.5 sm:px-5">
                    <MiniatureProduit url={a.image_mini_url} nom={a.name ?? ''} taille={36} decorative />
                    <div className="min-w-0 flex-1 text-sm">
                        <Link to={`/catalogue/${a.produit_id}`} className="font-medium text-slate-900 hover:text-emerald-700 hover:underline">
                            <bdi>{a.name}</bdi>
                        </Link>
                        <p className="text-xs text-slate-500">
                            <span className="font-mono">{a.code}</span> · {t('{q} sur 12 mois', { q: `${quantite(a.quantite)}${a.unit ? ` ${a.unit}` : ''}` })}
                            {a.detail && <span className="block">{a.detail}</span>}
                        </p>
                    </div>
                    <div className="shrink-0 text-end text-sm">
                        <span className="sr-only">{libelleMontant} : </span>
                        <span className="tabular-nums font-medium text-slate-900">{montant(a.montant)}</span>
                    </div>
                </li>
            ))}
        </ul>
    );
}

function ActiviteRecente({ evenements }: { evenements: Vue360TiersData['activite_recente'] }) {
    const t = useT();
    const { montant } = useFormats();
    const TYPES_VENTE: Record<string, string> = {
        devis: t('Devis'),
        commande: t('Commande'),
        bon_livraison: t('Bon de livraison'),
        facture: t('Facture'),
        avoir: t('Avoir'),
    };
    const TYPES_ACHAT: Record<string, string> = { commande: t('Commande fournisseur'), reception: t('Réception fournisseur'), facture: t('Facture fournisseur') };

    const piece = (p: Piece) =>
        p ? (
            <Link to={`/${p.famille === 'achat' ? 'achats' : 'ventes'}/${p.id}`} className="font-medium text-emerald-700 hover:underline">
                {(p.famille === 'achat' ? TYPES_ACHAT : TYPES_VENTE)[p.type] ?? p.type} <span className="whitespace-nowrap font-mono">{p.code}</span>
            </Link>
        ) : null;

    const texte = (e: Vue360TiersData['activite_recente'][number]) => {
        const d = e.detail ?? {};
        switch (e.type) {
            case 'note':
                return (
                    <>
                        {t('Note')} : <q className="text-slate-600">{String(d.extrait ?? '')}</q>
                    </>
                );
            case 'piece_creee':
                return <>{t('Création')} · {piece(e.piece)}</>;
            case 'piece_validee':
                return <>{t('Validation')} · {piece(e.piece)}</>;
            case 'remboursement':
                return <>{t('Remboursement de {m} au client', { m: montant(String(d.montant ?? '')) })} · {piece(e.piece)}</>;
            case 'reglement':
                return <>{t('Règlement reçu de {m}', { m: montant(String(d.montant ?? '')) })} · {piece(e.piece)}</>;
            case 'reglement_fournisseur':
                return <>{t('Règlement fournisseur de {m}', { m: montant(String(d.montant ?? '')) })} · {piece(e.piece)}</>;
            case 'envoi_whatsapp':
                return <>{t('Envoi WhatsApp')} · {piece(e.piece)}</>;
            case 'relance':
                return (
                    <>
                        {d.canal === 'whatsapp' ? t('Relance niveau {n} par WhatsApp', { n: String(d.niveau ?? '') }) : t('Relance niveau {n}', { n: String(d.niveau ?? '') })} · {piece(e.piece)}
                    </>
                );
            case 'etape_accepte':
                // Écrite à la transformation d'un devis jamais accepté : on ne
                // prête pas au client une réponse qu'il n'a pas donnée.
                return <>{d.par_conversion ? t('Acceptation déduite de la transformation') : t('Acceptation par le client')} · {piece(e.piece)}</>;
            case 'etape_refuse':
                return <>{t('Refus du client')} · {piece(e.piece)}</>;
            case 'etape_converti':
                return <>{t('Transformation')} · {piece(e.piece)}</>;
            case 'etape_livre':
                return <>{t('Livraison')} · {piece(e.piece)}</>;
            case 'etape_paye':
                return <>{t('Pièce soldée')} · {piece(e.piece)}</>;
            default:
                if (e.type.startsWith('crm_')) {
                    return <>{t('CRM')} : <bdi>{String(d.sujet ?? '')}</bdi></>;
                }
                return e.type;
        }
    };

    return (
        <Carte titre={t('Activité récente')}>
            {evenements.length === 0 ? (
                <Vide>{t('Aucune activité.')}</Vide>
            ) : (
                <ol className="relative space-y-3 border-s border-slate-200 ps-4">
                    {evenements.map((e, i) => (
                        <li key={i} className="relative text-sm">
                            <span aria-hidden="true" className="absolute -start-[1.375rem] top-1 size-3 rounded-full bg-white ring-2 ring-emerald-600" />
                            <p className="break-words text-slate-800">{texte(e)}</p>
                            <p className="text-xs text-slate-500">
                                <time dateTime={e.date ?? undefined} className="tabular-nums">
                                    {horodatage(e.date)}
                                </time>
                                {e.utilisateur?.name && ` · ${e.utilisateur.name}`}
                            </p>
                        </li>
                    ))}
                </ol>
            )}
        </Carte>
    );
}
