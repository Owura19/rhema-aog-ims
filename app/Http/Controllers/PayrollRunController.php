<?php

namespace App\Http\Controllers;

use App\Models\PayrollRun;
use App\Models\PayrollRunLine;
use App\Models\PayrollSetting;
use App\Services\Payroll\PayrollRunException;
use App\Services\Payroll\PayrollRunService;
use Illuminate\Http\Request;

/** Monthly staff payroll runs: draft, then finalised and locked. Reopening is Super Admin only (see routes/payroll.php). */
class PayrollRunController extends Controller
{
    public function __construct(private readonly PayrollRunService $runs)
    {
    }

    public function index()
    {
        $start = PayrollSetting::startMonth();
        $suggest = max($start, now()->format('Y-m'));

        return view('payroll.runs.index', [
            'runs' => PayrollRun::with(['creator', 'finaliser'])->orderByDesc('period')->get(),
            'startMonth' => $start,
            'suggest' => $suggest,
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

        return redirect()->route('payroll.runs.show', $run)->with('success', 'Draft payroll created for ' . $run->monthLabel() . '.');
    }

    public function show(PayrollRun $run)
    {
        $run->load(['creator', 'finaliser', 'lines', 'events.user', 'events.staff']);

        return view('payroll.runs.show', [
            'run' => $run,
            'blockers' => $run->isDraft() ? $this->runs->blockers($run) : [],
        ]);
    }

    public function regenerate(Request $request, PayrollRun $run)
    {
        return $this->act(fn () => $this->runs->regenerate($run, $request->user()), 'Refreshed from the staff list.', $run);
    }

    public function exclude(Request $request, PayrollRun $run, PayrollRunLine $line)
    {
        $data = $request->validate(['note' => ['required', 'string', 'max:500']], ['note.required' => 'A note is required to leave someone out of this month.']);

        return $this->act(fn () => $this->runs->exclude($run, $line, $data['note'], $request->user()), "{$line->full_name} is left out of this month.", $run);
    }

    public function include(Request $request, PayrollRun $run, PayrollRunLine $line)
    {
        return $this->act(fn () => $this->runs->include($run, $line, $request->user()), "{$line->full_name} is included again.", $run);
    }

    public function finalise(Request $request, PayrollRun $run)
    {
        return $this->act(fn () => $this->runs->finalise($run, $request->user()), 'Payroll finalised and locked for ' . $run->monthLabel() . '.', $run);
    }

    public function reopen(Request $request, PayrollRun $run)
    {
        $data = $request->validate(['note' => ['required', 'string', 'max:500']], ['note.required' => 'A note is required to reopen a finalised run.']);

        return $this->act(fn () => $this->runs->reopen($run, $data['note'], $request->user()), 'Reopened as a draft. The reason is in the run history.', $run);
    }

    private function act(\Closure $do, string $success, PayrollRun $run)
    {
        try {
            $do();
        } catch (PayrollRunException $e) {
            return redirect()->route('payroll.runs.show', $run)->with('error', $e->getMessage());
        }

        return redirect()->route('payroll.runs.show', $run)->with('success', $success);
    }
}
