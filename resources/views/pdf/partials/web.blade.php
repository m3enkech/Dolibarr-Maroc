{{-- Règles propres à la PAGE D'IMPRESSION du navigateur (`$web`), posées APRÈS
     l'habillage commun. DomPDF ne les reçoit jamais : la vue ne les inclut que
     pour le rendu HTML (/impression), le PDF garde exactement son habillage.

     Ce qui change pour un navigateur :
     - le corps sans la marge de 8 px qu'un navigateur lui donne d'office ;
     - à l'ÉCRAN (dans l'<iframe> de la SPA), le corps EST la feuille A4 : ses
       marges intérieures reprennent celles de @page, le bandeau légal se pose
       au pied de la feuille au lieu de « fixed » hors de la vue, le filigrane
       reste dans la largeur de la feuille (pas de défilement horizontal) ;
     - à l'IMPRESSION, @page dit A4, les fonds (en-tête du tableau, blocs
       verts) s'impriment, le filigrane « fixed » revient sur chaque page, et
       le bandeau légal passe dans la boîte de marge basse de CHAQUE page,
       numérotée (voir pdf.partials.mentions) ;
     - le « Page N » du corps disparaît : counter(page) n'est lu par un
       navigateur que dans les boîtes de marge de @page.
     Polices : DejaVu Sans si elle est installée, sinon Verdana (même dessin
     large, même chasse), puis le sans-serif du système. --}}
<meta http-equiv="Content-Security-Policy" content="{{ \App\Core\Http\PageImpression::POLITIQUE }}">
@isset($document)<title>{{ $document->code }}</title>@endisset
<style>
    @page { size: A4 portrait; margin: 24px 28px 70px 28px; }
    html { background: #ffffff; }
    body { margin: 0; font-family: "DejaVu Sans", Verdana, "Segoe UI", Tahoma, sans-serif;
        -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    .mono, .numero, .ref { font-family: "DejaVu Sans Mono", "Cascadia Mono", Consolas, ui-monospace, monospace; }

    @media screen {
        body { box-sizing: border-box; position: relative; min-height: 297mm; padding: 24px 28px 70px 28px; }
        .pied { position: absolute; bottom: 20px; left: 28px; right: 28px; }
        .filigrane { position: absolute; left: 0; right: 0; }
    }
</style>
