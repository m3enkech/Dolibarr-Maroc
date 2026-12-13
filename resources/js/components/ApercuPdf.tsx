import { useEffect, useRef, useState } from 'react';
import { api } from '@/lib/api';
import { useMediaQuery } from '@/lib/useMediaQuery';

/**
 * Version d'une pièce pour l'aperçu : sa date de mise à jour ET ses
 * règlements. Le PDF d'une facture imprime les règlements et le reste dû, mais
 * un règlement (partiel) s'enregistre sans toucher la pièce : avec la seule
 * date, l'aperçu — et ce qu'on en imprime — restait celui d'avant.
 */
export function versionPiece(doc: { updated_at: string; paiements?: { id: number; montant: string }[] }): string {
    return [doc.updated_at, ...(doc.paiements ?? []).map((p) => `${p.id}:${p.montant}`)].join('|');
}

/**
 * Aperçu du PDF d'une pièce, DANS la fiche (onglet « Aperçu PDF »).
 *
 * Le PDF est derrière l'API, authentifiée par jeton Bearer : une <iframe> ne
 * peut pas l'envoyer. On le récupère donc avec le jeton (axios, réponse en
 * blob, `?affichage=inline`), puis l'<iframe> affiche une adresse `blob:` —
 * même origine, révoquée quand l'aperçu disparaît (pas de fuite mémoire d'un
 * PDF par pièce consultée).
 *
 * L'<iframe> porte un `title` qui dit ce qu'elle contient (son nom
 * accessible), et son défilement n'est pas bridé (zoom, grands caractères).
 *
 * Sur un téléphone, pas de visionneuse PDF intégrée fiable (Chrome Android
 * n'en a pas : `navigator.pdfViewerEnabled === false`) : à la place de
 * l'<iframe>, « Ouvrir le PDF » (nouvel onglet, visionneuse du système) et
 * « Télécharger ».
 *
 * L'état de chargement est annoncé (région polie), l'échec aussi (alerte),
 * avec un bouton pour réessayer.
 *
 * Écran de facturation, resté en français par décision : pas de t() ici.
 */
export default function ApercuPdf({
    chemin,
    nomFichier,
    titre,
    version,
    actif,
}: {
    /** Adresse de l'API qui rend le PDF (`/ventes/documents/12/pdf`). */
    chemin: string;
    /** Nom du fichier téléchargé (`FA-2026-00012.pdf`). */
    nomFichier: string;
    /** Nom accessible de l'<iframe> (« Aperçu PDF de la facture FA-… »). */
    titre: string;
    /** Change quand la pièce change (voir versionPiece) : le PDF est relu. */
    version: string;
    /** L'onglet est-il affiché ? Rien n'est chargé tant qu'il ne l'a jamais été. */
    actif: boolean;
}) {
    const iframe = useRef<HTMLIFrameElement>(null);
    // Chargé une première fois à l'affichage de l'onglet, puis gardé : revenir
    // sur l'onglet ne relance pas le rendu PDF du serveur.
    const [demande, setDemande] = useState(actif);
    if (actif && !demande) setDemande(true);

    const [essai, setEssai] = useState(0);
    const [etat, setEtat] = useState<{ statut: 'attente' | 'chargement' | 'pret' | 'erreur'; url?: string }>({
        statut: 'attente',
    });

    const pdfViewer = typeof navigator !== 'undefined' ? (navigator as Navigator & { pdfViewerEnabled?: boolean }).pdfViewerEnabled : undefined;
    const petitTactile = useMediaQuery('(pointer: coarse) and (max-width: 47.99rem)');
    const sansVisionneuse = pdfViewer === false || petitTactile;

    useEffect(() => {
        if (!demande) return;

        let annule = false;
        let url: string | null = null;
        setEtat({ statut: 'chargement' });

        api.get<Blob>(chemin, { params: { affichage: 'inline' }, responseType: 'blob' })
            .then((reponse) => {
                if (annule) return;
                url = URL.createObjectURL(new Blob([reponse.data], { type: 'application/pdf' }));
                setEtat({ statut: 'pret', url });
            })
            .catch(() => {
                if (!annule) setEtat({ statut: 'erreur' });
            });

        // Démontage, autre pièce, nouvelle version : l'ancienne adresse blob
        // est libérée.
        return () => {
            annule = true;
            if (url) URL.revokeObjectURL(url);
        };
    }, [demande, chemin, version, essai]);

    const imprimer = () => {
        // Même origine (blob:) : la fenêtre de l'<iframe> s'imprime. Sinon
        // (navigateur qui refuse), l'onglet du PDF, où l'on imprime à la main.
        try {
            iframe.current?.contentWindow?.focus();
            iframe.current?.contentWindow?.print();
        } catch {
            if (etat.url) window.open(etat.url, '_blank', 'noopener');
        }
    };

    const bouton =
        'inline-flex items-center gap-1.5 rounded-md border border-slate-300 bg-white px-3 py-1.5 text-sm font-medium text-slate-700 transition hover:bg-slate-50';
    const principal =
        'inline-flex items-center gap-1.5 rounded-md bg-emerald-600 px-3 py-1.5 text-sm font-medium text-white transition hover:bg-emerald-700';

    return (
        <div className="space-y-3">
            {/* Toujours présentes, seul leur texte change : une région qui naît
                avec son message n'est pas lue partout. */}
            <p role="status" className="sr-only">
                {etat.statut === 'chargement' ? 'Chargement de l’aperçu PDF…' : etat.statut === 'pret' ? 'Aperçu PDF prêt.' : ''}
            </p>
            <div role="alert" className="empty:hidden">
                {etat.statut === 'erreur' && (
                    <div className="flex flex-wrap items-center justify-between gap-2 rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">
                        <span>Le PDF n’a pas pu être chargé. Vérifiez la connexion, puis réessayez.</span>
                        <button type="button" onClick={() => setEssai((n) => n + 1)} className={bouton}>
                            Réessayer
                        </button>
                    </div>
                )}
            </div>

            {etat.statut === 'pret' && etat.url && (
                <div className="flex flex-wrap items-center gap-2">
                    {sansVisionneuse ? (
                        <a href={etat.url} target="_blank" rel="noopener" className={principal}>
                            Ouvrir le PDF
                        </a>
                    ) : (
                        <button type="button" onClick={imprimer} className={bouton}>
                            <span aria-hidden="true">🖨</span> Imprimer
                        </button>
                    )}
                    <a href={etat.url} download={nomFichier} className={bouton}>
                        <span aria-hidden="true">⬇</span> Télécharger
                    </a>
                    {!sansVisionneuse && (
                        <a href={etat.url} target="_blank" rel="noopener" className={bouton}>
                            Ouvrir dans un onglet
                        </a>
                    )}
                </div>
            )}

            {etat.statut === 'chargement' && (
                <div aria-hidden="true" className="flex h-64 items-center justify-center rounded-lg border border-dashed border-slate-300 bg-slate-50 text-sm text-slate-500">
                    Chargement de l’aperçu…
                </div>
            )}

            {etat.statut === 'pret' && etat.url && !sansVisionneuse && (
                <iframe
                    ref={iframe}
                    title={titre}
                    src={etat.url}
                    className="block h-[80vh] min-h-[32rem] w-full rounded-lg border border-slate-200 bg-slate-100"
                />
            )}

            {etat.statut === 'pret' && sansVisionneuse && (
                <p className="rounded-lg bg-slate-50 px-3 py-3 text-sm text-slate-600">
                    Ce navigateur n’affiche pas les PDF dans la page : ouvrez-le dans la visionneuse du téléphone, ou
                    téléchargez-le.
                </p>
            )}
        </div>
    );
}
