import { useQuery } from '@tanstack/react-query';
import { Link } from 'react-router-dom';
import GraphiqueBarres from '@/components/GraphiqueBarres';
import { api } from '@/lib/api';
import { useAuth } from '@/lib/auth';
import { formatMAD } from '@/lib/format';
import type { DashboardData, DashboardKpi } from '@/types';
import { useT } from '@/lib/langue';
import { dateFr } from '@/pages/tresorerie/commun';

/** Carte KPI avec valeur et, optionnellement, la variation vs mois précédent. */
function KpiCard({
    label,
    value,
    kpi,
    tone = 'slate',
    sub,
    to,
}: {
    label: string;
    value: string;
    kpi?: DashboardKpi;
    tone?: 'slate' | 'emerald' | 'amber' | 'red';
    sub?: string;
    /** Présent : la carte mène à l'écran qui détaille le chiffre. */
    to?: string;
}) {
    const v = kpi?.variation_pct;
    const hausse = typeof v === 'number' && v > 0;
    const baisse = typeof v === 'number' && v < 0;
    const toneCls = {
        slate: 'text-slate-900',
        emerald: 'text-emerald-600',
        amber: 'text-amber-600',
        red: 'text-red-600',
    }[tone];

    const contenu = (
        <>
            <div className="flex items-center justify-between gap-2 text-sm text-slate-500">
                {label}
                {/* La flèche suit le sens de lecture : retournée en arabe. */}
                {to && (
                    <span className="text-slate-400 transition group-hover:text-emerald-600 rtl:rotate-180" aria-hidden>
                        →
                    </span>
                )}
            </div>
            <div className={`mt-1 text-2xl font-semibold ${toneCls}`}>{value}</div>
            <div className="mt-1 flex items-center gap-2 text-xs">
                {typeof v === 'number' && (
                    <span className={hausse ? 'text-emerald-600' : baisse ? 'text-red-600' : 'text-slate-400'}>
                        {hausse ? '▲' : baisse ? '▼' : '='} {Math.abs(v)}%
                    </span>
                )}
                {sub && <span className="text-slate-400">{sub}</span>}
            </div>
        </>
    );

    return to ? (
        <Link
            to={to}
            className="group block rounded-xl bg-white p-5 shadow-sm ring-emerald-500 transition hover:ring-1 focus-visible:outline-none focus-visible:ring-2"
        >
            {contenu}
        </Link>
    ) : (
        <div className="rounded-xl bg-white p-5 shadow-sm">{contenu}</div>
    );
}

/** Donut de répartition des documents de vente par type. */
function Donut({ data }: { data: NonNullable<DashboardData['repartition_ventes']> }) {
    const t = useT();
    const segments = [
        { label: 'Devis', value: data.devis, color: '#6366f1' },
        { label: 'Commandes', value: data.commandes, color: '#0ea5e9' },
        { label: 'Factures', value: data.factures, color: '#059669' },
    ];
    const total = segments.reduce((s, x) => s + x.value, 0);
    const r = 52;
    const c = 2 * Math.PI * r;
    let offset = 0;

    return (
        <div className="flex items-center gap-6">
            <svg viewBox="0 0 140 140" className="h-32 w-32 shrink-0">
                <g transform="translate(70,70) rotate(-90)">
                    <circle r={r} fill="none" stroke="#f1f5f9" strokeWidth={16} />
                    {total > 0 &&
                        segments.map((s) => {
                            const len = (s.value / total) * c;
                            const el = (
                                <circle
                                    key={s.label}
                                    r={r}
                                    fill="none"
                                    stroke={s.color}
                                    strokeWidth={16}
                                    strokeDasharray={`${len} ${c - len}`}
                                    strokeDashoffset={-offset}
                                />
                            );
                            offset += len;
                            return el;
                        })}
                </g>
                <text x="70" y="66" textAnchor="middle" className="fill-slate-900" fontSize={20} fontWeight={600}>
                    {total}
                </text>
                <text x="70" y="82" textAnchor="middle" className="fill-slate-400" fontSize={10}>
                    {t('documents')}
                </text>
            </svg>
            <div className="space-y-2 text-sm">
                {segments.map((s) => (
                    <div key={s.label} className="flex items-center gap-2">
                        <span className="inline-block h-2.5 w-2.5 rounded-sm" style={{ background: s.color }} />
                        <span className="text-slate-600">{t(s.label)}</span>
                        <span className="ml-auto font-medium text-slate-900">{s.value}</span>
                    </div>
                ))}
            </div>
        </div>
    );
}

/** Liste top (clients ou produits) avec barre de proportion. */
function TopList({ items }: { items: { name: string; total: number }[] }) {
    const t = useT();
    const max = Math.max(1, ...items.map((i) => i.total));
    if (items.length === 0) {
        return <div className="py-6 text-sm text-slate-400">{t("Aucune donnée pour l'instant.")}</div>;
    }
    return (
        <ul className="space-y-3">
            {items.map((i, idx) => (
                <li key={idx}>
                    <div className="flex justify-between text-sm">
                        <span className="truncate text-slate-700">{i.name}</span>
                        <span className="ml-3 shrink-0 font-medium text-slate-900">{formatMAD(i.total)}</span>
                    </div>
                    <div className="mt-1 h-1.5 w-full rounded-full bg-slate-100">
                        <div className="h-full rounded-full bg-emerald-500" style={{ width: `${(i.total / max) * 100}%` }} />
                    </div>
                </li>
            ))}
        </ul>
    );
}

export default function Dashboard() {
    const t = useT();
    const { tenant, can } = useAuth();

    const { data, isLoading } = useQuery({
        queryKey: ['dashboard'],
        queryFn: async () => (await api.get<{ data: DashboardData }>('/dashboard')).data.data,
    });

    if (isLoading || !data) {
        return <div className="text-sm text-slate-400">{t('Chargement du tableau de bord…')}</div>;
    }

    const k = data.kpis;
    // Le prévisionnel de trésorerie : la première des 13 semaines dont le
    // solde prévu passe sous le seuil d'alerte (donnée seulement à qui lit la
    // compta). En tête : c'est la seule alerte qui annonce un manque d'argent.
    const decouvert = data.alertes.decouvert_prevu;
    const alertes = [
        decouvert
            ? {
                  to: '/tresorerie?vue=previsionnel',
                  label:
                      parseFloat(decouvert.solde) < 0
                          ? t('Découvert prévu la semaine du {date}', { date: dateFr(decouvert.debut) })
                          : t('Trésorerie sous le seuil la semaine du {date}', { date: dateFr(decouvert.debut) }),
                  value: t('Solde prévu : {solde} (seuil {seuil})', { solde: formatMAD(decouvert.solde), seuil: formatMAD(decouvert.seuil) }),
              }
            : null,
        data.alertes.factures_echues && data.alertes.factures_echues.count > 0
            ? {
                  to: '/relances',
                  label: t('Factures échues impayées'),
                  value: `${data.alertes.factures_echues.count} · ${formatMAD(data.alertes.factures_echues.montant)}`,
              }
            : null,
        data.alertes.stock_sous_seuil && data.alertes.stock_sous_seuil.count > 0
            ? { to: '/stock', label: t('Produits sous le seuil de stock'), value: `${data.alertes.stock_sous_seuil.count}` }
            : null,
        data.alertes.devis_attente && data.alertes.devis_attente.count > 0
            ? { to: '/ventes', label: t('Devis en attente de réponse'), value: `${data.alertes.devis_attente.count}` }
            : null,
    ].filter(Boolean) as { to: string; label: string; value: string }[];

    return (
        <div className="space-y-6">
            <div>
                <h1 className="text-xl font-semibold text-slate-900">{t('Tableau de bord')}</h1>
                <p className="mt-1 text-sm text-slate-500">{tenant?.name} — {t("vue d'ensemble")}</p>
            </div>

            {/* KPIs */}
            <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                {k.ca_mois && (
                    <KpiCard label={t("CA du mois")} value={formatMAD(k.ca_mois.value)} kpi={k.ca_mois} tone="emerald" sub={t("vs mois préc.")} />
                )}
                {k.ca_annee && <KpiCard label={t("CA cumulé (année)")} value={formatMAD(k.ca_annee.value)} />}
                {k.encaissements_mois && (
                    <KpiCard label={t("Encaissements du mois")} value={formatMAD(k.encaissements_mois.value)} kpi={k.encaissements_mois} sub={t("vs mois préc.")} />
                )}
                {/* Le total « Trésorerie disponible » de l'écran de trésorerie
                    (banques et caisses à ce jour), où la carte mène : le même
                    chiffre des deux côtés. Écran réservé au domaine compta. */}
                {k.tresorerie && (
                    <KpiCard
                        label={t("Trésorerie")}
                        value={formatMAD(k.tresorerie.value)}
                        to={can('compta') ? '/tresorerie' : undefined}
                    />
                )}
                {k.resultat && (
                    <KpiCard
                        label={t("Résultat (année)")}
                        value={formatMAD(k.resultat.value)}
                        tone={k.resultat.value >= 0 ? 'emerald' : 'red'}
                    />
                )}
                {k.creances && (
                    <KpiCard
                        label={t("Créances clients")}
                        value={formatMAD(k.creances.total)}
                        tone={k.creances.echu > 0 ? 'amber' : 'slate'}
                        sub={k.creances.echu > 0 ? `dont ${formatMAD(k.creances.echu)} ancien` : undefined}
                    />
                )}
                {k.dettes && <KpiCard label={t("Dettes fournisseurs")} value={formatMAD(k.dettes.total)} />}
            </div>

            {/* Alertes */}
            {alertes.length > 0 && (
                <div className="grid gap-4 sm:grid-cols-3">
                    {alertes.map((a) => (
                        <Link
                            key={a.to}
                            to={a.to}
                            className="flex items-center justify-between rounded-xl border border-amber-200 bg-amber-50 p-4 transition hover:bg-amber-100"
                        >
                            <div className="min-w-0">
                                <div className="text-sm font-medium text-amber-900">{a.label}</div>
                                <div className="mt-0.5 text-lg font-semibold text-amber-700">{a.value}</div>
                            </div>
                            <span className="text-amber-500 rtl:rotate-180" aria-hidden>→</span>
                        </Link>
                    ))}
                </div>
            )}

            {/* Graphe CA + répartition */}
            {data.capabilities.ventes && (
                <div className="grid gap-4 lg:grid-cols-3">
                    {/* `min-w-0` : un élément de grille refuse par défaut de
                        descendre sous la largeur de son contenu. Sans lui, le
                        graphique (560 px minimum) élargissait la carte, donc la
                        page entière, malgré son conteneur défilant. */}
                    <div className="min-w-0 rounded-xl bg-white p-5 shadow-sm lg:col-span-2">
                        <h2 className="font-medium text-slate-900">{t("Chiffre d'affaires — 12 derniers mois")}</h2>
                        <div className="mt-4">
                            {/* À l'échelle, comme avant l'extraction : même boîte
                                720 × 240 étirée, même plancher de 560 px. */}
                            <GraphiqueBarres
                                points={data.ventes_12_mois.map((d) => ({ mois: d.mois, valeur: d.ca, secondaire: d.achats }))}
                                titre={t("Chiffre d'affaires — 12 derniers mois")}
                                libelleValeur={t("Chiffre d'affaires")}
                                libelleSecondaire={data.capabilities.achats ? t('Achats') : undefined}
                                echelle={{ largeur: 720, hauteur: 240, largeurMin: 560 }}
                            />
                        </div>
                    </div>
                    {data.repartition_ventes && (
                        <div className="rounded-xl bg-white p-5 shadow-sm">
                            <h2 className="font-medium text-slate-900">{t('Documents de vente (année)')}</h2>
                            <div className="mt-6">
                                <Donut data={data.repartition_ventes} />
                            </div>
                        </div>
                    )}
                </div>
            )}

            {/* Top clients / produits */}
            {data.capabilities.ventes && (
                <div className="grid gap-4 lg:grid-cols-2">
                    <div className="rounded-xl bg-white p-5 shadow-sm">
                        <h2 className="font-medium text-slate-900">{t('Top 5 clients (année)')}</h2>
                        <div className="mt-4">
                            <TopList items={data.top_clients} />
                        </div>
                    </div>
                    <div className="rounded-xl bg-white p-5 shadow-sm">
                        <h2 className="font-medium text-slate-900">{t('Top 5 produits (année)')}</h2>
                        <div className="mt-4">
                            <TopList items={data.top_produits} />
                        </div>
                    </div>
                </div>
            )}

            {/* Fallback si aucun bloc (rôle très restreint) */}
            {!data.capabilities.ventes && !data.capabilities.compta && (
                <div className="rounded-xl bg-white p-5 shadow-sm text-sm text-slate-500">
                    {t('Votre profil donne accès à la caisse et au catalogue. Rendez-vous dans le menu pour démarrer.')}
                </div>
            )}
        </div>
    );
}
