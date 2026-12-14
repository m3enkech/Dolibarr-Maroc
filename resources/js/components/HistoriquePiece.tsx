import { Link } from 'react-router-dom';
import { formatDate, formatMAD } from '@/lib/format';
import { horodatage } from '@/components/Vue360';
import { ACHAT_TYPE_LABELS } from '@/pages/achats/common';
import { MODES_PAIEMENT, TYPE_LABELS } from '@/pages/ventes/common';
import type { AchatType, DocumentType } from '@/types';

/**
 * Une entrée du journal d'activité d'une pièce (GET …/historique, ou le bloc
 * `historique` de la vue 360). `origine: 'deduit'` : reconstituée de ce qui
 * est daté en base (pièce antérieure au journal) — on ne lui invente pas
 * d'auteur.
 */
export type EntreeHistorique = {
    id: number | null;
    action: string;
    date: string | null;
    utilisateur: { id: number | null; name: string | null } | null;
    detail: Record<string, unknown>;
    origine: 'journal' | 'deduit';
};

type Reference = { id: number; type: string; code: string };

const estReference = (v: unknown): v is Reference =>
    typeof v === 'object' && v !== null && 'id' in v && 'code' in v && 'type' in v;

/**
 * Le journal d'une pièce, du plus récent au plus ancien : quoi, quand (date
 * et heure du poste), qui. EN FRANÇAIS dans les deux langues, comme le reste
 * de la facturation.
 */
export default function HistoriquePiece({
    entrees,
    famille,
    typePiece,
}: {
    entrees: EntreeHistorique[];
    famille: 'vente' | 'achat';
    /** Le type de la pièce : un avoir se REMBOURSE, son argent sort. */
    typePiece?: string;
}) {
    const avoir = typePiece === 'avoir';
    const libelleType = (type: string) =>
        famille === 'achat' ? (ACHAT_TYPE_LABELS[type as AchatType] ?? type) : (TYPE_LABELS[type as DocumentType] ?? type);
    const lien = (r: Reference) => (
        <Link to={`/${famille === 'achat' ? 'achats' : 'ventes'}/${r.id}`} className="font-medium text-emerald-700 hover:underline">
            {libelleType(r.type).toLowerCase()} {r.code}
        </Link>
    );

    const phrase = (e: EntreeHistorique) => {
        const d = e.detail ?? {};
        const vers = estReference(d.vers) ? d.vers : null;
        const par = estReference(d.par) ? d.par : null;
        const source = estReference(d.source) ? d.source : null;

        switch (e.action) {
            case 'cree':
                return source ? <>Créée depuis {lien(source)}</> : 'Créée';
            case 'valide':
                return 'Validée';
            case 'accepte':
                // Écrite à la transformation d'un devis jamais accepté : le
                // client n'a rien dit, on ne le lui prête pas.
                return d.par_conversion ? 'Acceptée (à la transformation)' : 'Acceptée par le client';
            case 'refuse':
                return 'Refusée par le client';
            case 'converti':
                return vers ? (
                    <>
                        {d.partielle ? 'Livraison partielle : ' : 'Transformée en '}
                        {lien(vers)}
                    </>
                ) : (
                    'Transformée'
                );
            case 'livre':
                return par ? <>Livrée par {lien(par)}</> : 'Livrée';
            case 'recu':
                return par ? <>Reçue par {lien(par)}</> : 'Reçue';
            case 'facture':
                return par ? <>Facturée par {lien(par)}</> : 'Facturée';
            case 'paiement': {
                const mode = typeof d.mode === 'string' ? (MODES_PAIEMENT[d.mode] ?? d.mode) : null;
                return (
                    <>
                        {avoir ? 'Remboursement' : 'Règlement'} de <span className="tabular-nums">{formatMAD(String(d.montant ?? ''))}</span>
                        {mode && ` (${mode.toLowerCase()})`}
                        {typeof d.date_paiement === 'string' && ` du ${formatDate(d.date_paiement)}`}
                    </>
                );
            }
            case 'paye':
                return avoir ? 'Remboursé' : 'Soldée';
            case 'relance':
                return (
                    <>
                        Relance niveau {String(d.niveau ?? '?')}
                        {d.canal ? ` (${String(d.canal)})` : ''}
                        {typeof d.destinataire === 'string' && d.destinataire !== '' && (
                            <>
                                {' '}
                                au <span dir="ltr">{d.destinataire}</span>
                            </>
                        )}
                    </>
                );
            case 'envoi_whatsapp':
                return (
                    <>
                        Envoyée par WhatsApp
                        {typeof d.destinataire === 'string' && d.destinataire !== '' && (
                            <>
                                {' '}
                                au <span dir="ltr">{d.destinataire}</span>
                            </>
                        )}
                        {d.type === 'relance' && ' (relance)'}
                    </>
                );
            case 'supprime':
                return 'Supprimée';
            default:
                return e.action;
        }
    };

    if (entrees.length === 0) {
        return <p className="text-sm text-slate-400">Aucune activité enregistrée.</p>;
    }

    return (
        <ol className="relative space-y-3 border-s border-slate-200 ps-4">
            {entrees.map((e, i) => (
                <li key={e.id ?? `d-${i}`} className="relative text-sm">
                    <span
                        aria-hidden="true"
                        className="absolute -start-[1.375rem] top-0.5 flex size-3 items-center justify-center rounded-full bg-white text-[0.625rem] leading-none text-emerald-700 ring-2 ring-emerald-600"
                     />
                    <p className="text-slate-800">
                        {phrase(e)}
                        {e.detail?.origine === 'portail' && <span className="text-slate-500"> — portail client</span>}
                        {e.detail?.reprise === 'zoho_books' && <span className="text-slate-500"> — reprise Zoho Books</span>}
                    </p>
                    <p className="text-xs text-slate-500">
                        <time dateTime={e.date ?? undefined} className="tabular-nums">
                            {e.date ? horodatage(e.date) : 'date inconnue'}
                        </time>
                        {e.utilisateur?.name && ` · ${e.utilisateur.name}`}
                        {e.origine === 'deduit' && (
                            <span title="Reconstitué à partir des dates enregistrées : la pièce est antérieure au journal.">
                                {' '}
                                · reconstitué
                            </span>
                        )}
                    </p>
                </li>
            ))}
        </ol>
    );
}
