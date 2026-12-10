<?php

namespace App\Reports;

use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as PdfDocument;
use DateTimeInterface;

// Turns a built report into its export file: a PDF document or CSV text.
// Which report is exported, for whom and under what filename is decided by
// the ReportController, which also sends the download response.
class ReportExporter
{
    // The report as a rendered PDF: A4 landscape, with "Page X of Y"
    public function pdf(array $report, array $meta): PdfDocument
    {
        $pdf = Pdf::loadView('reports.pdf', ['report' => $report] + $meta)
            ->setPaper('a4', 'landscape')
            // Embed only the characters used, not the whole font file
            ->setOption('isFontSubsettingEnabled', true);

        $this->stampPageNumbers($pdf);

        return $pdf;
    }

    // Writes the report as CSV to the output, for a streamed download
    public function writeCsv(array $report, array $meta): void
    {
        $out = fopen('php://output', 'w');

        // Byte order mark so Excel reads characters such as "°" and "·" correctly
        fwrite($out, "\xEF\xBB\xBF");

        $write = fn (array $row) => fputcsv($out, $row, ',', '"', '');

        $write(['Chicago Chicken City']);
        $write([$report['title']]);
        $write(['Period', $report['period']]);
        $write(['Generated', $meta['generatedAt']->format('d M Y, g:i A') . ' by ' . $this->csvText($meta['generatedBy'])]);

        if ($meta['filterSummary']) {
            $write(['Filters', $this->csvText(collect($meta['filterSummary'])->map(fn ($value, $name) => "{$name}: {$value}")->implode('; '))]);
        }

        $write([]);
        $write(['Summary']);

        foreach ($report['summary'] as $item) {
            $write([$item['label'], $item['value']]);
        }

        foreach ($report['tables'] as $table) {
            $formats = array_values($table['columns']);

            $write([]);
            $write([$table['title']]);
            $write(array_keys($table['columns']));

            foreach ($table['rows'] as $row) {
                $write(array_map(fn ($cell, $format) => $this->csvCell($cell, $format), $row, $formats));
            }
        }

        fclose($out);
    }

    // "Page X of Y" at the bottom right of every PDF page. Dompdf only knows
    // the page count after rendering, so it is drawn onto the finished pages.
    private function stampPageNumbers(PdfDocument $pdf): void
    {
        $pdf->render();

        $dompdf = $pdf->getDomPDF();
        $canvas = $dompdf->getCanvas();
        $font = $dompdf->getFontMetrics()->getFont('DejaVu Sans');
        $size = 6; // points, the same as the footer text
        $pages = $canvas->get_page_count();
        $width = $dompdf->getFontMetrics()->getTextWidth("Page {$pages} of {$pages}", $font, $size);

        // Lines up with the footer in reports/pdf.blade.php (32px side margin)
        $canvas->page_text(
            $canvas->get_width() - 24 - $width,
            $canvas->get_height() - 22,
            'Page {PAGE_NUM} of {PAGE_COUNT}',
            $font,
            $size,
            [0.478, 0.388, 0.322]
        );
    }

    private function csvCell(mixed $value, string $format): string
    {
        return match (true) {
            $value === null => '',
            $value instanceof DateTimeInterface => $value->format('Y-m-d'),
            $format === 'money' => number_format((float) $value, 2, '.', ''),
            $format === 'number' => rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.'),
            default => $this->csvText((string) $value),
        };
    }

    // Text that starts like a formula is escaped, so spreadsheet apps
    // never run a value typed into the system as a formula
    private function csvText(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) ? "'{$value}" : $value;
    }
}
