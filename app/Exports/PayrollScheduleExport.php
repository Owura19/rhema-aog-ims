<?php

namespace App\Exports;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Base of the monthly payroll Excel files (PhpSpreadsheet, like AttendanceFollowUpExport): one header row,
 * one row per person, and a TOTAL row. Text columns are written as text (so account, SSNIT and TIN numbers keep
 * leading zeros, and a name starting with "=" is never read as a formula); money columns are numbers shown with
 * 2 decimals. Totals are added up in whole pesewas so they are exact.
 *
 * A subclass gives the header, which columns are money, and the rows (money as '1234.50' strings).
 */
abstract class PayrollScheduleExport
{
    /** @return list<string> */
    abstract protected function header(): array;

    /** @return list<int> 0-based indexes of the money columns */
    abstract protected function moneyColumns(): array;

    /** @return list<list<string>> */
    abstract protected function rows(): array;

    abstract protected function sheetTitle(): string;

    abstract public function filename(): string;

    /** Writes the workbook to php://output (call inside a streamed response). */
    public function write(): void
    {
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet();
        $sheet->setTitle($this->sheetTitle());

        $header = $this->header();
        $money = $this->moneyColumns();
        $rows = $this->rows();
        $totals = array_fill_keys($money, 0);

        foreach ($header as $c => $text) {
            $sheet->setCellValueExplicit(Coordinate::stringFromColumnIndex($c + 1) . '1', $text, DataType::TYPE_STRING);
        }

        $line = 2;
        foreach ($rows as $row) {
            foreach ($row as $c => $value) {
                $cell = Coordinate::stringFromColumnIndex($c + 1) . $line;
                if (in_array($c, $money, true)) {
                    $sheet->setCellValueExplicit($cell, (float) $value, DataType::TYPE_NUMERIC);
                    $totals[$c] += self::pesewas($value);
                } else {
                    $sheet->setCellValueExplicit($cell, (string) $value, DataType::TYPE_STRING);
                }
            }
            $line++;
        }

        $sheet->setCellValueExplicit("A{$line}", 'TOTAL', DataType::TYPE_STRING);
        foreach ($totals as $c => $pesewas) {
            $sheet->setCellValueExplicit(Coordinate::stringFromColumnIndex($c + 1) . $line, $pesewas / 100, DataType::TYPE_NUMERIC);
        }

        $last = Coordinate::stringFromColumnIndex(count($header));
        foreach ($money as $c) {
            $col = Coordinate::stringFromColumnIndex($c + 1);
            $sheet->getStyle("{$col}2:{$col}{$line}")->getNumberFormat()->setFormatCode('#,##0.00');
        }
        $sheet->getStyle("A1:{$last}1")->getFont()->setBold(true);
        $sheet->getStyle("A1:{$last}1")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('E2E8F0');
        $sheet->getStyle("A{$line}:{$last}{$line}")->getFont()->setBold(true);
        for ($c = 1; $c <= count($header); $c++) {
            $sheet->getColumnDimensionByColumn($c)->setAutoSize(true);
        }
        $sheet->freezePane('A2');

        $book->setActiveSheetIndex(0);
        (new Xlsx($book))->save('php://output');
    }

    private static function pesewas(string $amount): int
    {
        return \App\Services\Payroll\PayrollCalculator::toPesewas($amount);
    }
}
