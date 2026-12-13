import { useEffect, useId, useState, type FormEvent } from 'react';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { Link, useSearchParams } from 'react-router-dom';
import Pagination from '@/components/Pagination';
import { api } from '@/lib/api';
import {
    BoutonsExport,
    dateCourte,
    EN_FRANCAIS,
    EnTeteEtat,
    EtatChargement,
    EtatErreur,
    ltr,
    montant,
    RegionTableau,
    TD_NUM,
    TH_COL,
    type Meta,
    type PeriodeApi,
} from '@/pages/compta/rapports/commun';
import type { Periode } from '@/pages/compta/rapports/periode';
import type { Compte } from '@/types';

interface CompteGrandLivre {
    compte_id: number;
    code: string;
    label: string;
    classe: number;
    solde_ouverture: string;
    total_debit: string;
    total_credit: string;
    solde_cloture: string;
}

interface LigneGrandLivre {
    id: number;
    compte_id: number;
    compte: string;
    date: string;
    journal: string;
    ecriture_id: number;
    piece: string;
    reference: string | null;
    libelle: string | null;
    tiers: { id: number; nom: string } | null;
    debit: string;
    credit: string;
    solde: string;
    lettrage: string | null;
}

interface ReponseGrandLivre {
    periode: PeriodeApi;
    comptes: CompteGrandLivre[];
    data: LigneGrandLivre[];
    totaux: {
        solde_ouverture: string;
        debit: string;
        credit: string;
        solde_cloture: string;
    };
    /** suite_compte_id : la page commence au milieu de ce compte (pas de solde d'ouverture à répéter). */
    meta: Meta & { suite_compte_id: number | null };
}

/** Solde signé dit en toutes lettres : « 1.200,00 D » (débiteur) / « C » (créditeur). */
function solde(v: string): string {
    const n = parseFloat(v);
    if (Math.abs(n) < 0.005) return '0,00';

    return ltr(`${montant(Math.abs(n))} ${n > 0 ? 'D' : 'C'}`);
}

/** Le lien d'une écriture : le journal ouvert sur son jour, l'écriture dépliée. */
export function lienEcriture(l: { journal: string; date: string; ecriture_id: number }): string {
    const p = new URLSearchParams({
        section: 'journaux',
        journal: l.journal,
        du: l.date,
        au: l.date,
        comparaison: 'aucune',
        ecriture: String(l.ecriture_id),
    });

    return `/compta?${p.toString()}`;
}

/**
 * Grand livre : les lignes de chaque compte, avec le solde d'ouverture et le
 * SOLDE PROGRESSIF calculé par le serveur (juste d'une page à l'autre).
 *
 * Le compte se choisit par son numéro ou son intitulé (liste de suggestions
 * native) ; un début de numéro (« 411 ») prend tous les comptes qui
 * commencent ainsi. La pièce de chaque ligne mène à l'écriture, ouverte
 * dans son journal.
 */
export default function GrandLivre({ periode, comptes }: { periode: Periode; comptes: Compte[] }) {
    const ids = useId();
    const [searchParams, setSearchParams] = useSearchParams();
    const compte = /^\d{1,15}$/.test(searchParams.get('compte') ?? '') ? (searchParams.get('compte') as string) : '';
    const page = Math.max(1, Number(searchParams.get('page')) || 1);
    const parPage = [15, 25, 50, 100].includes(Number(searchParams.get('par_page'))) ? Number(searchParams.get('par_page')) : 100;
    const [saisie, setSaisie] = useState(compte);
    useEffect(() => setSaisie(compte), [compte]);

    const modifier = (valeurs: Record<string, string>) =>
        setSearchParams(
            (p) => {
                const s = new URLSearchParams(p);
                for (const [cle, v] of Object.entries(valeurs)) {
                    if (v) s.set(cle, v);
                    else s.delete(cle);
                }

                return s;
            },
            { replace: true },
        );

    const filtres = { ...periode.params, ...(compte ? { compte } : {}) };
    const requete = useQuery({
        queryKey: ['compta-rapports', 'grand-livre', filtres, page, parPage],
        queryFn: async () =>
            (
                await api.get<ReponseGrandLivre>('/compta/rapports/grand-livre', {
                    ...EN_FRANCAIS,
                    params: { ...filtres, page, par_page: parPage },
                })
            ).data,
        placeholderData: keepPreviousData,
    });
    const r = requete.data;
    const parId = new Map(r?.comptes.map((c) => [c.compte_id, c]) ?? []);

    // Un <tbody> par compte : l'en-tête de compte (scope="rowgroup") ne couvre
    // alors que SES lignes pour un lecteur d'écran.
    const groupes: { compte: CompteGrandLivre | undefined; compteId: number; lignes: LigneGrandLivre[] }[] = [];
    for (const l of r?.data ?? []) {
        const dernier = groupes[groupes.length - 1];
        if (dernier && dernier.compteId === l.compte_id) dernier.lignes.push(l);
        else groupes.push({ compte: parId.get(l.compte_id), compteId: l.compte_id, lignes: [l] });
    }
    // Comptes à solde d'ouverture SANS mouvement : aucune ligne ne les amène,
    // ils sont montrés après les autres, sur la dernière page.
    const presents = new Set(groupes.map((g) => g.compteId));
    const sansMouvement =
        r && r.meta.current_page >= r.meta.last_page
            ? r.comptes.filter(
                  (c) => !presents.has(c.compte_id) && Math.abs(parseFloat(c.total_debit)) < 0.005 && Math.abs(parseFloat(c.total_credit)) < 0.005,
              )
            : [];

    const choisir = (e: FormEvent) => {
        e.preventDefault();
        // « 5141 — Banque » choisi dans la liste, ou « 411 » tapé : on garde les chiffres de tête.
        const code = /^\s*(\d+)/.exec(saisie)?.[1] ?? '';
        const parIntitule = code ? null : comptes.find((c) => c.label.toLowerCase() === saisie.trim().toLowerCase());
        modifier({ compte: code || parIntitule?.code || '', page: '' });
    };

    const champ =
        'rounded-md border border-slate-300 bg-white px-2.5 py-1.5 text-sm focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500';
    const unSeul = r && r.comptes.length === 1 ? r.comptes[0] : null;

    return (
        <section aria-labelledby={`${ids}-titre`} className="min-w-0 space-y-3">
            <EnTeteEtat
                id={`${ids}-titre`}
                titre="Grand livre"
                periode={r?.periode}
                exports={<BoutonsExport chemin="/compta/rapports/grand-livre/export" params={filtres} nom="Grand livre" />}
            />

            <form onSubmit={choisir} role="search" aria-label="Choix du compte" className="flex flex-wrap items-end gap-2">
                <div className="flex min-w-0 flex-col">
                    <label htmlFor={`${ids}-compte`} className="text-xs font-medium text-slate-600">
                        Compte (numéro, début de numéro ou intitulé)
                    </label>
                    <input
                        id={`${ids}-compte`}
                        list={`${ids}-comptes`}
                        value={saisie}
                        onChange={(e) => setSaisie(e.target.value)}
                        placeholder="ex. 5141 ou 411"
                        autoComplete="off"
                        className={`${champ} w-72 max-w-full`}
                    />
                    <datalist id={`${ids}-comptes`}>
                        {comptes.map((c) => (
                            <option key={c.id} value={`${c.code} — ${c.label}`} />
                        ))}
                    </datalist>
                </div>
                <button type="submit" className="min-h-9 rounded-md bg-emerald-600 px-3 text-sm font-medium text-white hover:bg-emerald-700">
                    Afficher
                </button>
                {compte && (
                    <button
                        type="button"
                        onClick={() => modifier({ compte: '', page: '' })}
                        className="min-h-9 text-sm font-medium text-emerald-700 hover:underline"
                    >
                        Tous les comptes
                    </button>
                )}
            </form>

            {requete.isError ? (
                <EtatErreur erreur={requete.error} onReessayer={() => requete.refetch()} />
            ) : !r ? (
                <EtatChargement />
            ) : (
                <>
                    <dl className="grid grid-cols-2 gap-3 sm:grid-cols-4">
                        {[
                            ["Solde d'ouverture", solde(unSeul?.solde_ouverture ?? r.totaux.solde_ouverture)],
                            ['Total débit', montant(unSeul?.total_debit ?? r.totaux.debit)],
                            ['Total crédit', montant(unSeul?.total_credit ?? r.totaux.credit)],
                            ['Solde de clôture', solde(unSeul?.solde_cloture ?? r.totaux.solde_cloture)],
                        ].map(([t, v]) => (
                            <div key={t} className="min-w-0 rounded-xl bg-white px-3 py-2 shadow-sm">
                                <dt className="text-xs text-slate-500">{t}</dt>
                                <dd className="truncate font-semibold tabular-nums text-slate-900">{v}</dd>
                            </div>
                        ))}
                    </dl>
                    <p className="text-sm text-slate-600">
                        <bdi>
                            {unSeul ? (
                                <>
                                    Compte <span className="font-mono">{unSeul.code}</span> — {unSeul.label}
                                </>
                            ) : (
                                `${r.comptes.length} compte${r.comptes.length > 1 ? 's' : ''} mouvementé${r.comptes.length > 1 ? 's' : ''} ou à solde d'ouverture`
                            )}
                            {' · '}
                            {r.meta.total.toLocaleString('fr-MA')} ligne
                            {r.meta.total > 1 ? 's' : ''}
                        </bdi>
                    </p>

                    <RegionTableau legendeId={`${ids}-legende`} occupe={requete.isFetching}>
                        <table className="w-full border-separate border-spacing-0 text-sm">
                            <caption id={`${ids}-legende`} className="sr-only">
                                Grand livre, {r.periode.libelle}, en MAD, page {r.meta.current_page} sur {r.meta.last_page} : lignes par compte avec
                                solde progressif
                            </caption>
                            <thead>
                                <tr>
                                    <th scope="col" className={`${TH_COL} text-start`}>
                                        Date
                                    </th>
                                    <th scope="col" className={`${TH_COL} text-start`}>
                                        Jnl
                                    </th>
                                    <th scope="col" className={`${TH_COL} text-start`}>
                                        Pièce
                                    </th>
                                    <th scope="col" className={`${TH_COL} min-w-56 text-start`}>
                                        Libellé
                                    </th>
                                    <th scope="col" className={`${TH_COL} text-start`}>
                                        Tiers
                                    </th>
                                    <th scope="col" className={`${TH_COL} min-w-28 text-end`}>
                                        Débit
                                    </th>
                                    <th scope="col" className={`${TH_COL} min-w-28 text-end`}>
                                        Crédit
                                    </th>
                                    <th scope="col" className={`${TH_COL} min-w-32 text-end`}>
                                        Solde
                                    </th>
                                    <th scope="col" className={`${TH_COL} text-start`}>
                                        Lettr.
                                    </th>
                                </tr>
                            </thead>
                            {groupes.length === 0 && sansMouvement.length === 0 && (
                                <tbody>
                                    <tr>
                                        <td colSpan={9} className="px-4 py-8 text-center text-slate-500">
                                            Aucune ligne sur la période
                                            {compte ? ' pour ce compte' : ''}.
                                        </td>
                                    </tr>
                                </tbody>
                            )}
                            {groupes.map((g, gi) => (
                                <tbody key={`${g.compteId}-${g.lignes[0].id}`}>
                                    {g.compte && (
                                        <EnTeteCompte
                                            c={g.compte}
                                            // Le serveur dit si la page CONTINUE ce compte ; sinon son ouverture est rappelée.
                                            suite={gi === 0 && r.meta.suite_compte_id === g.compteId}
                                        />
                                    )}
                                    {g.lignes.map((l) => (
                                        <tr key={l.id} className="*:border-t *:border-slate-100 hover:bg-slate-50">
                                            <td className="whitespace-nowrap px-3 py-1.5 tabular-nums text-slate-600">
                                                <bdi>{dateCourte(l.date)}</bdi>
                                            </td>
                                            <td className="px-3 py-1.5 font-mono text-xs text-slate-600">{l.journal}</td>
                                            <td className="whitespace-nowrap px-3 py-1.5">
                                                <Link
                                                    to={lienEcriture(l)}
                                                    className="font-mono text-xs text-emerald-700 underline decoration-dotted underline-offset-4 hover:text-emerald-900"
                                                >
                                                    <span className="sr-only">Voir l'écriture </span>
                                                    {l.piece}
                                                </Link>
                                            </td>
                                            <td className="px-3 py-1.5 text-slate-800">
                                                {l.libelle}
                                                {l.reference && <span className="ms-1 text-xs text-slate-500">({l.reference})</span>}
                                            </td>
                                            <td className="max-w-48 truncate px-3 py-1.5 text-slate-600" title={l.tiers?.nom}>
                                                {l.tiers?.nom ?? ''}
                                            </td>
                                            <td className={`${TD_NUM} text-slate-800`}>{montant(l.debit, true)}</td>
                                            <td className={`${TD_NUM} text-slate-800`}>{montant(l.credit, true)}</td>
                                            <td className={`${TD_NUM} font-medium text-slate-900`}>{solde(l.solde)}</td>
                                            <td className="px-3 py-1.5 font-mono text-xs text-slate-500">{l.lettrage ?? ''}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            ))}
                            {sansMouvement.map((c) => (
                                <tbody key={`sans-${c.compte_id}`}>
                                    <EnTeteCompte c={c} suite={false} />
                                    <tr className="*:border-t *:border-slate-100">
                                        <td colSpan={7} className="px-3 py-1.5 text-slate-500">
                                            Aucun mouvement sur la période — solde reporté.
                                        </td>
                                        <td className={`${TD_NUM} font-medium text-slate-900`}>{solde(c.solde_cloture)}</td>
                                        <td />
                                    </tr>
                                </tbody>
                            ))}
                            {(groupes.length > 0 || sansMouvement.length > 0) && (
                                <tfoot>
                                    <tr className="bg-slate-100 *:border-t-2 *:border-slate-400">
                                        <th scope="row" colSpan={5} className="px-3 py-2 text-start font-bold text-slate-900">
                                            Totaux de la période
                                            {compte ? ` (comptes ${compte}…)` : ''}
                                        </th>
                                        <td className={`${TD_NUM} font-bold`}>{montant(r.totaux.debit)}</td>
                                        <td className={`${TD_NUM} font-bold`}>{montant(r.totaux.credit)}</td>
                                        <td className={`${TD_NUM} font-bold`}>{solde(r.totaux.solde_cloture)}</td>
                                        <td />
                                    </tr>
                                </tfoot>
                            )}
                        </table>
                    </RegionTableau>
                    <div className="rounded-xl bg-white shadow-sm empty:hidden">
                        <Pagination
                            meta={r.meta}
                            onPage={(p) => modifier({ page: p > 1 ? String(p) : '' })}
                            onPerPage={(n) => modifier({ par_page: String(n), page: '' })}
                        />
                    </div>
                    <p className="text-xs text-slate-500">
                        Soldes : D débiteur, C créditeur. Montants en MAD. La pièce ouvre l'écriture dans son journal.
                    </p>
                </>
            )}
        </section>
    );
}

/** La ligne d'en-tête d'un compte, en tête de son <tbody>. */
function EnTeteCompte({ c, suite }: { c: CompteGrandLivre; suite: boolean }) {
    return (
        <tr className="bg-slate-50 *:border-t *:border-slate-200">
            <th scope="rowgroup" colSpan={7} className="px-0 py-1.5 text-start font-semibold text-slate-900">
                <span className="sticky start-0 inline-block px-3">
                    <span className="me-2 font-mono">{c.code}</span>
                    {c.label}
                    <span className="ms-2 text-xs font-normal text-slate-500">{suite ? '(suite)' : `ouverture ${solde(c.solde_ouverture)}`}</span>
                </span>
            </th>
            <td className={`${TD_NUM} text-xs text-slate-500`}>clôture {solde(c.solde_cloture)}</td>
            <td />
        </tr>
    );
}
