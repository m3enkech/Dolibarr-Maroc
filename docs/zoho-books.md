# Reprise des données Zoho Books

Import en **lecture seule** depuis Zoho Books vers Dolibarr. Rien n'est jamais
écrit côté Zoho.

## 1. Obtenir un jeton de rafraîchissement

Un code d'autorisation ne sert qu'une fois et expire en quelques minutes ; c'est
le **jeton de rafraîchissement** qu'il faut, et lui ne périme pas.

> ⚠️ **Le centre de données compte.** Un compte européen n'accepte ni
> `accounts.zoho.com` ni `zohoapis.com`. L'erreur renvoyée est alors
> `invalid_client`, ce qui laisse croire à tort que les identifiants sont faux.
> L'organisation Media Desk est européenne : tout passe par `.eu`.

### a. Créer une application « Self Client »

Sur <https://api-console.zoho.eu> → **Self Client** (et non « Server-based » :
il n'y a pas de navigateur dans une commande console, donc pas d'URL de retour).

Notez le **Client ID** et le **Client Secret**.

### b. Engendrer un code

Onglet **Generate Code**, avec :

| Champ | Valeur |
| --- | --- |
| Scope | `ZohoBooks.contacts.READ,ZohoBooks.invoices.READ,ZohoBooks.settings.READ` |
| Time Duration | 10 minutes |
| Scope Description | `Reprise Dolibarr` |

Choisissez l'organisation **Media Desk** si Zoho la demande.

### c. Échanger le code contre le jeton

Le code expire vite : enchaînez tout de suite. Depuis PowerShell, en
remplaçant les trois valeurs :

```powershell
$r = Invoke-RestMethod -Method POST -Uri "https://accounts.zoho.eu/oauth/v2/token" -Body @{
    grant_type    = "authorization_code"
    client_id     = "VOTRE_CLIENT_ID"
    client_secret = "VOTRE_CLIENT_SECRET"
    code          = "LE_CODE_QUE_VOUS_VENEZ_DE_GENERER"
}
$r.refresh_token
```

La réponse contient `refresh_token`. **Gardez-le pour vous** : il ouvre l'accès
à votre comptabilité, il n'a sa place que dans `.env`.

Si la réponse dit `invalid_code`, le code a expiré — régénérez-en un et
recommencez. S'il dit `invalid_client`, vérifiez que vous êtes bien sur `.eu`.

### d. Renseigner `.env`

```
ZOHO_CLIENT_ID=1000.xxxxxxxx
ZOHO_CLIENT_SECRET=xxxxxxxx
ZOHO_REFRESH_TOKEN=1000.xxxxxxxx
ZOHO_BOOKS_ORGANIZATION_ID=20080363566
```

`20080363566` est l'organisation **Media Desk** (MAD, Zoho One). Attention à ne
pas viser « Media Bookings Org », qui est en dollars.

## 2. Importer les tiers

**Toujours en simulation d'abord.** Elle lit tout, n'écrit rien, et rend
exactement le rapport de ce qui serait fait :

```bash
php artisan zoho:import-tiers admin@mediadesk.ma --simulation --journal=reprise-tiers.csv
```

Puis, une fois le journal relu :

```bash
php artisan zoho:import-tiers admin@mediadesk.ma --journal=reprise-tiers.csv
```

L'adresse est celle d'un utilisateur de l'entreprise de destination : sans
contexte d'entreprise, le cloisonnement multi-entreprises est fail-closed et
rien ne s'écrirait.

### Ce que fait le rapprochement

- **Sur l'ICE**, comparé sur ses chiffres seuls — espaces et tirets varient d'un
  système à l'autre. C'est l'identifiant officiel d'une entreprise marocaine :
  unique et stable, là où le nom produit un doublon à la première abréviation.
- **Un contact client ET fournisseur ne fait qu'un seul tiers**, portant les deux
  drapeaux. Books tient deux fiches, Dolibarr n'en veut qu'une.
- **Aucune donnée existante n'est écrasée.** Un tiers déjà saisi a pu être
  corrigé à la main ; on ne remplit que les champs vides et on lève les drapeaux
  de rôle. L'import est donc rejouable sans rien abîmer.
- **Sans ICE**, on retombe sur le nom normalisé (accents, casse et espaces
  neutralisés). Ces créations-là sont **signalées à part** : c'est là que
  d'éventuels doublons se cachent, et elles méritent un coup d'œil.
- Rien n'est écarté en silence : le journal CSV donne, ligne à ligne, l'action et
  sa raison.

## 3. Importer les articles

À jouer **après** les tiers et **avant** les factures : une ligne de facture qui
ne retrouve pas son article reste un simple libellé — elle s'affiche, mais elle
ne compte ni dans l'état du stock, ni dans le réappro fondé sur les ventes, ni
dans le détail par dépôt.

```bash
php artisan zoho:import-articles books@mediadesk.local --simulation --journal=reprise-articles.csv
php artisan zoho:import-articles books@mediadesk.local --journal=reprise-articles.csv
```

### Deux décisions qui ne se rattrapent pas

**Le SKU devient la référence Dolibarr** quand il tient dans la colonne (20
caractères) et qu'il est libre. « T-TN211 » est ce que les équipes cherchent et
dictent au téléphone ; leur servir « PR-0042 » à la place leur ferait perdre leur
catalogue. À défaut, la séquence maison reprend la main et le rapport le dit.

**Le type suit `product_type`, jamais `track_inventory`.** Books ne suit *aucun*
stock dans cette organisation : les 1 698 articles y sont tous à
`track_inventory: false`. S'y fier ferait de tout le catalogue des *services*,
c'est-à-dire des articles sans stock — et le type d'un produit ne se change plus
ensuite. `product_type` dit ce que l'article **est** (`goods` ou `service`),
indépendamment de ce que Books comptait.

Un taux de TVA hors barème marocain (0, 7, 10, 14, 20) est ramené à 20 % et
signalé : un taux exotique passerait à l'import mais rendrait la fiche produit
impossible à enregistrer ensuite.

### Les images des articles

Une centaine d'articles sur 1 698 ont une image chez Books. La liste
`GET /items` le dit par trois champs — `image_name`, `image_type` et
`image_document_id` — mais ne porte pas l'image elle-même : elle se lit article
par article, par `GET /items/{item_id}/image`, qui rend **le fichier** (octets
et `Content-Type`), et du JSON (`code`, `message`) en cas de refus.

⚠️ Cette route n'est pas listée dans la documentation publique de l'API Books v3
(seule l'API Zoho Inventory, qui partage le même catalogue, la documente :
« Retrieve an item image »). Le client la traite donc avec méfiance : un 404 veut
dire « pas d'image », une réponse en JSON est un refus, et ce qui arrive n'est
jamais pris au mot — c'est le CONTENU qui décide (voir plus bas).

```bash
# Le comptage, sans rien télécharger :
php artisan zoho:import-articles books@mediadesk.local --simulation
# Avec les images (par défaut) :
php artisan zoho:import-articles books@mediadesk.local --journal=reprise-articles.csv
# Sans les images :
php artisan zoho:import-articles books@mediadesk.local --sans-images
```

⚠️ En production (Docker), **toujours avec `-u www-data`** (l'alias `art` de
[deploiement-vps.md](deploiement-vps.md) le fait) : lancée en root, la commande
créerait le dossier des images en root, et l'application ne pourrait plus y
écrire. Le démarrage du conteneur répare ce cas, mais autant ne pas le créer.

Le rapport ajoute un tableau **« Images reprises / Déjà à jour / Refusées /
Retirées »** (« Images à reprendre » et « À retirer » en simulation) et le
journal CSV une colonne `image`.

- **Rejouable sans appel inutile.** Le produit retient l'`image_document_id`
  (colonne `image_source`). Tant qu'il n'a pas changé, rien ne part sur le
  réseau : un second import ne télécharge aucune image. Une image changée chez
  Books (nouveau document) remplace l'ancienne, dont les fichiers sont supprimés.
- **Une image posée à la main dans Dolibarr n'est jamais écrasée** — même règle
  que pour les autres champs.
- **Une image retirée dans Dolibarr ne revient pas.** Le retrait est retenu
  (`image_source` = `retiree:<document>`) ; seule une NOUVELLE image chez Books
  (autre document) serait reprise.
- **Une image supprimée chez Books est retirée de Dolibarr** (comptée
  « Retirées »), à condition qu'elle vienne de Books — jamais une image posée à
  la main. Seulement si la liste de Books porte les champs d'image vides : une
  réponse qui ne les contiendrait pas du tout n'efface rien.
- **Une image refusée n'arrête rien.** Type hors liste (SVG, GIF…), plus de 5 Mo,
  fichier illisible, 404 ou refus de Zoho : l'article est importé, l'image est
  comptée « refusée », la raison va dans le journal CSV et dans
  `storage/logs/laravel.log`. Un refus dû au CONTENU (type, poids, 404) est
  retenu (`image_source` = `refus:<document>`) : il n'est plus retéléchargé tant
  que Books ne change pas d'image. Un refus dû au réseau, à Zoho ou au disque du
  serveur n'est pas retenu : le prochain import réessaie.
- **Mémoire.** Une image dont le décodage dépasserait la mémoire restante de
  PHP (environ 8 octets par pixel pour un PNG, 5 pour un JPEG) est refusée
  avant d'être décodée ; la réponse de Zoho est lue en flux et coupée à 5 Mo.
- **Quota.** Zoho borne ses appels à une centaine par minute : on espace les
  téléchargements de 700 ms (`ZOHO_PAUSE_IMAGES_MS`), soit une centaine
  d'images en un peu plus d'une minute.
- `--simulation` compte les images à reprendre **sans en télécharger aucune**.

Chaque image passe par le même contrôle qu'un envoi depuis la fiche produit :
JPEG, PNG ou WebP seulement, jugés sur leurs octets ; **ré-encodée** (WebP, ou
JPEG si GD n'a pas WebP), plus grand côté ramené à 1 600 px, miniature de
320 px ; métadonnées (EXIF, GPS) supprimées ; stockée sur le disque **privé**
(`storage/app/private/produits/<entreprise>/…`, dans le volume `app-storage`
qui survit aux redéploiements), lue seulement par lien signé.

## 4. Importer les factures

À jouer **en dernier**. Comptez du temps : Books ne donne pas les lignes dans la
liste, il faut un appel par facture.

```bash
php artisan zoho:import-factures books@mediadesk.local --simulation --journal=reprise-factures.csv
php artisan zoho:import-factures books@mediadesk.local --journal=reprise-factures.csv
```

| Option | Effet |
| --- | --- |
| `--simulation` | joue tout puis **annule** : le résultat annoncé est le vrai |
| `--depuis=2024-01-01` | ne reprend que les factures de ce jour ou après |
| `--avec-stock` | sort aussi la marchandise du stock (voir ci-dessous) |
| `--sans-paiements` | n'enregistre aucun règlement |

### Les partis pris

**La facture garde son numéro.** « MDK24-00110 » est imprimé sur le papier que le
client détient ; renuméroter en « FA-0001 » rendrait l'archive introuvable le
jour d'un contrôle.

**Le montant de Books fait foi, et ce qui ne tombe pas juste est refusé.** Après
écriture, le total du document est comparé à celui de Books ; au-delà d'un
centime d'arrondi par ligne, la facture est annulée et signalée. Un trou qu'on
voit vaut mieux qu'un chiffre d'affaires faux qu'on ne voit pas — et comme
l'import est rejouable, la pièce corrigée rentrera au passage suivant.

**La remise est déduite, pas lue.** Le champ `discount` de Books vaut tantôt un
pourcentage, tantôt une somme, selon un réglage d'organisation. Le rapport entre
le brut (quantité × prix) et le net (`item_total`) ne dépend, lui, d'aucun
réglage. Frais de port, ajustement et arrondi deviennent des lignes à part —
sans quoi le total ne tomberait jamais juste.

**La reprise ne passe pas par `valider()`.** Valider une facture vivante
déclenche des effets destinés au présent — sortie de stock, et demain
télédéclaration ou relance. Une reprise écrit la comptabilité et *rien d'autre*,
sauf demande explicite.

**Le stock ne bouge pas par défaut.** Books n'en suivait aucun : sortir quatre
ans de ventes sans le moindre achat en regard enfoncerait chaque article à des
milliers d'unités négatives. Le stock de départ s'établit par un **inventaire**,
à la date du jour — pas en rejouant l'histoire. `--avec-stock` pour passer outre.

**Les règlements suivent les factures.** Sans eux, les factures soldées depuis
des années s'afficheraient comme impayées et la balance âgée ne voudrait plus
rien dire. Le mode n'est pas dans Books : tout passe en « autre » (banque).

**Une facture déjà reprise ne coûte même pas son appel réseau.** Un import
interrompu se relance sans tout refaire.

### L'obstacle qui reste : la clôture comptable

`ComptaService::creerEcriture` refuse toute écriture datée dans un exercice clos,
et les factures Books remontent à **2021**. La commande lit la dernière année
clôturée *avant* de commencer et l'affiche : si un exercice est clos, toutes les
factures de cette année-là et d'avant seront refusées, une à une et sans
interrompre le reste. Il faut alors rouvrir l'exercice pour reprendre ces
années-là.

### La traçabilité

`tiers`, `produits`, `documents_vente` — et pour les achats `documents_achat`,
`paiements_fournisseur`, `operations_tresorerie`, `ecritures` (dépense payée par un
associé) — portent `source_systeme` + `source_id`,
sous index unique par entreprise. C'est ce qui rend les trois imports rejouables :
au second passage, le rapprochement ne devine plus — il reconnaît.

## 5. Importer les achats

Factures fournisseurs (`bills`), leurs règlements, dépenses hors facture
(`expenses`). Sans eux le CPC n'a que des produits : un résultat égal au chiffre
d'affaires, des dettes fournisseurs à zéro.

À jouer **après** `zoho:import-tiers` (les fournisseurs) et `zoho:import-articles`.

> ⚠️ **Le jeton doit couvrir les achats.** Le scope de la section 1 ne lit que
> contacts, factures et réglages. Engendrez un nouveau jeton avec, en plus :
> `ZohoBooks.bills.READ,ZohoBooks.expenses.READ,ZohoBooks.debitnotes.READ,ZohoBooks.vendorpayments.READ,ZohoBooks.banking.READ,ZohoBooks.accountants.READ`
> (factures fournisseurs, dépenses, avoirs fournisseurs, règlements fournisseurs, comptes de banque, plan des comptes).
> Un scope manquant ne fait pas échouer l'import en silence : le bilan l'affiche en
> avertissement (« types des comptes de paiement illisibles — scope ZohoBooks.banking.READ ? »).

### a. Vérifier la correspondance des comptes

Chaque ligne d'achat de Books est rangée dans un compte (« Rent Expense »,
« Office Supplies »…). Il lui faut son compte CGNC. Une **proposition par
défaut** est versionnée dans `config/zoho.php` (clés `comptes` et
`tresorerie`) ; chaque entreprise la corrige compte par compte, sa décision est
rangée en base (`correspondances_comptes`) et l'emporte.

```bash
php artisan zoho:comptes books@mediadesk.local                       # le tableau, depuis le plan des comptes de Books
php artisan zoho:comptes books@mediadesk.local --hors-ligne          # sans appeler Books
php artisan zoho:comptes books@mediadesk.local --associer="Lodging=6131" --associer="Other Expenses=6126"
php artisan zoho:comptes books@mediadesk.local --associer="Uncategorized="   # aucune : refuser ces pièces
php artisan zoho:comptes books@mediadesk.local --retirer="Lodging"           # revenir à la proposition
```

**Un compte sans correspondance fait REFUSER la pièce** — jamais de compte
d'attente silencieux. La simulation les rassemble dans un tableau « Comptes de
Books sans correspondance CGNC », avec le nombre de pièces bloquées.

> **Chez Media Desk, « Lodging » est un loyer.** Les 56 dépenses de Books
> (mai 2022 → décembre 2026) sont toutes sous « Lodging », 6 000 MAD le 1er de
> chaque mois, payées par la banque « BP », sans TVA — environ 336 000 MAD.
> La proposition n'a donc **aucune** correspondance pour « Lodging » : le sens
> de Books (6143, hébergement en déplacement) rangerait un loyer dans les
> déplacements, et le choisir à la place de l'entreprise serait un rangement
> silencieux. Ces dépenses sont **refusées** tant que rien n'est décidé ; pour
> Media Desk, très probablement `--associer="Lodging=6131"` (Locations et
> charges locatives). Si le bailleur est une personne physique, pensez à la
> **retenue à la source** sur les loyers, que la reprise ne calcule pas.

#### Un compte de paiement tenu par un associé : « Petty Cash » → 4463

Chez Media Desk, « Petty Cash » n'est pas une caisse de l'entreprise : c'est
l'argent qu'un associé avance de sa poche (décision du 2026-12-13). Ce qu'il
paie va donc au **compte courant d'associé** (4463 « Associés — comptes
courants créditeurs », au plan livré ; un sous-compte 44631… convient aussi) :

```bash
php artisan zoho:comptes books@mediadesk.local --associer="Petty Cash=4463"
```

Un **compte de paiement** de Books (type *bank*, *cash*, *payment_clearing*,
*credit_card*, ou listé sous `tresorerie` dans `config/zoho.php`) ne peut
répondre qu'à une **trésorerie** (classe 5) ou au **compte courant d'associé**
(4463…). Tout autre compte est refusé par `zoho:comptes` (`Petty Cash=4411`,
`Petty Cash=6131`), comme tout compte de tiers de classe 4 autre que 4463 pour
n'importe quel compte de Books, et 4463 pour un compte de Books dont le type
connu n'est pas un compte de paiement. La proposition versionnée garde
« Petty Cash » → 5161 : passer à 4463 est une décision d'entreprise.

#### Le droit à déduction de la TVA

Une taxe de Books est déductible par défaut (34552 sur charges, 34551 sur
immobilisations). La clé `taxes` de `config/zoho.php` liste celles qui sont
**à trancher** : « TVA GASOIL » — l'art. 106-I du CGI exclut du droit à
déduction les produits pétroliers qui ne sont ni matière première ni source
d'énergie de la production (le carburant d'une agence ; pas celui d'un
transporteur). Une pièce qui porte une taxe à trancher est refusée.

```bash
php artisan zoho:comptes books@mediadesk.local --tva="TVA GASOIL=non-deductible"   # TVA laissée dans la charge
php artisan zoho:comptes books@mediadesk.local --tva="TVA GASOIL=deductible"
php artisan zoho:comptes books@mediadesk.local --tva="TVA GASOIL="                 # revenir à la proposition
```

Non déductible, la TVA reste sur la facture (le document montre ce que le
fournisseur a facturé) mais l'écriture la passe dans le compte de charge de la
ligne. Le nom de la taxe vient de la ligne (`tax_name`), sinon de
`/settings/taxes` par son identifiant.

Le taux doit être du barème du CGI (0, 7, 10, 14, 20 %) : un taux de 15 % est
refusé, sur une facture comme sur une dépense.

### b. Importer

```bash
php artisan zoho:import-achats books@mediadesk.local --simulation --journal=reprise-achats.csv
php artisan zoho:import-achats books@mediadesk.local --journal=reprise-achats.csv
```

| Option | Effet |
| --- | --- |
| `--simulation` | joue tout (factures, règlements, dépenses) puis **annule** |
| `--depuis=2024-01-01` | ne reprend que les pièces **datées** de ce jour ou après (date AAAA-MM-JJ vérifiée). Borne la date de la pièce, pas celle du règlement : un règlement récent d'une facture plus ancienne n'est ajouté que par un rejeu sans `--depuis`, qui est aussi le seul à rechercher les factures supprimées chez Books |
| `--sans-paiements` | aucun règlement fournisseur — un rejeu sans l'option les ajoutera |
| `--sans-depenses` | ne reprend pas les dépenses hors facture |
| `--journal=…csv` | une ligne par pièce : `piece;zoho_id;numero;date;fournisseur;total;ht;tva;action;raison` |

Le bilan sépare factures (reprises / complétées / déjà présentes / ignorées /
refusées, HT, TVA, TTC), règlements (nombre, montant, refusés) et dépenses.

### Ce que devient chaque pièce

**Facture fournisseur** → `documents_achat` de type facture, validée (sans
`valider()`), numéro Dolibarr `FF-…`, numéro de Books dans `ref_fournisseur`.
Les lignes retrouvent leur article quand l'`item_id` est connu, sinon restent
des libellés. Écriture au journal **AC** :

| | Compte |
| --- | --- |
| D | compte CGNC de **chaque ligne** (sa correspondance), HT — plus sa TVA si elle n'est pas déductible |
| D | 34552 TVA récupérable sur charges (mapping `tva_recuperable`) |
| D | 34551 TVA récupérable sur immobilisations (lignes en 22xx / 23xx) |
| C | 4411 Fournisseurs, TTC, au tiers |

Le TTC **et la TVA** de Books sont contrôlés : une TVA perdue en route (ligne
sans taux, taxe sans `tax_percentage`) fait refuser la pièce au lieu de glisser
dans la charge. Le budget toléré est celui de l'arrondi **effectivement fait**
(prix unitaire ramené à deux décimales, taux de remise, montant de chaque
ligne) : un prix déjà à deux décimales n'en produit presque aucun. Une
**remise d'en-tête** de Books (`discount`, hors `item_level`) est refusée,
jamais confondue avec un arrondi.

**Avoir imputé à une facture** : Books la dit soldée, mais le module Achats n'a
pas d'avoir. La facture est reprise, son reste dû Dolibarr dépasse celui de
Books du montant de l'avoir (gardé dans `source_solde_par_avoir`), le journal le
chiffre et le bilan le totalise. À solder par une OD (D 4411 / C charge et TVA).
Le rejeu ne relit pas ces factures pour un règlement qui n'existe pas.

**Règlement en espèces** d'au moins 5 000 MAD sur une facture taxée : signalé
(art. 106-II du CGI, TVA non déductible), à régulariser. Une **dépense** réglée
en espèces au-delà du seuil passe directement sa TVA dans la charge.

**Règlement** (`payments` du détail du bill) → règlement de la facture
(`paiements_fournisseur`), écriture **BQ** 4411 / trésorerie. La trésorerie
vient du compte « Paid Through » : « BP » (type *bank*) → banque par défaut
5141, « Petty Cash » → caisse 5161 ; une caisse règle en espèces, une banque
selon le libellé de Books (chèque, virement, carte, sinon « autre »).

**Payé par un associé, de sa poche** — le compte « Paid Through » associé au
compte courant d'associé (voir ci-dessous) : aucune trésorerie ne bouge.

| Pièce | Écriture (journal **OD**) | Trace |
| --- | --- | --- |
| Dépense | D charge HT + D 34552 (34551 pour 22xx/23xx) TVA / C 4463 TTC | l'écriture porte `source_id` = `expense_id` ; aucune `operations_tresorerie`, donc pas de contrôle « caisse jamais créditrice » |
| Règlement de facture | D 4411 (au fournisseur) / C 4463 | `paiements_fournisseur` sans trésorerie, `compte_contrepartie_id` = 4463 ; le reste dû baisse comme pour tout règlement |

La fiche de la facture affiche « Compte courant d'associé (4463) » dans la
colonne « Compte » du règlement ; le grand livre, le libellé « Règlement
fournisseur FF-… — réglé par compte courant d'associé (4463) ». Le seuil des
espèces (art. 106-II) s'applique aussi : une dépense que Books dit réglée en
*Cash* pour 5 000 MAD ou plus garde sa TVA dans la charge. Le bilan de
`zoho:import-achats` (simulation comprise) compte à part les dépenses et
règlements passés au compte courant, et leur montant.

**Dépense** → dépense de trésorerie (lot 2, `OperationsDiversesService`) : même
écriture et mêmes contrôles qu'une saisie à l'écran (exercice ouvert, caisse
jamais créditrice, taux du CGI). Une dépense ventilée sur plusieurs comptes ou
plusieurs taux est refusée (une dépense de trésorerie n'a qu'une contrepartie).

**Avoir fournisseur** (`vendorcredits`) → **signalé, non repris** : le module
Achats n'a pas d'avoir fournisseur. À passer en OD.

**Règlement fournisseur non imputé** (`vendorpayments` dont une partie n'est
affectée à aucune facture : avance, acompte, trop-versé) → **signalé, non
repris**, montant compris : la trésorerie de Dolibarr dépasse le relevé
d'autant, à saisir en OD (D 4091 / C 5141).

**Brouillons et pièces annulées** → ignorés, sans appel réseau. Une facture
annulée **après** sa reprise, ou que Books ne liste plus (supprimée), est
**signalée** : elle est toujours dans la comptabilité de Dolibarr.

### Les partis pris

Ceux des ventes — le total de Books fait foi (écart toléré = ce que l'arrondi du
prix unitaire peut produire, absorbé sur la plus grosse ligne et signalé ;
au-delà, pièce refusée), simulation par le vrai chemin, exercice clos → pièce
refusée sans arrêter l'import, annuaire en mémoire alimenté après commit — plus
trois :

1. **Le compte vient de la ligne, pas de l'article.** L'écriture est faite par
   la reprise, ligne à ligne, et non par `ComptaService::ecrireAchat` qui
   déduit le compte de la catégorie d'article.
2. **Pas de `valider()`** : ni entrée en stock, ni fiche d'immobilisation, ni
   prix d'achat mis à jour. Une immobilisation reprise est au bilan (2xxx) mais
   **pas au registre** : à y saisir pour l'amortir.
3. **Chaque règlement a son `source_id`** (`bill_payment_id`). Le rejeu
   **ajoute** les règlements manquants à une facture déjà reprise — y compris
   après un passage `--sans-paiements`, le défaut connu de la reprise des
   ventes. Pour ne pas relire chaque facture, le détail n'est rappelé que si
   « total − solde − avoirs imputés » chez Books dépasse ce qui est déjà
   repris. Si ce rappel échoue (réseau, 429), la facture est comptée en
   règlement **refusé** et figure au tableau des refus.

Refus supplémentaires : fournisseur introuvable (aucun tiers créé au passage :
jouez `zoho:import-tiers`), pièce en devise, doublon probable d'une facture
déjà dans Dolibarr (même fournisseur, même numéro, même montant) — saisie à la
main, **ou reprise de Books sous un autre `bill_id`** (supprimée puis
ressaisie chez Books) —, facture de total nul ou négatif.

## 6. Ce que ce module ne fait pas

- Aucune écriture vers Zoho : l'échange est à sens unique.
- Aucune synchronisation continue. C'est une **reprise d'historique**, déclenchée
  à la main. Une synchronisation courante demanderait une tâche planifiée et une
  stratégie de conflits, qui n'existent pas ici.
- Les devis, bons de commande (ventes comme achats) et avoirs fournisseurs ne
  sont pas repris.
- Le **stock de départ** n'est pas repris — Books n'en tenait pas. Il s'établit
  par un inventaire.
