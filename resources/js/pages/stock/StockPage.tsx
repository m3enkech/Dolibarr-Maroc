import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { api } from '@/lib/api';
import Alertes from '@/pages/stock/Alertes';
import Entrepots from '@/pages/stock/Entrepots';
import Inventaires from '@/pages/stock/Inventaires';
import StockMouvements from '@/pages/stock/StockMouvements';
import StockNiveaux from '@/pages/stock/StockNiveaux';
import Transferts from '@/pages/stock/Transferts';
import type { Entrepot } from '@/types';
import { useT } from '@/lib/langue';
import OngletsPage from '@/components/OngletsPage';

const TABS = [
    { key: 'niveaux', label: 'Niveaux' },
    { key: 'mouvements', label: 'Mouvements' },
    { key: 'transferts', label: 'Transferts' },
    { key: 'alertes', label: 'Réappro' },
    { key: 'inventaire', label: 'Inventaire' },
    { key: 'entrepots', label: 'Entrepôts' },
] as const;

type TabKey = (typeof TABS)[number]['key'];

export default function StockPage() {
    const t = useT();
    const [tab, setTab] = useState<TabKey>('niveaux');

    const { data: entrepots } = useQuery({
        queryKey: ['entrepots'],
        queryFn: async () => {
            const { data } = await api.get<{ data: Entrepot[] }>('/stock/entrepots');
            return data.data;
        },
    });

    return (
        <div className="space-y-4">
            <div>
                <h1 className="text-xl font-semibold text-slate-900">{t('Stock')}</h1>
                <p className="mt-1 text-sm text-slate-500">
                    Niveaux, mouvements, transferts, réapprovisionnement et inventaire — les factures validées
                    sortent le stock automatiquement
                </p>
            </div>

            <OngletsPage
                etiquette={t('Sections du stock')}
                libelleListe={t('Section')}
                actif={tab}
                onChoisir={(cle) => setTab(cle as TabKey)}
                onglets={TABS.map(({ key, label }) => ({ cle: key, libelle: t(label) }))}
            />

            {tab === 'niveaux' && <StockNiveaux entrepots={entrepots ?? []} />}
            {tab === 'mouvements' && <StockMouvements entrepots={entrepots ?? []} />}
            {tab === 'transferts' && <Transferts entrepots={entrepots ?? []} />}
            {tab === 'alertes' && <Alertes entrepots={entrepots ?? []} />}
            {tab === 'inventaire' && <Inventaires entrepots={entrepots ?? []} />}
            {tab === 'entrepots' && <Entrepots entrepots={entrepots ?? []} />}
        </div>
    );
}
