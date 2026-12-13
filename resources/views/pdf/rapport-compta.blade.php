{{-- États comptables et analyses (CPC, bilan, balance, grand livre, journaux,
     flux de trésorerie, analyse des ventes) : un Tableau mis à plat par
     App\Modules\Compta\Rapports\Export\RapportsEnTableaux. Même habillage que
     les pièces (vert #047857, logo et identité de l'entreprise). --}}
@php use App\Modules\Compta\Rapports\Export\ExportRapport; @endphp
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <title>{{ $tableau->titre }}</title>
    @include('pdf.partials.habillage')
    <style>
        table.etat { width: 100%; border-collapse: collapse; font-size: 8.2px; margin-bottom: 14px; }
        table.etat thead th { background: #0f172a; color: #ffffff; font-weight: bold; font-size: 7px; letter-spacing: 0.6px;
            text-transform: uppercase; padding: 5px 5px; text-align: left; }
        table.etat thead th.num { text-align: right; }
        table.etat tbody td { padding: 3.5px 5px; border-bottom: 1px solid #e2e8f0; vertical-align: top; }
        table.etat tbody tr { page-break-inside: avoid; }
        table.etat tr.compte td { color: #334155; }
        table.etat tr.compte td.premiere { padding-left: 14px; }
        table.etat tr.rubrique td { font-weight: bold; color: #0f172a; }
        table.etat tr.masse td { font-weight: bold; background: #f1f5f9; color: #0f172a; }
        table.etat tr.total td { font-weight: bold; background: #ecfdf5; color: #047857; border-top: 1.2px solid #047857; }
        .section-titre { font-size: 10px; font-weight: bold; color: #047857; margin: 6px 0 5px; }
        .notes { font-size: 7.6px; color: #64748b; line-height: 1.5; margin-top: 4px; }
    </style>
</head>
<body>
    <table class="tete">
        <tr>
            <td style="width: 55%;">@include('pdf.partials.emetteur', ['tenant' => $tenant])</td>
            <td style="width: 45%;">
                <div class="type">{{ mb_strtoupper($tableau->titre) }}</div>
                <div class="numero" style="font-family: DejaVu Sans, sans-serif; font-size: 10px;">{{ $tableau->sousTitre }}</div>
                <div class="petit" style="text-align: right; margin-top: 4px;">Édité le {{ $edite->format('d/m/Y à H:i') }}</div>
            </td>
        </tr>
    </table>

    <div style="height: 12px;"></div>

    @foreach ($tableau->sections as $section)
        @if ($section['titre'] !== null)
            <div class="section-titre">{{ $section['titre'] }}</div>
        @endif
        <table class="etat">
            <thead>
                <tr>
                    @foreach ($section['colonnes'] as $colonne)
                        <th class="{{ $colonne['type'] === 'texte' ? '' : 'num' }}">{{ $colonne['libelle'] }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @foreach ($section['lignes'] as $ligne)
                    <tr class="{{ $ligne['style'] ?? '' }}">
                        @foreach ($ligne['cellules'] as $i => $valeur)
                            @php $type = $section['colonnes'][$i]['type'] ?? 'texte'; @endphp
                            <td class="{{ $type === 'texte' ? ($i === 0 ? 'premiere' : '') : 'num' }}">
                                @if ($type === 'montant')
                                    {{ ExportRapport::montantPdf($valeur) }}
                                @elseif ($type === 'pourcent')
                                    {{ $valeur === null ? '' : str_replace('.', ',', (string) $valeur).' %' }}
                                @elseif ($type === 'nombre')
                                    {{ $valeur === null ? '' : str_replace('.', ',', (string) (0 + $valeur)) }}
                                @else
                                    {{ $valeur }}
                                @endif
                            </td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endforeach

    @foreach ($tableau->notes as $note)
        <div class="notes">{{ $note }}</div>
    @endforeach

    <div class="pied">
        <strong>{{ $tenant->name }}</strong> — {{ $tableau->titre }} — {{ $tableau->sousTitre }} — <span class="pagination"></span>
    </div>
</body>
</html>
