<?php

namespace App\Exports;

use App\Services\Attendance\AttendanceLogList;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The Attendance Logs records as an Excel sheet: the same records, in the same order, as the
 * page (AttendanceLogList). Read-only. Every value is written as explicit text, so phone
 * numbers keep their leading zero and a name that starts with = + - or @ is never a formula.
 */
class AttendanceLogExport
{
    public function __construct(private readonly AttendanceLogList $list)
    {
    }

    /** Letters, digits and hyphens only. */
    public static function filename(AttendanceLogList $list, string $extension): string
    {
        return 'Attendance-Records-' . now()->format('Ymd') . ($list->filters() !== [] ? '-filtered' : '') . '.' . $extension;
    }

    public function download(): StreamedResponse
    {
        $writer = new Xlsx($this->spreadsheet());

        return response()->streamDownload(
            fn () => $writer->save('php://output'),
            self::filename($this->list, 'xlsx'),
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Cache-Control' => 'max-age=0'],
        );
    }

    public function spreadsheet(): Spreadsheet
    {
        $book  = new Spreadsheet();
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Attendance');

        $text = function (string $cell, mixed $value) use ($sheet): void {
            $sheet->setCellValueExplicit($cell, (string) $value, DataType::TYPE_STRING);
        };

        $text('A1', config('app.name'));
        $text('A2', 'Attendance Records');
        $text('A3', 'Generated ' . now()->format('M d, Y g:i A'));
        $text('A4', $this->list->description());
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14)->getColor()->setRGB('1A3C5E');
        $sheet->getStyle('A2')->getFont()->setBold(true)->setSize(12)->getColor()->setRGB('E8A020');
        $sheet->getStyle('A3:A4')->getFont()->setSize(9)->getColor()->setRGB('64748B');

        $head    = 6;
        $columns = range('A', 'I');
        foreach (AttendanceLogList::COLUMNS as $i => $label) {
            $text($columns[$i] . $head, $label);
        }
        $sheet->getStyle("A{$head}:I{$head}")->applyFromArray([
            'font'      => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'size' => 10],
            'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1A3C5E']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'borders'   => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'CCCCCC']]],
        ]);

        $line = $head;
        foreach ($this->list->rows() as $n => $row) {
            $line++;
            $sheet->setCellValue("A{$line}", $n + 1);
            foreach (array_values($row) as $i => $value) {
                if ($value !== '') {
                    $text($columns[$i + 1] . $line, $value);
                }
            }
        }

        foreach (['A' => 7, 'B' => 32, 'C' => 14, 'D' => 17, 'E' => 30, 'F' => 14, 'G' => 11, 'H' => 22, 'I' => 12] as $col => $width) {
            $sheet->getColumnDimension($col)->setWidth($width);
        }
        $sheet->freezePane('A' . ($head + 1));
        $sheet->getPageSetup()->setOrientation('landscape')->setFitToWidth(1)->setFitToHeight(0);
        $sheet->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd($head, $head);

        return $book;
    }
}
