import { Outlet, useLocation, useNavigate, useParams } from 'react-router-dom';
import { usePortailAuth } from '@/lib/portail-auth';
import { useT } from '@/lib/langue';
import SelecteurLangue from '@/components/SelecteurLangue';
import OngletsPage from '@/components/OngletsPage';

/**
 * Coquille du portail acheteur. Volontairement différente de l'ERP : pas de
 * barre latérale de modules, une navigation courte, et une mise en page pensée
 * pour un téléphone — un épicier commande depuis son comptoir.
 */
export default function PortailLayout() {
    const { acheteur, deconnexion } = usePortailAuth();
    const { grossiste } = useParams();
    const navigate = useNavigate();
    const t = useT();
    const { pathname } = useLocation();
    // La section : le segment qui suit le grossiste (`/portail/g/commandes/12` → commandes).
    const section = pathname.split('/')[3] ?? '';

    return (
        <div className="min-h-screen bg-slate-50">
            <header className="sticky top-0 z-20 border-b border-slate-200 bg-white">
                <div className="mx-auto flex max-w-5xl items-center justify-between gap-3 px-4 py-3">
                    <button
                        onClick={() => navigate('/portail')}
                        className="flex items-center gap-2 text-start"
                    >
                        <span className="flex h-9 w-9 items-center justify-center rounded-lg bg-emerald-600 text-sm font-bold text-white">
                            ⌁
                        </span>
                        <span>
                            <span className="block text-sm font-semibold text-slate-900">
                                {t('Espace client')}
                            </span>
                            <span className="block text-xs text-slate-500">{acheteur?.name}</span>
                        </span>
                    </button>

                    <div className="flex items-center gap-2">
                        <SelecteurLangue />
                        <button
                            onClick={() => deconnexion().then(() => navigate('/portail/connexion'))}
                            className="rounded-lg border border-slate-300 px-3 py-1.5 text-sm text-slate-600 transition hover:bg-slate-50"
                        >
                            {t('Se déconnecter')}
                        </button>
                    </div>
                </div>

                {/* Navigation propre à un grossiste : n'apparaît qu'une fois choisi. */}
                {grossiste && (
                    // Pastilles repliables au bureau, liste déroulante au
                    // téléphone (OngletsPage) : plus de rangée qui défile sous
                    // l'en-tête collant.
                    <OngletsPage
                        etiquette={t('Espace client')}
                        libelleListe={t('Section')}
                        className="mx-auto max-w-5xl px-4 pb-2"
                        actif={section}
                        onglets={[
                            { cle: 'catalogue', libelle: t('Catalogue'), vers: `/portail/${grossiste}/catalogue` },
                            { cle: 'commandes', libelle: t('Mes commandes'), vers: `/portail/${grossiste}/commandes` },
                            { cle: 'factures', libelle: t('Mes factures'), vers: `/portail/${grossiste}/factures` },
                            { cle: 'compte', libelle: t('Mon compte'), vers: `/portail/${grossiste}/compte` },
                            { cle: 'grossistes', libelle: t('Changer de grossiste'), vers: '/portail' },
                        ]}
                    />
                )}
            </header>

            <main className="mx-auto max-w-5xl px-4 py-6">
                <Outlet />
            </main>
        </div>
    );
}
