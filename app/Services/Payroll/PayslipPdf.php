<?php

namespace App\Services\Payroll;

use App\Models\PayrollRun;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as Document;
use Illuminate\Support\Collection;

/** Payslips of a finalised run as an A4 PDF, one person per page (one payslip, or all of them). */
class PayslipPdf
{
    /** @param Collection<int, \App\Models\PayrollRunLine> $lines */
    public function make(PayrollRun $run, Collection $lines): Document
    {
        return Pdf::loadView('payroll.pdf.payslips', [
            'run' => $run,
            'lines' => $lines->values(),
            'headings' => config('weekly_report.church_headings', ['RHEMA ASSEMBLY, ATONSU CENTRAL']),
        ])
            ->setPaper('a4', 'portrait')
            ->setOption('defaultFont', 'DejaVu Sans')      // has the cedi sign
            ->setOption('isRemoteEnabled', false);
    }
}
