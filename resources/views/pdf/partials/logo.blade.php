{{-- Le logo de l'entreprise du DOCUMENT ($tenant), jamais celle de l'utilisateur
     connecté. En data URI : DomPDF n'a besoin ni du réseau (le distant reste
     désactivé) ni d'accéder au dossier privé. Dimensions calculées côté serveur
     pour tenir dans une boîte de 50 × 20 mm, proportions gardées — DomPDF ne
     respecte pas max-width/max-height sur une image. Sans logo : rien, le
     rendu reste celui d'avant. --}}
@php $logo = \App\Core\Tenancy\LogoEntrepriseService::pourPdf($tenant); @endphp
@if ($logo !== null)
    <div style="margin-bottom: 2mm;"><img src="{{ $logo['src'] }}" alt="Logo {{ $tenant->name }}" style="width: {{ $logo['largeur'] }}mm; height: {{ $logo['hauteur'] }}mm;"></div>
@endif
