{{-- Habillage commun des pièces imprimées (vente et achat).
     DomPDF ne connaît ni flex, ni grid, ni variables CSS, ni position: sticky :
     la mise en page passe par des TABLES et les couleurs sont écrites en dur.
     Palette : encre #0f172a, #334155, #64748b ; filets #e2e8f0 ; accent #047857 ;
     fond doux #ecfdf5 bordé de #a7f3d0. --}}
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
    body { font-family: DejaVu Sans, sans-serif; font-size: 12.4px; line-height: 1.45; color: #0f172a; }
    .mono { font-family: DejaVu Sans Mono, monospace; }
    .petit { font-size: 10.4px; color: #64748b; }
    .num { text-align: right; white-space: nowrap; }

    /* Filigrane : posé en premier dans le corps, donc peint sous le contenu, et
       « fixed » pour revenir sur chaque page. */
    .filigrane { position: fixed; top: 330px; left: -40px; right: -40px; text-align: center; transform: rotate(-30deg);
        font-size: 84px; font-weight: bold; letter-spacing: 8px; color: #b3262e; opacity: 0.1; z-index: -1; }

    /* --- En-tête : émetteur à gauche, type et numéro à droite. --- */
    table.tete { width: 100%; border-collapse: collapse; }
    table.tete > tbody > tr > td { vertical-align: top; }
    .emetteur-nom { font-size: 18.2px; font-weight: bold; color: #0f172a; margin-bottom: 2px; }
    .emetteur-ligne { color: #334155; font-size: 11.4px; line-height: 1.5; }
    .type { font-size: 26px; font-weight: bold; letter-spacing: 1.2px; color: #047857; text-align: right; line-height: 1; }
    .numero { font-family: DejaVu Sans Mono, monospace; font-size: 15.6px; font-weight: bold; text-align: right; margin-top: 6px; }
    .non-definitif { color: #b3262e; font-size: 10.4px; font-weight: bold; letter-spacing: 1px; text-align: right; margin-top: 3px; }
    table.reperes { margin-top: 7px; margin-left: auto; border-collapse: collapse; font-size: 11.4px; }
    table.reperes td { padding: 1.6px 0 1.6px 14px; text-align: right; white-space: nowrap; }
    table.reperes td.libelle { color: #64748b; }
    .solde { margin-top: 7px; margin-left: auto; width: 170px; background: #ecfdf5; border: 1px solid #a7f3d0; border-radius: 5px; padding: 5px 9px; text-align: right; }
    .solde-libelle { font-size: 9.8px; font-weight: bold; letter-spacing: 1px; text-transform: uppercase; color: #64748b; }
    .solde-montant { font-size: 16.9px; font-weight: bold; color: #0f172a; }

    /* --- Deux blocs : destinataire (fond doux) et conditions. --- */
    table.blocs { width: 100%; border-collapse: collapse; margin: 20px 0 15px; }
    table.blocs > tbody > tr > td.bloc { vertical-align: top; border: 1px solid #e2e8f0; border-radius: 7px; padding: 9px 11px; }
    table.blocs > tbody > tr > td.bloc.accent { background: #ecfdf5; border-color: #a7f3d0; }
    .etiquette { font-size: 9.5px; font-weight: bold; letter-spacing: 1.1px; text-transform: uppercase; color: #64748b; margin-bottom: 4px; }
    .nom { font-size: 14.3px; font-weight: bold; color: #0f172a; margin-bottom: 2px; }
    .bloc-ligne { font-size: 11.4px; color: #334155; line-height: 1.5; }
    .bloc-ligne strong { color: #0f172a; }

    /* --- Lignes : en-tête sombre, petites capitales espacées. L'en-tête du
       tableau se répète en haut de chaque page (thead), une ligne n'est jamais
       coupée entre deux pages. --- */
    table.lignes { width: 100%; border-collapse: collapse; font-size: 11.4px; }
    table.lignes thead th { background: #0f172a; color: #ffffff; font-weight: bold; font-size: 9.5px; letter-spacing: 0.8px;
        text-transform: uppercase; padding: 6px 7px; text-align: left; }
    table.lignes thead th.num { text-align: right; }
    table.lignes tbody td { padding: 6px 7px; border-bottom: 1px solid #e2e8f0; vertical-align: top; }
    table.lignes tbody tr { page-break-inside: avoid; }
    .ref { font-family: DejaVu Sans Mono, monospace; font-weight: bold; font-size: 10.4px; white-space: nowrap; }
    .colis { font-size: 10.4px; color: #64748b; margin-top: 1px; }

    /* --- Bas : montant en lettres et cachet à gauche, totaux à droite. Toute la
       clôture d'un seul tenant : si elle ne tient plus en bas de page, elle passe
       entière à la suivante (DomPDF ne la coupe que si elle dépasse une page). --- */
    .cloture { page-break-inside: avoid; margin-top: 15px; }
    table.bas { width: 100%; border-collapse: collapse; }
    table.bas > tbody > tr > td { vertical-align: top; }
    .lettres { font-size: 11.4px; color: #334155; line-height: 1.5; }
    .lettres strong { color: #0f172a; }
    table.totaux { width: 100%; border-collapse: collapse; font-size: 12px; }
    table.totaux td { padding: 3.5px 0; }
    table.totaux td.valeur { text-align: right; white-space: nowrap; padding-left: 8px; }
    table.totaux tr.ttc td { border-top: 1.5px solid #0f172a; padding-top: 6px; font-size: 15.6px; font-weight: bold; color: #047857; }
    table.totaux tr.sep td { border-top: 1px solid #e2e8f0; }
    table.totaux tr.du td { font-weight: bold; }
    table.cadres { width: 100%; border-collapse: separate; border-spacing: 0; margin-top: 12px; }
    table.cadres td.cadre { border: 1px solid #cbd5e1; border-radius: 7px; height: 78px; padding: 6px 9px; vertical-align: top; }
    .cadre-aide { font-size: 10.1px; color: #64748b; margin-top: 3px; line-height: 1.6; }
    .remarques { margin-top: 13px; font-size: 11.4px; color: #334155; line-height: 1.55; }

    /* Le bandeau légal se répète sur CHAQUE page : une page détachée d'une
       facture doit rester identifiable et régulière. */
    .pied { position: fixed; bottom: -50px; left: 0; right: 0; border-top: 1px solid #e2e8f0; padding-top: 6px;
        font-size: 9.5px; color: #64748b; text-align: center; line-height: 1.55; }
    .pied strong { color: #334155; }
    .pagination:after { content: "Page " counter(page); }
</style>
@if (! empty($web))
    @include('pdf.partials.web')
@endif
