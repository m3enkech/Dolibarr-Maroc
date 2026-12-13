import { Fragment, useEffect, useId, useState, type FormEvent } from 'react';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { useSearchParams } from 'react-router-dom';
import { api } from '@/lib/api';
import {
    BoutonsExport,
    EN_FRANCAIS,
    EnTeteEtat,
    EtatChargement,
    EtatErreur,
    montant,
    RegionTableau,
    TD_NUM,
    TH_COL,
    type PeriodeApi,
} from '@/pages/compta/rapports/commun';
import type { Periode } from '@/pages/compta/rapports/periode';

const COLONNES = ['ouverture_debit', 'ouverture_credit', 'mouvements_debit', 'mouvements_credit', 'cloture_debit', 'cloture_credit'] as const;
type Colonnes = Record<(typeof COLONNES)[number], string>;

interface LigneBalance extends Colonnes {
    compte_id: number;
    code: string;
    label: string;
    classe: number;
}

interface ReponseBalance {
    periode: PeriodeApi;
    data: LigneBalance[];
    classes: ({ classe: number; libelle: string } & Colonnes)[];
    totaux: Colonnes;
    equilibre: {
        ouverture: boolean;
        mouvements: boolean;
        cloture: boolean;
    } | null;
}

export const CLASSES_CGNC: Record<number, string> = {
    1: 'Comptes de financement permanent',
    2: "Comptes d'actif immobilisé",
    3: "Comptes d'actif circulant",
    4: 'Comptes de passif circulant',
    5: 'Comptes de trésorerie',
    6: 'Comptes de charges',
    7: 'Comptes de produits',
    8: 'Comptes de résultats',
    9: 'Comptes analytiques',
};

/**
 * Balance générale à six colonnes : soldes d'ouverture (au jour qui précède
 * la période), mouvements de la période, soldes de clôture. Sous-totaux par
 * classe, totaux et contrôle d'équilibre des trois blocs.
 *
 * Filtres (dans l'adresse) : classe et début de numéro de compte. Filtrée,
 * la balance n'est plus équilibrée par nature : le contrôle disparaît.
 */
export default function BalanceGenerale({ periode }: { periode: Periode }) {
    const ids = useId();
    const [searchParams, setSearchParams] = useSearchParams();
    const classe = /^[1-9]$/.test(searchParams.get('classe') ?? '') ? (searchParams.get('classe') as string) : '';
    const compte = /^\d{1,15}$/.test(searchParams.get('compte') ?? '') ? (searchParams.get('compte') as string) : '';
    const [saisieCompte, setSaisieCompte] = useState(compte);
    useEffect(() => setSaisieCompte(compte), [compte]);

    const filtre = (cle: string, valeur: string) =>
        setSearchParams(
            (p) => {
                const s = new URLSearchParams(p);
                if (valeur) s.set(cle, valeur);
                else s.delete(cle);

                return s;
            },
            { replace: true },
        );

    const params = {
        ...periode.params,
        ...(classe ? { classe } : {}),
        ...(compte ? { compte } : {}),
    };
    const requete = useQuery({
        queryKey: ['compta-rapports', 'balance', params],
        queryFn: async () =>
            (
                await api.get<ReponseBalance>('/compta/rapports/balance', {
                    ...EN_FRANCAIS,
                    params,
                })
            ).data,
        placeholderData: keepPreviousData,
    });
    const r = requete.data;

    const appliquerCompte = (e: FormEvent) => {
        e.preventDefault();
        filtre('compte', saisieCompte.replace(/\D/g, ''));
    };

    const champ =
        'rounded-md border border-slate-300 bg-white px-2.5 py-1.5 text-sm focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500';
    const STICKY = 'sticky start-0 z-[1] min-w-52 max-w-72 px-3 @max-md:min-w-36 @max-md:max-w-44 py-1.5 text-start font-normal';

    return (
        <section aria-labelledby={`${ids}-titre`} className="min-w-0 space-y-3">
            <EnTeteEtat
                id={`${ids}-titre`}
                titre="Balance générale"
                periode={r?.periode}
                exports={<BoutonsExport chemin="/compta/rapports/balance/export" params={params} nom="Balance" />}
            />

            <div className="flex flex-wrap items-end gap-3">
                <div className="flex flex-col">
                    <label htmlFor={`${ids}-classe`} className="text-xs font-medium text-slate-600">
                        Classe
                    </label>
                    <select id={`${ids}-classe`} value={classe} onChange={(e) => filtre('classe', e.target.value)} className={`${champ} pe-8`}>
                        <option value="">Toutes les classes</option>
                        {Object.entries(CLASSES_CGNC).map(([n, libelle]) => (
                            <option key={n} value={n}>
                                {n} — {libelle}
                            </option>
                        ))}
                    </select>
                </div>
                <form onSubmit={appliquerCompte} className="flex items-end gap-2">
                    <div className="flex flex-col">
                        <label htmlFor={`${ids}-compte`} className="text-xs font-medium text-slate-600">
                            Comptes commençant par
                        </label>
                        <input
                            id={`${ids}-compte`}
                            inputMode="numeric"
                            value={saisieCompte}
                            onChange={(e) => setSaisieCompte(e.target.value)}
                            placeholder="ex. 342"
                            className={`${champ} w-32 font-mono`}
                        />
                    </div>
                    <button
                        type="submit"
                        className="min-h-9 rounded-md border border-slate-300 bg-white px-3 text-sm font-medium text-slate-700 hover:bg-slate-50"
                    >
                        Filtrer
                    </button>
                </form>
                {(classe || compte) && (
                    <button
                        type="button"
                        onClick={() =>
                            setSearchParams(
                                (p) => {
                                    const s = new URLSearchParams(p);
                                    s.delete('classe');
                                    s.delete('compte');

                                    return s;
                                },
                                { replace: true },
                            )
                        }
                        className="min-h-9 text-sm font-medium text-emerald-700 hover:underline"
                    >
                        Retirer les filtres
                    </button>
                )}
            </div>

            {requete.isError ? (
                <EtatErreur erreur={requete.error} onReessayer={() => requete.refetch()} />
            ) : !r ? (
                <EtatChargement />
            ) : (
                <>
                    {r.equilibre && (
                        <ul className="flex flex-wrap gap-2 text-sm" aria-label="Contrôle d'équilibre">
                            {(['ouverture', 'mouvements', 'cloture'] as const).map((bloc) => (
                                <li
                                    key={bloc}
                                    className={`rounded-full px-3 py-1 ${r.equilibre![bloc] ? 'bg-emerald-50 text-emerald-800' : 'bg-red-50 text-red-700'}`}
                                >
                                    <span aria-hidden>{r.equilibre![bloc] ? '✓ ' : '⚠ '}</span>
                                    {bloc === 'ouverture' ? 'Ouverture' : bloc === 'mouvements' ? 'Mouvements' : 'Clôture'}{' '}
                                    {r.equilibre![bloc] ? 'équilibrée' : 'déséquilibrée'}
                                </li>
                            ))}
                        </ul>
                    )}

                    <RegionTableau legendeId={`${ids}-legende`} occupe={requete.isFetching}>
                        <table className="w-full border-separate border-spacing-0 text-sm">
                            <caption id={`${ids}-legende`} className="sr-only">
                                Balance générale, {r.periode.libelle}, en MAD : soldes d'ouverture, mouvements et soldes de clôture par compte
                            </caption>
                            <thead>
                                <tr>
                                    <th scope="col" rowSpan={2} className={`${TH_COL} start-0 z-20 text-start align-bottom`}>
                                        Compte
                                    </th>
                                    <th scope="colgroup" colSpan={2} className={`${TH_COL} border-s text-center`}>
                                        Soldes d'ouverture
                                    </th>
                                    <th scope="colgroup" colSpan={2} className={`${TH_COL} border-s text-center`}>
                                        Mouvements de la période
                                    </th>
                                    <th scope="colgroup" colSpan={2} className={`${TH_COL} border-s text-center`}>
                                        Soldes de clôture
                                    </th>
                                </tr>
                                <tr>
                                    {COLONNES.map((c, i) => (
                                        <th key={c} scope="col" className={`${TH_COL} top-8 min-w-28 text-end ${i % 2 === 0 ? 'border-s' : ''}`}>
                                            {c.endsWith('debit') ? 'Débit' : 'Crédit'}
                                        </th>
                                    ))}
                                </tr>
                            </thead>
                            {r.data.length === 0 && (
                                <tbody>
                                    <tr>
                                        <td colSpan={7} className="px-4 py-8 text-center text-slate-500">
                                            Aucun compte mouvementé sur la période.
                                        </td>
                                    </tr>
                                </tbody>
                            )}
                            {r.classes.map((cl) => {
                                const lignes = r.data.filter((l) => l.classe === cl.classe);

                                return (
                                    <Fragment key={cl.classe}>
                                        <tbody>
                                            {lignes.map((l) => (
                                                <tr key={l.compte_id} className="*:border-t *:border-slate-100 hover:bg-slate-50">
                                                    <th scope="row" className={`${STICKY} bg-white text-slate-800`}>
                                                        <span className="me-2 font-mono text-xs text-slate-600">{l.code}</span>
                                                        {l.label}
                                                    </th>
                                                    {COLONNES.map((c, i) => (
                                                        <td
                                                            key={c}
                                                            className={`${TD_NUM} text-slate-700 ${i % 2 === 0 ? 'border-s border-s-slate-100' : ''}`}
                                                        >
                                                            {montant(l[c], true)}
                                                        </td>
                                                    ))}
                                                </tr>
                                            ))}
                                            <tr className="bg-slate-50 font-medium *:border-t *:border-slate-200">
                                                <th scope="row" className={`${STICKY} bg-slate-50 font-semibold text-slate-900`}>
                                                    Total classe {cl.classe} — {cl.libelle}
                                                </th>
                                                {COLONNES.map((c, i) => (
                                                    <td
                                                        key={c}
                                                        className={`${TD_NUM} text-slate-900 ${i % 2 === 0 ? 'border-s border-s-slate-200' : ''}`}
                                                    >
                                                        {montant(cl[c], true)}
                                                    </td>
                                                ))}
                                            </tr>
                                        </tbody>
                                    </Fragment>
                                );
                            })}
                            {r.data.length > 0 && (
                                <tfoot>
                                    <tr className="bg-slate-100 *:border-t-2 *:border-slate-400">
                                        <th scope="row" className={`${STICKY} bg-slate-100 font-bold text-slate-900`}>
                                            Totaux
                                            {classe || compte ? ' (filtrés)' : ''}
                                        </th>
                                        {COLONNES.map((c, i) => (
                                            <td
                                                key={c}
                                                className={`${TD_NUM} font-bold text-slate-900 ${i % 2 === 0 ? 'border-s border-s-slate-300' : ''}`}
                                            >
                                                {montant(r.totaux[c])}
                                            </td>
                                        ))}
                                    </tr>
                                </tfoot>
                            )}
                        </table>
                    </RegionTableau>
                    <p className="text-xs text-slate-500">
                        {r.data.length} compte{r.data.length > 1 ? 's' : ''}. Montants en MAD ; « — » : néant. Un exercice clôturé apparaît après
                        clôture (classes 6 et 7 soldées par l'écriture de détermination du résultat).
                    </p>
                </>
            )}
        </section>
    );
}
