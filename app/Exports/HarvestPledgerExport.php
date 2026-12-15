<?php

namespace App\Exports;

use App\Models\Harvest;
use App\Services\Harvest\HarvestPledgerList;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The harvest pledger list as an Excel sheet: the same rows and totals as the Harvest page
 * (HarvestPledgerList). Read-only. Every name and word is written as explicit text, so a
 * name that starts with = + - or @ is never read as a formula.
 */
class HarvestPledgerExport
{
    private const MONEY = '#,##0.00';

    public function __construct(private readonly HarvestPledgerList $list, private readonly Harvest $harvest)
    {
    }

    /** Letters, digits and hyphens only. */
    public static function filename(Harvest $harvest, bool $filtered, string $extension): string
    {
        $slug = Str::slug($harvest->name) ?: 'campaign';

        return 'Harvest-Pledgers-' . $slug . '-' . now()->format('Ymd') . ($filtered ? '-filtered' : '') . '.' . $extension;
    }

    public function download(): StreamedResponse
    {
        $writer = new Xlsx($this->spreadsheet());

        return response()->streamDownload(
            fn () => $writer->save('php://output'),
            self::filename($this->harvest, $this->list->isFiltered(), 'xlsx'),
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Cache-Control' => 'max-age=0'],
        );
    }

    public function spreadsheet(): Spreadsheet
    {
        $book  = new Spreadsheet();
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Pledgers');

        $text = function (string $cell, mixed $value) use ($sheet): void {
            $sheet->setCellValueExplicit($cell, (string) $value, DataType::TYPE_STRING);
        };

        $campaign = $this->list->campaignTotals();
        $term     = $this->list->term();

        $text('A1', config('app.name'));
        $text('A2', $this->harvest->name . ' — Pledgers');
        $text('A3', 'Generated ' . now()->format('M d, Y g:i A')
            . ($this->harvest->harvest_date ? ' · Harvest date ' . $this->harvest->harvest_date->format('M d, Y') : '')
            . ($term !== null ? ' · Filtered by "' . $term . '" (' . $this->list->rows()->count() . ' of ' . $this->list->everyone()->count() . ' pledgers)' : ''));
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14)->getColor()->setRGB('1A3C5E');
        $sheet->getStyle('A2')->getFont()->setBold(true)->setSize(12)->getColor()->setRGB('E8A020');
        $sheet->getStyle('A3')->getFont()->setSize(9)->getColor()->setRGB('64748B');

        // The four campaign figures: always the whole campaign, whatever was searched.
        foreach (['B' => ['Target', 'target'], 'C' => ['Total Pledged', 'pledged'], 'D' => ['Collected', 'collected'], 'E' => ['Outstanding', 'outstanding']] as $col => [$label, $key]) {
            $text($col . '4', $label);
            $sheet->setCellValue($col . '5', $campaign[$key]);
            $sheet->getStyle($col . '5')->getNumberFormat()->setFormatCode(self::MONEY);
        }
        $this->header($sheet, 'B4:E4');
        $sheet->getStyle('B5:E5')->getFont()->setBold(true);

        $head = 7;
        foreach (['#', 'Pledger', 'Reference', 'Pledged', 'Paid', 'Balance', '%', 'Status'] as $i => $label) {
            $text(chr(65 + $i) . $head, $label);
        }
        $this->header($sheet, "A{$head}:H{$head}");

        $row = $head;
        foreach ($this->list->rows() as $n => $r) {
            $row++;
            $sheet->setCellValue("A{$row}", $n + 1);
            $text("B{$row}", $r['name']);
            $text("C{$row}", $r['reference']);
            $sheet->setCellValue("D{$row}", $r['pledged']);
            $sheet->setCellValue("E{$row}", $r['paid']);
            $sheet->setCellValue("F{$row}", $r['balance']);
            $sheet->setCellValue("G{$row}", $r['percent']);
            $text("H{$row}", $r['status']);
        }
        $last = $row;

        $total = $last + 1;
        $text("A{$total}", 'TOTAL');
        foreach (['D', 'E', 'F'] as $col) {
            $sheet->setCellValue("{$col}{$total}", $last > $head ? "=SUM({$col}" . ($head + 1) . ":{$col}{$last})" : 0);
        }
        $sheet->getStyle("A{$total}:H{$total}")->applyFromArray([
            'font'    => ['bold' => true, 'color' => ['rgb' => '1A3C5E']],
            'fill'    => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'DBEAFE']],
            'borders' => ['top' => ['borderStyle' => Border::BORDER_DOUBLE, 'color' => ['rgb' => '1A3C5E']]],
        ]);

        if ($last > $head) {
            $sheet->getStyle('A' . ($head + 1) . ":H{$last}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('E2E8F0');
        }
        $sheet->getStyle('D' . ($head + 1) . ":F{$total}")->getNumberFormat()->setFormatCode(self::MONEY);
        $sheet->getStyle('G' . ($head + 1) . ":G{$last}")->getNumberFormat()->setFormatCode('0.0');
        $sheet->getStyle('D' . ($head + 1) . ":G{$total}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);

        foreach (['A' => 6, 'B' => 36, 'C' => 20, 'D' => 16, 'E' => 16, 'F' => 16, 'G' => 8, 'H' => 12] as $col => $width) {
            $sheet->getColumnDimension($col)->setWidth($width);
        }
        $sheet->freezePane('A' . ($head + 1));
        $sheet->getPageSetup()->setOrientation('landscape')->setFitToWidth(1)->setFitToHeight(0);
        $sheet->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd($head, $head);
        $sheet->getSheetView()->setZoomScale(100);
        $book->getProperties()->setTitle($this->harvest->name . ' pledgers');

        return $book;
    }

    private function header($sheet, string $range): void
    {
        $sheet->getStyle($range)->applyFromArray([
            'font'      => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'size' => 10],
            'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1A3C5E']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'borders'   => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'CCCCCC']]],
        ]);
    }
}
