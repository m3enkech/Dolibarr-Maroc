import { useId, useState } from 'react';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { api } from '@/lib/api';
import { formatMAD } from '@/lib/format';
import { dateFr, EN_FRANCAIS, montantGrille, plageSemaine, RUBRIQUES_PREVISIONNEL } from '@/pages/tresorerie/commun';
import DetailCase from '@/pages/tresorerie/DetailCase';
import ParametresPrevisionnel from '@/pages/tresorerie/ParametresPrevisionnel';
import type { PeriodeTva, Previsionnel as DonneesPrevisionnel, RetardRubrique, SemainePrevisionnel, SensPrevisionnel } from '@/types';

/** Ce que compte chaque rubrique en retard, pour dire « 2 factures ». */
const UNITES: Record<string, [string, string]> = {
    clients: ['facture', 'factures'],
    fournisseurs: ['facture', 'factures'],
    effets: ['effet', 'effets'],
    recurrentes: ['échéance', 'échéances'],
    charges: ['échéance', 'échéances'],
    tva: ['période', 'périodes'],
};

const nombreDe = (cle: string, n: number) => `${n} ${(UNITES[cle] ?? ['ligne', 'lignes'])[n > 1 ? 1 : 0]}`;

/**
 * Prévisionnel de trésorerie sur 13 semaines : d'où l'on part, ce qui doit
 * entrer et sortir chaque semaine (du lundi au dimanche, la première contient
 * aujourd'hui), où l'on arrive.
 *
 * LE TABLEAU EST UNE MATRICE — rubriques en lignes, semaines en colonnes — dont
 * le sens est dans la LECTURE EN TRAVERS : le solde qui descend semaine après
 * semaine. Sur un téléphone, on garde donc la matrice dans une RÉGION
 * DÉFILANTE NOMMÉE (tabindex=0, role=region, aria-labelledby sur la légende),
 * les en-têtes de ligne COLLÉS au bord de début (guide « responsive-table ») :
 * on fait glisser les semaines sans perdre le nom de la ligne. La présentation
 * empilée par semaine aurait fait 13 cartes d'une quinzaine de lignes chacune
 * (près de 200 lignes à faire défiler) et cassé la comparaison d'une semaine à
 * l'autre — ce que le tableau sert précisément à voir. Ce qui compte sans faire
 * défiler est DIT en texte au-dessus : l'alerte, le départ, les retards.
 *
 * Une rubrique nulle sur les 13 semaines n'a pas de ligne (elle est nommée
 * sous le tableau) ; chaque montant non nul ouvre le DÉTAIL de sa case, qui
 * retombe exactement dessus.
 *
 * PRUDENCE (choix du serveur, rappelés à l'écran) : les créances clients en
 * retard sont montrées à part et hors du solde, sauf option ; les dettes en
 * retard tombent en semaine 1. La colonne « au-delà » est à part, pour
 * information. La TVA est une ESTIMATION, et l'écran le dit partout où elle
 * paraît.
 *
 * Une semaine qui passe sous le seuil d'alerte est signalée PAR LE TEXTE
 * (« sous le seuil », « découvert ») dans sa case, pas seulement en rouge.
 */
export default function Previsionnel({
    retards,
    onRetards,
    gestion,
    lienOperation,
    lienCharge,
}: {
    retards: 'exclure' | 'inclure';
    onRetards: (choix: 'exclure' | 'inclure') => void;
    gestion: boolean;
    lienOperation: (id: number) => string;
    lienCharge: (id: number) => string;
}) {
    const ids = useId();
    const [caseOuverte, setCaseOuverte] = useState<{ semaine: string; rubrique: string; quand?: string } | null>(null);
    const [reglages, setReglages] = useState(false);
    const [avis, setAvis] = useState<string | null>(null);

    const previsionnel = useQuery({
        queryKey: ['tresorerie', 'previsionnel', retards],
        queryFn: async () =>
            (await api.get<{ data: DonneesPrevisionnel }>('/tresorerie/previsionnel', { ...EN_FRANCAIS, params: { retards_clients: retards } }))
                .data.data,
        placeholderData: keepPreviousData,
    });
    const p = previsionnel.data;
    // Une semaine se nomme comme son en-tête de colonne : « semaine 4 (14–20 déc.) ».
    const ouvrir = (semaine: string, rubrique: string) => {
        const s = p?.semaines.find((x) => x.debut === semaine);
        setCaseOuverte({ semaine, rubrique, quand: s ? `semaine ${s.numero} (${plageSemaine(s.debut, s.fin)})` : undefined });
    };

    return (
        <section aria-labelledby="tresorerie-previsionnel" className="min-w-0 space-y-4">
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div className="min-w-0">
                    <h2 id="tresorerie-previsionnel" tabIndex={-1} className="text-lg font-semibold text-slate-900 focus:outline-none">
                        Prévisionnel sur 13 semaines
                    </h2>
                    {p && (
                        <p className="mt-0.5 text-sm text-slate-500">
                            Du lundi {dateFr(p.semaines[0].debut)} au dimanche {dateFr(p.semaines[p.semaines.length - 1].fin)} — montants en MAD
                        </p>
                    )}
                </div>
                {gestion && p && (
                    <button
                        type="button"
                        onClick={() => {
                            setAvis(null);
                            setReglages(true);
                        }}
                        className="rounded-md border border-slate-300 bg-white px-3 py-2 text-sm font-medium text-slate-700 transition hover:bg-slate-50"
                    >
                        Réglages du prévisionnel
                    </button>
                )}
            </div>

            {/* Toujours présente ET affichée (vide, sans marge) : une région d'état n'annonce que ce qui change en elle. */}
            <div role="status" className="empty:mb-0">
                {avis && (
                    <p className="flex flex-wrap items-center gap-x-3 gap-y-1 rounded-md bg-emerald-50 px-4 py-2 text-sm text-emerald-800">
                        <span className="min-w-0">{avis}</span>
                        <button
                            type="button"
                            onClick={() => setAvis(null)}
                            aria-label="Masquer ce message"
                            className="ms-auto rounded px-1.5 text-lg leading-none text-emerald-700 hover:bg-emerald-100"
                        >
                            <span aria-hidden>×</span>
                        </button>
                    </p>
                )}
            </div>

            {/* L'alerte, dite (polie) quand elle apparaît : au chargement, après
                un réglage du seuil, en comptant les retards. */}
            <div role="status" className="empty:mb-0">
                {p?.alerte && <BandeauAlerte alerte={p.alerte} />}
            </div>

            {previsionnel.isError ? (
                <div className="flex flex-wrap items-center gap-3 rounded-md bg-red-50 px-4 py-3 text-sm text-red-700">
                    Le prévisionnel n'a pas pu être calculé.
                    <button type="button" onClick={() => previsionnel.refetch()} className="font-medium underline">
                        Réessayer
                    </button>
                </div>
            ) : !p ? (
                <div aria-busy="true" className="space-y-3">
                    <p className="sr-only">Calcul du prévisionnel…</p>
                    <div className="h-20 animate-pulse rounded-xl bg-white shadow-sm" aria-hidden />
                    <div className="h-96 animate-pulse rounded-xl bg-white shadow-sm" aria-hidden />
                </div>
            ) : (
                <>
                    <div className="space-y-3 rounded-xl bg-white p-4 text-sm shadow-sm sm:p-5">
                        <p className="text-slate-700">
                            <span className="font-medium text-slate-900">Départ : {formatMAD(p.depart.solde)}</span> aujourd'hui (
                            {dateFr(p.depart.date)}) — banques {formatMAD(p.depart.banques)}, caisses {formatMAD(p.depart.caisses)}.
                        </p>
                        <p className="text-slate-600">
                            Seuil d'alerte : <span className="tabular-nums">{formatMAD(p.parametres.seuil_alerte)}</span>
                            {parseFloat(p.parametres.seuil_alerte) < 0 && ' (découvert autorisé)'} · TVA{' '}
                            {p.tva.actif ? `estimée (déclaration ${p.tva.periodicite})` : 'non projetée'}
                        </p>
                        <div className="flex items-start gap-2 border-t border-slate-100 pt-3">
                            <input
                                id={`${ids}-retards`}
                                type="checkbox"
                                checked={retards === 'inclure'}
                                onChange={(ev) => onRetards(ev.target.checked ? 'inclure' : 'exclure')}
                                aria-describedby={`${ids}-retards-aide`}
                                className="mt-0.5 size-4 shrink-0 accent-emerald-600"
                            />
                            <div className="min-w-0">
                                <label htmlFor={`${ids}-retards`} className="font-medium text-slate-800">
                                    Compter les créances en retard en semaine 1
                                </label>
                                <p id={`${ids}-retards-aide`} className="text-xs text-slate-500">
                                    Par prudence, les factures clients, effets et recettes échus ne sont pas dans le solde projeté : un retard ne dit
                                    pas quand l'argent viendra.
                                    {parseFloat(p.en_retard.encaissements.total) > 0 &&
                                        ` Aujourd'hui : ${formatMAD(p.en_retard.encaissements.total)} en retard.`}
                                </p>
                            </div>
                        </div>
                    </div>

                    <TableauSemaines
                        p={p}
                        ids={ids}
                        enCalcul={previsionnel.isFetching}
                        onOuvrir={ouvrir}
                    />

                    <div className="grid gap-4 lg:grid-cols-2">
                        <Retards p={p} onOuvrir={ouvrir} />
                        <AuDela p={p} onOuvrir={ouvrir} />
                    </div>

                    {parseFloat(p.informations.avoirs_non_imputes.montant) > 0 && (
                        <p className="rounded-md bg-slate-100 px-4 py-2 text-sm text-slate-700">
                            Avoirs clients non imputés : {formatMAD(p.informations.avoirs_non_imputes.montant)} (
                            {p.informations.avoirs_non_imputes.nombre} client{p.informations.avoirs_non_imputes.nombre > 1 ? 's' : ''}{' '}
                            créditeur{p.informations.avoirs_non_imputes.nombre > 1 ? 's' : ''}) — non projetés : rien ne dit s'ils seront remboursés ou
                            déduits d'une vente future.
                        </p>
                    )}

                    <Tva p={p} />
                </>
            )}

            {caseOuverte && (
                <DetailCase
                    key={`${caseOuverte.semaine}-${caseOuverte.rubrique}`}
                    semaine={caseOuverte.semaine}
                    rubrique={caseOuverte.rubrique}
                    retards={retards}
                    quand={caseOuverte.quand}
                    lienOperation={lienOperation}
                    lienCharge={lienCharge}
                    onFermer={() => setCaseOuverte(null)}
                />
            )}

            {reglages && p && (
                <ParametresPrevisionnel
                    initiales={p.parametres}
                    onFermer={() => setReglages(false)}
                    onEnregistres={(r) => {
                        setReglages(false);
                        setAvis(
                            `Réglages enregistrés : seuil d'alerte ${formatMAD(r.seuil_alerte)}, TVA ${
                                r.tva_previsionnel ? `estimée (déclaration ${r.tva_periodicite})` : 'non projetée'
                            }.`,
                        );
                    }}
                />
            )}
        </section>
    );
}

/** L'alerte : la première semaine dont le solde de fin passe sous le seuil, dite en toutes lettres. */
function BandeauAlerte({ alerte }: { alerte: NonNullable<DonneesPrevisionnel['alerte']> }) {
    const decouvert = parseFloat(alerte.solde_fin) < 0;

    return (
        <div className="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
            <p className="font-semibold">
                <span aria-hidden>⚠ </span>
                {decouvert ? 'Découvert prévu' : 'Trésorerie sous le seuil'} la semaine du {dateFr(alerte.debut)} au {dateFr(alerte.fin)} (semaine{' '}
                {alerte.semaine})
            </p>
            <p className="mt-0.5">
                Solde prévu en fin de semaine : <span className="font-medium tabular-nums">{formatMAD(alerte.solde_fin)}</span>, sous le seuil
                d'alerte de <span className="tabular-nums">{formatMAD(alerte.seuil)}</span>.
            </p>
        </div>
    );
}

/** Une ligne de montants : un bouton par case non nulle, qui ouvre son détail. */
function CasesRubrique({
    semaines,
    sens,
    cle,
    nom,
    onOuvrir,
}: {
    semaines: SemainePrevisionnel[];
    sens: SensPrevisionnel;
    cle: string;
    nom: string;
    onOuvrir: (semaine: string, rubrique: string) => void;
}) {
    return (
        <>
            {semaines.map((s) => {
                const valeur = (s[sens] as Record<string, string>)[cle];
                const nul = parseFloat(valeur) === 0;

                return (
                    // Positionnée : le texte lu (sr-only) reste dans la région défilante.
                    <td key={s.numero} className="relative whitespace-nowrap px-1.5 py-1 text-end tabular-nums">
                        {nul ? (
                            <>
                                <span aria-hidden className="pe-1.5 text-slate-300">
                                    —
                                </span>
                                <span className="sr-only">néant</span>
                            </>
                        ) : (
                            <button
                                type="button"
                                onClick={() => onOuvrir(s.debut, `${sens}.${cle}`)}
                                className="relative rounded px-1.5 py-1 text-slate-800 underline decoration-slate-300 decoration-dotted underline-offset-4 transition hover:bg-emerald-50 hover:text-emerald-800 hover:decoration-emerald-500"
                            >
                                <span className="sr-only">
                                    Détail {nom}, semaine {s.numero} :{' '}
                                </span>
                                {montantGrille(valeur)}
                            </button>
                        )}
                    </td>
                );
            })}
        </>
    );
}

/** La matrice des 13 semaines, dans sa région défilante. */
function TableauSemaines({
    p,
    ids,
    enCalcul,
    onOuvrir,
}: {
    p: DonneesPrevisionnel;
    ids: string;
    enCalcul: boolean;
    onOuvrir: (semaine: string, rubrique: string) => void;
}) {
    const seuil = parseFloat(p.parametres.seuil_alerte);
    const colonnes = p.semaines.length + 1;
    // Une rubrique sans aucun montant sur les 13 semaines n'a pas de ligne.
    const visibles = (sens: SensPrevisionnel) =>
        RUBRIQUES_PREVISIONNEL[sens].filter(([cle]) => p.semaines.some((s) => parseFloat((s[sens] as Record<string, string>)[cle]) !== 0));
    const masquees = (['encaissements', 'decaissements'] as const).flatMap((sens) =>
        RUBRIQUES_PREVISIONNEL[sens]
            .filter(([cle]) => !visibles(sens).some(([c]) => c === cle))
            .map(([, nom]) => `${nom}${sens === 'encaissements' ? ' (entrées)' : ' (sorties)'}`),
    );
    // Les en-têtes de ligne restent collés au bord de début quand les semaines défilent.
    const LIGNE = 'sticky start-0 z-10 min-w-36 px-3 py-1.5 text-start font-normal sm:min-w-48';
    const TOTAL = 'whitespace-nowrap px-3 py-1.5 text-end font-medium tabular-nums';

    const groupe = (sens: SensPrevisionnel, titre: string) => {
        const lignes = visibles(sens);

        return (
            <tbody>
                <tr className="bg-slate-50 *:border-t *:border-slate-200">
                    {/* L'intitulé du groupe reste lisible quand on fait défiler les semaines. */}
                    <th scope="rowgroup" colSpan={colonnes} className="px-0 py-1.5 text-start text-xs font-semibold uppercase tracking-wide text-slate-600">
                        <span className="sticky start-0 inline-block px-3">{titre}</span>
                    </th>
                </tr>
                {lignes.map(([cle, nom]) => (
                    <tr key={cle} className="*:border-t *:border-slate-100">
                        <th scope="row" className={`${LIGNE} bg-white text-slate-700`}>
                            {nom}
                        </th>
                        <CasesRubrique semaines={p.semaines} sens={sens} cle={cle} nom={nom} onOuvrir={onOuvrir} />
                    </tr>
                ))}
                <tr className="bg-slate-50 *:border-t *:border-slate-200">
                    <th scope="row" className={`${LIGNE} bg-slate-50 font-medium text-slate-900`}>
                        {sens === 'encaissements' ? 'Total des entrées' : 'Total des sorties'}
                    </th>
                    {p.semaines.map((s) => (
                        <td key={s.numero} className={`${TOTAL} text-slate-900`}>
                            {montantGrille(s[sens].total)}
                        </td>
                    ))}
                </tr>
            </tbody>
        );
    };

    return (
        <div className="min-w-0 rounded-xl bg-white shadow-sm">
            <div
                tabIndex={0}
                role="region"
                aria-labelledby={`${ids}-legende`}
                aria-busy={enCalcul}
                className={`overflow-x-auto rounded-xl focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-emerald-500 ${
                    enCalcul ? 'opacity-60 transition-opacity' : ''
                }`}
            >
                <table className="w-full border-separate border-spacing-0 text-sm">
                    <caption id={`${ids}-legende`} className="sr-only">
                        Prévisionnel de trésorerie par semaine, en MAD : solde de début, entrées et sorties prévues par rubrique, solde de fin
                    </caption>
                    <thead className="text-slate-600">
                        <tr>
                            <th scope="col" className="sticky start-0 z-20 bg-white px-3 py-2 text-start align-bottom text-xs font-medium text-slate-500">
                                Semaine
                            </th>
                            {p.semaines.map((s) => (
                                <th key={s.numero} scope="col" className="min-w-28 px-3 py-2 text-end align-bottom font-medium">
                                    <span className="block text-xs font-normal text-slate-500">
                                        S{s.numero}
                                        {s.numero === 1 && ' · en cours'}
                                    </span>
                                    {/* Isolée : « 23–29 nov. » se lit de gauche à droite même quand la page est retournée (arabe). */}
                                    <bdi className="block whitespace-nowrap text-slate-800">{plageSemaine(s.debut, s.fin)}</bdi>
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        <tr className="bg-slate-50 *:border-t *:border-slate-200">
                            <th scope="row" className={`${LIGNE} bg-slate-50 font-medium text-slate-700`}>
                                Solde de début
                            </th>
                            {p.semaines.map((s) => (
                                <td key={s.numero} className={`${TOTAL} font-normal text-slate-600`}>
                                    {montantGrille(s.solde_debut)}
                                </td>
                            ))}
                        </tr>
                    </tbody>
                    {groupe('encaissements', 'Entrées prévues')}
                    {groupe('decaissements', 'Sorties prévues')}
                    <tbody>
                        <tr className="bg-slate-100 *:border-t *:border-slate-300">
                            <th scope="row" className={`${LIGNE} bg-slate-100 font-semibold text-slate-900`}>
                                Solde de fin
                            </th>
                            {p.semaines.map((s) => {
                                const solde = parseFloat(s.solde_fin);
                                const sous = solde < seuil;

                                return (
                                    <td key={s.numero} className={`${TOTAL} align-top font-semibold ${sous ? 'text-red-700' : 'text-slate-900'}`}>
                                        {montantGrille(s.solde_fin)}
                                        {/* Le texte dit l'alerte : la couleur seule ne se lit pas partout. */}
                                        {sous && (
                                            <span className="block text-xs font-medium">
                                                <span aria-hidden>▼ </span>
                                                {solde < 0 ? 'découvert' : 'sous le seuil'}
                                            </span>
                                        )}
                                    </td>
                                );
                            })}
                        </tr>
                    </tbody>
                </table>
            </div>
            <p className="border-t border-slate-100 px-4 py-2 text-xs text-slate-500 sm:px-5">
                Chaque montant ouvre le détail de sa case.
                {masquees.length > 0 && ` Rien de prévu sur ces 13 semaines : ${masquees.join(', ')}.`}
            </p>
        </div>
    );
}

/** Un montant de rubrique hors grille (retards, au-delà) : le bouton porte le nom, le nombre et le montant. */
function LigneRubrique({
    cle,
    nom,
    retard,
    montant,
    onOuvrir,
}: {
    cle: string;
    nom: string;
    retard?: RetardRubrique;
    montant: string;
    onOuvrir: () => void;
}) {
    return (
        <li>
            <button
                type="button"
                onClick={onOuvrir}
                className="flex w-full flex-wrap items-baseline justify-between gap-x-3 rounded-md px-2 py-1.5 text-start text-sm transition hover:bg-emerald-50"
            >
                <span className="min-w-0 text-slate-700">
                    <span className="text-emerald-700 underline decoration-dotted underline-offset-4">{nom}</span>
                    {retard && <span className="text-xs text-slate-500"> · {nombreDe(cle, retard.nombre)}</span>}
                </span>
                <span className="tabular-nums text-slate-900">{formatMAD(montant)}</span>
            </button>
        </li>
    );
}

/** Ce qui est échu : les créances (hors solde par défaut) et les dettes (en semaine 1). */
function Retards({ p, onOuvrir }: { p: DonneesPrevisionnel; onOuvrir: (semaine: string, rubrique: string) => void }) {
    const liste = (sens: SensPrevisionnel) => {
        const retards = p.en_retard[sens] as unknown as Record<string, RetardRubrique>;

        return RUBRIQUES_PREVISIONNEL[sens].filter(([cle]) => retards[cle] && retards[cle].nombre > 0).map(([cle, nom]) => ({ cle, nom, r: retards[cle] }));
    };
    const creances = liste('encaissements');
    const dettes = liste('decaissements');

    return (
        <section aria-labelledby="previsionnel-retards" className="min-w-0 rounded-xl bg-white p-4 shadow-sm sm:p-5">
            <h3 id="previsionnel-retards" className="font-medium text-slate-900">
                En retard
            </h3>
            <div className="mt-3 space-y-4">
                <div>
                    <h4 className="text-sm font-medium text-slate-700">
                        Créances échues{' '}
                        <span className="font-normal text-slate-500">
                            — {p.en_retard.encaissements.inclus ? 'comptées en semaine 1' : 'hors du solde projeté'}
                        </span>
                    </h4>
                    {creances.length === 0 ? (
                        <p className="mt-1 text-sm text-slate-500">Aucune.</p>
                    ) : (
                        <ul className="mt-1 -mx-2">
                            {creances.map(({ cle, nom, r }) => (
                                <LigneRubrique key={cle} cle={cle} nom={nom} retard={r} montant={r.montant} onOuvrir={() => onOuvrir('en_retard', `encaissements.${cle}`)} />
                            ))}
                        </ul>
                    )}
                </div>
                <div>
                    <h4 className="text-sm font-medium text-slate-700">
                        Dettes échues <span className="font-normal text-slate-500">— comptées en semaine 1</span>
                    </h4>
                    {dettes.length === 0 ? (
                        <p className="mt-1 text-sm text-slate-500">Aucune.</p>
                    ) : (
                        <ul className="mt-1 -mx-2">
                            {dettes.map(({ cle, nom, r }) => (
                                <LigneRubrique key={cle} cle={cle} nom={nom} retard={r} montant={r.montant} onOuvrir={() => onOuvrir('en_retard', `decaissements.${cle}`)} />
                            ))}
                        </ul>
                    )}
                </div>
            </div>
            <p className="mt-3 text-xs text-slate-500">
                Charges et recettes récurrentes : retards des 12 derniers mois, depuis le {dateFr(p.informations.retards_charges_depuis)}.
            </p>
        </section>
    );
}

/** Après les 13 semaines : pour information, hors du solde. */
function AuDela({ p, onOuvrir }: { p: DonneesPrevisionnel; onOuvrir: (semaine: string, rubrique: string) => void }) {
    const lignes = (['encaissements', 'decaissements'] as const).flatMap((sens) =>
        RUBRIQUES_PREVISIONNEL[sens]
            .filter(([cle]) => parseFloat((p.au_dela[sens] as Record<string, string>)[cle]) !== 0)
            .map(([cle, nom]) => ({ sens, cle, nom, montant: (p.au_dela[sens] as Record<string, string>)[cle] })),
    );

    return (
        <section aria-labelledby="previsionnel-au-dela" className="min-w-0 rounded-xl bg-white p-4 shadow-sm sm:p-5">
            <h3 id="previsionnel-au-dela" className="font-medium text-slate-900">
                Au-delà du {dateFr(p.au_dela.debut)}
            </h3>
            <p className="mt-0.5 text-xs text-slate-500">
                Pour information, hors du solde projeté : les pièces échues plus tard. Charges récurrentes et TVA n'y sont pas projetées.
            </p>
            {lignes.length === 0 ? (
                <p className="mt-3 text-sm text-slate-500">Aucune pièce échue plus tard.</p>
            ) : (
                <ul className="mt-2 -mx-2">
                    {lignes.map(({ sens, cle, nom, montant }) => (
                        <LigneRubrique
                            key={`${sens}-${cle}`}
                            cle={cle}
                            nom={`${nom} (${sens === 'encaissements' ? 'entrée' : 'sortie'})`}
                            montant={montant}
                            onOuvrir={() => onOuvrir('au_dela', `${sens}.${cle}`)}
                        />
                    ))}
                </ul>
            )}
        </section>
    );
}

/** L'état d'une période de TVA, en mots. */
function etatTva(t: PeriodeTva): string {
    if (t.payee) return 'réglée';
    if (parseFloat(t.a_payer) > 0) return t.en_retard ? 'en retard' : t.close ? 'à payer' : 'en cours';
    if (parseFloat(t.net) < 0) return 'crédit';

    return '—';
}

/** Comment la TVA est estimée, période par période : repliée, sous le tableau. */
function Tva({ p }: { p: DonneesPrevisionnel }) {
    const ids = useId();
    if (!p.tva.actif) {
        return <p className="text-sm text-slate-500">TVA non projetée : le réglage du prévisionnel l'a désactivée.</p>;
    }
    // Les périodes où il s'est passé quelque chose.
    const periodes = p.tva.periodes.filter(
        (t) => [t.collectee, t.deductible, t.a_payer, t.credit_impute].some((m) => parseFloat(m) !== 0) || t.payee,
    );

    return (
        <details className="group min-w-0 rounded-xl bg-white shadow-sm">
            <summary className="cursor-pointer list-none px-4 py-3 font-medium text-slate-900 sm:px-5">
                <span aria-hidden className="me-1 inline-block transition group-open:rotate-90 rtl:-scale-x-100">
                    ▸
                </span>
                TVA : une estimation — comment elle est calculée
            </summary>
            <div className="space-y-3 border-t border-slate-100 px-4 py-3 text-sm sm:px-5">
                <p className="max-w-prose text-xs leading-relaxed text-slate-600">{p.tva.methode}</p>
                <p className="text-xs text-slate-600">
                    Déclaration {p.tva.periodicite}.{' '}
                    {p.tva.dernier_paiement ? `Dernier paiement de TVA lu au grand livre : ${dateFr(p.tva.dernier_paiement)}.` : 'Aucun paiement de TVA au grand livre.'}
                    {parseFloat(p.tva.credit_reporte) > 0 && ` Crédit de TVA reporté sur la suite : ${formatMAD(p.tva.credit_reporte)}.`}
                </p>
                {periodes.length === 0 ? (
                    <p className="text-slate-500">Aucune TVA au grand livre sur les périodes regardées.</p>
                ) : (
                    <div
                        tabIndex={0}
                        role="region"
                        aria-labelledby={`${ids}-tva`}
                        className="overflow-x-auto rounded-lg border border-slate-200 focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-500"
                    >
                        <table className="w-full text-sm">
                            <caption id={`${ids}-tva`} className="sr-only">
                                TVA estimée par période, en MAD
                            </caption>
                            <thead className="bg-slate-50 text-xs text-slate-500">
                                <tr>
                                    <th scope="col" className="px-3 py-1.5 text-start font-medium">Période</th>
                                    <th scope="col" className="px-3 py-1.5 text-start font-medium">Échéance</th>
                                    <th scope="col" className="px-3 py-1.5 text-end font-medium">Collectée</th>
                                    <th scope="col" className="px-3 py-1.5 text-end font-medium">Déductible</th>
                                    <th scope="col" className="px-3 py-1.5 text-end font-medium">Crédit imputé</th>
                                    <th scope="col" className="px-3 py-1.5 text-end font-medium">À payer</th>
                                    <th scope="col" className="px-3 py-1.5 text-start font-medium">État</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100">
                                {periodes.map((t) => (
                                    <tr key={t.periode}>
                                        <th scope="row" className="whitespace-nowrap px-3 py-1.5 text-start font-normal text-slate-800">
                                            {t.libelle}
                                        </th>
                                        <td className="whitespace-nowrap px-3 py-1.5 tabular-nums text-slate-600">{dateFr(t.echeance)}</td>
                                        <td className="whitespace-nowrap px-3 py-1.5 text-end tabular-nums">{montantGrille(t.collectee)}</td>
                                        <td className="whitespace-nowrap px-3 py-1.5 text-end tabular-nums">{montantGrille(t.deductible)}</td>
                                        <td className="whitespace-nowrap px-3 py-1.5 text-end tabular-nums">{montantGrille(t.credit_impute)}</td>
                                        <td className="whitespace-nowrap px-3 py-1.5 text-end font-medium tabular-nums">{montantGrille(t.a_payer)}</td>
                                        <td className={`whitespace-nowrap px-3 py-1.5 ${t.en_retard && !t.payee ? 'font-medium text-red-700' : 'text-slate-600'}`}>
                                            {etatTva(t)}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </div>
        </details>
    );
}
