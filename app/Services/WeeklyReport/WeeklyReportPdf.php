<?php

namespace App\Services\WeeklyReport;

use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as Document;

/**
 * The Cover Note, Bank Deposits & Balances, Analysis, Weekly Returns and Notes as one A4
 * document with page numbers. The checks are not part of it.
 */
class WeeklyReportPdf
{
    /** @param array $report as built by WeeklyReport */
    public function make(array $report, string $title): Document
    {
        $analysis = app(WeeklyAnalysis::class)->build($report);

        $bank = app(WeeklyBankBalances::class)->build($report, $analysis);
        $coverNote = app(WeeklyCover::class)->build($report);

        $pdf = Pdf::loadView('finance.pdf.weekly-report', compact('report', 'analysis', 'bank', 'coverNote', 'title'))
            ->setPaper('a4', 'portrait')
            ->setOption('defaultFont', 'DejaVu Sans')       // has the cedi sign
            ->setOption('isFontSubsettingEnabled', true)    // only the letters used, so a small file
            ->setOption('isRemoteEnabled', false);
        $pdf->render();

        // Written on the finished pages, when their number is known.
        $dompdf = $pdf->getDomPDF();
        $canvas = $dompdf->getCanvas();
        $font = $dompdf->getFontMetrics()->getFont('DejaVu Sans');
        $size = 8.25;   // points: 11px, a little under the body's 12px
        $width = $dompdf->getFontMetrics()->getTextWidth('Page 88 of 88', $font, $size);
        $canvas->page_text(($canvas->get_width() - $width) / 2, $canvas->get_height() - 30, 'Page {PAGE_NUM} of {PAGE_COUNT}', $font, $size, [0.4, 0.45, 0.55]);

        return $pdf;
    }
}
