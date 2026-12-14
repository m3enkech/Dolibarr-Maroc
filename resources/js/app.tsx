import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { BrowserRouter, Navigate, Outlet, Route, Routes, useLocation } from 'react-router-dom';
import { AuthProvider, RequireAuth } from '@/lib/auth';
import { LangueProvider } from '@/lib/langue';
import { ConfirmationProvider } from '@/components/Confirmation';
import Layout from '@/components/Layout';
import Landing from '@/pages/Landing';
import { PortailAuthProvider, RequirePortailAuth } from '@/lib/portail-auth';
import PortailLayout from '@/pages/portail/PortailLayout';
import PortailConnexion from '@/pages/portail/PortailConnexion';
import PortailGrossistes from '@/pages/portail/PortailGrossistes';
import PortailCatalogue from '@/pages/portail/PortailCatalogue';
import PortailCommandes from '@/pages/portail/PortailCommandes';
import PortailCommandeDetail from '@/pages/portail/PortailCommandeDetail';
import PortailFactures from '@/pages/portail/PortailFactures';
import PortailFactureDetail from '@/pages/portail/PortailFactureDetail';
import PortailCompte from '@/pages/portail/PortailCompte';
import Dashboard from '@/pages/Dashboard';
import PilotagePage from '@/pages/pilotage/PilotagePage';
import Login from '@/pages/Login';
import Register from '@/pages/Register';
import Rejoindre from '@/pages/Rejoindre';
import MotDePasseOublie from '@/pages/MotDePasseOublie';
import Reinitialiser from '@/pages/Reinitialiser';
import Profil from '@/pages/Profil';
import Superadmin from '@/pages/superadmin/Superadmin';
import CategoriesProduit from '@/pages/catalogue/CategoriesProduit';
import Tarifs from '@/pages/catalogue/Tarifs';
import ProduitForm from '@/pages/catalogue/ProduitForm';
import Produit360 from '@/pages/catalogue/Produit360';
import ProduitsList from '@/pages/catalogue/ProduitsList';
import AchatDetail from '@/pages/achats/AchatDetail';
import AchatForm from '@/pages/achats/AchatForm';
import AchatsList from '@/pages/achats/AchatsList';
import ComptaPage from '@/pages/compta/ComptaPage';
import CrmPage from '@/pages/crm/CrmPage';
import OpportuniteDetail from '@/pages/crm/OpportuniteDetail';
import Effets from '@/pages/effets/Effets';
import Reglages, { VersReglages } from '@/pages/reglages/Reglages';
import PosPage from '@/pages/pos/PosPage';
import Relances from '@/pages/relances/Relances';
import StockPage from '@/pages/stock/StockPage';
import Adhesions from '@/pages/tiers/Adhesions';
import TiersForm from '@/pages/tiers/TiersForm';
import TresoreriePage from '@/pages/tresorerie/TresoreriePage';
import Tiers360 from '@/pages/tiers/Tiers360';
import TiersEspace, { TiersAucunChoisi } from '@/pages/tiers/TiersEspace';
import VenteDetail from '@/pages/ventes/VenteDetail';
import VenteForm from '@/pages/ventes/VenteForm';
import VentesList from '@/pages/ventes/VentesList';
import PageImpression from '@/pages/impression/PageImpression';

/*
 * UNE CRÉATION EST TOUJOURS UN FORMULAIRE NEUF. React Router ne met aucune clé
 * sur ses routes : passer de /catalogue/12 à /catalogue/nouveau (le bouton
 * « Créer » de la barre du haut est sur toutes les pages, formulaires compris)
 * garde la MÊME instance de ProduitForm, donc les champs du produit 12 — et
 * l'enregistrement crée un doublon. Ces formulaires ne lisent leur état
 * qu'au montage (useState initial, ou un effet sur la fiche chargée qui ne
 * part jamais en création) : une clé propre à la création les remonte.
 *
 * Pour les ventes, la clé suit aussi les paramètres : de « Nouveau devis » à
 * « Nouvelle facture », seule la requête change (?type=), et le type n'est lu
 * qu'au montage — on enregistrerait un devis en croyant faire une facture.
 * VenteForm ne réécrit jamais sa propre adresse : cette clé ne le remonte pas
 * en pleine saisie. Pas de key={pathname} sur l'<Outlet> du Layout : l'espace
 * tiers y perdrait sa liste à chaque fiche ouverte.
 */
function VenteFormNouveau() {
    const { search } = useLocation();

    return <VenteForm key={`nouveau${search}`} />;
}

const queryClient = new QueryClient({
    defaultOptions: {
        queries: {
            retry: 1,
            refetchOnWindowFocus: false,
        },
    },
});

function App() {
    return (
        <QueryClientProvider client={queryClient}>
            {/* La langue est au-dessus de tout : elle vaut pour l'ERP comme
                pour le portail, et pose `dir` sur <html>. */}
            <LangueProvider>
            {/* Les confirmations (useConfirmer) : une seule fenêtre pour toute
                l'application, sous la langue pour ses mots par défaut. */}
            <ConfirmationProvider>
            <BrowserRouter>
                <AuthProvider>
                    <Routes>
                        {/*
                         * Portail acheteur : sa PROPRE session (jeton et clés de
                         * stockage distincts de l'ERP), sa propre coquille, et
                         * aucun accès aux écrans de gestion.
                         */}
                        <Route
                            path="/portail"
                            element={
                                <PortailAuthProvider>
                                    <Outlet />
                                </PortailAuthProvider>
                            }
                        >
                            <Route path="connexion" element={<PortailConnexion />} />
                            <Route
                                element={
                                    <RequirePortailAuth>
                                        <PortailLayout />
                                    </RequirePortailAuth>
                                }
                            >
                                <Route index element={<PortailGrossistes />} />
                                <Route path=":grossiste/catalogue" element={<PortailCatalogue />} />
                                <Route path=":grossiste/commandes" element={<PortailCommandes />} />
                                <Route path=":grossiste/commandes/:id" element={<PortailCommandeDetail />} />
                                <Route path=":grossiste/factures" element={<PortailFactures />} />
                                <Route path=":grossiste/factures/:id" element={<PortailFactureDetail />} />
                                <Route path=":grossiste/compte" element={<PortailCompte />} />
                            </Route>
                        </Route>

                        <Route path="/" element={<Landing />} />
                        <Route path="/login" element={<Login />} />
                        <Route path="/register" element={<Register />} />
                        <Route path="/rejoindre/:token" element={<Rejoindre />} />
                        <Route path="/mot-de-passe-oublie" element={<MotDePasseOublie />} />
                        <Route path="/reinitialiser/:token" element={<Reinitialiser />} />
                        {/* Caisse : plein écran, hors du Layout applicatif. */}
                        <Route
                            path="/caisse"
                            element={
                                <RequireAuth>
                                    <PosPage />
                                </RequireAuth>
                            }
                        />
                        {/* Impression d'une pièce : plein écran, hors du Layout (ni
                            menu ni barre de l'application), connexion exigée. */}
                        <Route
                            path="/ventes/:id/impression"
                            element={
                                <RequireAuth>
                                    <PageImpression module="ventes" key="ventes" />
                                </RequireAuth>
                            }
                        />
                        <Route
                            path="/achats/:id/impression"
                            element={
                                <RequireAuth>
                                    <PageImpression module="achats" key="achats" />
                                </RequireAuth>
                            }
                        />
                        <Route
                            element={
                                <RequireAuth>
                                    <Layout />
                                </RequireAuth>
                            }
                        >
                            <Route path="/dashboard" element={<Dashboard />} />
                            <Route path="/pilotage" element={<PilotagePage />} />
                            {/*
                             * Liste et fiche côte à côte : `/tiers` et `/tiers/:id`
                             * partagent la colonne de liste, seule la fiche change.
                             * Création et édition restent des pages pleine largeur —
                             * un formulaire de vingt champs n'a rien à faire dans
                             * une colonne. Les routes statiques l'emportent sur
                             * `:id` : « nouveau » n'est jamais lu comme un identifiant.
                             */}
                            <Route path="/tiers/nouveau" element={<TiersForm key="nouveau" />} />
                            <Route path="/tiers/:id/modifier" element={<TiersForm />} />
                            <Route path="/tiers" element={<TiersEspace />}>
                                <Route index element={<TiersAucunChoisi />} />
                                {/* La fiche est une CONSULTATION ; l'edition vit derriere un bouton. */}
                                <Route path=":id" element={<Tiers360 />} />
                            </Route>
                            <Route path="/adhesions" element={<Adhesions />} />
                            <Route path="/catalogue" element={<ProduitsList />} />
                            <Route path="/catalogue/categories" element={<CategoriesProduit />} />
                            <Route path="/catalogue/tarifs" element={<Tarifs />} />
                            <Route path="/catalogue/nouveau" element={<ProduitForm key="nouveau" />} />
                            <Route path="/catalogue/:id" element={<Produit360 />} />
                            <Route path="/catalogue/:id/modifier" element={<ProduitForm />} />
                            <Route path="/ventes" element={<VentesList />} />
                            <Route path="/ventes/nouveau" element={<VenteFormNouveau />} />
                            <Route path="/ventes/:id" element={<VenteDetail />} />
                            <Route path="/ventes/:id/modifier" element={<VenteForm />} />
                            <Route path="/achats" element={<AchatsList />} />
                            <Route path="/achats/nouveau" element={<AchatForm key="nouveau" />} />
                            <Route path="/achats/:id" element={<AchatDetail />} />
                            <Route path="/achats/:id/modifier" element={<AchatForm />} />
                            <Route path="/stock" element={<StockPage />} />
                            <Route path="/relances" element={<Relances />} />
                            <Route path="/crm" element={<CrmPage />} />
                            <Route path="/crm/opportunites/:id" element={<OpportuniteDetail />} />
                            <Route path="/effets" element={<Effets />} />
                            <Route path="/compta" element={<ComptaPage />} />
                            <Route path="/tresorerie" element={<TresoreriePage />} />
                            <Route path="/superadmin" element={<Superadmin />} />
                            <Route path="/profil" element={<Profil />} />
                            {/* Paramètres, Équipe et Abonnement : trois onglets d'une
                                même page. Les anciennes adresses y mènent toujours. */}
                            <Route path="/reglages" element={<Reglages />} />
                            <Route path="/parametres" element={<VersReglages onglet="parametres" />} />
                            <Route path="/equipe" element={<VersReglages onglet="equipe" />} />
                            <Route path="/abonnement" element={<VersReglages onglet="abonnement" />} />
                        </Route>
                        <Route path="*" element={<Navigate to="/" replace />} />
                    </Routes>
                </AuthProvider>
            </BrowserRouter>
            </ConfirmationProvider>
            </LangueProvider>
        </QueryClientProvider>
    );
}

createRoot(document.getElementById('root')!).render(<App />);

// Service worker (PWA / caisse hors-ligne) : uniquement en production, pour ne
// pas interférer avec le HMR de Vite en développement.
if (import.meta.env.PROD && 'serviceWorker' in navigator) {
    window.addEventListener('load', () => {
        navigator.serviceWorker.register('/sw.js').catch(() => {});
    });
}
