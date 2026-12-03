<?php

namespace App\Domain\Reports;

use Barryvdh\DomPDF\Facade\Pdf;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Export hasil laporan ke CSV, XLSX, PDF, atau halaman cetak.
 * Angka di CSV/XLSX tetap berupa angka (bukan teks "Rp1.000") agar bisa diolah di Excel.
 */
class ReportExporter
{
    public function export(string $format, string $key, array $def, array $result, array $meta): Response
    {
        $name = $key.'_'.$meta['from'].($meta['from'] !== $meta['to'] ? '_'.$meta['to'] : '');

        return match ($format) {
            'csv' => $this->csv($name, $result),
            'xlsx' => $this->xlsx($name, $def, $result, $meta),
            'pdf' => Pdf::loadView('print.report', ['def' => $def, 'result' => $result, 'meta' => $meta, 'pdf' => true])
                ->setPaper('a4', count($result['columns']) > 7 ? 'landscape' : 'portrait')->download("{$name}.pdf"),
            default => response()->view('print.report', ['def' => $def, 'result' => $result, 'meta' => $meta, 'pdf' => false]),
        };
    }

    /** Nilai mentah untuk spreadsheet: angka sebagai float, sisanya teks. */
    public static function cell(array $col, array $row, string $key): mixed
    {
        $v = $row[$key] ?? null;
        $type = $col['type'] === 'auto' ? ($row['_type'] ?? 'text') : $col['type'];
        if ($v === null || $v === '') {
            return '';
        }

        return in_array($type, ['money', 'qty', 'int', 'pct', 'change'], true) ? (float) $v : (string) $v;
    }

    /** Teks tampilan (cetak/PDF) dengan format Indonesia. */
    public static function display(array $col, array $row): string
    {
        $v = $row[$col['key']] ?? null;
        $type = $col['type'] === 'auto' ? ($row['_type'] ?? 'text') : $col['type'];
        if ($v === null || $v === '') {
            return $type === 'change' || $type === 'pct' ? '–' : '';
        }

        return match ($type) {
            'money' => 'Rp'.number_format((float) $v, 0, ',', '.'),
            'qty' => rtrim(rtrim(number_format((float) $v, 4, ',', '.'), '0'), ','),
            'int' => number_format((float) $v, 0, ',', '.'),
            'pct' => number_format((float) $v, 1, ',', '.').'%',
            'change' => ((float) $v >= 0 ? '+' : '').number_format((float) $v, 1, ',', '.').'%',
            'date' => date('d/m/Y', strtotime((string) $v)),
            'datetime' => date('d/m/Y H:i', strtotime((string) $v)),
            default => (string) $v.(isset($row['sub']) && $col['key'] === 'label' && $row['sub'] ? ' ('.$row['sub'].')' : ''),
        };
    }

    private function csv(string $name, array $result): StreamedResponse
    {
        return response()->streamDownload(function () use ($result) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // BOM agar Excel membaca UTF-8
            fputcsv($out, array_column($result['columns'], 'label'), ';');
            foreach ($result['rows'] as $row) {
                fputcsv($out, array_map(fn ($c) => $this->csvValue($c, $row), $result['columns']), ';');
            }
            if ($result['totals']) {
                fputcsv($out, array_map(fn ($c) => $this->csvValue($c, $result['totals']), $result['columns']), ';');
            }
            fclose($out);
        }, "{$name}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function csvValue(array $col, array $row): string
    {
        $v = self::cell($col, $row, $col['key']);

        // Hindari formula injection saat CSV dibuka di spreadsheet.
        return is_string($v) && $v !== '' && in_array($v[0], ['=', '+', '-', '@'], true) ? "'".$v : (string) $v;
    }

    private function xlsx(string $name, array $def, array $result, array $meta): StreamedResponse
    {
        return response()->streamDownload(function () use ($def, $result, $meta) {
            $writer = new Writer;
            $writer->openToFile('php://output');
            $bold = new Style(fontBold: true);
            $writer->addRow(Row::fromValuesWithStyle([$def['title']], new Style(fontBold: true, fontSize: 14)));
            $writer->addRow(Row::fromValues([$meta['business'].' · '.$meta['period']]));
            $writer->addRow(Row::fromValues([]));
            $writer->addRow(Row::fromValuesWithStyle(array_column($result['columns'], 'label'), new Style(fontBold: true, backgroundColor: 'E2E8F0')));
            $styles = array_map(fn ($c) => new Style(format: match ($c['type']) {
                'money', 'int' => '#,##0', 'qty' => '#,##0.####', 'pct', 'change' => '0.0"%"', default => null,
            }), $result['columns']);
            foreach ($result['rows'] as $row) {
                $writer->addRow(Row::fromValuesWithStyles(array_map(fn ($c) => self::cell($c, $row, $c['key']), $result['columns']), $styles));
            }
            if ($result['totals']) {
                $writer->addRow(Row::fromValuesWithStyle(array_map(fn ($c) => self::cell($c, $result['totals'], $c['key']), $result['columns']), $bold));
            }
            foreach ($result['notes'] as $note) {
                $writer->addRow(Row::fromValues([$note]));
            }
            $writer->close();
        }, "{$name}.xlsx", ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }
}
