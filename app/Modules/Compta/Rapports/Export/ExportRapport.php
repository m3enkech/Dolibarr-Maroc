<?php

namespace App\Modules\Compta\Rapports\Export;

use App\Core\Tenancy\TenantContext;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Sortie d'un Tableau en PDF (DomPDF, habillage des pièces : vert #047857,
 * logo de l'entreprise), en CSV pour Excel FR (UTF-8 avec BOM, « ; »,
 * décimales à la virgule, sans séparateur de milliers : Excel le lit comme
 * des nombres) ou en classeur XLSX (PhpSpreadsheet, déjà présent pour la TVA).
 */
class ExportRapport
{
    public const FORMATS = ['pdf', 'csv', 'xlsx'];

    private const LIGNES_LARGEUR_AUTO_MAX = 2000;

    public function __construct(private TenantContext $tenants) {}

    public function reponse(Tableau $tableau, string $format): Response
    {
        return match ($format) {
            'csv' => $this->csv($tableau),
            'xlsx' => $this->xlsx($tableau),
            default => $this->pdf($tableau),
        };
    }

    public function pdf(Tableau $tableau): Response
    {
        $tenant = $this->tenants->get() ?? throw new \RuntimeException('Export sans entreprise courante.');

        return Pdf::loadView('pdf.rapport-compta', [
            'tableau' => $tableau,
            'tenant' => $tenant,
            'edite' => CarbonImmutable::now(),
        ])
            ->setPaper('a4', $tableau->paysage ? 'landscape' : 'portrait')
            ->download($tableau->fichier.'.pdf');
    }

    public function csv(Tableau $tableau): StreamedResponse
    {
        return response()->streamDownload(function () use ($tableau) {
            $sortie = fopen('php://output', 'w');
            fwrite($sortie, "\xEF\xBB\xBF");
            foreach ($this->rangees($tableau) as $rangee) {
                fputcsv($sortie, array_map(fn ($c) => $this->texteCsv($c[0], $c[1]), $rangee), ';', '"', '');
            }
            fclose($sortie);
        }, $tableau->fichier.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function xlsx(Tableau $tableau): StreamedResponse
    {
        $classeur = new Spreadsheet;
        $feuille = $classeur->getActiveSheet();
        $feuille->setTitle(mb_substr(preg_replace('/[\\\\\/?*\[\]:]/', ' ', $tableau->titre), 0, 31));

        $ligne = 1;
        $feuille->setCellValue([1, $ligne], $tableau->titre);
        $feuille->getStyle([1, $ligne])->getFont()->setBold(true)->setSize(13);
        $ligne++;
        $feuille->setCellValue([1, $ligne], $tableau->sousTitre);
        $ligne += 2;
        $largeurMax = 1;

        foreach ($tableau->sections as $section) {
            if ($section['titre'] !== null) {
                $feuille->setCellValue([1, $ligne], $section['titre']);
                $feuille->getStyle([1, $ligne])->getFont()->setBold(true)->getColor()->setRGB('047857');
                $ligne++;
            }
            foreach ($section['colonnes'] as $i => $colonne) {
                $feuille->setCellValue([$i + 1, $ligne], $colonne['libelle']);
            }
            $nb = count($section['colonnes']);
            $largeurMax = max($largeurMax, $nb);
            $entete = $feuille->getStyle([1, $ligne, $nb, $ligne]);
            $entete->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
            $entete->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('0F172A');
            $ligne++;

            foreach ($section['lignes'] as $l) {
                foreach ($l['cellules'] as $i => $valeur) {
                    $type = $section['colonnes'][$i]['type'] ?? 'texte';
                    if ($valeur === null || $valeur === '') {
                        continue;
                    }
                    if ($type === 'montant' || $type === 'nombre' || $type === 'pourcent') {
                        $feuille->setCellValue([$i + 1, $ligne], (float) $valeur);
                        $feuille->getStyle([$i + 1, $ligne])->getNumberFormat()->setFormatCode(match ($type) {
                            'montant' => '#,##0.00',
                            'pourcent' => '0.0" %"',
                            default => '#,##0.###',
                        });
                    } else {
                        $feuille->setCellValueExplicit([$i + 1, $ligne], (string) $valeur, DataType::TYPE_STRING);
                    }
                }
                if (in_array($l['style'], ['masse', 'total', 'rubrique'], true)) {
                    $feuille->getStyle([1, $ligne, $nb, $ligne])->getFont()->setBold(true);
                }
                if ($l['style'] === 'total') {
                    $feuille->getStyle([1, $ligne, $nb, $ligne])->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('ECFDF5');
                }
                $ligne++;
            }
            $ligne++;
        }
        foreach ($tableau->notes as $note) {
            $feuille->setCellValue([1, $ligne++], $note);
        }
        // La largeur automatique mesure chaque cellule : au-delà de quelques
        // milliers de lignes (grand livre, journaux), largeurs fixes.
        $grosVolume = $ligne > self::LIGNES_LARGEUR_AUTO_MAX;
        for ($c = 1; $c <= $largeurMax; $c++) {
            $grosVolume
                ? $feuille->getColumnDimensionByColumn($c)->setWidth($c === 1 ? 14 : 20)
                : $feuille->getColumnDimensionByColumn($c)->setAutoSize(true);
        }

        return response()->streamDownload(function () use ($classeur) {
            (new Xlsx($classeur))->save('php://output');
        }, $tableau->fichier.'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * Rangées à plat (titre, sous-titre, sections, notes), chaque cellule
     * accompagnée de son type.
     *
     * @return list<list<array{0: mixed, 1: string}>>
     */
    private function rangees(Tableau $tableau): array
    {
        $rangees = [[[$tableau->titre, 'texte']], [[$tableau->sousTitre, 'texte']], []];
        foreach ($tableau->sections as $section) {
            if ($section['titre'] !== null) {
                $rangees[] = [[$section['titre'], 'texte']];
            }
            $rangees[] = array_map(fn ($c) => [$c['libelle'], 'texte'], $section['colonnes']);
            foreach ($section['lignes'] as $l) {
                $rangees[] = array_map(
                    fn ($valeur, $i) => [$valeur, $section['colonnes'][$i]['type'] ?? 'texte'],
                    $l['cellules'],
                    array_keys($l['cellules']),
                );
            }
            $rangees[] = [];
        }
        foreach ($tableau->notes as $note) {
            $rangees[] = [[$note, 'texte']];
        }

        return $rangees;
    }

    private function texteCsv(mixed $valeur, string $type): string
    {
        if ($valeur === null) {
            return '';
        }

        return match ($type) {
            'montant' => number_format((float) $valeur, 2, ',', ''),
            'pourcent' => str_replace('.', ',', (string) $valeur),
            'nombre' => str_replace('.', ',', (string) (0 + $valeur)),
            default => (string) $valeur,
        };
    }

    /** Montant pour le PDF : « 1 234,56 » (espace insécable en milliers). */
    public static function montantPdf(mixed $valeur): string
    {
        if ($valeur === null || $valeur === '') {
            return '';
        }

        return str_replace(' ', "\u{00A0}", number_format((float) $valeur, 2, ',', ' '));
    }
}
