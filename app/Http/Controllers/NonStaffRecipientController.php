<?php

namespace App\Http\Controllers;

use App\Models\NonStaffRecipient;
use Illuminate\Http\Request;

/** The non-staff list: people paid a fixed monthly allowance. They need not be church members. Never deleted: mark inactive. */
class NonStaffRecipientController extends Controller
{
    public function index(Request $request)
    {
        $show = $request->query('show') === 'inactive' ? 'inactive' : 'active';
        $recipients = NonStaffRecipient::where('is_active', $show === 'active')->orderBy('name')->get();

        return view('non-staff.recipients.index', [
            'recipients' => $recipients, 'show' => $show,
            'monthly' => $show === 'active' ? $recipients->sum(fn ($r) => (float) $r->monthly_allowance) : null,
        ]);
    }

    public function create()
    {
        return view('non-staff.recipients.form', ['person' => new NonStaffRecipient(['is_active' => true])]);
    }

    public function store(Request $request)
    {
        $person = NonStaffRecipient::create($this->validated($request));

        return redirect()->route('non-staff.recipients.index')->with('success', "{$person->name} added.");
    }

    public function edit(NonStaffRecipient $recipient)
    {
        return view('non-staff.recipients.form', ['person' => $recipient]);
    }

    public function update(Request $request, NonStaffRecipient $recipient)
    {
        $recipient->update($this->validated($request));

        return redirect()->route('non-staff.recipients.index')->with('success', "{$recipient->name} updated. Runs already finalised are not changed.");
    }

    public function toggleActive(NonStaffRecipient $recipient)
    {
        $recipient->update(['is_active' => ! $recipient->is_active]);

        return back()->with('success', $recipient->name . ($recipient->is_active ? ' is active again.' : ' is now inactive and will not be in new runs.'));
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'role_description' => ['required', 'string', 'max:255'],
            'bank_name' => ['required', 'string', 'max:255'],
            'bank_account_no' => ['required', 'string', 'max:50'],
            'monthly_allowance' => ['required', 'numeric', 'gt:0', 'max:9999999999', 'decimal:0,2'],
            'is_active' => ['nullable', 'boolean'],
        ]);
        $data['is_active'] = $request->boolean('is_active');

        return $data;
    }
}
