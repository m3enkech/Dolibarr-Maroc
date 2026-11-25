import { useId, type ReactNode } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Link } from 'react-router-dom';
import Surcouche from '@/components/Surcouche';
import { api } from '@/lib/api';
import { useAuth } from '@/lib/auth';
import { formatMAD } from '@/lib/format';
import { dateFr, EN_FRANCAIS, nomRubrique, plageSemaine } from '@/pages/tresorerie/commun';
import { EntetePanneau } from '@/pages/tresorerie/useErreursFormulaire';
import type { DetailPrevisionnel, LignePrevisionnel } from '@/types';

/** Les rubriques dont un retard est une CRÉANCE : hors du solde, sauf demande. */
const CREANCES = ['encaissements.clients', 'encaissements.effets', 'encaissements.recurrentes'];

/**
 * Le détail d'une case du prévisionnel : les pièces, échéances et écritures
 * qui la composent, chacune avec son montant, sa date et de quoi l'ouvrir.
 *
 * LE TOTAL RETOMBE SUR LA CASE : le serveur recalcule les mêmes lignes et les
 * filtre (PrevisionnelService::detail) ; le panneau ne fait aucun calcul.
 *
 * Une case d'une semaine, les retards d'une rubrique (« en_retard » : tous,
 * comptés ou non dans le solde) ou ce qui tombe au-delà des 13 semaines
 * (« au_dela »).
 *
 * Un lien vers une autre pièce de la trésorerie (opération, charge) reste sur
 * la page : le panneau se ferme d'abord, le détail suivant s'ouvre à sa place.
 */
export default function DetailCase({
    semaine,
    rubrique,
    retards,
    quand: quandConnu,
    lienOperation,
    lienCharge,
    onFermer,
}: {
    /** Le lundi d'une des 13 semaines, « en_retard » ou « au_dela ». */
    semaine: string;
    rubrique: string;
    /** « semaine 4 (14–20 déc.) » : le titre ne change pas quand le détail arrive. */
    quand?: string;
    retards: 'exclure' | 'inclure';
    lienOperation: (id: number) => string;
    lienCharge: (id: number) => string;
    onFermer: () => void;
}) {
    const { can } = useAuth();
    const base = useId();
    const titre = `${base}-titre`;
    const nom = nomRubrique(rubrique);

    const detail = useQuery({
        queryKey: ['tresorerie', 'previsionnel-detail', semaine, rubrique, retards],
        queryFn: async () =>
            (
                await api.get<{ data: DetailPrevisionnel }>('/tresorerie/previsionnel/detail', {
                    ...EN_FRANCAIS,
                    params: { semaine, rubrique, retards_clients: retards },
                })
            ).data.data,
    });
    const d = detail.data;

    const quand =
        quandConnu ??
        (semaine === 'en_retard'
            ? 'en retard'
            : semaine === 'au_dela'
              ? 'au-delà des 13 semaines'
              : d && typeof d.semaine === 'object'
                ? `semaine ${d.semaine.numero} (${plageSemaine(d.semaine.debut, d.semaine.fin)})`
                : `semaine du ${dateFr(semaine)}`);
    const horsSolde = semaine === 'au_dela' || (semaine === 'en_retard' && CREANCES.includes(rubrique) && retards === 'exclure');

    /** Le lien d'une ligne, selon les droits : sans droit, le code reste lisible, sans lien. */
    const lien = (l: LignePrevisionnel, texte: ReactNode): ReactNode => {
        const cible = l.lien;
        if (!cible) return texte;
        const classe = 'text-emerald-700 hover:underline';
        switch (cible.type) {
            case 'vente':
                return can('ventes') ? <Link to={`/ventes/${cible.id}`} className={classe}>{texte}</Link> : texte;
            case 'achat':
                return can('achats') ? <Link to={`/achats/${cible.id}`} className={classe}>{texte}</Link> : texte;
            case 'effet':
                return can('effets') ? <Link to="/effets" className={classe}>{texte}</Link> : texte;
            case 'tiers':
                // Un solde d'ouverture n'a pas de pièce : la fiche du tiers le porte.
                return can('tiers') ? <Link to={`/tiers/${cible.id}`} className={classe}>{texte}</Link> : texte;
            case 'ecriture':
                return <Link to="/compta?section=ecritures" className={classe}>{texte}</Link>;
            case 'operation':
                // Même page : ce panneau se ferme, le détail de l'opération s'ouvre.
                return (
                    <Link to={lienOperation(cible.id)} onClick={onFermer} className={classe}>
                        {texte}
                    </Link>
                );
            case 'charge':
                return (
                    <Link to={lienCharge(cible.id)} onClick={onFermer} className={classe}>
                        {texte}
                    </Link>
                );
        }
    };

    return (
        <Surcouche onFermer={onFermer} etiquettePar={titre}>
            <div lang="fr" className="relative">
                <EntetePanneau
                    id={titre}
                    titre={`${nom ? nom.nom : rubrique} — ${quand}`}
                    sousTitre={nom ? (nom.sens === 'encaissements' ? 'Encaissements prévus' : 'Décaissements prévus') : undefined}
                    onFermer={onFermer}
                />

                {nom && (
                    <p className="mt-3 text-xs leading-relaxed text-slate-500">
                        {nom.aide}
                        {/* La semaine 1 porte aussi ce qui est échu et compté. */}
                        {d && typeof d.semaine === 'object' && d.semaine.numero === 1 && d.lignes.some((l) => l.en_retard) && (
                            <span className="block">La semaine en cours compte aussi ce qui est échu : les lignes « en retard ».</span>
                        )}
                    </p>
                )}
                {horsSolde && (
                    <p className="mt-2 rounded-md bg-amber-50 px-3 py-2 text-xs text-amber-900">
                        {semaine === 'au_dela'
                            ? 'Pour information : ces montants tombent après les 13 semaines, ils ne sont pas dans le solde projeté.'
                            : "Par prudence, ces créances en retard ne sont pas comptées dans le solde projeté (un retard ne dit pas quand l'argent viendra). L'option « Compter les créances en retard » les met en semaine 1."}
                    </p>
                )}

                {detail.isError ? (
                    <p className="mt-4 rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">
                        Le détail n'a pas pu être chargé.{' '}
                        <button type="button" onClick={() => detail.refetch()} className="font-medium underline">
                            Réessayer
                        </button>
                    </p>
                ) : !d ? (
                    <p className="mt-4 text-sm text-slate-400">Chargement…</p>
                ) : d.lignes.length === 0 ? (
                    <p className="mt-4 text-sm text-slate-500">Rien dans cette case.</p>
                ) : (
                    <>
                        <ul className="mt-4 divide-y divide-slate-100 rounded-lg border border-slate-200 text-sm">
                            {d.lignes.map((l, i) => {
                                const montant = parseFloat(l.montant);

                                return (
                                    <li key={`${l.type}-${l.id ?? 'x'}-${l.code ?? i}`} className="px-3 py-2.5">
                                        <div className="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5">
                                            <span className="min-w-0 break-words font-medium text-slate-800">{lien(l, l.libelle ?? l.code ?? '—')}</span>
                                            <span className={`shrink-0 tabular-nums ${montant < 0 ? 'text-amber-700' : 'text-slate-900'}`}>
                                                {formatMAD(l.montant)}
                                            </span>
                                        </div>
                                        <div className="mt-0.5 flex flex-wrap gap-x-2 gap-y-0.5 text-xs text-slate-500">
                                            {l.tiers && <span>{l.tiers.name}</span>}
                                            {l.echeance_origine && (
                                                <span>
                                                    {l.type === 'ecriture' || l.type === 'solde_ouverture' ? 'datée du' : 'échéance'}{' '}
                                                    {dateFr(l.echeance_origine)}
                                                </span>
                                            )}
                                            {l.date_prevue !== l.echeance_origine && <span>attendue le {dateFr(l.date_prevue)}</span>}
                                            {l.en_retard && <span className="font-medium text-red-700">en retard</span>}
                                            {l.estimation && <span className="font-medium text-amber-700">estimation</span>}
                                            {montant < 0 && <span className="text-amber-700">ajustement en moins</span>}
                                        </div>
                                        {l.calcul && (
                                            <p className="mt-1 text-xs tabular-nums text-slate-500">
                                                TTC {formatMAD(l.calcul.total_ttc)}
                                                {parseFloat(l.calcul.regle) !== 0 && ` − réglé ${formatMAD(l.calcul.regle)}`}
                                                {parseFloat(l.calcul.effets) !== 0 && ` − tiré en effet ${formatMAD(l.calcul.effets)}`}
                                                {parseFloat(l.calcul.avoirs_imputes) !== 0 && ` − avoirs ${formatMAD(l.calcul.avoirs_imputes)}`}
                                            </p>
                                        )}
                                    </li>
                                );
                            })}
                        </ul>
                        <p className="mt-3 flex flex-wrap items-baseline justify-between gap-x-3 border-t border-slate-200 pt-3 text-sm font-medium text-slate-900">
                            <span>
                                Total · {d.lignes.length} ligne{d.lignes.length > 1 ? 's' : ''}
                            </span>
                            <span className="tabular-nums">{formatMAD(d.total)}</span>
                        </p>
                    </>
                )}
            </div>
        </Surcouche>
    );
}
