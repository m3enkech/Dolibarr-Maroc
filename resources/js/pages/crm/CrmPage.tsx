import { useState } from 'react';
import Activites from '@/pages/crm/Activites';
import CrmStats from '@/pages/crm/CrmStats';
import Opportunites from '@/pages/crm/Opportunites';
import { useT } from '@/lib/langue';
import OngletsPage from '@/components/OngletsPage';

const TABS = [
    { key: 'pipeline', label: 'Pipeline' },
    { key: 'activites', label: 'Activités' },
    { key: 'stats', label: 'Statistiques' },
] as const;

type TabKey = (typeof TABS)[number]['key'];

export default function CrmPage() {
    const t = useT();
    const [tab, setTab] = useState<TabKey>('pipeline');

    return (
        <div className="space-y-4">
            <div>
                <h1 className="text-xl font-semibold text-slate-900">CRM</h1>
                <p className="mt-1 text-sm text-slate-500">
                    {t("Pilotez votre activité commerciale : pipeline d'opportunités et suivi des interactions")}
                </p>
            </div>

            <OngletsPage
                etiquette={t('Sections du CRM')}
                libelleListe={t('Section')}
                actif={tab}
                onChoisir={(cle) => setTab(cle as TabKey)}
                onglets={TABS.map(({ key, label }) => ({ cle: key, libelle: t(label) }))}
            />

            {tab === 'pipeline' && <Opportunites />}
            {tab === 'activites' && <Activites />}
            {tab === 'stats' && <CrmStats />}
        </div>
    );
}
