<?php

namespace App\Http\Controllers;

use App\Models\PayrollRateSet;
use App\Models\PayrollRun;
use App\Models\PayrollSetting;
use App\Models\PayrollTaxBandSet;
use App\Services\Payroll\PayrollCalculator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Payroll settings: the start month, SSNIT rates and insurable limits, and the monthly PAYE bands, each
 * with an effective-from date. Nothing is built in: the tables start empty and you enter the official figures.
 * A set that a finalised run has used cannot be deleted (add a newer-dated one instead).
 */
class PayrollSettingsController extends Controller
{
    public const BAND_ROWS = 10;

    public function index()
    {
        return view('payroll.settings', [
            'startMonth' => PayrollSetting::startMonth(),
            'rateSets' => PayrollRateSet::orderByDesc('effective_from')->get(),
            'bandSets' => PayrollTaxBandSet::with('bands')->orderByDesc('effective_from')->get(),
            'usedRates' => $this->usedIds('rate_set_id'),
            'usedBands' => $this->usedIds('band_set_id'),
            'bandRows' => self::BAND_ROWS,
        ]);
    }

    public function updateStartMonth(Request $request)
    {
        $data = $request->validate(['start_month' => ['required', 'date_format:Y-m']]);

        $earliest = PayrollRun::min('period');
        if ($earliest !== null && $data['start_month'] > $earliest) {
            return back()->withErrors(['start_month' => 'A payroll run already exists for ' . date('F Y', strtotime($earliest . '-01')) . ', so the start month cannot be later than that.'])->withInput();
        }

        PayrollSetting::setStartMonth($data['start_month']);

        return back()->with('success', 'Payroll now starts from ' . date('F Y', strtotime($data['start_month'] . '-01')) . '.');
    }

    public function storeRates(Request $request)
    {
        $data = $request->validate([
            'effective_from' => ['required', 'date', Rule::unique('payroll_rate_sets', 'effective_from')],
            'ssnit_employee_pct' => ['required', 'numeric', 'min:0', 'max:100', 'decimal:0,4'],
            'ssnit_employer_pct' => ['required', 'numeric', 'min:0', 'max:100', 'decimal:0,4'],
            'tier1_pct' => ['required', 'numeric', 'min:0', 'max:100', 'decimal:0,4'],
            'tier2_pct' => ['required', 'numeric', 'min:0', 'max:100', 'decimal:0,4'],
            'ssnit_min_insurable' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'ssnit_max_insurable' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $min = ($data['ssnit_min_insurable'] ?? '') === '' ? null : $data['ssnit_min_insurable'];
        $max = ($data['ssnit_max_insurable'] ?? '') === '' ? null : $data['ssnit_max_insurable'];
        if ($min !== null && $max !== null && PayrollCalculator::toPesewas($max) < PayrollCalculator::toPesewas($min)) {
            return back()->withErrors(['ssnit_max_insurable' => 'The maximum insurable earnings cannot be less than the minimum.'])->withInput();
        }

        $total = PayrollCalculator::toRate($data['ssnit_employee_pct']) + PayrollCalculator::toRate($data['ssnit_employer_pct']);
        $tiers = PayrollCalculator::toRate($data['tier1_pct']) + PayrollCalculator::toRate($data['tier2_pct']);
        if ($total !== $tiers) {
            return back()->withErrors(['tier1_pct' => 'Tier 1 + Tier 2 must equal the employee + employer total (the tiers split the same contribution).'])->withInput();
        }

        PayrollRateSet::create([
            'effective_from' => $data['effective_from'],
            'ssnit_employee_pct' => $data['ssnit_employee_pct'],
            'ssnit_employer_pct' => $data['ssnit_employer_pct'],
            'tier1_pct' => $data['tier1_pct'],
            'tier2_pct' => $data['tier2_pct'],
            'ssnit_min_insurable' => $min,
            'ssnit_max_insurable' => $max,
            'note' => $data['note'] ?? null,
            'created_by' => $request->user()->id,
        ]);

        return back()->with('success', 'SSNIT rates added.');
    }

    public function destroyRates(PayrollRateSet $rateSet)
    {
        if (in_array($rateSet->id, $this->usedIds('rate_set_id'), true)) {
            return back()->with('error', 'A finalised payroll run used these rates, so they cannot be deleted. Add a newer-dated set instead.');
        }

        $rateSet->delete();

        return back()->with('success', 'SSNIT rates deleted.');
    }

    public function storeBands(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'effective_from' => ['required', 'date', Rule::unique('payroll_tax_band_sets', 'effective_from')],
            'note' => ['nullable', 'string', 'max:255'],
            'bands' => ['required', 'array'],
            'bands.*.width' => ['nullable', 'numeric', 'gt:0', 'decimal:0,2'],
            'bands.*.rate' => ['nullable', 'numeric', 'min:0', 'max:100', 'decimal:0,4'],
        ]);

        // Blank rows are ignored. A row needs a rate; every band but the last needs a width; the last has none.
        $rows = collect($request->input('bands', []))
            ->filter(fn ($b) => ($b['width'] ?? '') !== '' || ($b['rate'] ?? '') !== '')
            ->values();

        $validator->after(function ($v) use ($rows) {
            if ($rows->isEmpty()) {
                $v->errors()->add('bands', 'Enter at least one band.');

                return;
            }
            foreach ($rows as $i => $row) {
                if (($row['rate'] ?? '') === '') {
                    $v->errors()->add('bands', 'Band ' . ($i + 1) . ' needs a rate.');
                }
                $isLast = $i === $rows->count() - 1;
                $hasWidth = ($row['width'] ?? '') !== '';
                if ($isLast && $hasWidth) {
                    $v->errors()->add('bands', 'The last band covers all income above the earlier bands: leave its width empty.');
                }
                if (! $isLast && ! $hasWidth) {
                    $v->errors()->add('bands', 'Band ' . ($i + 1) . ' needs a width (only the last band has none).');
                }
            }
        });

        $data = $validator->validate();

        DB::transaction(function () use ($data, $rows, $request) {
            $set = PayrollTaxBandSet::create([
                'effective_from' => $data['effective_from'],
                'note' => $data['note'] ?? null,
                'created_by' => $request->user()->id,
            ]);
            foreach ($rows as $i => $row) {
                $set->bands()->create([
                    'position' => $i + 1,
                    'band_width' => ($row['width'] ?? '') === '' ? null : $row['width'],
                    'rate_pct' => $row['rate'],
                ]);
            }
        });

        return back()->with('success', 'PAYE bands added.');
    }

    public function destroyBands(PayrollTaxBandSet $bandSet)
    {
        if (in_array($bandSet->id, $this->usedIds('band_set_id'), true)) {
            return back()->with('error', 'A finalised payroll run used these bands, so they cannot be deleted. Add a newer-dated set instead.');
        }

        $bandSet->delete();   // its bands go with it (cascade)

        return back()->with('success', 'PAYE bands deleted.');
    }

    /** Ids of rate/band sets that a finalised run recorded in its snapshot. @return list<int> */
    private function usedIds(string $key): array
    {
        return PayrollRun::where('status', PayrollRun::FINALISED)->get(['rates_snapshot'])
            ->map(fn ($run) => $run->rates_snapshot[$key] ?? null)
            ->filter()->unique()->values()->all();
    }
}
