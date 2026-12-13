export interface Tenant {
    id: number;
    name: string;
    slug: string;
    plan: string;
    /** Lien signé et temporaire du logo (relu à chaque chargement par /auth/me), null sans logo. */
    logo_url?: string | null;
}

export interface User {
    id: number;
    name: string;
    email: string;
    role: string;
    is_superadmin?: boolean;
    tenant_id: number;
}

export type TiersForme = 'entreprise' | 'particulier';

export interface Tiers {
    id: number;
    code: string;
    name: string;
    /** Entreprise (défaut de tout l'existant) ou particulier — jamais déduite de l'ICE. */
    forme: TiersForme;
    is_client: boolean;
    is_supplier: boolean;
    is_prospect: boolean;
    lead_source: string | null;
    converti_at: string | null;
    categorie_tarifaire_id: number | null;
    plafond_credit: string | null;
    delai_paiement_jours: number | null;
    ice: string | null;
    if_number: string | null;
    rc: string | null;
    patente: string | null;
    cnss: string | null;
    address: string | null;
    city: string | null;
    postal_code: string | null;
    country: string;
    /**
     * Vrai : on livre à l'adresse de facturation, et les trois champs qui
     * suivent sont vides (le serveur les vide). Faux : ils disent où livrer.
     */
    livraison_identique: boolean;
    adresse_livraison: string | null;
    ville_livraison: string | null;
    code_postal_livraison: string | null;
    phone: string | null;
    email: string | null;
    website: string | null;
    contact_name: string | null;
    notes: string | null;
    is_active: boolean;
    created_at: string;
    updated_at: string;
    /**
     * Solde client SIGNÉ (« -120.50 » = c'est nous qui devons), servi par la
     * liste sur `avec_solde=1` seulement — pour TOUT tiers qui a des lignes
     * ouvertes au compte clients, coché « client » ou non. `null` : aucune
     * ligne ouverte et pas un client confirmé (fournisseur pur, prospect).
     */
    solde?: string | null;
}

export interface CategorieProduit {
    id: number;
    name: string;
    compte_vente_id: number | null;
    compte_vente: string | null;
    compte_achat_id: number | null;
    compte_achat: string | null;
    is_immobilisation: boolean;
    compte_amortissement_id: number | null;
    compte_amortissement: string | null;
    duree_amortissement: number | null;
    produits_count?: number;
}

export interface KitComposant {
    produit_id: number;
    quantite: string;
    name: string | null;
    code: string | null;
    type: string | null;
    unit: string | null;
}

export interface Produit {
    id: number;
    code: string;
    name: string;
    description: string | null;
    type: 'product' | 'service' | 'kit';
    categorie_produit_id?: number | null;
    categorie?: string | null;
    composants?: KitComposant[];
    sell_price: string;
    sell_price_ttc: string;
    buy_price: string | null;
    tva_rate: string;
    unit: string | null;
    stock_min: string | null;
    stock_reappro: string | null;
    barcode: string | null;
    is_active: boolean;
    /** Liens signés, relatifs et temporaires vers l'image (null sans image). */
    image_url: string | null;
    image_mini_url: string | null;
    /** Stock de tous les entrepôts — sur `avec_stock=1` seulement ; `null` pour un service ou un kit. */
    stock_disponible?: string | null;
    /** Prix de vente HT au tarif du client — sur `avec_tarif=1` seulement. */
    prix_tarif?: string;
    /** client = prix négocié ; categorie = catégorie du client ; defaut = catégorie par défaut. */
    prix_tarif_origine?: 'client' | 'categorie' | 'defaut' | 'catalogue';
    created_at: string;
    updated_at: string;
}

export type DocumentType = 'devis' | 'commande' | 'bon_livraison' | 'facture' | 'avoir';
export type DocumentStatut = 'brouillon' | 'valide' | 'accepte' | 'refuse' | 'paye';

export interface DocumentVenteLigne {
    id: number;
    produit_id: number | null;
    designation: string;
    quantite: string;
    prix_unitaire: string;
    remise_percent: string;
    tva_rate: string;
    montant_ht: string;
    montant_tva: string;
    quantite_livree?: string;
    reste_a_livrer?: string;
    conditionnement_id?: number | null;
    quantite_colis?: string | null;
    conditionnement?: string | null;
    /** Unités de stock par colis (« Carton de 12 » → "12.000"). */
    conditionnement_quantite_base?: string | null;
    source_ligne_id?: number | null;
    montant_ttc: string;
    position: number;
    /**
     * Référence et nom de l'article, pour le sélecteur du formulaire de
     * modification. Présent seulement dans la réponse de show() ; `null` pour
     * une ligne libre ou un article supprimé depuis.
     */
    produit?: ArticleDeLigne | null;
}

/** L'article d'une ligne de document, réduit à ce qu'un sélecteur affiche. */
export interface ArticleDeLigne {
    id: number;
    code: string;
    name: string;
    /** Lien signé de la miniature (null sans image). */
    image_mini_url?: string | null;
}

export interface Paiement {
    id: number;
    date_paiement: string;
    montant: string;
    mode: string;
    reference: string | null;
    note: string | null;
    /** null : le compte par défaut du mode au moment du règlement. */
    compte_tresorerie_id?: number | null;
    compte_tresorerie?: CompteTresorerieResume | null;
    /** Chèque reçu (vente) : le bordereau de remise qui l'a porté en banque, null tant qu'il attend en 5111. */
    remise_id?: number | null;
    /** Chèque reçu constaté déjà remis par une écriture manuelle (avant les bordereaux). */
    remis_hors_bordereau?: boolean;
    /** Règlement fournisseur payé par un associé de sa poche : le compte courant crédité (4463), aucune trésorerie. */
    compte_contrepartie?: { code: string; libelle: string } | null;
}

export interface DocumentVente {
    id: number;
    type: DocumentType;
    code: string;
    /** Le bon de commande du CLIENT, qu'il cite dans ses règlements. */
    reference_client: string | null;
    statut: DocumentStatut;
    tiers_id: number;
    tiers?: { id: number; code: string; name: string; ice: string | null; city: string | null };
    date_document: string;
    date_echeance: string | null;
    total_ht: string;
    total_tva: string;
    total_ttc: string;
    notes: string | null;
    validated_at: string | null;
    /** Commandes : état de livraison dérivé des lignes. */
    livraison?: 'aucune' | 'partielle' | 'complete';
    lignes?: DocumentVenteLigne[];
    paiements?: Paiement[];
    montant_paye?: string;
    reste_a_payer?: string;
    source?: { id: number; type: DocumentType; code: string } | null;
    created_at: string;
    updated_at: string;
}

export interface Entrepot {
    id: number;
    code: string;
    name: string;
    address: string | null;
    is_default: boolean;
    is_active: boolean;
}

export interface MouvementStock {
    id: number;
    type: 'entree' | 'sortie' | 'ajustement' | 'vente' | 'achat' | 'transfert' | 'retour';
    quantite: string;
    quantite_apres: string;
    reference: string | null;
    note: string | null;
    produit: { id: number; code: string; name: string; unit: string | null } | null;
    entrepot: { id: number; name: string } | null;
    created_at: string;
}

export interface StockNiveau {
    produit_id: number;
    code: string;
    name: string;
    unit: string | null;
    quantite: string;
    en_commande: string;
    stock_min: string | null;
    sous_seuil: boolean;
    valeur_achat: string | null;
}

/** Pourquoi un article n'a pas pu être commandé — lisible par la machine. */
export type RaisonIgnore = 'fournisseur_inconnu' | 'rien_a_commander';

export interface CommandeReapproResultat {
    commandes: {
        id: number;
        code: string;
        statut: string;
        fournisseur: { id: number | null; name: string | null };
        entrepot: { id: number; name: string } | null;
        nb_lignes: number;
        total_ht: string;
        total_ttc: string;
    }[];
    /** Les articles écartés reviennent avec leur raison : jamais ignorés en silence. */
    ignores: { produit_id: number; code: string; name: string; raison: RaisonIgnore }[];
}

export interface FluxCompteur {
    count: number;
    montant_ttc?: string;
    montant_ht?: string;
    reste?: string;
}

/** Un indicateur qu'on refuse de publier, avec la raison — jamais un chiffre faux. */
export interface FluxIndisponible {
    cle: string;
    libelle: string;
    raison: string;
}

export interface PilotageFlux {
    /**
     * Les blocs interdits sont ABSENTS de la réponse, pas mis à zéro : afficher
     * « 0 facture impayée » à qui n'a pas accès aux ventes serait un mensonge.
     */
    capabilities: { ventes: boolean; achats: boolean; stock: boolean };
    genere_a: string;
    indisponible: FluxIndisponible[];
    ventes?: {
        commandes_ouvertes: FluxCompteur;
        commandes_reliquat: FluxCompteur;
        devis_en_attente: FluxCompteur;
        brouillons: FluxCompteur;
        bl_a_preparer: FluxCompteur;
        factures_impayees: FluxCompteur;
        factures_echues: FluxCompteur;
    };
    achats?: {
        commandes_ouvertes: FluxCompteur;
        reception_partielle: FluxCompteur;
        reste_a_recevoir: FluxCompteur;
        factures_a_payer: FluxCompteur;
    };
    stock?: {
        references_actives: number;
        en_rupture: number;
        sous_seuil: number;
        valeur_achat: string;
    };
}

/** Ce qu'un dépôt détient et attend pour un article donné. */
export interface DepotLigne {
    entrepot_id: number;
    code: string;
    name: string;
    is_default: boolean;
    quantite: string;
    en_commande: string;
}

export interface DepotMouvement {
    id: number;
    type: string;
    quantite: string;
    entrepot: string | null;
    reference: string | null;
    note: string | null;
    created_at: string;
}

export interface ProduitDepots {
    produit: {
        id: number;
        code: string;
        name: string;
        unit: string | null;
        stock_min: string | null;
        stock_reappro: string | null;
        buy_price: string | null;
    };
    total: { quantite: string; en_commande: string };
    depots: DepotLigne[];
    /**
     * Attendu sur une commande dont le dépôt de destination n'est pas désigné.
     * Compté à part, jamais réparti : la vue agrégée le compte partout, ce qui
     * ferait croire à chaque dépôt qu'il l'attend.
     */
    sans_entrepot: { en_commande: string };
    derniers_mouvements: DepotMouvement[];
}

/** D'où sort la quantité conseillée — le chiffre porte toujours son étiquette. */
export type ReapproOrigine = 'ventes' | 'ventes_court' | 'seuil' | 'sans_historique';

export interface StockAlerte {
    produit_id: number;
    code: string;
    name: string;
    unit: string | null;
    quantite: string;
    stock_min: string | null;
    stock_reappro: string | null;
    en_commande: string;
    suggestion: string | null;
    origine: ReapproOrigine;
    /** Consommation moyenne par jour VENDABLE (jours de rupture exclus). */
    conso_jour: string;
    /** Jours de vente que le stock actuel permet encore de tenir. */
    couverture_restante: number | null;
    demande_periode: string;
    jours_rupture: number;
    fenetre_jours: number;
    horizon_jours: number;
    /** Déduit du dernier achat validé : rien en base ne relie un produit à un fournisseur. */
    fournisseur_id: number | null;
    fournisseur_nom: string | null;
    dernier_prix_achat: string | null;
}

/**
 * Ce que l'écran Réappro passe au formulaire d'achat, par l'état de
 * navigation : rien n'est écrit en base tant que l'acheteur n'a pas
 * enregistré.
 */
export interface PreRemplissageAchat {
    fournisseur_id: number | null;
    entrepot_id: number | null;
    lignes: {
        produit_id: number;
        designation: string;
        /** Référence de l'article : le sélecteur l'affiche sans relire l'article. */
        code?: string;
        quantite: number;
        prix_unitaire: string | null;
    }[];
}

export interface ReapproHypotheses {
    fenetre_jours: number;
    couverture_jours: number;
    delai_appro_jours: number;
    securite_jours: number;
}

export type InventaireStatut = 'brouillon' | 'valide';

export interface InventaireLigne {
    id: number;
    produit_id: number;
    quantite_theorique: string;
    quantite_comptee: string | null;
    ecart: string | null;
    produit?: { id: number; code: string; name: string; unit: string | null } | null;
}

export interface Inventaire {
    id: number;
    code: string;
    statut: InventaireStatut;
    note: string | null;
    entrepot?: { id: number; name: string } | null;
    lignes?: InventaireLigne[];
    validated_at: string | null;
    created_at: string;
}

export type AchatType = 'commande' | 'reception' | 'facture';
export type AchatStatut = 'brouillon' | 'valide' | 'recue_partielle' | 'recue' | 'paye';

export interface DocumentAchatLigne {
    id: number;
    produit_id: number | null;
    source_ligne_id: number | null;
    designation: string;
    quantite: string;
    quantite_recue: string;
    reste_a_recevoir: string;
    prix_unitaire: string;
    remise_percent: string;
    tva_rate: string;
    montant_ht: string;
    montant_tva: string;
    montant_ttc: string;
    position: number;
    /** Voir DocumentVenteLigne.produit : présent seulement dans la réponse de show(). */
    produit?: ArticleDeLigne | null;
}

export interface DocumentAchat {
    id: number;
    type: AchatType;
    code: string;
    statut: AchatStatut;
    tiers_id: number;
    tiers?: { id: number; code: string; name: string; ice: string | null };
    entrepot_id: number | null;
    entrepot?: { id: number; name: string } | null;
    ref_fournisseur: string | null;
    date_document: string;
    date_echeance: string | null;
    total_ht: string;
    total_tva: string;
    total_ttc: string;
    notes: string | null;
    validated_at: string | null;
    lignes?: DocumentAchatLigne[];
    paiements?: Paiement[];
    montant_paye?: string;
    reste_a_payer?: string;
    source?: { id: number; type: AchatType; code: string } | null;
    created_at: string;
    updated_at: string;
}

export interface Compte {
    id: number;
    code: string;
    label: string;
    classe: number;
    classe_label: string;
    is_system: boolean;
    is_active: boolean;
}

export interface ComptaMappingRow {
    cle: string;
    label: string;
    compte_id: number | null;
    compte_code: string | null;
    compte_label: string | null;
}

export interface EcritureLigne {
    id: number;
    compte_code: string | null;
    compte_label: string | null;
    libelle: string | null;
    debit: string;
    credit: string;
}

export interface Ecriture {
    id: number;
    journal: 'VT' | 'AC' | 'BQ' | 'OD' | 'AN';
    numero: string;
    date_ecriture: string;
    libelle: string;
    reference: string | null;
    is_auto: boolean;
    lignes: EcritureLigne[];
    total_debit: string;
    created_at: string;
}

export interface BalanceRow {
    compte_id: number;
    code: string;
    label: string;
    classe: number;
    total_debit: string;
    total_credit: string;
    solde_debiteur: string;
    solde_crediteur: string;
}

export type PosSessionStatut = 'ouverte' | 'fermee';

export interface PosSession {
    id: number;
    code: string;
    statut: PosSessionStatut;
    fond_caisse: string;
    montant_compte: string | null;
    ecart: string | null;
    note: string | null;
    entrepot_id?: number | null;
    entrepot_nom?: string | null;
    vendeur?: string | null;
    opened_at: string;
    closed_at: string | null;
}

export interface PosRapport {
    tickets: number;
    total_ht: string;
    total_tva: string;
    total_ttc: string;
    par_mode: Record<string, string>;
    total_remises: string;
    fond_caisse: string;
    especes_theorique: string;
}

export interface BalanceAgeeRow {
    tiers_id: number | null;
    code: string | null;
    name: string;
    total: string;
    t0_30: string;
    t31_60: string;
    t61_90: string;
    t90_plus: string;
}

export interface BalanceAgeeResponse {
    type: 'clients' | 'fournisseurs';
    date_reference: string;
    data: BalanceAgeeRow[];
    totaux: Omit<BalanceAgeeRow, 'tiers_id' | 'code' | 'name'>;
}

export interface Features {
    relances: boolean;
    effets: boolean;
    crm: boolean;
}

export type OpportuniteEtape = 'nouveau' | 'qualifie' | 'proposition' | 'negociation';
export type OpportuniteStatut = 'ouverte' | 'gagnee' | 'perdue';

export interface Opportunite {
    id: number;
    code: string;
    titre: string;
    montant_estime: string;
    probabilite: number;
    etape: OpportuniteEtape;
    statut: OpportuniteStatut;
    date_cloture_prevue: string | null;
    note: string | null;
    tiers_id: number;
    tiers: string | null;
    vendeur: string | null;
    close_at: string | null;
    created_at: string;
}

/** Origines de lead (miroir de Tiers::LEAD_SOURCES côté serveur). */
export const LEAD_SOURCES = [
    'site_web', 'salon', 'recommandation', 'appel_entrant',
    'prospection', 'reseaux_sociaux', 'autre',
] as const;

export const LEAD_SOURCE_LABELS: Record<string, string> = {
    site_web: 'Site web',
    salon: 'Salon / foire',
    recommandation: 'Recommandation',
    appel_entrant: 'Appel entrant',
    prospection: 'Prospection',
    reseaux_sociaux: 'Réseaux sociaux',
    autre: 'Autre',
};

export interface CrmStats {
    synthese: {
        total: number;
        ouvertes: number;
        gagnees: number;
        perdues: number;
        taux_conversion: number;
        montant_gagne: string;
        montant_perdu: string;
        pipeline_ouvert: string;
        forecast_pondere: string;
        panier_moyen_gagne: string;
        duree_moyenne_jours: number | null;
    };
    par_etape: { etape: string; nombre: number; montant: string }[];
    par_vendeur: {
        user_id: number | null;
        vendeur: string;
        total: number;
        gagnees: number;
        perdues: number;
        ouvertes: number;
        taux_conversion: number;
        montant_gagne: string;
        pipeline: string;
    }[];
    par_source: { source: string; total: number; prospects: number; convertis: number }[];
    transformation: {
        opportunites: number;
        devis: number;
        factures: number;
        ca_facture: string;
        taux_devis: number;
    };
}

export interface OpportuniteDetail {
    opportunite: Opportunite;
    vendeur: string | null;
    activites: {
        id: number;
        type: string;
        sujet: string;
        note: string | null;
        date_prevue: string | null;
        fait: boolean;
    }[];
    documents: {
        id: number;
        code: string;
        type: string;
        statut: string;
        date_document: string | null;
        total_ttc: string;
    }[];
    dates: {
        creee_le: string | null;
        close_le: string | null;
        cloture_prevue: string | null;
        jours_ouverts: number | null;
    };
}

export type ActiviteType = 'appel' | 'email' | 'reunion' | 'note' | 'tache';

export interface Activite {
    id: number;
    type: ActiviteType;
    sujet: string;
    note: string | null;
    date_prevue: string | null;
    fait: boolean;
    fait_at: string | null;
    en_retard: boolean;
    tiers_id: number;
    tiers: string | null;
    opportunite_id: number | null;
    opportunite: string | null;
    vendeur: string | null;
    created_at: string;
}

export interface TimelineItem {
    kind: 'activite' | 'opportunite' | 'document';
    id: number;
    date: string | null;
    type?: string;
    titre: string;
    detail: string | null;
    statut: string;
}

export interface PipelineBoard {
    etapes: OpportuniteEtape[];
    colonnes: Record<OpportuniteEtape, Opportunite[]>;
    stats: {
        ouvertes: number;
        total_pipeline: string;
        forecast_pondere: string;
        gagnees_montant: string;
    };
}

export interface Societe {
    name: string;
    ice: string | null;
    if: string | null;
    rc: string | null;
    patente: string | null;
    cnss: string | null;
    /** Capital social, tel qu'il doit figurer au bandeau légal des factures. */
    capital: string | null;
    /** « Payable à réception », « 30 jours fin de mois »… imprimé sur la facture. */
    conditions_paiement: string | null;
    address: string | null;
    city: string | null;
    postal_code: string | null;
    phone: string | null;
    email: string | null;
    website: string | null;
}

export interface Parametres {
    name: string;
    plan: string;
    features: Features;
    societe: Societe;
    /** Lien signé et temporaire du logo, null sans logo. */
    logo_url: string | null;
}

export type PermissionLevel = 'none' | 'read' | 'write';
export type Permissions = Record<string, PermissionLevel>;

export interface EquipeUser {
    id: number;
    name: string;
    email: string;
    role: string;
    role_label: string;
    is_active: boolean;
    is_superadmin: boolean;
    created_at: string;
}

export interface EquipeInvitation {
    id: number;
    email: string;
    role: string;
    role_label: string;
    token: string;
    expires_at: string;
}

export interface RoleOption {
    value: string;
    label: string;
}

export interface Subscription {
    plan: string;
    plan_label: string;
    included_seats: number;
    extra_seats: number;
    seat_limit: number;
    seats_used: number;
    pending_invitations: number;
    seats_available: number;
    extra_seat_price: number;
}

export interface EquipeData {
    users: EquipeUser[];
    invitations: EquipeInvitation[];
    roles: RoleOption[];
    subscription: Subscription;
}

export interface SuperadminTenant {
    id: number;
    name: string;
    slug: string;
    plan: string;
    plan_label: string;
    included_seats: number;
    extra_seats: number;
    seat_limit: number;
    seats_used: number;
    users_count: number;
    suspended: boolean;
    billing_cycle: string;
    subscription_status: string;
    effective_status: string;
    trial_ends_at: string | null;
    current_period_end: string | null;
    next_due: string | null;
    subscription_amount: number;
    mrr: number;
    payments_count: number;
    last_payment: { amount: number; paid_at: string } | null;
    created_at: string;
    contact: SuperadminContact;
}

/** Coordonnées saisies par l'abonné dans « Identité de la société ». */
export interface SuperadminContact {
    email: string | null;
    phone: string | null;
    address: string | null;
    postal_code: string | null;
    city: string | null;
    website: string | null;
    ice: string | null;
    if: string | null;
    rc: string | null;
    admin_name: string | null;
    admin_email: string | null;
}

export interface SuperadminPayment {
    id: number;
    amount: number;
    method: string;
    paid_at: string;
    period_start: string;
    period_end: string;
    reference: string | null;
    note: string | null;
    has_invoice?: boolean;
}

export interface AbonnementFacture {
    id: number;
    amount: number;
    method: string;
    paid_at: string;
    period_start: string;
    period_end: string;
    reference: string | null;
    has_invoice: boolean;
}

export interface AbonnementData {
    subscription: {
        plan: string;
        plan_label: string;
        billing_cycle: string;
        status: string;
        current_period_end: string | null;
        trial_ends_at: string | null;
        amount: number;
    };
    factures: AbonnementFacture[];
}

export interface SuperadminStats {
    tenants_total: number;
    tenants_active: number;
    tenants_suspended: number;
    en_essai: number;
    en_retard: number;
    users_total: number;
    users_active: number;
    by_plan: Record<string, number>;
    extra_seats_sold: number;
    mrr_estimated: number;
    encaisse_mois: number;
}

export interface SuperadminData {
    tenants: SuperadminTenant[];
    stats: SuperadminStats;
    plans: { value: string; label: string; price: number; price_annual: number }[];
    methods: string[];
}

export interface DashboardKpi {
    value: number;
    previous?: number;
    variation_pct?: number | null;
}

export interface DashboardData {
    periode: { mois: string; annee: number };
    capabilities: { ventes: boolean; compta: boolean; achats: boolean; stock: boolean };
    kpis: {
        ca_mois?: DashboardKpi;
        ca_annee?: DashboardKpi;
        encaissements_mois?: DashboardKpi;
        tresorerie?: DashboardKpi;
        resultat?: DashboardKpi;
        creances?: { total: number; echu: number };
        dettes?: { total: number };
    };
    ventes_12_mois: { mois: string; ca: number; achats?: number }[];
    repartition_ventes: { devis: number; commandes: number; factures: number } | null;
    top_clients: { tiers_id: number | null; name: string; total: number }[];
    top_produits: { produit_id: number; name: string; total: number; quantite: number }[];
    alertes: {
        factures_echues?: { count: number; montant: number };
        devis_attente?: { count: number };
        stock_sous_seuil?: { count: number };
        /** Première des 13 semaines dont le solde prévu passe sous le seuil ; absente sans la compta. */
        decouvert_prevu?: { semaine: number; debut: string; solde: string; seuil: string } | null;
    };
}

export interface RelanceLigne {
    document_vente_id: number;
    code: string;
    tiers: string | null;
    tiers_id: number | null;
    date_echeance: string;
    jours_retard: number;
    total_ttc: string;
    reste_a_payer: string;
    dernier_niveau: number | null;
    nb_relances: number;
    derniere_relance: string | null;
    /** Canal de la relance la plus récente : courrier, email, telephone, whatsapp, autre. */
    dernier_canal: string | null;
}

/* --- Envois WhatsApp (module Communications) --- */

export type TypeEnvoiWhatsApp = 'facture' | 'devis' | 'paiement' | 'relance';

export type LangueMessage = 'fr' | 'ar';

export interface DestinataireWhatsApp {
    /** Chiffres seuls, indicatif compris : 212661000000. */
    numero: string;
    /** « +212 6 61 00 00 00 ». */
    affichage: string;
    /** « Karim Alami · mobile », déjà dans la langue demandée. */
    libelle: string;
    nom: string;
    source: 'contact_mobile' | 'tiers_telephone' | 'contact_telephone';
    contact_id: number | null;
    nature: 'mobile' | 'fixe' | 'etranger';
    /** « fixe — WhatsApp peu probable », ou null. */
    avertissement: string | null;
    selectionne: boolean;
}

export interface NumeroIgnoreWhatsApp {
    libelle: string;
    saisie: string;
    raison: string;
}

export interface NiveauRelanceWhatsApp {
    niveau: number;
    label: string;
    /** Faux avant l'échéance pour les niveaux 2 et 3 : le serveur les refuserait. */
    possible: boolean;
    suggere: boolean;
}

export interface PreparationWhatsApp {
    type: TypeEnvoiWhatsApp;
    document: {
        id: number;
        type: DocumentType;
        code: string;
        statut: DocumentStatut;
        date_document: string | null;
        date_echeance: string | null;
        total_ttc: string;
        reste_a_payer: string;
        tiers: { id: number; nom: string } | null;
        /** Relance seulement. */
        echue?: boolean;
        jours_retard?: number;
    };
    paiement_id: number | null;
    niveau: number | null;
    niveau_label: string | null;
    niveaux: NiveauRelanceWhatsApp[] | null;
    destinataires: DestinataireWhatsApp[];
    numeros_ignores: NumeroIgnoreWhatsApp[];
    numero_selectionne: string | null;
    messages: Record<LangueMessage, string>;
    lien_document: { url: string; expire_le: string };
    liens_whatsapp: Record<LangueMessage, string>;
}

/** Une ligne du journal : WhatsApp OUVERT avec le message prêt, pas un envoi confirmé. */
export interface EnvoiWhatsApp {
    id: number;
    canal: string;
    type: TypeEnvoiWhatsApp;
    niveau: number | null;
    document_vente_id: number;
    paiement_id: number | null;
    relance_id: number | null;
    tiers_id: number | null;
    destinataire: string | null;
    destinataire_affichage: string | null;
    langue: LangueMessage;
    message: string;
    auteur: { id: number | null; nom: string | null };
    etat: 'whatsapp_ouvert';
    etat_libelle: string;
    created_at: string;
    /** Réponse du journal seulement : le lien tel que le serveur l'aurait construit. */
    lien_whatsapp?: string;
    /** Relance seulement ; null si la Relance a disparu depuis (rejeu d'un envoi ancien). */
    relance?: { id: number; niveau: number; niveau_label: string; canal: string } | null;
}

export type EffetType = 'recevoir' | 'payer';
export type EffetStatut = 'portefeuille' | 'encaisse' | 'paye' | 'impaye';

export interface Effet {
    id: number;
    type: EffetType;
    code: string;
    montant: string;
    date_creation: string;
    date_echeance: string;
    statut: EffetStatut;
    en_retard: boolean;
    tiers: string | null;
    facture: string | null;
    /** Banque du mouvement à l'échéance ; null = banque par défaut, ou effet encore en portefeuille. */
    compte_tresorerie_id?: number | null;
    compte_tresorerie?: CompteTresorerieResume | null;
    created_at: string;
}

export type AdhesionStatut = 'en_attente' | 'approuve' | 'refuse' | 'revoque';

/** Demande d'accès d'un acheteur au portail, vue côté grossiste. */
export interface PortailAdhesion {
    id: number;
    acheteur: { name: string | null; email: string | null; phone: string | null };
    client: { id: number; code: string; name: string } | null;
    statut: AdhesionStatut;
    demande_at: string | null;
    approuve_at: string | null;
}

export interface Paginated<T> {
    data: T[];
    meta: {
        current_page: number;
        last_page: number;
        per_page: number;
        total: number;
    };
}

/* ------------------------------------------------------------------ */
/* Trésorerie                                                          */
/* ------------------------------------------------------------------ */

export type TypeTresorerie = 'banque' | 'caisse';

/** Ce qu'un règlement montre de sa banque ou de sa caisse. */
export interface CompteTresorerieResume {
    id: number;
    libelle: string;
    type: TypeTresorerie;
}

/** Fiche d'une banque ou d'une caisse (gestion, domaine compta). */
export interface CompteTresorerie extends CompteTresorerieResume {
    etablissement: string | null;
    /** Complet seulement pour qui peut modifier la fiche (compta en écriture) ; null sinon. */
    rib: string | null;
    rib_formate: string | null;
    /** « 011 519 ••••5349 21 », pour tous : ce qu'une carte affiche. */
    rib_masque: string | null;
    swift: string | null;
    actif: boolean;
    est_defaut: boolean;
    ordre: number;
    compte: { id: number; code: string | null; label: string | null };
    /** Sous-compte créé avec la fiche (514101…), et non un compte du plan rattaché. */
    compte_genere: boolean;
    a_des_mouvements: boolean;
    /** Indicatif : le serveur tranche à la suppression. */
    supprimable: boolean;
}

export interface DernierReleve {
    id: number;
    libelle: string;
    date: string | null;
    solde: string;
    lignes: number;
    lignes_rapprochees: number;
    complet: boolean;
}

/** Une banque ou une caisse dans la position. Montants en chaînes à 2 décimales. */
export interface LignePosition {
    id: number;
    type: TypeTresorerie;
    libelle: string;
    etablissement: string | null;
    actif: boolean;
    est_defaut: boolean;
    compte: { id: number; code: string | null; label: string | null };
    solde: string;
    decouvert: boolean;
    alerte: null | 'decouvert' | 'caisse_negative';
    solde_il_y_a_30_jours: string;
    variation_30_jours: string;
    lignes_non_pointees: number;
    dernier_releve: DernierReleve | null;
}

export interface PositionTresorerie {
    au: string;
    comptes: LignePosition[];
    totaux: { banques: string; caisses: string; general: string; decouverts: number; montant_decouverts: string };
    /** Classe 5 sans fiche (5111 toujours) : montrée à part, hors des totaux. */
    hors_comptes: {
        compte: { id: number; code: string; label: string };
        nature: 'cheques_a_encaisser' | 'autre';
        solde: string;
        /** Transit des chèques seulement : reçus pas encore remis, émis qu'aucune banque n'a supportés. */
        cheques?: { recus: string; emis: string };
    }[];
    total_classe_5: string;
}

export type PasSerie = 'jour' | 'semaine' | 'mois';

export interface PointSerie {
    /** '2026-11-22' (jour), '2026-W47' (semaine) ou '2026-11' (mois). */
    periode: string;
    debut: string;
    fin: string;
    entrees: string;
    sorties: string;
    solde: string;
}

export interface SerieTresorerie {
    pas: PasSerie;
    au: string;
    points: PointSerie[];
}

export interface MouvementTresorerie {
    id: number;
    ecriture_id: number;
    date: string;
    journal: string;
    numero: string | null;
    libelle: string | null;
    reference: string | null;
    /**
     * Pièce à ouvrir. Une opération de trésorerie (`nature` = son type) est
     * désignée par son écriture d'origine COMME par sa contre-passation.
     */
    piece:
        | { type: 'vente' | 'achat' | 'effet'; id: number; code: string; nature: string }
        | { type: 'operation'; id: number; code: string; nature: TypeOperation; annulee: boolean }
        | null;
    tiers: { id: number; name: string } | null;
    debit: string;
    credit: string;
    /** Solde cumulé APRÈS la ligne, juste d'une page à l'autre. */
    solde: string;
    pointee: boolean;
}

export interface MouvementsTresorerie {
    data: MouvementTresorerie[];
    meta: {
        current_page: number;
        last_page: number;
        per_page: number;
        total: number;
        from: number | null;
        to: number | null;
        ordre: 'asc' | 'desc';
        solde_debut: string;
        solde_fin: string;
    };
}

/** Comptes proposés à un règlement : sans solde ni RIB. */
export interface ChoixComptesReglement {
    data: (CompteTresorerieResume & { est_defaut: boolean })[];
    /** Types admis par mode et par sens ; [] = aucun compte (chèque reçu → 5111). */
    regles: Record<string, Record<SensReglement, TypeTresorerie[]>>;
    /**
     * Où va un règlement sans compte choisi, par mode, pour le SENS demandé :
     * la fiche par défaut d'un type, ou le transit des chèques (5111) — pour
     * un chèque REÇU seulement ; un chèque émis part sur la banque par défaut.
     */
    sans_choix: Record<string, TypeTresorerie | 'cheques'>;
    /** Les deux sens d'un coup, pour un écran qui les mêle. */
    sans_choix_par_sens?: Record<SensReglement, Record<string, TypeTresorerie | 'cheques'>>;
}

export type SensReglement = 'encaissement' | 'decaissement';

/* Opérations de trésorerie (lot 2) ---------------------------------- */

export type TypeOperation = 'depense' | 'recette' | 'virement' | 'remise' | 'ouverture';

/** banque→banque, banque→caisse, caisse→banque, caisse→caisse. */
export type NatureVirement = 'virement' | 'retrait' | 'versement' | 'transfert';

export interface EcritureResume {
    id: number;
    numero: string | null;
    journal: string;
    date: string | null;
}

/** Une opération telle que la liste la rend. Montants en chaînes « 1234.56 ». */
export interface OperationTresorerie {
    id: number;
    /** « DEP-2026-00001 », « REC-… », « VIR-… », « REM-… », « OUV-… ». */
    code: string;
    type: TypeOperation;
    statut: 'valide' | 'annulee';
    date: string;
    libelle: string | null;
    reference: string | null;
    mode: string | null;
    /** Clé de la catégorie rapide, s'il y en a une. */
    categorie: string | null;
    /** TTC d'une dépense ou d'une recette, total d'une remise. */
    montant: string;
    taux_tva: number | null;
    montant_ht: string | null;
    montant_tva: string | null;
    /**
     * Le compte (dépense, recette, ouverture), la SOURCE (virement), la banque
     * (remise). null pour une recette reçue par CHÈQUE : elle attend en 5111
     * jusqu'à son bordereau de remise.
     */
    compte_tresorerie: CompteTresorerieResume | null;
    compte_tresorerie_destination: CompteTresorerieResume | null;
    nature_virement: NatureVirement | null;
    /** Pour une ouverture : le compte d'attente 4497 ou 3497. */
    compte_contrepartie: { id: number; code: string; label: string; classe: number } | null;
    tiers: { id: number; code: string; name: string } | null;
    /** Ouverture : débiteur (de l'argent dessus) ou créditeur (découvert). */
    sens: 'debiteur' | 'crediteur' | null;
    /** Remise : chèques portés à la saisie, annulée ou non. */
    nombre_cheques: number | null;
    /** Remise : part du solde historique de 5111, hors règlements. */
    montant_hors_pieces: string | null;
    /** Recette reçue par chèque : le bordereau qui l'a remise en banque. */
    remise: { id: number; code: string } | null;
    /** Recette reçue par chèque : sortie de 5111 par une écriture manuelle. */
    remis_hors_bordereau: boolean;
    /** Dépense ou recette qui a payé l'échéance d'une charge récurrente (gardé après annulation). */
    charge_recurrente: { id: number; libelle: string; type: 'depense' | 'recette' } | null;
    /** La période payée : « 2026-12 », « 2026-T4 », « 2026-W48 »… */
    periode: string | null;
    /** Calculé par le serveur pour toute la page : « Annuler » n'est proposé que s'il est vrai. */
    annulable: boolean;
    ecriture: EcritureResume | null;
    annulation: {
        date: string | null;
        motif: string | null;
        ecriture: EcritureResume | null;
        par: { id: number; name: string } | null;
    } | null;
    cree_par: { id: number; name: string } | null;
    created_at: string | null;
}

/**
 * Chèque reçu, en attente de remise ou porté par un bordereau : le règlement
 * d'une facture client (`paiement_id`) ou une recette hors facture reçue par
 * chèque (`recette_id`) — l'un des deux, jamais les deux.
 */
export interface ChequeRecu {
    paiement_id: number | null;
    recette_id: number | null;
    date: string;
    montant: string;
    /** Le numéro du chèque, saisi en référence. */
    reference: string | null;
    /** Le bordereau qui le porte AUJOURD'HUI ; null s'il attend en 5111. */
    remise_id: number | null;
    /** Constaté déjà remis par une écriture manuelle. */
    remis_hors_bordereau: boolean;
    tiers: { id: number; code: string; name: string } | null;
    piece: { type: 'vente'; id: number; code: string } | { type: 'operation'; id: number; code: string; libelle: string | null } | null;
}

export interface LigneEcritureOperation {
    id: number;
    compte: { id: number | null; code: string | null; label: string | null };
    libelle: string | null;
    tiers: { id: number; name: string } | null;
    debit: string;
    credit: string;
}

/** Le détail : l'opération, ses écritures, les chèques d'une remise, ce qui empêche de l'annuler. */
export interface OperationTresorerieDetail extends OperationTresorerie {
    raison_non_annulable: string | null;
    ecritures: (EcritureResume & {
        role: 'origine' | 'annulation';
        libelle: string | null;
        lignes: LigneEcritureOperation[];
    })[];
    cheques: ChequeRecu[];
}

export interface ListeOperationsTresorerie {
    data: OperationTresorerie[];
    meta: { current_page: number; last_page: number; per_page: number; total: number; from: number | null; to: number | null };
    /** Sur tout le filtre, opérations annulées exclues. */
    totaux: Record<TypeOperation, string>;
}

/** Catégorie rapide d'une dépense ou d'une recette. Le taux n'est qu'une suggestion. */
export interface CategorieOperation {
    cle: string;
    label: string;
    type: 'depense' | 'recette';
    taux_tva: number | null;
    compte: { id: number; code: string; label: string } | null;
}

/** GET /tresorerie/remises/cheques */
export interface ChequesARemettre {
    au: string | null;
    data: ChequeRecu[];
    totaux: {
        nombre: number;
        cheques: string;
        /** Chèques reçus encore en 5111, toutes origines. */
        transit_recus: string;
        /** transit_recus − chèques listés : remettable en `montant_hors_pieces`. */
        historique_non_rattache: string;
        /** Chèques listés que 5111 ne couvre plus (sans doute déjà remis par une OD). */
        cheques_non_couverts: string;
    };
}

/** GET /tresorerie/comptes/{id}/ouverture */
export interface ContexteOuvertureTresorerie {
    ouverture: OperationTresorerieDetail | null;
    premier_mouvement: string | null;
    date_proposee: string;
    date_max: string;
    /** Non null : une reprise de balance a déjà ouvert ce compte, la saisie sera refusée. */
    reprise_de_balance: { numero: string; date: string } | null;
}

/* Prévisionnel et charges récurrentes (lot 3) ----------------------- */

export type RubriqueEncaissement = 'clients' | 'effets' | 'cheques' | 'recurrentes' | 'comptabilise';
export type RubriqueDecaissement = 'fournisseurs' | 'effets' | 'cheques' | 'charges' | 'tva' | 'comptabilise';
export type SensPrevisionnel = 'encaissements' | 'decaissements';

/** Une colonne du prévisionnel : chaque rubrique et leur total, en chaînes « 1234.56 ». */
export interface FluxPrevisionnel {
    encaissements: Record<RubriqueEncaissement | 'total', string>;
    decaissements: Record<RubriqueDecaissement | 'total', string>;
}

/** Une semaine, du lundi au dimanche ; la première contient aujourd'hui. */
export interface SemainePrevisionnel extends FluxPrevisionnel {
    numero: number;
    debut: string;
    fin: string;
    solde_debut: string;
    solde_fin: string;
}

export interface RetardRubrique {
    montant: string;
    nombre: number;
}

export interface ParametresPrevisionnel {
    /** Négatif admis : une autorisation de découvert. */
    seuil_alerte: string;
    tva_previsionnel: boolean;
    tva_periodicite: 'mensuelle' | 'trimestrielle';
}

export interface PeriodeTva {
    /** « 2026-11 » ou « 2026-T4 ». */
    periode: string;
    libelle: string;
    debut: string;
    fin: string;
    echeance: string;
    close: boolean;
    collectee: string;
    deductible: string;
    net: string;
    credit_impute: string;
    a_payer: string;
    payee: boolean;
    en_retard: boolean;
}

/** GET /tresorerie/previsionnel */
export interface Previsionnel {
    aujourdhui: string;
    parametres: ParametresPrevisionnel & { retards_clients: 'exclure' | 'inclure' };
    depart: { date: string; banques: string; caisses: string; solde: string };
    semaines: SemainePrevisionnel[];
    /** Pour information, HORS solde : charges récurrentes et TVA n'y sont pas projetées. */
    au_dela: FluxPrevisionnel & { debut: string };
    en_retard: {
        /** inclus : comptées en semaine 1 (les créances seulement sur demande). */
        encaissements: Record<'clients' | 'effets' | 'recurrentes', RetardRubrique> & { total: string; inclus: boolean };
        decaissements: Record<'fournisseurs' | 'effets' | 'charges' | 'tva', RetardRubrique> & { total: string; inclus: boolean };
    };
    /** La première semaine dont le solde de fin passe STRICTEMENT sous le seuil. */
    alerte: { semaine: number; debut: string; fin: string; solde_fin: string; seuil: string } | null;
    tva: {
        actif: boolean;
        estimation: true;
        periodicite: 'mensuelle' | 'trimestrielle';
        methode: string;
        dernier_paiement: string | null;
        credit_reporte: string;
        periodes: PeriodeTva[];
    };
    informations: {
        avoirs_non_imputes: RetardRubrique;
        retards_charges_depuis: string;
    };
}

export type TypeLignePrevisionnel =
    | 'facture_vente'
    | 'facture_achat'
    | 'effet_a_recevoir'
    | 'effet_a_payer'
    | 'cheque_recu'
    | 'transit_5111'
    | 'cheques_emis_5111'
    | 'echeance_charge'
    | 'tva'
    | 'ecriture'
    /** Solde d'ouverture d'un tiers repris sans facture (fiche du tiers) : ce qu'il en reste dû. */
    | 'solde_ouverture';

export type LienPrevisionnel =
    | { type: 'vente' | 'achat' | 'effet' | 'operation' | 'ecriture' | 'tiers'; id: number }
    | { type: 'charge'; id: number; periode: string };

/** Une ligne du détail d'une case : une pièce, une échéance ou une écriture. */
export interface LignePrevisionnel {
    rubrique: string;
    type: TypeLignePrevisionnel;
    id: number | null;
    code: string | null;
    libelle: string | null;
    tiers: { id: number; code: string | null; name: string } | null;
    /** Factures : comment le reste attendu se calcule. */
    calcul?: { total_ttc: string; regle: string; effets: string; avoirs_imputes: string };
    estimation?: boolean;
    lien: LienPrevisionnel | null;
    echeance_origine: string | null;
    date_prevue: string;
    en_retard: boolean;
    /** Peut être négatif (ajustement du transit 5111). */
    montant: string;
}

/** GET /tresorerie/previsionnel/detail */
export interface DetailPrevisionnel {
    semaine: { numero: number; debut: string; fin: string } | 'en_retard' | 'au_dela';
    rubrique: string;
    total: string;
    lignes: LignePrevisionnel[];
}

export type PeriodiciteCharge = 'hebdomadaire' | 'mensuelle' | 'trimestrielle' | 'semestrielle' | 'annuelle';
export type EtatEcheance = 'a_venir' | 'en_retard' | 'payee' | 'ignoree';

/** Une échéance calculée d'une charge récurrente (jamais stockée). */
export interface EcheanceCharge {
    charge: {
        id: number;
        libelle: string;
        type: 'depense' | 'recette';
        categorie: string | null;
        mode: string;
        statut: 'active' | 'suspendue';
        tiers: { id: number; code: string | null; name: string } | null;
    };
    /** « 2026-12 », « 2026-T4 », « 2026-S2 », « 2026 », « 2026-W48 ». */
    periode: string;
    /** « novembre 2026 », « 4e trimestre 2026 »… */
    libelle_periode: string;
    date: string;
    montant_prevu: string;
    etat: EtatEcheance;
    operation: { id: number; code: string; date: string; montant: string } | null;
    ignoree: { motif: string | null; par: { id: number; name: string } | null; le: string | null } | null;
}

export interface EcheancierCharges {
    du: string;
    au: string;
    data: EcheanceCharge[];
    totaux: Record<EtatEcheance, RetardRubrique>;
}

/** Une charge (ou recette) récurrente et son résumé. */
export interface ChargeRecurrente {
    id: number;
    type: 'depense' | 'recette';
    libelle: string;
    categorie: string | null;
    /** null : celui de la catégorie, résolu au paiement. */
    compte_contrepartie: { id: number; code: string; label: string } | null;
    /** Le TTC prévu. */
    montant: string;
    taux_tva: number | null;
    /** null : le compte par défaut du mode, résolu au paiement. */
    compte_tresorerie: CompteTresorerieResume | null;
    mode: string;
    tiers: { id: number; code: string | null; name: string } | null;
    periodicite: PeriodiciteCharge;
    /** 1-31 ; 1-7 en hebdomadaire (1 = lundi). */
    jour_echeance: number;
    date_debut: string;
    date_fin: string | null;
    /** Sa date de fin est passée. */
    terminee: boolean;
    statut: 'active' | 'suspendue';
    suspensions: { du: string; au: string | null }[];
    notes: string | null;
    cree_par: { id: number; name: string } | null;
    created_at: string | null;
    prochaine_echeance: EcheanceCharge | null;
    en_retard: RetardRubrique;
    /** Paiements VALIDES. */
    nombre_paiements: number;
    supprimable: boolean;
    /** Nature et périodicité figées : un paiement (même annulé) ou une échéance ignorée. */
    structure_figee: boolean;
}

/** GET /tresorerie/charges/{id} */
export interface ChargeRecurrenteDetail extends ChargeRecurrente {
    echeancier: EcheancierCharges;
}

/** POST …/echeances/{periode}/payer */
export interface PaiementEcheance {
    data: OperationTresorerieDetail;
    echeance: EcheanceCharge;
}
