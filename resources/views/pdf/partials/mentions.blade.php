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
    <br>@if (! empty($suffixe)){{ $suffixe }} · @endif<span class="pagination"></span>
</div>
