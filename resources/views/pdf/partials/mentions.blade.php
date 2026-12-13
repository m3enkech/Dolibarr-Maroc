{{-- Bandeau légal, répété en pied de CHAQUE page (position: fixed). Les
     mentions viennent des réglages de l'entreprise du document. --}}
@php
    $s = $tenant->settings ?? [];
    $mentions = array_filter([
        ! empty($s['capital']) ? 'Capital de '.$s['capital'] : null,
        ! empty($s['rc']) ? 'R.C : '.$s['rc'] : null,
        ! empty($s['if']) ? 'I.F : '.$s['if'] : null,
        ! empty($s['ice']) ? 'ICE : '.$s['ice'] : null,
        ! empty($s['patente']) ? 'Patente : '.$s['patente'] : null,
        ! empty($s['cnss']) ? 'C.N.S.S : '.$s['cnss'] : null,
    ]);
@endphp
<div class="pied">
    <strong>{{ $tenant->name }}</strong>@if ($mentions) · {{ implode(' · ', $mentions) }}@endif
    @if (empty($web))
    <br>@if (! empty($suffixe)){{ $suffixe }} · @endif<span class="pagination"></span>
    @else
    {{-- Page d'impression du navigateur : pas de « Page N » ici (counter(page)
         n'y vaut rien hors des marges de @page), donc pas de séparateur orphelin. --}}
    @if (! empty($suffixe))<br>{{ $suffixe }}@endif
    @endif
</div>
@if (! empty($web))
    @php
        // Chaîne CSS sûre : guillemets, barres obliques, chevrons (« </style> »)
        // et retours à la ligne passent en échappements hexadécimaux CSS.
        $chaineCss = fn (string $texte) => '"'.preg_replace_callback(
            '/[\\\\"<>\r\n]/u',
            fn ($m) => sprintf('\\%X ', mb_ord($m[0])),
            $texte,
        ).'"';
        $ligne1 = $tenant->name.($mentions ? ' · '.implode(' · ', $mentions) : '');
        $ligne2 = ! empty($suffixe) ? $suffixe.' · ' : '';
    @endphp
    {{-- À l'IMPRESSION depuis le navigateur, le bandeau légal passe dans la
         boîte de marge basse de chaque page (@page @bottom-center) : un élément
         « fixed » posé dans la marge y est rogné par le navigateur, et posé
         dans la page il recouvrirait les dernières lignes. Le navigateur y
         numérote aussi les pages. À l'écran, le bandeau reste le bloc .pied. --}}
    <style>
        @media print { .pied { display: none; } }
        @page {
            @bottom-center {
                content: {!! $chaineCss($ligne1) !!} "\A " {!! $chaineCss($ligne2) !!} "Page " counter(page) " / " counter(pages);
                white-space: pre-wrap; text-align: center; vertical-align: top; padding-top: 8px;
                font-family: "DejaVu Sans", Verdana, "Segoe UI", Tahoma, sans-serif; font-size: 7.3px; line-height: 1.55; color: #64748b;
            }
        }
    </style>
@endif
