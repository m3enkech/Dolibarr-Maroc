<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    @include('pdf.partials.habillage')
</head>
<body>
@php
    $titles = ['commande' => 'Bon de commande', 'reception' => 'Bon de réception', 'facture' => 'Facture fournisseur'];
    $fmt = fn ($v) => number_format((float) $v, 2, ',', "\u{00A0}");
    $qte = fn ($v) => rtrim(rtrim(number_format((float) $v, 3, ',', "\u{00A0}"), '0'), ',');
    $taux = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, ',', ''), '0'), ',')."\u{00A0}%";
    $tiers = $document->tiers;
    $avecRemise = $document->lignes->contains(fn ($l) => (float) $l->remise_percent > 0);
    $paye = (float) $document->paiements->sum('montant');
    $sources = ['commande' => 'Commande', 'reception' => 'Réception', 'facture' => 'Facture'];
@endphp

@if ($document->statut === 'brouillon')
    <div class="filigrane">BROUILLON</div>
@endif

@include('pdf.partials.mentions', ['tenant' => $document->tenant, 'suffixe' => 'Document généré par '.config('app.name')])

<table class="tete">
    <tr>
        <td style="width: 55%; padding-right: 20px;">
            @include('pdf.partials.emetteur', ['tenant' => $document->tenant])
        </td>
        <td>
            <div class="type">{{ mb_strtoupper($titles[$document->type] ?? 'Document') }}</div>
            <div class="numero">N° {{ $document->code }}</div>
            @if ($document->statut === 'brouillon')
                <div class="non-definitif">BROUILLON — NON DÉFINITIF</div>
            @endif
            <table class="reperes">
                <tr><td class="libelle">Date</td><td><strong>{{ $document->date_document?->format('d/m/Y') }}</strong></td></tr>
                @if ($document->date_echeance)
                    <tr><td class="libelle">Échéance</td><td>{{ $document->date_echeance->format('d/m/Y') }}</td></tr>
                @endif
                @if ($document->ref_fournisseur)
                    <tr><td class="libelle">Réf. fournisseur</td><td class="mono">{{ $document->ref_fournisseur }}</td></tr>
                @endif
                @if ($document->source)
                    <tr><td class="libelle">{{ $sources[$document->source->type] ?? 'Origine' }}</td><td class="mono">{{ $document->source->code }}</td></tr>
                @endif
            </table>
        </td>
    </tr>
</table>

<table class="blocs">
    <tr>
        <td class="bloc accent" style="width: 55%;">
            <div class="etiquette">Fournisseur</div>
            <div class="nom">{{ $tiers->name }}</div>
            @if ($tiers->address)<div class="bloc-ligne">{{ $tiers->address }}</div>@endif
            @if ($tiers->city || $tiers->postal_code)
                <div class="bloc-ligne">{{ trim(($tiers->postal_code ?? '').' '.($tiers->city ?? '')) }}</div>
            @endif
            @php
                $identifiants = array_filter([
                    $tiers->ice ? 'ICE : '.$tiers->ice : null,
                    $tiers->if_number ? 'I.F : '.$tiers->if_number : null,
                    $tiers->rc ? 'R.C : '.$tiers->rc : null,
                ]);
                $contact = array_filter([$tiers->phone ? 'Tél. '.$tiers->phone : null, $tiers->email]);
            @endphp
            @if ($identifiants)<div class="bloc-ligne" style="margin-top: 3px;">{{ implode(' · ', $identifiants) }}</div>@endif
            @if ($contact)<div class="bloc-ligne">{{ implode(' · ', $contact) }}</div>@endif
            <div class="petit" style="margin-top: 3px;">Code fournisseur : {{ $tiers->code }}</div>
        </td>
        <td style="width: 4%;"></td>
        <td class="bloc">
            <div class="etiquette">Livraison</div>
            @if ($document->entrepot)
                <div class="bloc-ligne"><strong>{{ $document->entrepot->name }}</strong></div>
                @if ($document->entrepot->address)<div class="bloc-ligne">{{ $document->entrepot->address }}</div>@endif
            @else
                <div class="bloc-ligne">À l’adresse de l’entreprise.</div>
            @endif
        </td>
    </tr>
</table>

<table class="lignes">
    <thead>
        <tr>
            <th style="width: 104px;">Référence</th>
            <th style="width: 46%;">Désignation</th>
            <th class="num">Qté</th>
            <th class="num">PU HT</th>
            @if ($avecRemise)<th class="num">Remise</th>@endif
            <th class="num">Montant HT</th>
            <th class="num">TVA</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($document->lignes as $ligne)
            <tr>
                <td class="ref">{{ $ligne->produit?->code }}</td>
                <td>{{ $ligne->designation }}</td>
                <td class="num">{{ $qte($ligne->quantite) }}</td>
                <td class="num">{{ $fmt($ligne->prix_unitaire) }}</td>
                @if ($avecRemise)<td class="num">{{ (float) $ligne->remise_percent > 0 ? $taux($ligne->remise_percent) : '—' }}</td>@endif
                <td class="num"><strong>{{ $fmt($ligne->montant_ht) }}</strong></td>
                <td class="num">{{ $taux($ligne->tva_rate) }}</td>
            </tr>
        @endforeach
    </tbody>
</table>

<div class="cloture">
<table class="bas">
    <tr>
        <td style="width: 55%; padding-right: 24px;">
            <table class="cadres" style="margin-top: 0;">
                <tr><td class="cadre"><div class="etiquette">Cachet et signature</div></td></tr>
            </table>
        </td>
        <td>
            <table class="totaux">
                <tr><td>Total HT</td><td class="valeur">{{ $fmt($document->total_ht) }} MAD</td></tr>
                @foreach ($tvaBreakdown as $ligneTva)
                    <tr>
                        <td>TVA {{ $taux($ligneTva['rate']) }} <span class="petit">sur {{ $fmt($ligneTva['ht']) }}</span></td>
                        <td class="valeur">{{ $fmt($ligneTva['tva']) }}</td>
                    </tr>
                @endforeach
                <tr><td>Total TVA</td><td class="valeur">{{ $fmt($document->total_tva) }} MAD</td></tr>
                <tr class="ttc"><td>Total TTC</td><td class="valeur">{{ $fmt($document->total_ttc) }} MAD</td></tr>
                @if ($document->type === 'facture' && $document->paiements->isNotEmpty())
                    <tr class="sep"><td>Payé</td><td class="valeur">{{ $fmt($paye) }} MAD</td></tr>
                    <tr class="du"><td>Reste à payer</td><td class="valeur">{{ $fmt((float) $document->total_ttc - $paye) }} MAD</td></tr>
                @endif
            </table>
        </td>
    </tr>
</table>

@if ($document->notes)
    <div class="remarques">
        <div class="etiquette">Notes</div>
        {!! nl2br(e($document->notes)) !!}
    </div>
@endif
</div>
</body>
</html>
