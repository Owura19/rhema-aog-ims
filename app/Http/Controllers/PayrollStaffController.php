<?php

namespace App\Http\Controllers;

use App\Models\PayrollStaff;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The payroll list: the people the church pays a monthly salary. Kept apart from member records.
 * People are never deleted (old runs keep their own copy of the details): mark them inactive, or set an end date.
 */
class PayrollStaffController extends Controller
{
    public function index(Request $request)
    {
        $show = $request->query('show') === 'inactive' ? 'inactive' : 'active';

        $staff = PayrollStaff::where('is_active', $show === 'active')->orderBy('full_name')->get();

        return view('payroll.staff.index', [
            'staff' => $staff,
            'show' => $show,
            'monthlyBasic' => $show === 'active' ? $staff->sum(fn ($s) => (float) $s->basic_salary) : null,
        ]);
    }

    public function create()
    {
        return view('payroll.staff.form', ['person' => new PayrollStaff(['is_active' => true]), 'categories' => PayrollStaff::CATEGORIES]);
    }

    public function store(Request $request)
    {
        $person = PayrollStaff::create($this->validated($request));

        return redirect()->route('payroll.staff.index')->with('success', "{$person->full_name} added to the payroll list.");
    }

    public function edit(PayrollStaff $staff)
    {
        return view('payroll.staff.form', ['person' => $staff, 'categories' => PayrollStaff::CATEGORIES]);
    }

    public function update(Request $request, PayrollStaff $staff)
    {
        $staff->update($this->validated($request));

        return redirect()->route('payroll.staff.index')->with('success', "{$staff->full_name} updated. Runs already finalised are not changed.");
    }

    public function toggleActive(PayrollStaff $staff)
    {
        $staff->update(['is_active' => ! $staff->is_active]);

        return back()->with('success', $staff->full_name . ($staff->is_active ? ' is active again.' : ' is now inactive and will not be in new runs.'));
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'full_name' => ['required', 'string', 'max:255'],
            'job_title' => ['required', 'string', 'max:255'],
            'category' => ['required', Rule::in(PayrollStaff::CATEGORIES)],
            'basic_salary' => ['required', 'numeric', 'min:0', 'max:9999999999', 'decimal:0,2'],
            'bank_name' => ['required', 'string', 'max:255'],
            'bank_account_no' => ['required', 'string', 'max:50'],
            'ssnit_no' => ['nullable', 'string', 'max:50'],
            'tin' => ['nullable', 'string', 'max:50'],
            'start_date' => ['required', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $data['is_active'] = $request->boolean('is_active');
        foreach (['ssnit_no', 'tin', 'end_date'] as $optional) {
            $data[$optional] = ($data[$optional] ?? '') === '' ? null : $data[$optional];
        }

        return $data;
    }
}
