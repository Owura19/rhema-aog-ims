<?php

namespace App\Exports;

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The Excel finance report: IE, INCOME NOTE, EXPENDITURE NOTE and ACTUALS.
 *
 * Every row is built from the account the confirmed transactions are posted to (see
 * FinanceFigures and config weekly_report.excel). Money on no row is shown on an
 * "Unclassified" row, so on every sheet the rows add up to the TOTAL.
 */
class FinanceExport
{
    protected int $year;

    /** @var array{income: array, expense: array} */
    private array $figures;

    public function __construct(?int $year = null)
    {
        $this->year = $year ?? now()->year;
    }

    public function download(): StreamedResponse
    {
        $writer = new Xlsx($this->spreadsheet());

        return response()->streamDownload(fn () => $writer->save('php://output'), 'Rhema_Finance_' . $this->year . '.xlsx', [
            'Content-Type'  => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'max-age=0',
        ]);
    }

    public function spreadsheet(): Spreadsheet
    {
        $this->figures = (new FinanceFigures($this->year))->build();

        $spreadsheet = new Spreadsheet();
        $spreadsheet->removeSheetByIndex(0);
        $this->buildIESheet($spreadsheet);
        $this->buildIncomeNoteSheet($spreadsheet);
        $this->buildExpenditureNoteSheet($spreadsheet);
        $this->buildActualsSheet($spreadsheet);
        $spreadsheet->setActiveSheetIndex(0);

        return $spreadsheet;
    }

    // ── HELPERS ───────────────────────────────────────────

    private function styleHeader($sheet, string $range, string $bg = '1a3c5e', string $fg = 'FFFFFF'): void
    {
        $sheet->getStyle($range)->applyFromArray([
            'font'      => ['bold' => true, 'color' => ['rgb' => $fg], 'size' => 11],
            'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $bg]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'borders'   => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'CCCCCC']]],
        ]);
    }

    private function styleRow($sheet, string $range, string $bg = 'FFFFFF'): void
    {
        $sheet->getStyle($range)->applyFromArray([
            'fill'    => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $bg]],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'E2E8F0']]],
        ]);
    }

    private function styleTotalRow($sheet, string $range): void
    {
        $sheet->getStyle($range)->applyFromArray([
            'font'    => ['bold' => true, 'color' => ['rgb' => '1a3c5e']],
            'fill'    => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'dbeafe']],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => '93C5FD']]],
        ]);
    }

    private function setCurrency($sheet, string $range): void
    {
        $sheet->getStyle($range)->getNumberFormat()->setFormatCode('#,##0.00');
    }

    private function months(): array
    {
        return [
            'January', 'February', 'March', 'April', 'May', 'June',
            'July', 'August', 'September', 'October', 'November', 'December',
        ];
    }

    private function setColWidths($sheet, int $labelWidth = 35): void
    {
        $sheet->getColumnDimension('A')->setWidth(8);
        $sheet->getColumnDimension('B')->setWidth($labelWidth);
        $sheet->getColumnDimension('C')->setWidth(8);
        foreach (range('D', 'P') as $c) {
            $sheet->getColumnDimension($c)->setWidth(13);
        }
    }

    /** A figure in cedis, or "-" for none. */
    private function cedis(int $pesewas): float|string
    {
        return $pesewas === 0 ? '-' : round($pesewas / 100, 2);
    }

    /**
     * Writes twelve months and the total of one row, starting at $col.
     *
     * @param  array<int, int>  $months  pesewas, by month 1..12
     * @return string the column of the total
     */
    private function writeFigures($sheet, int $row, string $col, array $months, int $total): string
    {
        foreach (range(1, 12) as $m) {
            // A month with no records at all is said so, never shown as zeros.
            $sheet->setCellValue($col . $row, in_array($m, $this->figures['no_records'], true) ? 'No records' : $this->cedis($months[$m]));
            $col++;
        }
        $sheet->setCellValue($col . $row, $this->cedis($total));

        return $col;
    }

    /** The Unclassified row looks different once it holds money. */
    private function styleUnclassified($sheet, int $row, string $first, string $last, array $unclassified): void
    {
        $this->styleRow($sheet, "{$first}{$row}:{$last}{$row}", $unclassified['total'] !== 0 ? 'fef3c7' : 'f8fafc');
        $this->setCurrency($sheet, "{$first}{$row}:{$last}{$row}");
        if ($unclassified['total'] !== 0) {
            $sheet->getStyle("{$first}{$row}:{$last}{$row}")->getFont()->setBold(true)->getColor()->setRGB('92400e');
        }
    }

    private function sectionHeader($sheet, int $row, string $text, string $color, string $fill, string $lastCol): void
    {
        $sheet->mergeCells("A{$row}:{$lastCol}{$row}");
        $sheet->setCellValue("A{$row}", $text);
        $sheet->getStyle("A{$row}")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => $color]],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $fill]],
        ]);
    }

    /**
     * Particulars rows (one per income or expenditure row, then Unclassified, then the total).
     * IE has a REF column; ACTUALS does not.
     *
     * @return array{int, string} the next free row, and the last column
     */
    private function writeRows($sheet, int $row, array $block, string $totalLabel, string $firstFigure, bool $withRef): array
    {
        $last = $firstFigure;
        foreach ($block['rows'] as $i => $line) {
            $sheet->setCellValue('A' . $row, (string) ($i + 1));
            $sheet->setCellValue('B' . $row, $line['label']);
            if ($withRef) {
                $sheet->setCellValue('C' . $row, $line['ref']);
            }
            $last = $this->writeFigures($sheet, $row, $firstFigure, $line['months'], $line['total']);
            $this->styleRow($sheet, 'A' . $row . ':' . $last . $row, $row % 2 === 0 ? 'f8fafc' : 'FFFFFF');
            $this->setCurrency($sheet, $firstFigure . $row . ':' . $last . $row);
            $row++;
        }

        $sheet->setCellValue('B' . $row, $block['unclassified']['label']);
        $this->writeFigures($sheet, $row, $firstFigure, $block['unclassified']['months'], $block['unclassified']['total']);
        $this->styleUnclassified($sheet, $row, 'A', $last, $block['unclassified']);
        $row++;

        $sheet->setCellValue('B' . $row, $totalLabel);
        $this->writeFigures($sheet, $row, $firstFigure, $block['months'], $block['total']);
        $this->styleTotalRow($sheet, 'A' . $row . ':' . $last . $row);
        $this->setCurrency($sheet, $firstFigure . $row . ':' . $last . $row);

        return [$row + 2, $last];
    }

    /** The balance row: income less expenditure, month by month. */
    private function writeBalance($sheet, int $row, string $label, string $firstFigure, string $fill): void
    {
        $income = $this->figures['income'];
        $expense = $this->figures['expense'];
        $months = [];
        foreach (range(1, 12) as $m) {
            $months[$m] = $income['months'][$m] - $expense['months'][$m];
        }

        $sheet->setCellValue('A' . $row, 'C');
        $sheet->setCellValue('B' . $row, $label);
        $last = $this->writeFigures($sheet, $row, $firstFigure, $months, $income['total'] - $expense['total']);
        $sheet->getStyle('A' . $row . ':' . $last . $row)->applyFromArray([
            'font'    => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill'    => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $fill]],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_MEDIUM]],
        ]);
        $this->setCurrency($sheet, $firstFigure . $row . ':' . $last . $row);
    }

    private function monthHeaders($sheet, int $row, string $col): string
    {
        foreach ($this->months() as $m) {
            $sheet->setCellValue($col . $row, strtoupper($m));
            $col++;
        }
        $sheet->setCellValue($col . $row, 'TOTAL');

        return $col;
    }

    // ── SHEET 1 — IE SUMMARY ──────────────────────────────

    private function buildIESheet(Spreadsheet $spreadsheet): void
    {
        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle('IE');

        // Header: the church, then the two lines the weekly report prints under it
        [$line2, $line3] = array_pad(config('weekly_report.church_headings', []), 2, '');
        $sheet->mergeCells('A1:P1');
        $sheet->setCellValue('A1', config('app.name'));
        $sheet->getStyle('A1')->applyFromArray([
            'font'      => ['bold' => true, 'size' => 14, 'color' => ['rgb' => '1a3c5e']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);

        $sheet->mergeCells('A2:P2');
        $sheet->setCellValue('A2', $line2);
        $sheet->getStyle('A2')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        $sheet->mergeCells('A3:P3');
        $sheet->setCellValue('A3', $line3);
        $sheet->getStyle('A3')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        $sheet->mergeCells('A4:P4');
        $sheet->setCellValue('A4', 'INCOME & EXPENDITURE STATEMENT — YEAR ' . $this->year);
        $sheet->getStyle('A4')->applyFromArray([
            'font'      => ['bold' => true, 'size' => 12, 'color' => ['rgb' => 'FFFFFF']],
            'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1a3c5e']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);

        // Column headers
        $sheet->setCellValue('A6', '#');
        $sheet->setCellValue('B6', 'PARTICULARS');
        $sheet->setCellValue('C6', 'REF');
        $last = $this->monthHeaders($sheet, 6, 'D');
        $this->styleHeader($sheet, 'A6:' . $last . '6');
        $sheet->getRowDimension(6)->setRowHeight(25);
        $this->sourceRow($sheet, 5, 'D');

        $this->sectionHeader($sheet, 7, 'A   INCOME — INFLOWS', '15803d', 'dcfce7', 'P');
        [$row] = $this->writeRows($sheet, 8, $this->figures['income'], 'TOTAL INCOME', 'D', true);

        $this->sectionHeader($sheet, $row, 'B   EXPENDITURE — OUTFLOWS', 'b91c1c', 'fee2e2', 'P');
        [$row] = $this->writeRows($sheet, $row + 1, $this->figures['expense'], 'TOTAL EXPENDITURE', 'D', true);

        $this->writeBalance($sheet, $row, 'INFLOWS — OUTFLOWS = BALANCE', 'D', '1a3c5e');
        $this->writeFootnotes($sheet, $row + 2);

        $this->setColWidths($sheet, 30);
    }

    /** Under each month's heading, where its figures come from. */
    private function sourceRow($sheet, int $row, string $col): void
    {
        $sheet->setCellValue('B' . $row, 'Figures from');
        foreach (range(1, 12) as $m) {
            $sheet->setCellValue($col . $row, match ($this->figures['sources'][$m]) {
                'history' => 'History',
                'none'    => 'No records',
                default   => 'Ledger',
            });
            $col++;
        }
        $sheet->getStyle('B' . $row . ':' . $col . $row)->applyFromArray([
            'font'      => ['italic' => true, 'size' => 9, 'color' => ['rgb' => '64748b']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);
        $sheet->getStyle('B' . $row)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
    }

    /** Payments the Weekly Report leaves out of its totals but this statement counts. */
    private function writeFootnotes($sheet, int $row): void
    {
        if (! $this->figures['footnotes']) {
            return;
        }

        $sheet->setCellValue('B' . $row, 'Note: counted here, but left out of the Weekly Report totals');
        $sheet->getStyle('B' . $row)->getFont()->setBold(true);
        foreach ($this->figures['footnotes'] as $note) {
            $row++;
            $sheet->setCellValue('B' . $row, trim("{$note['reference']} · {$note['date']} · {$note['account']} · " . number_format($note['amount'] / 100, 2) . ' ' . ($note['description'] ?? '')));
        }
    }

    // ── NOTES ─────────────────────────────────────────────

    /**
     * One note sheet: a section per row, listing its accounts, with a subtotal; then an
     * Unclassified section listing the accounts (or "no account") the rest was posted to.
     */
    private function writeNotes($sheet, int $row, array $block, string $color, string $fill): void
    {
        $sections = $block['rows'];
        $sections[] = $block['unclassified'] + ['title' => 'Unclassified — not on any row above'];

        foreach ($sections as $section) {
            $unclassified = $section['label'] === 'Unclassified';
            $this->sectionHeader($sheet, $row, $unclassified ? $section['title'] : $section['ref'] . ' — ' . $section['label'], $color, $fill, 'N');
            $row++;

            foreach ($section['accounts'] as $account) {
                $sheet->setCellValue('A' . $row, $account['code']);
                $sheet->setCellValue('B' . $row, $account['name'] . (isset($account['kind']) && $account['code'] !== '' ? ' (' . $account['kind'] . ')' : ''));
                $last = $this->writeFigures($sheet, $row, 'C', $account['months'], $account['total']);
                $this->styleRow($sheet, 'A' . $row . ':' . $last . $row, $row % 2 === 0 ? 'f8fafc' : 'FFFFFF');
                $this->setCurrency($sheet, 'C' . $row . ':' . $last . $row);
                $row++;
            }
            if (! $section['accounts']) {
                $sheet->setCellValue('B' . $row, 'None');
                $row++;
            }

            $sheet->setCellValue('B' . $row, 'SUBTOTAL — ' . ($unclassified ? 'Unclassified' : $section['ref']));
            $last = $this->writeFigures($sheet, $row, 'C', $section['months'], $section['total']);
            $this->styleTotalRow($sheet, 'A' . $row . ':' . $last . $row);
            $this->setCurrency($sheet, 'C' . $row . ':' . $last . $row);
            $row += 2;
        }
    }

    // ── SHEET 2 — INCOME NOTE ─────────────────────────────

    private function buildIncomeNoteSheet(Spreadsheet $spreadsheet): void
    {
        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle('INCOME NOTE');
        $block = $this->figures['income'];

        $sheet->mergeCells('A1:N1');
        $sheet->setCellValue('A1', 'INCOME NOTES — YEAR ' . $this->year);
        $sheet->getStyle('A1')->applyFromArray([
            'font'      => ['bold' => true, 'size' => 13, 'color' => ['rgb' => 'FFFFFF']],
            'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '15803d']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);

        $sheet->setCellValue('A2', 'REF');
        $sheet->setCellValue('B2', 'NOTES');
        $last = $this->monthHeaders($sheet, 2, 'C');
        $this->styleHeader($sheet, 'A2:' . $last . '2', '15803d');

        // Overall total
        $sheet->setCellValue('B3', 'OVERALL TOTAL');
        $last = $this->writeFigures($sheet, 3, 'C', $block['months'], $block['total']);
        $this->styleTotalRow($sheet, 'A3:' . $last . '3');
        $this->setCurrency($sheet, 'C3:' . $last . '3');

        $this->writeNotes($sheet, 5, $block, '15803d', 'dcfce7');
        $this->setColWidths($sheet);
    }

    // ── SHEET 3 — EXPENDITURE NOTE ────────────────────────

    private function buildExpenditureNoteSheet(Spreadsheet $spreadsheet): void
    {
        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle('EXPENDITURE NOTE');
        $block = $this->figures['expense'];

        $sheet->mergeCells('A1:N1');
        $sheet->setCellValue('A1', 'EXPENDITURE NOTES — YEAR ' . $this->year);
        $sheet->getStyle('A1')->applyFromArray([
            'font'      => ['bold' => true, 'size' => 13, 'color' => ['rgb' => 'FFFFFF']],
            'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'b91c1c']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);

        $sheet->setCellValue('A2', 'REF');
        $sheet->setCellValue('B2', 'NOTES');
        $last = $this->monthHeaders($sheet, 2, 'C');
        $this->styleHeader($sheet, 'A2:' . $last . '2', 'b91c1c');

        // Overall total
        $sheet->setCellValue('B3', 'OVERALL TOTAL');
        $last = $this->writeFigures($sheet, 3, 'C', $block['months'], $block['total']);
        $this->styleTotalRow($sheet, 'A3:' . $last . '3');
        $this->setCurrency($sheet, 'C3:' . $last . '3');

        $this->writeNotes($sheet, 5, $block, 'b91c1c', 'fee2e2');
        $this->setColWidths($sheet);
    }

    // ── SHEET 4 — ACTUALS ─────────────────────────────────

    private function buildActualsSheet(Spreadsheet $spreadsheet): void
    {
        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle('ACTUALS');

        $sheet->mergeCells('A1:N1');
        $sheet->setCellValue('A1', 'ACTUALS — YEAR ' . $this->year);
        $sheet->getStyle('A1')->applyFromArray([
            'font'      => ['bold' => true, 'size' => 13, 'color' => ['rgb' => 'FFFFFF']],
            'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '7c3aed']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);

        $sheet->setCellValue('A2', '#');
        $sheet->setCellValue('B2', 'PARTICULARS');
        $last = $this->monthHeaders($sheet, 2, 'C');
        $this->styleHeader($sheet, 'A2:' . $last . '2', '7c3aed');

        $this->sectionHeader($sheet, 3, 'A   INCOME — INFLOWS', '15803d', 'dcfce7', 'N');
        [$row] = $this->writeRows($sheet, 4, $this->figures['income'], 'TOTAL INCOME', 'C', false);

        $this->sectionHeader($sheet, $row, 'B   EXPENDITURE — OUTFLOWS', 'b91c1c', 'fee2e2', 'N');
        [$row] = $this->writeRows($sheet, $row + 1, $this->figures['expense'], 'TOTAL EXPENDITURE', 'C', false);

        $this->writeBalance($sheet, $row, 'BALANCE (Income - Expenditure)', 'C', '7c3aed');

        $this->setColWidths($sheet);
    }
}
