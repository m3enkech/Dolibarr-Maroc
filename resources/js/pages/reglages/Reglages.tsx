import type { ComponentType } from 'react';
import { Link, Navigate, useLocation } from 'react-router-dom';
import { useT } from '@/lib/langue';
import { ongletsReglages, useVisibilite, type CleOnglet } from '@/lib/navigation';
import Abonnement from '@/pages/abonnement/Abonnement';
import Equipe from '@/pages/equipe/Equipe';
import Parametres from '@/pages/Parametres';

const ECRANS: Record<CleOnglet, ComponentType> = {
    parametres: Parametres,
    equipe: Equipe,
    abonnement: Abonnement,
};

/**
 * Réglages : Paramètres, Équipe et Mon abonnement, qui occupaient trois
 * entrées du menu, réunis sous une seule — ce qu'on règle une fois ne doit pas
 * disputer la place à ce qu'on fait tous les jours.
 *
 * L'onglet est dans l'URL (`?onglet=equipe`) : un lien copié, un signet ou un
 * retour arrière rouvrent le même écran. Ce sont donc des LIENS, marqués
 * aria-current="page", et non des onglets ARIA : le guide « tabs » réserve
 * tablist/tab à ce qui ne change pas d'adresse (même choix que la
 * trésorerie). Chaque onglet garde le droit de son ancienne entrée de menu
 * (Paramètres et Équipe : écriture) ; un onglet interdit demandé par
 * l'adresse ouvre le premier permis.
 *
 * Pas de titre propre : chaque écran garde son <h1> (« Équipe »…), et le fil
 * d'Ariane dit déjà « Réglages › Équipe ». Un second <h1> au-dessus en ferait
 * deux sur la page.
 */
export default function Reglages() {
    const t = useT();
    const { search } = useLocation();
    const visible = useVisibilite();
    const { onglets, courant } = ongletsReglages(visible, search);
    const Ecran = ECRANS[courant.cle];

    return (
        <div className="space-y-6">
            {/* Une seule rangée, qui défile si elle ne tient pas (téléphone, arabe) : jamais sur deux lignes. */}
            <nav aria-label={t('Réglages')} className="-mx-4 overflow-x-auto px-4 sm:mx-0 sm:px-0">
                <ul className="flex min-w-max gap-1 border-b border-slate-200">
                    {onglets.map((o) => (
                        <li key={o.cle}>
                            <Link
                                to={`/reglages?onglet=${o.cle}`}
                                aria-current={o.cle === courant.cle ? 'page' : undefined}
                                // Le soulignement de l'onglet ouvert est une BORDURE (sur un
                                // pseudo-élément) : il reste visible en couleurs forcées, où
                                // fond et ombre disparaissent — et la couleur seule ne
                                // suffirait pas à le distinguer.
                                className="relative flex min-h-10 items-center whitespace-nowrap px-3 text-sm text-slate-600 transition-colors hover:text-slate-900 pointer-coarse:min-h-11! aria-[current=page]:font-medium aria-[current=page]:text-emerald-700 aria-[current=page]:after:absolute aria-[current=page]:after:inset-x-0 aria-[current=page]:after:-bottom-px aria-[current=page]:after:border-b-2 aria-[current=page]:after:border-emerald-600"
                            >
                                {t(o.label)}
                            </Link>
                        </li>
                    ))}
                </ul>
            </nav>

            <Ecran />
        </div>
    );
}

/**
 * Les anciennes adresses (/parametres, /equipe, /abonnement) : liens
 * existants, signets, historique. Elles mènent à l'onglet correspondant, en
 * gardant les autres paramètres, et REMPLACENT l'entrée d'historique — sinon
 * « retour » ramènerait sur la redirection, qui renverrait aussitôt en avant.
 */
export function VersReglages({ onglet }: { onglet: CleOnglet }) {
    const { search, hash } = useLocation();
    const params = new URLSearchParams(search);
    params.set('onglet', onglet);

    return <Navigate to={`/reglages?${params.toString()}${hash}`} replace />;
}
