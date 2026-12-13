<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    @include('pdf.partials.habillage')
</head>
<body>
@php
    $titres = ['devis' => 'Devis', 'commande' => 'Bon de commande', 'bon_livraison' => 'Bon de livraison', 'facture' => 'Facture', 'avoir' => 'Avoir'];
    // Formule d'arrêté accordée au genre du document : « la présente facture »,
    // mais « le présent devis / bon / avoir ».
    $arretes = [
        'devis' => 'Arrêté le présent devis',
        'commande' => 'Arrêté le présent bon de commande',
        'bon_livraison' => 'Arrêté le présent bon de livraison',
        'facture' => 'Arrêtée la présente facture',
        'avoir' => 'Arrêté le présent avoir',
    ];
    $fmt = fn ($v) => number_format((float) $v, 2, ',', "\u{00A0}");
    $qte = fn ($v) => rtrim(rtrim(number_format((float) $v, 3, ',', "\u{00A0}"), '0'), ',');
    $taux = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, ',', ''), '0'), ',')."\u{00A0}%";
    $s = $document->tenant->settings ?? [];
    $tiers = $document->tiers;
    $type = $document->type;

    $paye = (float) $document->paiements->sum('montant');
    $du = round((float) $document->total_ttc - $paye, 2);
    $estFacture = in_array($type, ['facture', 'avoir'], true);
    $avecRemise = $document->lignes->contains(fn ($l) => (float) $l->remise_percent > 0);

    // Les pièces liées, en remontant la chaîne devis → commande → BL → facture.
    // Le bon de commande du CLIENT (sa propre référence) se lit sur la pièce la
    // plus proche qui le porte : une facture issue d'un BL ne le recopie pas.
    $liees = [];
    $refClient = $document->reference_client;
    for ($p = $document->source, $n = 0; $p !== null && $n < 4; $p = $p->source, $n++) {
        $liees[$p->type] ??= $p->code;
        $refClient = $refClient ?: $p->reference_client;
    }

    $filigrane = match (true) {
        method_exists($document, 'trashed') && $document->trashed() => 'ANNULÉ',
        $document->statut === 'brouillon' => 'BROUILLON',
        $document->statut === 'refuse' => 'REFUSÉ',
        default => null,
    };

    $livraisonDistincte = $type === 'bon_livraison' && ! $tiers->livraison_identique && ($tiers->adresse_livraison || $tiers->ville_livraison);
@endphp

@if ($filigrane)
    <div class="filigrane">{{ $filigrane }}</div>
@endif

@include('pdf.partials.mentions', ['tenant' => $document->tenant])

<table class="tete">
    <tr>
        <td style="width: 55%; padding-right: 20px;">
            @include('pdf.partials.emetteur', ['tenant' => $document->tenant])
        </td>
        <td>
            <div class="type">{{ mb_strtoupper($titres[$type]) }}</div>
            <div class="numero">N° {{ $document->code }}</div>
            @if ($document->statut === 'brouillon')
                <div class="non-definitif">BROUILLON — NON DÉFINITIF</div>
            @endif
            <table class="reperes">
                <tr><td class="libelle">Date{{ $type === 'facture' ? ' de facture' : '' }}</td><td><strong>{{ $document->date_document?->format('d/m/Y') }}</strong></td></tr>
                @if ($document->date_echeance)
                    <tr><td class="libelle">{{ $type === 'devis' ? 'Valable jusqu’au' : 'Échéance' }}</td><td>{{ $document->date_echeance->format('d/m/Y') }}</td></tr>
                @endif
                @if ($type === 'avoir' && isset($liees['facture']))
                    <tr><td class="libelle">Avoir sur facture</td><td class="mono">{{ $liees['facture'] }}</td></tr>
                @endif
                @if ($refClient)
                    <tr><td class="libelle">N° de bon de commande</td><td class="mono">{{ $refClient }}</td></tr>
                @endif
                @if (isset($liees['devis']))
                    <tr><td class="libelle">Devis</td><td class="mono">{{ $liees['devis'] }}</td></tr>
                @endif
                @if (isset($liees['commande']))
                    <tr><td class="libelle">Commande</td><td class="mono">{{ $liees['commande'] }}</td></tr>
                @endif
                @if (isset($liees['bon_livraison']))
                    <tr><td class="libelle">Livraison</td><td class="mono">{{ $liees['bon_livraison'] }}</td></tr>
                @endif
            </table>
            @if ($estFacture)
                <div class="solde">
                    <div class="solde-libelle">{{ $du > 0.004 ? 'Solde dû' : 'Réglée' }}</div>
                    <div class="solde-montant">{{ $fmt(max($du, 0)) }} DH</div>
                </div>
            @endif
        </td>
    </tr>
</table>

<table class="blocs">
    <tr>
        <td class="bloc accent" style="width: 55%;">
            <div class="etiquette">{{ $tiers->is_supplier && ! $tiers->is_client ? 'Fournisseur' : 'Facturé à' }}</div>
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
            <div class="petit" style="margin-top: 3px;">Code client : {{ $tiers->code }}</div>
        </td>
        <td style="width: 4%;"></td>
        <td class="bloc">
            @if ($type === 'bon_livraison')
                <div class="etiquette">Livraison</div>
                {{-- Le bon de livraison dit OÙ livrer quand ce n'est pas l'adresse de
                     facturation : c'est la feuille que le livreur a en main. Rien
                     sinon — répéter l'adresse ci-contre n'apprendrait rien. --}}
                @if ($livraisonDistincte)
                    <div class="bloc-ligne"><strong>Livrer à</strong></div>
                    @if ($tiers->adresse_livraison)<div class="bloc-ligne">{{ $tiers->adresse_livraison }}</div>@endif
                    @if ($tiers->ville_livraison || $tiers->code_postal_livraison)
                        <div class="bloc-ligne">{{ trim(($tiers->code_postal_livraison ?? '').' '.($tiers->ville_livraison ?? '')) }}</div>
                    @endif
                @else
                    <div class="bloc-ligne">À l’adresse de facturation.</div>
                @endif
                @if ($document->entrepot)
                    <div class="bloc-ligne" style="margin-top: 3px;">Expédié depuis : <strong>{{ $document->entrepot->name }}</strong></div>
                @endif
                {{-- Les conditions de paiement restaient imprimées sur le BL avant
                     l'habillage : le client les lit aussi à la réception. --}}
                @if (! empty($s['conditions_paiement']))
                    <div class="bloc-ligne" style="margin-top: 3px;">Paiement : <strong>{{ $s['conditions_paiement'] }}</strong></div>
                @endif
            @else
                <div class="etiquette">Conditions</div>
                @if (! empty($s['conditions_paiement']))
                    <div class="bloc-ligne">Paiement : <strong>{{ $s['conditions_paiement'] }}</strong></div>
                @endif
                @if ($document->date_echeance)
                    <div class="bloc-ligne">{{ $type === 'devis' ? 'Validité' : 'Échéance' }} : <strong>{{ $document->date_echeance->format('d/m/Y') }}</strong></div>
                @endif
                @if ($estFacture && $paye > 0)
                    <div class="bloc-ligne">Déjà réglé : <strong>{{ $fmt($paye) }} DH</strong></div>
                @endif
                @if (empty($s['conditions_paiement']) && ! $document->date_echeance && ! ($estFacture && $paye > 0))
                    <div class="bloc-ligne">Aucune condition particulière.</div>
                @endif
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
                <td>
                    {{ $ligne->designation }}
                    @if ($ligne->conditionnement_id && $ligne->quantite_colis)
                        {{-- Vente au colis : le client commande des cartons, pas des pièces. --}}
                        <div class="colis">{{ $qte($ligne->quantite_colis) }} × {{ $ligne->conditionnement->nom ?? 'colis' }}</div>
                    @endif
                </td>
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
            {{-- Article 145 du CGI : la mention en toutes lettres fait foi. --}}
            <p class="lettres">
                {{ $arretes[$type] }} à la somme de :<br>
                <strong>{{ $montantEnLettres }}</strong> toutes taxes comprises.
            </p>
            <table class="cadres">
                <tr>
                    <td class="cadre">
                        <div class="etiquette">Cachet et signature</div>
                    </td>
                    @if ($type === 'devis')
                        <td style="width: 10px; border: 0;"></td>
                        <td class="cadre">
                            <div class="etiquette">Bon pour accord</div>
                            <div class="cadre-aide">Date :<br>Signature et cachet du client</div>
                        </td>
                    @endif
                </tr>
            </table>
        </td>
        <td>
            <table class="totaux">
                <tr><td>Total HT</td><td class="valeur">{{ $fmt($document->total_ht) }}</td></tr>
                @forelse ($tvaBreakdown as $ligneTva)
                    <tr>
                        <td>TVA {{ $taux($ligneTva['rate']) }} <span class="petit">sur {{ $fmt($ligneTva['ht']) }}</span></td>
                        <td class="valeur">{{ $fmt($ligneTva['tva']) }}</td>
                    </tr>
                @empty
                    <tr><td>TVA</td><td class="valeur">{{ $fmt($document->total_tva) }}</td></tr>
                @endforelse
                @if ($tvaBreakdown->count() > 1)
                    <tr><td>Total TVA</td><td class="valeur">{{ $fmt($document->total_tva) }}</td></tr>
                @endif
                <tr class="ttc"><td>Total TTC</td><td class="valeur">{{ $fmt($document->total_ttc) }} DH</td></tr>
                @if ($estFacture && $document->paiements->isNotEmpty())
                    <tr class="sep"><td>Déjà réglé</td><td class="valeur">{{ $fmt($paye) }}</td></tr>
                    <tr class="du"><td>Solde dû</td><td class="valeur">{{ $fmt($du) }} DH</td></tr>
                @endif
            </table>
        </td>
    </tr>
</table>

@if ($document->notes)
    <div class="remarques">
        <div class="etiquette">Remarques</div>
        {!! nl2br(e($document->notes)) !!}
    </div>
@endif
</div>
</body>
</html>
