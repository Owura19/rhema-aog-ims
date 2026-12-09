<?php

namespace App\Http\Controllers;

use App\Exports\PayrollBankScheduleExport;
use App\Exports\PayrollPayeScheduleExport;
use App\Exports\PayrollScheduleExport;
use App\Exports\PayrollSsnitScheduleExport;
use App\Models\PayrollRun;
use App\Models\PayrollRunLine;
use App\Services\Payroll\PayslipPdf;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The month's outputs: payslips (PDF) and the bank, PAYE and SSNIT schedules (Excel). Only for a finalised run. */
class PayrollReportController extends Controller
{
    public function payslips(PayrollRun $run, PayslipPdf $pdf)
    {
        if ($blocked = $this->unlessFinalised($run)) {
            return $blocked;
        }

        return $pdf->make($run, $run->paidLines()->get())->download('payslips-' . $run->period . '.pdf');
    }

    public function payslip(PayrollRun $run, PayrollRunLine $line, PayslipPdf $pdf)
    {
        if ($blocked = $this->unlessFinalised($run)) {
            return $blocked;
        }
        abort_unless($line->run_id === $run->id && ! $line->isExcluded(), 404);

        return $pdf->make($run, collect([$line]))->download('payslip-' . $run->period . '-' . $line->id . '.pdf');
    }

    public function bank(PayrollRun $run)
    {
        return $this->excel($run, new PayrollBankScheduleExport($run));
    }

    public function paye(PayrollRun $run)
    {
        return $this->excel($run, new PayrollPayeScheduleExport($run));
    }

    public function ssnit(PayrollRun $run)
    {
        return $this->excel($run, new PayrollSsnitScheduleExport($run));
    }

    private function excel(PayrollRun $run, PayrollScheduleExport $export): StreamedResponse|\Illuminate\Http\RedirectResponse
    {
        if ($blocked = $this->unlessFinalised($run)) {
            return $blocked;
        }

        return response()->streamDownload(fn () => $export->write(), $export->filename(), [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    private function unlessFinalised(PayrollRun $run): ?\Illuminate\Http\RedirectResponse
    {
        return $run->isFinalised()
            ? null
            : redirect()->route('payroll.runs.show', $run)->with('error', 'Finalise the payroll first: payslips and schedules come from a finalised run.');
    }
}
