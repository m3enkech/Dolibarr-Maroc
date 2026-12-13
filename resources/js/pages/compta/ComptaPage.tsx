import { useEffect, useId } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import { useQuery } from '@tanstack/react-query';
import { api } from '@/lib/api';
import { useAuth } from '@/lib/auth';
import BalanceAgee from '@/pages/compta/BalanceAgee';
import Cloture from '@/pages/compta/Cloture';
import Ecritures from '@/pages/compta/Ecritures';
import EtatTva from '@/pages/compta/EtatTva';
import Immobilisations from '@/pages/compta/Immobilisations';
import Lettrage from '@/pages/compta/Lettrage';
import Ouverture from '@/pages/compta/Ouverture';
import PlanComptable from '@/pages/compta/PlanComptable';
import Rapprochement from '@/pages/compta/Rapprochement';
import AnalyseVentes from '@/pages/compta/rapports/AnalyseVentes';
import BalanceGenerale from '@/pages/compta/rapports/BalanceGenerale';
import EtatsFinanciers from '@/pages/compta/rapports/EtatsFinanciers';
import FiltrePeriode from '@/pages/compta/rapports/FiltrePeriode';
import FluxTresorerie from '@/pages/compta/rapports/FluxTresorerie';
import GrandLivre from '@/pages/compta/rapports/GrandLivre';
import Journaux from '@/pages/compta/rapports/Journaux';
import { PARAMETRES_PERIODE, usePeriode } from '@/pages/compta/rapports/periode';
import type { ComptaMappingRow, Compte } from '@/types';

/**
 * Les pages de la comptabilité, rangées en TROIS FAMILLES — ce qu'on saisit,
 * ce qu'on lit, ce qui touche l'exercice. Le sous-menu « Comptabilité » du
 * menu principal (lib/navigation.ts) reprend ces familles et ces pages.
 *
 * Les clés sont les valeurs de `?section=` : les anciennes adresses
 * (ecritures, balance, etats, tva…) restent valables. `domaine` : le droit
 * de LECTURE qu'il faut pour voir la page (celui de sa route serveur), le
 * même que celui du menu principal.
 */
export const FAMILLES_COMPTA = [
    {
        titre: 'Saisie',
        pages: [
            { cle: 'ecritures', label: 'Écritures', domaine: 'compta' },
            { cle: 'lettrage', label: 'Lettrage', domaine: 'compta' },
            { cle: 'rapprochement', label: 'Rapprochement', domaine: 'compta' },
        ],
    },
    {
        titre: 'États',
        pages: [
            { cle: 'balance', label: 'Balance', domaine: 'compta' },
            { cle: 'grand-livre', label: 'Grand livre', domaine: 'compta' },
            { cle: 'journaux', label: 'Journaux', domaine: 'compta' },
            { cle: 'balance-agee', label: 'Balance âgée', domaine: 'compta' },
            { cle: 'etats', label: 'Bilan / CPC', domaine: 'compta' },
            { cle: 'flux-tresorerie', label: 'Flux de trésorerie', domaine: 'compta' },
            { cle: 'analyse-ventes', label: 'Analyse des ventes', domaine: 'ventes' },
            { cle: 'tva', label: 'État TVA', domaine: 'compta' },
        ],
    },
    {
        titre: 'Exercice',
        pages: [
            { cle: 'ouverture', label: "Balance d'ouverture", domaine: 'compta' },
            { cle: 'immobilisations', label: 'Immobilisations', domaine: 'compta' },
            { cle: 'cloture', label: 'Clôture', domaine: 'compta' },
            { cle: 'plan', label: 'Plan comptable', domaine: 'compta' },
        ],
    },
] as const;

type Section = (typeof FAMILLES_COMPTA)[number]['pages'][number]['cle'];

/** Les états qui lisent la période commune ; les deux derniers comparent aussi. */
const AVEC_PERIODE: readonly Section[] = ['balance', 'grand-livre', 'journaux', 'etats', 'flux-tresorerie', 'analyse-ventes'];
const AVEC_COMPARAISON: readonly Section[] = ['etats', 'analyse-ventes'];

export default function ComptaPage() {
    const ids = useId();
    const navigate = useNavigate();
    const { can } = useAuth();
    const [searchParams] = useSearchParams();
    const periode = usePeriode();

    // Chaque page sous le droit de sa route : un commercial (ventes sans
    // compta) ne voit que l'analyse des ventes, pas quatorze pages refusées.
    const lectureCompta = can('compta', 'read');
    const familles = FAMILLES_COMPTA.map((f) => ({
        ...f,
        pages: f.pages.filter((p) => can(p.domaine, 'read')),
    })).filter((f) => f.pages.length > 0);
    const cles = familles.flatMap((f) => f.pages.map((p) => p.cle as string));
    const brut = searchParams.get('section') ?? '';
    const repli = cles.includes('ecritures') ? 'ecritures' : (cles[0] ?? null);
    const section = (cles.includes(brut) ? brut : repli) as Section | null;

    /** L'adresse d'une page : la période choisie suit d'un état à l'autre. */
    const lien = (cle: string) => {
        const p = new URLSearchParams({ section: cle });
        for (const nom of PARAMETRES_PERIODE) {
            const v = searchParams.get(nom);
            if (v) p.set(nom, v);
        }

        return `/compta?${p.toString()}`;
    };

    // Section refusée ou inconnue : l'adresse prend la page de repli, pour que
    // le menu principal (qui lit l'adresse) marque la page affichée.
    const aCorriger = section !== null && brut !== section;
    useEffect(() => {
        if (aCorriger && section) navigate(lien(section), { replace: true });
        // lien() lit les paramètres courants : seule la section compte ici.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [aCorriger, section]);

    const { data: comptesData } = useQuery({
        queryKey: ['compta-comptes'],
        enabled: lectureCompta,
        queryFn: async () => {
            const { data } = await api.get<{
                data: Compte[];
                classes: Record<string, string>;
            }>('/compta/comptes');
            return data;
        },
    });

    const { data: mappings } = useQuery({
        queryKey: ['compta-mappings'],
        enabled: lectureCompta,
        queryFn: async () => {
            const { data } = await api.get<{ data: ComptaMappingRow[] }>('/compta/mappings');
            return data.data;
        },
    });

    if (section === null) {
        return (
            <div className="min-w-0 space-y-4">
                <h1 className="text-xl font-semibold text-slate-900">Comptabilité</h1>
                <p role="alert" className="rounded-md bg-amber-50 px-4 py-3 text-sm text-amber-900">
                    Vous n'avez accès à aucune page de la comptabilité.
                </p>
            </div>
        );
    }

    return (
        <div className="min-w-0 space-y-4">
            <div>
                <h1 className="text-xl font-semibold text-slate-900">Comptabilité</h1>
                <p className="mt-1 text-sm text-slate-500">
                    Plan comptable marocain (CGNC) — les écritures de vente et d'encaissement sont générées automatiquement
                </p>
            </div>

            {/*
             * Navigation entre PAGES (des liens, aria-current="page") et non
             * un jeu d'onglets ARIA : chaque page a son adresse. Les familles
             * se replient sur plusieurs lignes au lieu de défiler. Sur un
             * téléphone, une liste déroulante groupée prend moins de place
             * qu'une quinzaine de boutons.
             */}
            <nav aria-label="Pages de la comptabilité" className="rounded-xl bg-white p-2 shadow-sm">
                <div className="sm:hidden">
                    <label htmlFor={`${ids}-section`} className="block px-1 pb-1 text-xs font-medium text-slate-600">
                        Page
                    </label>
                    <select
                        id={`${ids}-section`}
                        value={section}
                        onChange={(e) => navigate(lien(e.target.value))}
                        className="w-full rounded-md border border-slate-300 bg-white px-3 py-2 text-sm font-medium text-slate-900 focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500"
                    >
                        {familles.map((f) => (
                            <optgroup key={f.titre} label={f.titre}>
                                {f.pages.map((p) => (
                                    <option key={p.cle} value={p.cle}>
                                        {p.label}
                                    </option>
                                ))}
                            </optgroup>
                        ))}
                    </select>
                </div>

                <div className="flex flex-wrap gap-x-6 gap-y-2 max-sm:hidden">
                    {familles.map((f, i) => (
                        <div key={f.titre} className="min-w-0">
                            <p id={`${ids}-famille-${i}`} className="px-2 pb-0.5 text-xs font-semibold text-slate-500">
                                {f.titre}
                            </p>
                            <ul aria-labelledby={`${ids}-famille-${i}`} className="flex flex-wrap gap-1">
                                {f.pages.map((p) => {
                                    const actif = p.cle === section;

                                    return (
                                        <li key={p.cle}>
                                            <Link
                                                to={lien(p.cle)}
                                                aria-current={actif ? 'page' : undefined}
                                                // Page active : un fond ET un trait sous le libellé, tracé par la
                                                // BORDURE d'un pseudo-élément (guide « tabs ») : en couleurs forcées,
                                                // fonds et ombres disparaissent, la bordure reste (CanvasText).
                                                className={`relative inline-flex min-h-9 items-center rounded-md px-3 text-sm font-medium transition ${
                                                    actif
                                                        ? 'bg-emerald-50 text-emerald-900 after:absolute after:inset-x-2 after:bottom-0 after:border-b-[3px] after:border-emerald-600 forced-colors:after:border-[CanvasText]'
                                                        : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900'
                                                }`}
                                            >
                                                {p.label}
                                            </Link>
                                        </li>
                                    );
                                })}
                            </ul>
                        </div>
                    ))}
                </div>
            </nav>

            {AVEC_PERIODE.includes(section) && <FiltrePeriode periode={periode} avecComparaison={AVEC_COMPARAISON.includes(section)} />}

            {section === 'ecritures' && <Ecritures comptes={comptesData?.data ?? []} />}
            {section === 'lettrage' && <Lettrage comptes={comptesData?.data ?? []} mappings={mappings ?? []} />}
            {section === 'rapprochement' && <Rapprochement />}
            {section === 'balance' && <BalanceGenerale periode={periode} />}
            {section === 'grand-livre' && <GrandLivre periode={periode} comptes={comptesData?.data ?? []} />}
            {section === 'journaux' && <Journaux periode={periode} />}
            {section === 'balance-agee' && <BalanceAgee />}
            {section === 'etats' && <EtatsFinanciers periode={periode} />}
            {section === 'flux-tresorerie' && <FluxTresorerie periode={periode} />}
            {section === 'analyse-ventes' && <AnalyseVentes periode={periode} />}
            {section === 'tva' && <EtatTva />}
            {section === 'ouverture' && <Ouverture />}
            {section === 'immobilisations' && <Immobilisations />}
            {section === 'cloture' && <Cloture />}
            {section === 'plan' && <PlanComptable comptes={comptesData?.data ?? []} classes={comptesData?.classes ?? {}} mappings={mappings ?? []} />}
        </div>
    );
}
