import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { Link, useSearchParams } from 'react-router-dom';
import GraphiqueSeries, { COULEURS, type PointGraphique } from '@/components/GraphiqueSeries';
import { Carte, Chargement, Erreur, Indicateur, pourcentage, quantite, Vide } from '@/components/Vue360';
import { api } from '@/lib/api';
import { useAuth } from '@/lib/auth';
import { formatDate } from '@/lib/format';
import { useFormats } from '@/lib/formats-langue';
import { useT } from '@/lib/langue';

/* Réponse de GET /dashboard/360 — un bloc absent est un bloc que le rôle ne voit pas. */

type Periode = 'mois' | 'exercice' | '12m';
const PERIODES: Periode[] = ['mois', 'exercice', '12m'];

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

type TiersCourt = { id: number; code?: string; name: string } | null;

type Dashboard360 = {
    periode: { cle: Periode; du: string; au: string; n1: { du: string; au: string } };
    genere_a: string;
    indicateurs: {
        ca_ht?: { valeur: string; n1: string; evolution_pct: number | null };
        marge_brute?: Marge;
        resultat?: { valeur: string; marge_nette_pct: number | null };
        tresorerie?: { banques: string; caisses: string; total: string };
        creances?: { total: string; en_retard: string };
        dettes?: { total: string; moins_30j: string };
    };
    serie_12m?: { mois: string; ca_ht: string; ca_ht_n1: string; encaisse: string; encaisse_n1: string }[];
    previsionnel?: {
        depart: { date: string; solde: string };
        seuil_alerte: number | null;
        alerte: { semaine: number; debut: string; solde_fin: string; seuil: string } | null;
        semaines: { numero: number; debut: string; fin: string; encaissements: string | null; decaissements: string | null; solde_fin: string }[];
    };
    /** Absent de la moitié `blocs=periode` : il ne dépend pas de la période. */
    a_faire?: {
        factures_a_relancer?: {
            count: number;
            reste: string;
            liste?: { id: number; code: string; tiers: TiersCourt; date_echeance: string; jours_retard: number; reste: string }[];
        };
        devis_expirant?: {
            count: number;
            montant_ttc: string;
            liste: { id: number; code: string; tiers: TiersCourt; validite: string | null; total_ttc: string }[];
        };
        commandes_a_livrer?: {
            count: number;
            liste: { id: number; code: string; tiers: TiersCourt; date_document: string; total_ttc: string }[];
        };
        echeances_charges?: {
            count: number;
            en_retard: { nombre: number; montant: string };
            a_venir: { nombre: number; montant: string };
            liste: { charge: { id: number; libelle: string }; date: string; montant_prevu: string; etat: string }[];
        };
    };
    top_clients?: { tiers_id: number; code: string | null; name: string | null; ca_ht: string }[];
    stock_a_surveiller?: {
        ruptures: number;
        sous_seuil: number;
        couverture_faible: number;
        seuil_couverture_jours: number;
        liste: {
            produit_id: number;
            code: string;
            name: string;
            unit: string | null;
            motif: 'rupture' | 'sous_seuil' | 'couverture_faible';
            quantite: string;
            stock_min: string | null;
            en_commande: string;
            couverture_jours: number | null;
            suggestion: string | null;
        }[];
    };
};

type Reponse = { data: Dashboard360; capacites: { ventes: boolean; compta: boolean; relances: boolean; stock: boolean; achats: boolean } };

const num = (v: string | null | undefined) => (v === null || v === undefined ? null : parseFloat(v));

/**
 * Le tableau de bord « 360 » : la période choisie (dans l'URL), cinq
 * indicateurs, les ventes et encaissements de douze mois contre N-1, la
 * trésorerie des 13 prochaines semaines face au seuil d'alerte, ce qu'il y a
 * à faire aujourd'hui, les meilleurs clients et le stock à surveiller.
 *
 * L'écran montre les blocs que le SERVEUR envoie : un caissier ne reçoit ni
 * chiffre d'affaires ni trésorerie, il ne les voit donc pas — rien n'est
 * redécidé ici.
 */
export default function Dashboard() {
    const t = useT();
    const { tenant } = useAuth();
    const { montant, moisCourt, moisLong } = useFormats();
    const [params, setParams] = useSearchParams();
    const brut = params.get('periode');
    const periode: Periode = PERIODES.find((p) => p === brut) ?? 'mois';

    // Deux moitiés : ce qui dépend de la période (CA, marge, résultat,
    // meilleurs clients), et le reste — trésorerie, prévisionnel, à faire,
    // stock à surveiller, série 12 mois — dont la clé n'a PAS de période :
    // changer de période ne relance ni le réappro ni le prévisionnel.
    const partPeriode = useQuery({
        queryKey: ['dashboard-360', 'periode', periode],
        queryFn: async () => (await api.get<Reponse>('/dashboard/360', { params: { periode, blocs: 'periode' } })).data,
        placeholderData: keepPreviousData,
    });
    const partFixe = useQuery({
        queryKey: ['dashboard-360', 'fixes'],
        queryFn: async () => (await api.get<Reponse>('/dashboard/360', { params: { blocs: 'fixes' } })).data,
        staleTime: 60_000,
    });
    const requete = {
        data:
            partPeriode.data && partFixe.data
                ? {
                      capacites: partPeriode.data.capacites,
                      data: {
                          ...partFixe.data.data,
                          ...partPeriode.data.data,
                          indicateurs: { ...partFixe.data.data.indicateurs, ...partPeriode.data.data.indicateurs },
                          a_faire: partFixe.data.data.a_faire,
                      },
                  }
                : undefined,
        isError: partPeriode.isError || partFixe.isError,
        isPlaceholderData: partPeriode.isPlaceholderData,
        refetch: () => {
            if (partPeriode.isError) partPeriode.refetch();
            if (partFixe.isError) partFixe.refetch();
        },
    };

    const LIBELLES: Record<Periode, string> = { mois: t('Ce mois'), exercice: t('Exercice'), '12m': t('12 mois') };

    const choixPeriode = (
        <fieldset className="flex flex-wrap items-center gap-2">
            <legend className="sr-only">{t('Période')}</legend>
            <div className="inline-flex rounded-lg bg-slate-100 p-1">
                {PERIODES.map((p) => (
                    <label
                        key={p}
                        className="cursor-pointer rounded-md px-3 py-1.5 text-sm text-slate-600 transition has-checked:bg-white has-checked:font-medium has-checked:text-slate-900 has-checked:shadow-sm has-focus-visible:outline-2 has-focus-visible:outline-emerald-500 pointer-coarse:py-2.5"
                    >
                        <input
                            type="radio"
                            name="periode-tableau"
                            value={p}
                            checked={periode === p}
                            onChange={() => setParams((prev) => {
                                const suite = new URLSearchParams(prev);
                                if (p === 'mois') suite.delete('periode');
                                else suite.set('periode', p);
                                return suite;
                            }, { replace: true })}
                            className="sr-only"
                        />
                        {LIBELLES[p]}
                    </label>
                ))}
            </div>
        </fieldset>
    );

    const entete = (
        <div className="flex flex-wrap items-end justify-between gap-3">
            <div className="min-w-0">
                <h1 className="text-xl font-semibold text-slate-900">{t('Tableau de bord')}</h1>
                <p className="mt-1 text-sm text-slate-500">
                    {tenant?.name}
                    {requete.data && (
                        <>
                            {' — '}
                            {t('du {du} au {au}', { du: formatDate(requete.data.data.periode.du), au: formatDate(requete.data.data.periode.au) })}
                        </>
                    )}
                </p>
            </div>
            {choixPeriode}
        </div>
    );

    if (requete.isError && !requete.data) {
        return (
            <div className="space-y-4">
                {entete}
                <Erreur message={t('Le tableau de bord n’a pas pu être chargé.')} libelleReessayer={t('Réessayer')} onReessayer={() => requete.refetch()} />
            </div>
        );
    }

    if (!requete.data) {
        return (
            <div className="space-y-4">
                {entete}
                <Chargement libelle={t('Chargement du tableau de bord…')} blocs={5} />
            </div>
        );
    }

    const { data: d, capacites } = requete.data;
    const k = d.indicateurs;
    const enCours = requete.isPlaceholderData;

    const evol = k.ca_ht?.evolution_pct ?? null;
    const resultatLibelle = periode === 'exercice' ? t("Résultat de l'exercice") : periode === 'mois' ? t('Résultat du mois') : t('Résultat sur 12 mois');

    const points: PointGraphique[] = (d.serie_12m ?? []).map((m) => ({
        cle: m.mois,
        court: moisCourt(m.mois),
        long: moisLong(m.mois),
        valeurs: {
            ca: num(m.ca_ht),
            ca_n1: num(m.ca_ht_n1),
            enc: num(m.encaisse),
            enc_n1: num(m.encaisse_n1),
        },
    }));

    const rien = !capacites.ventes && !capacites.compta && !capacites.stock && !capacites.relances;

    return (
        <div className={`space-y-4 transition-opacity ${enCours ? 'opacity-60' : ''}`} aria-busy={enCours}>
            {entete}

            {rien && (
                <p className="rounded-xl bg-white p-5 text-sm text-slate-500 shadow-sm">
                    {t('Votre profil donne accès à la caisse et au catalogue. Rendez-vous dans le menu pour démarrer.')}
                </p>
            )}

            {/* ------------------------- indicateurs ------------------------- */}
            {(k.ca_ht || k.resultat || k.tresorerie || k.creances || k.dettes) && (
                <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-5">
                    {k.ca_ht && (
                        <Indicateur
                            libelle={t("Chiffre d'affaires HT")}
                            valeur={montant(k.ca_ht.valeur)}
                            vers="/ventes?type=facture"
                            detail={
                                <>
                                    <span className={evol === null ? '' : evol >= 0 ? 'text-emerald-700' : 'text-red-700'}>
                                        {evol === null ? t('N-1 : {n1}', { n1: montant(k.ca_ht.n1) }) : `${evol >= 0 ? '▲' : '▼'} ${pourcentage(evol, true)} ${t('vs N-1')}`}
                                    </span>
                                    {k.marge_brute && (
                                        <span className="block">
                                            {k.marge_brute.calculable
                                                ? `${t('Marge brute')} : ${k.marge_brute.taux !== null ? pourcentage(k.marge_brute.taux) : '—'}`
                                                : k.marge_brute.taux_partiel !== null && k.marge_brute.couverture_pct !== null
                                                  ? // Une ligne sans coût ne réduit pas tout à « non calculable ».
                                                    t('Marge brute partielle : {taux} sur {p} du CA', {
                                                        taux: pourcentage(k.marge_brute.taux_partiel),
                                                        p: pourcentage(k.marge_brute.couverture_pct),
                                                    })
                                                  : `${t('Marge brute')} : ${t('non calculable')}`}
                                        </span>
                                    )}
                                </>
                            }
                        />
                    )}
                    {k.resultat && (
                        <Indicateur
                            libelle={resultatLibelle}
                            valeur={montant(k.resultat.valeur)}
                            ton={parseFloat(k.resultat.valeur) < 0 ? 'alerte' : 'bon'}
                            vers="/compta"
                            detail={
                                k.resultat.marge_nette_pct === null
                                    ? t('Marge nette : non calculable')
                                    : t('Marge nette : {taux}', { taux: pourcentage(k.resultat.marge_nette_pct) })
                            }
                        />
                    )}
                    {k.tresorerie && (
                        <Indicateur
                            libelle={t('Trésorerie disponible')}
                            valeur={montant(k.tresorerie.total)}
                            ton={parseFloat(k.tresorerie.total) < 0 ? 'alerte' : 'neutre'}
                            vers="/tresorerie"
                            detail={t('Banques {b} · Caisses {c}', { b: montant(k.tresorerie.banques), c: montant(k.tresorerie.caisses) })}
                        />
                    )}
                    {k.creances && (
                        <Indicateur
                            libelle={t('Créances clients')}
                            valeur={montant(k.creances.total)}
                            ton={parseFloat(k.creances.en_retard) > 0 ? 'attention' : 'neutre'}
                            vers="/relances"
                            detail={
                                parseFloat(k.creances.en_retard) > 0 ? (
                                    <span className="font-medium text-red-700">{t('dont {m} en retard', { m: montant(k.creances.en_retard) })}</span>
                                ) : (
                                    t('aucune en retard')
                                )
                            }
                        />
                    )}
                    {k.dettes && (
                        <Indicateur
                            libelle={t('Dettes fournisseurs')}
                            valeur={montant(k.dettes.total)}
                            vers="/achats?type=facture"
                            detail={t('dont {m} à moins de 30 j', { m: montant(k.dettes.moins_30j) })}
                        />
                    )}
                </div>
            )}

            {/* --------------------- principale + latérale --------------------- */}
            {!rien && (
                <div className="grid gap-4 lg:grid-cols-[minmax(0,1fr)_22rem]">
                    <div className="min-w-0 space-y-4">
                        {d.serie_12m && (
                            <Carte titre={t('Ventes et encaissements — 12 mois, comparés à N-1')}>
                                <GraphiqueSeries
                                    titre={t('Ventes et encaissements — 12 mois, comparés à N-1')}
                                    description={t('Chiffre d’affaires HT facturé (barres) et encaissements (lignes) par mois, pour les douze derniers mois et les mêmes mois un an plus tôt.')}
                                    libelleAbscisse={t('Mois')}
                                    format={(v) => montant(v)}
                                    points={points}
                                    hauteur={230}
                                    series={[
                                        { cle: 'ca', libelle: t('CA HT'), genre: 'barre', couleur: COULEURS.principale },
                                        { cle: 'ca_n1', libelle: t('CA HT N-1'), genre: 'barre', couleur: COULEURS.principaleN1, contour: COULEURS.principale },
                                        { cle: 'enc', libelle: t('Encaissé'), genre: 'ligne', couleur: COULEURS.secondaire },
                                        { cle: 'enc_n1', libelle: t('Encaissé N-1'), genre: 'ligne', couleur: COULEURS.secondaire, pointille: true },
                                    ]}
                                />
                            </Carte>
                        )}

                        {d.previsionnel && <Previsionnel p={d.previsionnel} />}

                        {d.stock_a_surveiller && <StockASurveiller s={d.stock_a_surveiller} />}
                    </div>

                    <div className="min-w-0 space-y-4">
                        {d.a_faire && <AFaire a={d.a_faire} />}
                        {d.top_clients && (
                            <Carte titre={t('Meilleurs clients')}>
                                {d.top_clients.length === 0 ? (
                                    <Vide>{t('Aucune vente sur la période.')}</Vide>
                                ) : (
                                    <ol className="space-y-3">
                                        {d.top_clients.map((c) => {
                                            const max = Math.max(1, ...d.top_clients!.map((x) => parseFloat(x.ca_ht)));
                                            return (
                                                <li key={c.tiers_id}>
                                                    <div className="flex justify-between gap-3 text-sm">
                                                        <Link to={`/tiers/${c.tiers_id}`} className="min-w-0 truncate text-slate-700 hover:text-emerald-700 hover:underline">
                                                            <bdi>{c.name ?? c.code}</bdi>
                                                        </Link>
                                                        <span className="shrink-0 font-medium tabular-nums text-slate-900">{montant(c.ca_ht)}</span>
                                                    </div>
                                                    <div className="mt-1 h-1.5 w-full rounded-full bg-slate-100" aria-hidden>
                                                        <div
                                                            className="h-full rounded-full bg-emerald-600"
                                                            style={{ width: `${Math.max(0, (parseFloat(c.ca_ht) / max) * 100)}%` }}
                                                        />
                                                    </div>
                                                </li>
                                            );
                                        })}
                                    </ol>
                                )}
                            </Carte>
                        )}
                    </div>
                </div>
            )}
        </div>
    );
}

function Previsionnel({ p }: { p: NonNullable<Dashboard360['previsionnel']> }) {
    const t = useT();
    const { montant } = useFormats();
    const seuil = p.seuil_alerte ?? 0;
    const points: PointGraphique[] = p.semaines.map((s) => ({
        cle: String(s.numero),
        court: `S${s.numero}`,
        long: t('Semaine du {du} au {au}', { du: formatDate(s.debut), au: formatDate(s.fin) }),
        valeurs: { enc: num(s.encaissements), dec: num(s.decaissements), solde: num(s.solde_fin) },
    }));

    return (
        <Carte
            titre={t('Trésorerie prévisionnelle — 13 semaines')}
            action={
                <Link to="/tresorerie?vue=previsionnel" className="text-sm font-medium text-emerald-700 hover:underline">
                    {t('Détail')}
                </Link>
            }
        >
            <p className="mb-2 text-sm text-slate-600">
                {t('Solde de départ au {date} : {solde}', { date: formatDate(p.depart.date), solde: montant(p.depart.solde) })}
            </p>
            {p.alerte && (
                <p role="note" className="mb-3 rounded-md border-s-4 border-red-600 bg-red-50 px-3 py-2 text-sm text-red-800">
                    <span aria-hidden="true">⚠ </span>
                    {t('Le solde passe sous le seuil la semaine du {date} : {solde} (seuil {seuil}).', {
                        date: formatDate(p.alerte.debut),
                        solde: montant(p.alerte.solde_fin),
                        seuil: montant(p.alerte.seuil),
                    })}
                </p>
            )}
            <GraphiqueSeries
                titre={t('Trésorerie prévisionnelle — 13 semaines')}
                description={t('Encaissements et décaissements prévus par semaine (barres) et solde de fin de semaine (ligne), avec le seuil d’alerte.')}
                libelleAbscisse={t('Semaine')}
                format={(v) => montant(v)}
                points={points}
                hauteur={220}
                repere={{ valeur: seuil, libelle: t('Seuil d’alerte {seuil}', { seuil: montant(seuil) }) }}
                series={[
                    { cle: 'enc', libelle: t('Encaissements'), genre: 'barre', couleur: COULEURS.principale },
                    { cle: 'dec', libelle: t('Décaissements'), genre: 'barre', couleur: COULEURS.tertiaire },
                    { cle: 'solde', libelle: t('Solde fin de semaine'), genre: 'ligne', couleur: COULEURS.secondaire },
                ]}
            />
        </Carte>
    );
}

const LIEN_LISTE = 'flex items-baseline justify-between gap-3 rounded-md px-2 py-1.5 text-sm hover:bg-slate-50';

function AFaire({ a }: { a: NonNullable<Dashboard360['a_faire']> }) {
    const t = useT();
    const { montant } = useFormats();
    const blocs = [a.factures_a_relancer, a.devis_expirant, a.commandes_a_livrer, a.echeances_charges].filter(Boolean);
    if (blocs.length === 0) return null;
    const total = blocs.reduce((s, b) => s + (b?.count ?? 0), 0);

    return (
        <Carte titre={t("À faire aujourd'hui")}>
            {total === 0 && <Vide>{t('Rien d’urgent : tout est à jour.')}</Vide>}
            <div className="space-y-4">
                {a.factures_a_relancer && a.factures_a_relancer.count > 0 && (
                    <GroupeAFaire
                        titre={t('Factures à relancer')}
                        compte={a.factures_a_relancer.count}
                        resume={montant(a.factures_a_relancer.reste)}
                        vers="/relances"
                        alerte
                    >
                        {a.factures_a_relancer.liste?.map((f) => (
                            <li key={f.id}>
                                <Link to={`/ventes/${f.id}`} className={LIEN_LISTE}>
                                    <span className="min-w-0">
                                        <span className="font-mono text-xs text-slate-500">{f.code}</span>{' '}
                                        <bdi className="text-slate-800">{f.tiers?.name}</bdi>
                                        <span className="block text-xs text-red-700">{t('{n} j de retard', { n: f.jours_retard })}</span>
                                    </span>
                                    <span className="shrink-0 tabular-nums font-medium text-slate-900">{montant(f.reste)}</span>
                                </Link>
                            </li>
                        ))}
                    </GroupeAFaire>
                )}
                {a.devis_expirant && a.devis_expirant.count > 0 && (
                    <GroupeAFaire
                        titre={t('Devis qui expirent cette semaine')}
                        compte={a.devis_expirant.count}
                        resume={montant(a.devis_expirant.montant_ttc)}
                        vers="/ventes?type=devis"
                    >
                        {a.devis_expirant.liste.map((dv) => (
                            <li key={dv.id}>
                                <Link to={`/ventes/${dv.id}`} className={LIEN_LISTE}>
                                    <span className="min-w-0">
                                        <span className="font-mono text-xs text-slate-500">{dv.code}</span>{' '}
                                        <bdi className="text-slate-800">{dv.tiers?.name}</bdi>
                                        <span className="block text-xs text-slate-500">{t('valable jusqu’au {date}', { date: formatDate(dv.validite) })}</span>
                                    </span>
                                    <span className="shrink-0 tabular-nums text-slate-900">{montant(dv.total_ttc)}</span>
                                </Link>
                            </li>
                        ))}
                    </GroupeAFaire>
                )}
                {a.commandes_a_livrer && a.commandes_a_livrer.count > 0 && (
                    <GroupeAFaire titre={t('Commandes à livrer')} compte={a.commandes_a_livrer.count} vers="/ventes?type=commande">
                        {a.commandes_a_livrer.liste.map((c) => (
                            <li key={c.id}>
                                <Link to={`/ventes/${c.id}`} className={LIEN_LISTE}>
                                    <span className="min-w-0">
                                        <span className="font-mono text-xs text-slate-500">{c.code}</span>{' '}
                                        <bdi className="text-slate-800">{c.tiers?.name}</bdi>
                                        <span className="block text-xs text-slate-500">{t('du {date}', { date: formatDate(c.date_document) })}</span>
                                    </span>
                                    <span className="shrink-0 tabular-nums text-slate-900">{montant(c.total_ttc)}</span>
                                </Link>
                            </li>
                        ))}
                    </GroupeAFaire>
                )}
                {a.echeances_charges && a.echeances_charges.count > 0 && (
                    <GroupeAFaire
                        titre={t('Échéances de charges (7 jours)')}
                        compte={a.echeances_charges.count}
                        resume={
                            a.echeances_charges.en_retard.nombre > 0
                                ? t('{n} en retard', { n: a.echeances_charges.en_retard.nombre })
                                : undefined
                        }
                        vers="/tresorerie?vue=charges"
                        alerte={a.echeances_charges.en_retard.nombre > 0}
                    >
                        {a.echeances_charges.liste.map((e) => (
                            <li key={`${e.charge.id}-${e.date}`} className={LIEN_LISTE}>
                                <span className="min-w-0">
                                    <bdi className="text-slate-800">{e.charge.libelle}</bdi>
                                    <span className={`block text-xs ${e.etat === 'en_retard' ? 'text-red-700' : 'text-slate-500'}`}>
                                        {e.etat === 'en_retard' && <span aria-hidden="true">⚠ </span>}
                                        {formatDate(e.date)}
                                        {e.etat === 'en_retard' && ` · ${t('en retard')}`}
                                    </span>
                                </span>
                                <span className="shrink-0 tabular-nums text-slate-900">{montant(e.montant_prevu)}</span>
                            </li>
                        ))}
                    </GroupeAFaire>
                )}
            </div>
        </Carte>
    );
}

function GroupeAFaire({
    titre,
    compte,
    resume,
    vers,
    alerte = false,
    children,
}: {
    titre: string;
    compte: number;
    resume?: string;
    vers: string;
    alerte?: boolean;
    children: React.ReactNode;
}) {
    const t = useT();

    return (
        <div>
            <div className="mb-1 flex items-baseline justify-between gap-2">
                <h3 className={`text-sm font-medium ${alerte ? 'text-red-800' : 'text-slate-800'}`}>
                    {titre} <span className="tabular-nums text-slate-500">({compte})</span>
                </h3>
                {resume && <span className="text-xs tabular-nums text-slate-500">{resume}</span>}
            </div>
            <ul className="-mx-2">{children}</ul>
            <Link to={vers} className="mt-1 inline-block text-xs font-medium text-emerald-700 hover:underline">
                {t('Tout voir')}
            </Link>
        </div>
    );
}

function StockASurveiller({ s }: { s: NonNullable<Dashboard360['stock_a_surveiller']> }) {
    const t = useT();
    const MOTIFS: Record<string, { libelle: string; classe: string }> = {
        rupture: { libelle: t('Rupture'), classe: 'bg-red-100 text-red-800' },
        sous_seuil: { libelle: t('Sous le seuil'), classe: 'bg-amber-100 text-amber-800' },
        couverture_faible: { libelle: t('Couverture faible'), classe: 'bg-sky-100 text-sky-800' },
    };

    return (
        <Carte
            titre={t('Stock à surveiller')}
            sansMarge
            action={
                <Link to="/pilotage" className="text-sm font-medium text-emerald-700 hover:underline">
                    {t('Pilotage')}
                </Link>
            }
        >
            <p className="px-4 text-sm text-slate-600 sm:px-5">
                {t('{r} en rupture · {s} sous le seuil · {c} à moins de {j} jours de couverture', {
                    r: s.ruptures,
                    s: s.sous_seuil,
                    c: s.couverture_faible,
                    j: s.seuil_couverture_jours,
                })}
            </p>
            {s.liste.length === 0 ? (
                <Vide>{t('Aucun article à surveiller.')}</Vide>
            ) : (
                <ul className="mt-2 divide-y divide-slate-100">
                    {s.liste.map((p) => (
                        <li key={p.produit_id} className="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 px-4 py-2.5 text-sm sm:px-5">
                            <div className="min-w-0 flex-1">
                                <Link to={`/catalogue/${p.produit_id}`} className="font-medium text-slate-900 hover:text-emerald-700 hover:underline">
                                    <bdi>{p.name}</bdi>
                                </Link>
                                <span className="ms-2 font-mono text-xs text-slate-500">{p.code}</span>
                                <div className="mt-0.5 text-xs text-slate-500">
                                    {t('Stock {q}', { q: quantite(p.quantite) })}
                                    {p.stock_min !== null && ` · ${t('seuil {q}', { q: quantite(p.stock_min) })}`}
                                    {parseFloat(p.en_commande) > 0 && ` · ${t('{q} en commande', { q: quantite(p.en_commande) })}`}
                                    {p.couverture_jours !== null && ` · ${t('{n} j de couverture', { n: p.couverture_jours })}`}
                                </div>
                            </div>
                            <div className="flex items-center gap-2">
                                {p.suggestion !== null && parseFloat(p.suggestion) > 0 && (
                                    <span className="text-xs text-slate-600">{t('commander {q}', { q: quantite(p.suggestion) })}</span>
                                )}
                                <span className={`rounded px-2 py-0.5 text-xs font-medium ${MOTIFS[p.motif]?.classe ?? ''}`}>{MOTIFS[p.motif]?.libelle}</span>
                            </div>
                        </li>
                    ))}
                </ul>
            )}
        </Carte>
    );
}
