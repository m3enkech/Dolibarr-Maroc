import type { ComponentType } from 'react';
import { Navigate, useLocation } from 'react-router-dom';
import OngletsPage from '@/components/OngletsPage';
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
 * trésorerie) — rendus par OngletsPage : pastilles repliables au bureau,
 * liste déroulante au téléphone, jamais de rangée qui défile. Chaque onglet garde le droit de son ancienne entrée de menu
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
            <OngletsPage
                etiquette={t('Réglages')}
                libelleListe={t('Section')}
                actif={courant.cle}
                onglets={onglets.map((o) => ({ cle: o.cle, libelle: t(o.label), vers: `/reglages?onglet=${o.cle}` }))}
            />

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
