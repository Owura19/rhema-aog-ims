<?php

namespace App\Exports;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * The member attendance record as .xlsx (PhpSpreadsheet, like FinanceExport): one row per Active
 * member with the Sundays attended, the Sundays that were eligible, the percentage and the status.
 * Built from AttendanceReports::memberRecord() (the rows the page is showing).
 */
class AttendanceMemberRecordExport
{
    private const HEADER = ['Member code', 'Name', 'Sundays attended', 'Eligible Sundays', 'Attendance %', 'Status', 'Last attended'];

    /** @param list<array> $rows  @param ?string $latest the latest tracked Sunday */
    public function __construct(private readonly array $rows, private readonly ?string $latest)
    {
    }

    public function filename(): string
    {
        return 'attendance-member-record-' . ($this->latest ?? 'no-data') . '.xlsx';
    }

    /** Writes the workbook to php://output (call inside a streamed response). */
    public function write(): void
    {
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Member record');
        $sheet->fromArray(self::HEADER, null, 'A1');

        $line = 2;
        foreach ($this->rows as $row) {
            $sheet->setCellValueExplicit("A{$line}", (string) $row['member_id'], DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("B{$line}", (string) $row['name'], DataType::TYPE_STRING);
            $sheet->setCellValue("C{$line}", (int) $row['attended']);
            $sheet->setCellValue("D{$line}", (int) $row['eligible']);
            $row['percent'] === null ? $sheet->setCellValue("E{$line}", '') : $sheet->setCellValue("E{$line}", (float) $row['percent']);
            $sheet->setCellValueExplicit("F{$line}", (string) $row['status'], DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("G{$line}", (string) $row['last'], DataType::TYPE_STRING);
            $line++;
        }

        $last = Coordinate::stringFromColumnIndex(count(self::HEADER));
        $sheet->getStyle("A1:{$last}1")->getFont()->setBold(true);
        $sheet->getStyle("A1:{$last}1")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('E2E8F0');
        if ($line > 2) {
            $sheet->getStyle('E2:E' . ($line - 1))->getNumberFormat()->setFormatCode('0.0');
        }
        for ($c = 1; $c <= count(self::HEADER); $c++) {
            $sheet->getColumnDimensionByColumn($c)->setAutoSize(true);
        }
        $sheet->freezePane('A2');

        (new Xlsx($book))->save('php://output');
    }
}
