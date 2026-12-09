<?php

namespace App\Http\Controllers;

use App\Exports\NonStaffVoucherExport;
use App\Models\NonStaffRun;
use App\Models\NonStaffRunLine;
use App\Services\Payroll\NonStaffRunService;
use App\Services\Payroll\PayrollRunException;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;

/** Monthly non-staff allowance runs and their voucher list (Excel or PDF). Reopening is Super Admin only (see routes/payroll.php). */
class NonStaffRunController extends Controller
{
    public function __construct(private readonly NonStaffRunService $runs)
    {
    }

    public function index()
    {
        return view('non-staff.runs.index', [
            'runs' => NonStaffRun::with(['creator', 'finaliser'])->orderByDesc('period')->get(),
            'suggest' => now()->format('Y-m'),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate(['period' => ['required', 'date_format:Y-m']]);

        try {
            $run = $this->runs->create($data['period'], $request->user());
        } catch (PayrollRunException $e) {
            return back()->withErrors(['period' => $e->getMessage()])->withInput();
        }

        return redirect()->route('non-staff.runs.show', $run)->with('success', 'Draft created for ' . $run->monthLabel() . '.');
    }

    public function show(NonStaffRun $run)
    {
        $run->load(['creator', 'finaliser', 'lines', 'events.user', 'events.recipient']);

        return view('non-staff.runs.show', ['run' => $run, 'blockers' => $run->isDraft() ? $this->runs->blockers($run) : []]);
    }

    public function regenerate(Request $request, NonStaffRun $run)
    {
        return $this->act(fn () => $this->runs->regenerate($run, $request->user()), 'Refreshed from the recipients list.', $run);
    }

    public function exclude(Request $request, NonStaffRun $run, NonStaffRunLine $line)
    {
        $data = $request->validate(['note' => ['required', 'string', 'max:500']], ['note.required' => 'A note is required to leave someone out of this month.']);

        return $this->act(fn () => $this->runs->exclude($run, $line, $data['note'], $request->user()), "{$line->name} is left out of this month.", $run);
    }

    public function include(Request $request, NonStaffRun $run, NonStaffRunLine $line)
    {
        return $this->act(fn () => $this->runs->include($run, $line, $request->user()), "{$line->name} is included again.", $run);
    }

    public function finalise(Request $request, NonStaffRun $run)
    {
        return $this->act(fn () => $this->runs->finalise($run, $request->user()), 'Finalised and locked for ' . $run->monthLabel() . '.', $run);
    }

    public function reopen(Request $request, NonStaffRun $run)
    {
        $data = $request->validate(['note' => ['required', 'string', 'max:500']], ['note.required' => 'A note is required to reopen a finalised run.']);

        return $this->act(fn () => $this->runs->reopen($run, $data['note'], $request->user()), 'Reopened as a draft. The reason is in the run history.', $run);
    }

    public function vouchersExcel(NonStaffRun $run)
    {
        if ($blocked = $this->unlessFinalised($run)) {
            return $blocked;
        }
        $export = new NonStaffVoucherExport($run);

        return response()->streamDownload(fn () => $export->write(), $export->filename(), [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function vouchersPdf(NonStaffRun $run)
    {
        if ($blocked = $this->unlessFinalised($run)) {
            return $blocked;
        }

        return Pdf::loadView('non-staff.pdf.vouchers', [
            'run' => $run, 'lines' => $run->paidLines()->get(),
            'headings' => config('weekly_report.church_headings', ['RHEMA ASSEMBLY, ATONSU CENTRAL']),
        ])->setPaper('a4', 'portrait')->setOption('defaultFont', 'DejaVu Sans')->setOption('isRemoteEnabled', false)
            ->download('non-staff-allowances-' . $run->period . '.pdf');
    }

    private function act(\Closure $do, string $success, NonStaffRun $run)
    {
        try {
            $do();
        } catch (PayrollRunException $e) {
            return redirect()->route('non-staff.runs.show', $run)->with('error', $e->getMessage());
        }

        return redirect()->route('non-staff.runs.show', $run)->with('success', $success);
    }

    private function unlessFinalised(NonStaffRun $run): ?\Illuminate\Http\RedirectResponse
    {
        return $run->isFinalised()
            ? null
            : redirect()->route('non-staff.runs.show', $run)->with('error', 'Finalise the run first: the voucher list comes from a finalised run.');
    }
}
