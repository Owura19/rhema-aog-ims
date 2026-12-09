<?php

namespace App\Exports;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * The absentee follow-up list as .xlsx (PhpSpreadsheet, like FinanceExport): sheet "Missed latest
 * Sunday" (every Active member who attended before and missed it) and sheet "Missed N or more"
 * (those who have missed N tracked Sundays in a row). Built from AttendanceReports::absentees().
 */
class AttendanceFollowUpExport
{
    private const HEADER = ['Member code', 'Name', 'Phone', 'Alt phone', 'Cell groups', 'Last attended', 'Sundays missed in a row'];

    /** @param array{sunday: ?string, rows: list<array>, two_or_more: list<array>, needs: int} $absentees */
    public function __construct(private readonly array $absentees)
    {
    }

    public function filename(): string
    {
        return 'attendance-follow-up-' . ($this->absentees['sunday'] ?? 'no-data') . '.xlsx';
    }

    /** Writes the workbook to php://output (call inside a streamed response). */
    public function write(): void
    {
        $book = new Spreadsheet();

        $first = $book->getActiveSheet();
        $first->setTitle('Missed latest Sunday');
        $this->fill($first, $this->absentees['rows']);

        $second = $book->createSheet();
        $second->setTitle('Missed ' . $this->absentees['needs'] . ' or more');
        $this->fill($second, $this->absentees['two_or_more']);

        $book->setActiveSheetIndex(0);
        (new Xlsx($book))->save('php://output');
    }

    private function fill($sheet, array $rows): void
    {
        $sheet->fromArray(self::HEADER, null, 'A1');

        $line = 2;
        foreach ($rows as $row) {
            $sheet->setCellValueExplicit("A{$line}", (string) $row['member_id'], DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("B{$line}", (string) $row['name'], DataType::TYPE_STRING);
            // Phone numbers keep their leading zero: written as text.
            $sheet->setCellValueExplicit("C{$line}", (string) $row['phone'], DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("D{$line}", (string) $row['alt_phone'], DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("E{$line}", (string) $row['cell_groups'], DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("F{$line}", (string) $row['last'], DataType::TYPE_STRING);
            $sheet->setCellValue("G{$line}", (int) $row['missed']);
            $line++;
        }

        $last = Coordinate::stringFromColumnIndex(count(self::HEADER));
        $sheet->getStyle("A1:{$last}1")->getFont()->setBold(true);
        $sheet->getStyle("A1:{$last}1")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('E2E8F0');
        for ($c = 1; $c <= count(self::HEADER); $c++) {
            $sheet->getColumnDimensionByColumn($c)->setAutoSize(true);
        }
        $sheet->freezePane('A2');
    }
}
