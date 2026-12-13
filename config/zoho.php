<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Zoho Books
    |--------------------------------------------------------------------------
    |
    | Accès en LECTURE à Zoho Books, pour rapatrier tiers et factures.
    |
    | ⚠️ LE CENTRE DE DONNÉES COMPTE. Un compte européen ne répond pas sur les
    | domaines `.com` de la documentation : l'authentification échouerait sur un
    | « invalid client » parfaitement trompeur, puisque les identifiants sont
    | bons. Les valeurs par défaut ci-dessous visent l'Europe, qui est le centre
    | de l'organisation Media Desk.
    |
    | Aucune de ces valeurs n'a sa place dans le dépôt : elles vivent dans .env.
    |
    */

    'books' => [
        'client_id' => env('ZOHO_CLIENT_ID'),
        'client_secret' => env('ZOHO_CLIENT_SECRET'),

        // Jeton de rafraîchissement : il ne périme pas, contrairement au code
        // d'autorisation qui l'a engendré (valable quelques minutes, à usage unique).
        'refresh_token' => env('ZOHO_REFRESH_TOKEN'),

        'organization_id' => env('ZOHO_BOOKS_ORGANIZATION_ID'),

        'accounts_url' => env('ZOHO_ACCOUNTS_URL', 'https://accounts.zoho.eu'),
        'api_url' => env('ZOHO_BOOKS_API_URL', 'https://www.zohoapis.eu/books/v3'),

        // Zoho borne ses appels par minute. On respire entre deux pages plutôt
        // que de se faire couper au milieu d'un import de plusieurs centaines
        // d'enregistrements.
        'pause_entre_pages_ms' => (int) env('ZOHO_PAUSE_PAGES_MS', 400),

        // Même prudence pour les images d'articles, une requête chacune : 700 ms
        // d'écart, c'est au plus ~85 appels par minute, sous la limite de Zoho
        // (une centaine) même avec les pages et le jeton par-dessus.
        'pause_entre_images_ms' => (int) env('ZOHO_PAUSE_IMAGES_MS', 700),

        // Le détail d'une facture fournisseur ou d'une dépense coûte un appel
        // chacun (la liste ne porte ni les lignes ni les règlements).
        'pause_entre_details_ms' => (int) env('ZOHO_PAUSE_DETAILS_MS', 300),
    ],

    /*
    |--------------------------------------------------------------------------
    | Correspondance des comptes Zoho Books → plan comptable CGNC
    |--------------------------------------------------------------------------
    |
    | PROPOSITION PAR DÉFAUT, versionnée, pour la reprise des achats et des
    | dépenses (zoho:import-achats). Chaque entreprise peut la corriger compte
    | par compte (zoho:comptes … --associer="Lodging=6131") : sa décision est
    | rangée en base et l'emporte sur ce qui suit.
    |
    | La clé est le NOM du compte tel que Books l'affiche (les comptes standard
    | de Books gardent leur nom anglais, quelle que soit la langue de
    | l'organisation) ; le rapprochement ignore casse, accents et espaces.
    |
    | `null` = PAS de correspondance proposée, volontairement : une pièce qui
    | touche ce compte est REFUSÉE et listée, jusqu'à ce que l'entreprise en
    | décide. C'est le cas des comptes fourre-tout (« Uncategorized », « Other
    | Expenses ») et de ceux dont le code CGNC juste n'est pas au plan livré
    | (pertes sur créances, pertes de change, RRR obtenus) : les ranger
    | d'office dans un compte voisin serait un compte d'attente qui ne dit pas
    | son nom.
    |
    | Seuls des codes de PlanComptableMarocain sont proposés : un code absent du
    | plan ferait refuser chaque pièce. Le comptable peut viser un sous-compte
    | qu'il a créé (61251, 61254…) par --associer.
    |
    */

    'comptes' => [
        // Charges (classe 6)
        'Advertising And Marketing' => '6144',   // Publicité, publications et relations publiques
        'Air Travel Expense' => '6143',          // Déplacements, missions et réceptions
        'Automobile Expense' => '6125',          // carburant et petit entretien (cf. CategoriesOperations « carburant »)
        'Bank Fees and Charges' => '6147',       // Services bancaires
        'Consultant Expense' => '6136',          // Rémunérations d'intermédiaires et honoraires
        'Credit Card Charges' => '6147',         // Services bancaires
        'Fuel/Mileage Expenses' => '6125',       // Achats non stockés (carburant)
        'IT and Internet Expenses' => '6145',    // Frais postaux et de télécommunications
        'Janitorial Expense' => '6126',          // Prestations de services (nettoyage)
        // PAS de proposition : chez Media Desk, les 56 dépenses de Books sont
        // TOUTES sous « Lodging » (6 000 MAD le 1er du mois, mai 2022 → déc.
        // 2026) — un loyer (6131), pas un hébergement en déplacement (6143).
        // Proposer l'un ou l'autre rangerait ~336 000 MAD sans que personne
        // l'ait décidé : chaque entreprise tranche par zoho:comptes.
        'Lodging' => null,
        'Meals and Entertainment' => '6143',     // Déplacements, missions et réceptions
        'Office Supplies' => '6125',             // Fournitures de bureau (achats non stockés)
        'Parking' => '6143',                     // Frais de déplacement
        'Postage' => '6145',                     // Frais postaux
        'Printing and Stationery' => '6125',     // Imprimés et fournitures
        'Rent Expense' => '6131',                // Locations et charges locatives
        'Repairs and Maintenance' => '6126',     // faute de 6133 au plan livré
        'Salaries and Employee Wages' => '6171', // Rémunérations du personnel
        'Telephone Expense' => '6145',           // Télécommunications
        'Cost of Goods Sold' => '6111',          // Achats de marchandises
        'Inventory Asset' => '6111',             // un achat de marchandise se constate en 6111, le stock à l'inventaire

        // Immobilisations (classe 2) : TVA en 34551
        'Furniture and Equipment' => '2352',     // Matériel de bureau (2351 mobilier, 2355 informatique)

        // Sans correspondance : pièce refusée jusqu'à décision
        'Uncategorized' => null,
        'Other Expenses' => null,
        'Bad Debt' => null,                      // 6182 pertes sur créances : absent du plan
        'Depreciation Expense' => null,          // une dotation n'est pas un achat
        'Exchange Gain or Loss' => null,         // 6331 pertes de change : absent du plan
        'Purchase Discounts' => null,            // 6119 RRR obtenus : absent du plan
        'Prepaid Expenses' => null,
        'Employee Advance' => null,
    ],

    /*
    | Comptes de paiement de Books (« Paid Through ») → trésorerie CGNC.
    |
    | Sans entrée ici, un compte que Books déclare de type « bank » va sur la
    | banque par défaut (mapping `banque`, 5141) — une banque est une banque.
    | Tout autre type sans entrée est refusé.
    |
    | Un compte de paiement peut aussi répondre au COMPTE COURANT D'UN ASSOCIÉ
    | (4463 ou un sous-compte) : ce qu'il « paie » est l'argent d'un associé,
    | pas celui d'une caisse. Dépense → OD D charge + TVA / C 4463 ; règlement
    | de facture → D 4411 / C 4463 ; aucune trésorerie ne bouge. C'est une
    | décision d'entreprise, pas une proposition : zoho:comptes
    | --associer="Petty Cash=4463" (Media Desk, décision du 2026-12-13). Aucun
    | autre compte de classe 4 n'est admis.
    */
    'tresorerie' => [
        'Petty Cash' => '5161',                  // Caisse
        'Undeposited Funds' => null,             // fonds en transit : pas une trésorerie
        'PayPal Clearing' => null,               // compte de compensation
        'Employee Reimbursements' => null,       // dette envers un salarié, pas une sortie de banque
    ],

    /*
    | Droit à déduction de la TVA, par NOM de taxe de Books.
    |
    | Une taxe absente d'ici est déductible : c'est la règle (34552 sur les
    | charges, 34551 sur les immobilisations). `null` = À TRANCHER : la pièce
    | qui la porte est refusée jusqu'à ce que l'entreprise décide
    | (zoho:comptes --tva="TVA GASOIL=non-deductible"). `non_deductible` =
    | la TVA reste dans la charge.
    |
    | « TVA GASOIL » : l'art. 106-I du CGI exclut du droit à déduction les
    | produits pétroliers qui ne sont ni matière première ni source d'énergie
    | de la production — le cas du carburant d'une agence ; pas celui d'un
    | transporteur. La réponse dépend du métier : on ne la devine pas.
    */
    'taxes' => [
        'TVA GASOIL' => null,
    ],

];
