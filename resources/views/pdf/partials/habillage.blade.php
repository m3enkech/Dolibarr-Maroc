{{-- Habillage commun des pièces imprimées (vente et achat).
     DomPDF ne connaît ni flex, ni grid, ni variables CSS, ni position: sticky :
     la mise en page passe par des TABLES et les couleurs sont écrites en dur.
     Palette : encre #1c1d22, #3f424d, #75798c ; filets #d9dcea ; accent #5d5294 ;
     fond doux #f5f4ff bordé de #e0ddfb. --}}
<style>
    @page { margin: 24px 28px 70px 28px; }
    /* Remise à zéro limitée au CONTENU (« body * »), pas « * » : chez DomPDF, le
       sélecteur universel atteint aussi la boîte de page et y efface les marges
       de @page. Le texte touchait alors les bords de la feuille (0 à 6 pt sur
       595) — lettres coupées sur la dernière page —, et le bandeau légal du bas,
       posé dans la marge basse, tombait hors de la feuille. Pour la même raison,
       ne jamais remettre html ni body à zéro : DomPDF y reporte les marges de
       @page (vérifié : « html, body { margin: 0 } » les annule aussi). */
    body * { margin: 0; padding: 0; box-sizing: border-box; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 9.5px; line-height: 1.45; color: #1c1d22; }
    .mono { font-family: DejaVu Sans Mono, monospace; }
    .petit { font-size: 8px; color: #75798c; }
    .num { text-align: right; white-space: nowrap; }

    /* Filigrane : posé en premier dans le corps, donc peint sous le contenu, et
       « fixed » pour revenir sur chaque page. */
    .filigrane { position: fixed; top: 330px; left: -40px; right: -40px; text-align: center; transform: rotate(-30deg);
        font-size: 84px; font-weight: bold; letter-spacing: 8px; color: #b3262e; opacity: 0.1; z-index: -1; }

    /* --- En-tête : émetteur à gauche, type et numéro à droite. --- */
    table.tete { width: 100%; border-collapse: collapse; }
    table.tete > tbody > tr > td { vertical-align: top; }
    .emetteur-nom { font-size: 14px; font-weight: bold; color: #1c1d22; margin-bottom: 2px; }
    .emetteur-ligne { color: #3f424d; font-size: 8.8px; line-height: 1.5; }
    .type { font-size: 20px; font-weight: bold; letter-spacing: 1.2px; color: #5d5294; text-align: right; line-height: 1; }
    .numero { font-family: DejaVu Sans Mono, monospace; font-size: 12px; font-weight: bold; text-align: right; margin-top: 6px; }
    .non-definitif { color: #b3262e; font-size: 8px; font-weight: bold; letter-spacing: 1px; text-align: right; margin-top: 3px; }
    table.reperes { margin-top: 7px; margin-left: auto; border-collapse: collapse; font-size: 8.8px; }
    table.reperes td { padding: 1.6px 0 1.6px 14px; text-align: right; white-space: nowrap; }
    table.reperes td.libelle { color: #75798c; }
    .solde { margin-top: 7px; margin-left: auto; width: 170px; background: #f5f4ff; border: 1px solid #e0ddfb; border-radius: 5px; padding: 5px 9px; text-align: right; }
    .solde-libelle { font-size: 7.5px; font-weight: bold; letter-spacing: 1px; text-transform: uppercase; color: #75798c; }
    .solde-montant { font-size: 13px; font-weight: bold; color: #1c1d22; }

    /* --- Deux blocs : destinataire (fond doux) et conditions. --- */
    table.blocs { width: 100%; border-collapse: collapse; margin: 20px 0 15px; }
    table.blocs > tbody > tr > td.bloc { vertical-align: top; border: 1px solid #d9dcea; border-radius: 7px; padding: 9px 11px; }
    table.blocs > tbody > tr > td.bloc.accent { background: #f5f4ff; border-color: #e0ddfb; }
    .etiquette { font-size: 7.3px; font-weight: bold; letter-spacing: 1.1px; text-transform: uppercase; color: #75798c; margin-bottom: 4px; }
    .nom { font-size: 11px; font-weight: bold; color: #1c1d22; margin-bottom: 2px; }
    .bloc-ligne { font-size: 8.8px; color: #3f424d; line-height: 1.5; }
    .bloc-ligne strong { color: #1c1d22; }

    /* --- Lignes : en-tête sombre, petites capitales espacées. L'en-tête du
       tableau se répète en haut de chaque page (thead), une ligne n'est jamais
       coupée entre deux pages. --- */
    table.lignes { width: 100%; border-collapse: collapse; font-size: 8.8px; }
    table.lignes thead th { background: #1c1d22; color: #ffffff; font-weight: bold; font-size: 7.3px; letter-spacing: 0.8px;
        text-transform: uppercase; padding: 6px 7px; text-align: left; }
    table.lignes thead th.num { text-align: right; }
    table.lignes tbody td { padding: 6px 7px; border-bottom: 1px solid #d9dcea; vertical-align: top; }
    table.lignes tbody tr { page-break-inside: avoid; }
    .ref { font-family: DejaVu Sans Mono, monospace; font-weight: bold; font-size: 8px; }
    .colis { font-size: 8px; color: #75798c; margin-top: 1px; }

    /* --- Bas : montant en lettres et cachet à gauche, totaux à droite. Toute la
       clôture d'un seul tenant : si elle ne tient plus en bas de page, elle passe
       entière à la suivante (DomPDF ne la coupe que si elle dépasse une page). --- */
    .cloture { page-break-inside: avoid; margin-top: 15px; }
    table.bas { width: 100%; border-collapse: collapse; }
    table.bas > tbody > tr > td { vertical-align: top; }
    .lettres { font-size: 8.8px; color: #3f424d; line-height: 1.5; }
    .lettres strong { color: #1c1d22; }
    table.totaux { width: 100%; border-collapse: collapse; font-size: 9.2px; }
    table.totaux td { padding: 3.5px 0; }
    table.totaux td.valeur { text-align: right; white-space: nowrap; padding-left: 8px; }
    table.totaux tr.ttc td { border-top: 1.5px solid #1c1d22; padding-top: 6px; font-size: 12px; font-weight: bold; color: #5d5294; }
    table.totaux tr.sep td { border-top: 1px solid #d9dcea; }
    table.totaux tr.du td { font-weight: bold; }
    table.cadres { width: 100%; border-collapse: separate; border-spacing: 0; margin-top: 12px; }
    table.cadres td.cadre { border: 1px solid #b2b6ca; border-radius: 7px; height: 78px; padding: 6px 9px; vertical-align: top; }
    .cadre-aide { font-size: 7.8px; color: #75798c; margin-top: 3px; line-height: 1.6; }
    .remarques { margin-top: 13px; font-size: 8.8px; color: #3f424d; line-height: 1.55; }

    /* Le bandeau légal se répète sur CHAQUE page : une page détachée d'une
       facture doit rester identifiable et régulière. */
    .pied { position: fixed; bottom: -50px; left: 0; right: 0; border-top: 1px solid #d9dcea; padding-top: 6px;
        font-size: 7.3px; color: #75798c; text-align: center; line-height: 1.55; }
    .pied strong { color: #3f424d; }
    .pagination:after { content: "Page " counter(page); }
</style>
