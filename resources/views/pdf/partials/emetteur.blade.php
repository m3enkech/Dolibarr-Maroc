{{-- L'émetteur : l'identité de l'entreprise du document (réglages « Société »),
     jamais une identité codée en dur — chaque entreprise imprime la sienne.
     Son logo en tête, s'il y en a un, le nom dessous. Pas (encore) de forme
     juridique : le capital est un texte libre, imprimé tel que saisi. --}}
@php $s = $tenant->settings ?? []; @endphp
@include('pdf.partials.logo', ['tenant' => $tenant])
<div class="emetteur-nom">{{ $tenant->name }}</div>
@if (! empty($s['capital']))<div class="emetteur-ligne">Capital de {{ $s['capital'] }}</div>@endif
@if (! empty($s['address']))<div class="emetteur-ligne">{{ $s['address'] }}</div>@endif
@if (! empty($s['city']) || ! empty($s['postal_code']))
    <div class="emetteur-ligne">{{ trim(($s['postal_code'] ?? '').' '.($s['city'] ?? '')) }}</div>
@endif
@if (! empty($s['phone']) || ! empty($s['email']))
    <div class="emetteur-ligne">{{ implode(' · ', array_filter([! empty($s['phone']) ? 'Tél. '.$s['phone'] : null, $s['email'] ?? null])) }}</div>
@endif
@if (! empty($s['website']))<div class="emetteur-ligne">{{ $s['website'] }}</div>@endif
