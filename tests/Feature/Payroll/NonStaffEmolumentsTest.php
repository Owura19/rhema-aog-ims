<?php

namespace Tests\Feature\Payroll;

use App\Models\NonStaffRecipient;
use App\Models\NonStaffRun;
use App\Models\User;
use App\Services\Payroll\NonStaffRunService;
use App\Services\Payroll\PayrollRunException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Non-staff emoluments: fixed monthly allowances, paid in full (no tax, no deductions), own list, own runs. */
class NonStaffEmolumentsTest extends TestCase
{
    use RefreshDatabase;

    private User $kelvin;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->kelvin = User::factory()->create(['name' => 'Kelvin']);
        $this->kelvin->givePermissionTo(['manage payroll', 'manage non-staff emoluments']);

        Role::findOrCreate('Super Admin', 'web')->givePermissionTo(['manage payroll', 'manage non-staff emoluments']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->admin = User::factory()->create(['name' => 'Admin'])->assignRole('Super Admin');
    }

    private function person(string $name = 'Mr Owusu', string $amount = '450.50', array $o = []): NonStaffRecipient
    {
        return NonStaffRecipient::create($o + [
            'name' => $name, 'role_description' => 'Security', 'bank_name' => 'GCB', 'bank_account_no' => '0099887766', 'monthly_allowance' => $amount,
        ]);
    }

    private function service(): NonStaffRunService
    {
        return app(NonStaffRunService::class);
    }

    public function test_a_run_pays_each_active_recipient_their_full_allowance_with_no_deductions(): void
    {
        $this->person('Mr Owusu', '450.50');
        $this->person('Mrs Addo', '1200.00');
        $this->person('Inactive', '99.00', ['is_active' => false]);

        $run = $this->service()->create('2027-01', $this->kelvin);

        $this->assertSame(['Mr Owusu' => '450.50', 'Mrs Addo' => '1200.00'], $run->lines->pluck('amount', 'name')->all());
        $this->assertSame('1650.50', $run->total);
        $this->assertSame($this->kelvin->id, $run->created_by);
        $this->assertSame(['created'], $run->events->pluck('action')->all());
        // No tax/deduction columns exist at all.
        $this->assertSame([], array_values(array_intersect(array_keys($run->lines->first()->getAttributes()), ['paye', 'ssnit_employee', 'net', 'tax', 'deduction'])));
    }

    public function test_it_does_not_need_payroll_rates_or_a_start_month(): void
    {
        $this->person();

        $this->assertSame('draft', $this->service()->create('2026-03', $this->kelvin)->status);   // before the payroll start month: fine
        $this->assertDatabaseCount('payroll_rate_sets', 0);
    }

    public function test_one_run_per_month_and_a_month_is_required(): void
    {
        $this->service()->create('2027-01', $this->kelvin);

        $this->expectException(PayrollRunException::class);
        $this->service()->create('2027-01', $this->kelvin);
    }

    public function test_finalise_records_who_and_when_and_locks_the_run(): void
    {
        $this->person();
        $run = $this->service()->create('2027-01', $this->kelvin);

        $done = $this->service()->finalise($run, $this->admin);

        $this->assertSame('finalised', $done->status);
        $this->assertSame([$this->kelvin->id, $this->admin->id], [$done->created_by, $done->finalised_by]);
        $this->assertNotNull($done->finalised_at);

        foreach ([
            fn () => $this->service()->regenerate($done, $this->kelvin),
            fn () => $this->service()->exclude($done, $done->lines->first(), 'x', $this->kelvin),
            fn () => $this->service()->include($done, $done->lines->first(), $this->kelvin),
            fn () => $this->service()->finalise($done, $this->kelvin),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('A finalised run must refuse edits.');
            } catch (PayrollRunException $e) {
                $this->assertStringContainsString('locked', $e->getMessage());
            }
        }
    }

    public function test_changes_to_a_recipient_after_finalising_do_not_alter_the_run(): void
    {
        $owusu = $this->person();
        $run = $this->service()->finalise($this->service()->create('2027-01', $this->kelvin), $this->kelvin);

        $owusu->update(['monthly_allowance' => '999.00', 'bank_account_no' => '1']);

        $line = $run->fresh()->lines->first();
        $this->assertSame(['450.50', '0099887766'], [$line->amount, $line->bank_account_no]);
    }

    public function test_a_stale_draft_cannot_be_finalised_until_refreshed(): void
    {
        $owusu = $this->person();
        $run = $this->service()->create('2027-01', $this->kelvin);
        $owusu->update(['monthly_allowance' => '500.00']);
        $this->person('New One', '100.00');

        $this->assertNotEmpty($this->service()->blockers($run));
        try {
            $this->service()->finalise($run, $this->kelvin);
            $this->fail('A stale draft must not finalise.');
        } catch (PayrollRunException $e) {
            $this->assertStringContainsString('Refresh from recipients', $e->getMessage());
        }

        $run = $this->service()->regenerate($run, $this->kelvin);
        $this->assertSame([], $this->service()->blockers($run));
        $this->assertSame('600.00', $run->total);
    }

    public function test_excluding_a_recipient_needs_a_note_is_recorded_and_leaves_them_out_of_the_total(): void
    {
        $owusu = $this->person('Mr Owusu', '450.50');
        $this->person('Mrs Addo', '1200.00');
        $run = $this->service()->create('2027-01', $this->kelvin);
        $line = $run->lines->firstWhere('recipient_id', $owusu->id);

        try {
            $this->service()->exclude($run, $line, '', $this->kelvin);
            $this->fail('A note is required.');
        } catch (PayrollRunException $e) {
            $this->assertStringContainsString('note is required', $e->getMessage());
        }

        $run = $this->service()->exclude($run, $line, 'Travelling', $this->kelvin);

        $this->assertSame('1200.00', $run->total);
        $event = $run->events->firstWhere('action', 'excluded');
        $this->assertSame([$owusu->id, 'Travelling', $this->kelvin->id], [$event->recipient_id, $event->note, $event->user_id]);

        // Survives a refresh; next month they are back; "include again" restores the total.
        $run = $this->service()->regenerate($run, $this->kelvin);
        $this->assertSame('1200.00', $run->total);
        $this->assertSame('1650.50', $this->service()->create('2027-02', $this->kelvin)->total);
        $run = $this->service()->include($run, $run->lines->firstWhere('recipient_id', $owusu->id), $this->kelvin);
        $this->assertSame('1650.50', $run->total);
    }

    public function test_reopening_needs_a_note_and_is_recorded(): void
    {
        $this->person();
        $run = $this->service()->finalise($this->service()->create('2027-01', $this->kelvin), $this->kelvin);

        try {
            $this->service()->reopen($run, ' ', $this->admin);
            $this->fail('A note is required.');
        } catch (PayrollRunException $e) {
            $this->assertStringContainsString('note is required', $e->getMessage());
        }

        $run = $this->service()->reopen($run, 'Wrong amount', $this->admin);

        $this->assertSame('draft', $run->status);
        $this->assertNull($run->finalised_by);
        $event = $run->events->last();
        $this->assertSame(['reopened', 'Wrong amount', $this->admin->id], [$event->action, $event->note, $event->user_id]);
    }

    public function test_nothing_is_posted_to_the_finance_ledger(): void
    {
        $ledger = ['transactions', 'journal_entries', 'journal_lines', 'payment_vouchers', 'accounts'];
        $before = collect($ledger)->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all();

        $this->person();
        $run = $this->service()->finalise($this->service()->create('2027-01', $this->kelvin), $this->kelvin);
        $this->service()->reopen($run, 'check', $this->admin);

        $this->assertSame($before, collect($ledger)->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all());
    }

    public function test_the_recipient_pages_store_the_account_number_encrypted_and_mask_it_in_the_list(): void
    {
        $this->actingAs($this->kelvin)->post(route('non-staff.recipients.store'), [
            'name' => 'Mr Owusu', 'role_description' => 'Security', 'bank_name' => 'GCB', 'bank_account_no' => '0099887766',
            'monthly_allowance' => '450.50', 'is_active' => '1',
        ])->assertRedirect(route('non-staff.recipients.index'));

        $r = NonStaffRecipient::firstOrFail();
        $this->assertStringNotContainsString('0099887766', DB::table('non_staff_recipients')->value('bank_account_no'));
        $this->assertSame('0099887766', $r->bank_account_no);

        $this->actingAs($this->kelvin)->get(route('non-staff.recipients.index'))->assertOk()->assertSee('Mr Owusu')->assertSee('7766')->assertDontSee('0099887766');
        $this->actingAs($this->kelvin)->get(route('non-staff.recipients.edit', $r))->assertOk()->assertSee('0099887766');

        $bad = ['name' => 'X', 'role_description' => 'Y', 'bank_name' => 'Z', 'bank_account_no' => '1'];
        $this->actingAs($this->kelvin)->post(route('non-staff.recipients.store'), $bad + ['monthly_allowance' => '0'])->assertSessionHasErrors('monthly_allowance');
        $this->actingAs($this->kelvin)->post(route('non-staff.recipients.store'), $bad + ['monthly_allowance' => '1.005'])->assertSessionHasErrors('monthly_allowance');
    }

    public function test_the_pages_walk_through_the_workflow_and_the_voucher_list_downloads(): void
    {
        $this->person('Mr Owusu', '450.50');
        $this->person('=Evil', '100.00');

        $this->actingAs($this->kelvin)->post(route('non-staff.runs.store'), ['period' => '2027-01'])->assertRedirect();
        $run = NonStaffRun::firstOrFail();
        $this->actingAs($this->kelvin)->get(route('non-staff.runs.index'))->assertOk()->assertSee('January 2027');
        $this->actingAs($this->kelvin)->get(route('non-staff.runs.show', $run))->assertOk()->assertSee('Mr Owusu')->assertSee('GH₵ 550.50');

        // Drafts have no voucher list.
        $this->actingAs($this->kelvin)->get(route('non-staff.runs.vouchers.excel', $run))->assertRedirect(route('non-staff.runs.show', $run))->assertSessionHas('error');

        $this->actingAs($this->kelvin)->post(route('non-staff.runs.finalise', $run))->assertSessionHas('success');

        $excel = $this->actingAs($this->kelvin)->get(route('non-staff.runs.vouchers.excel', $run));
        $excel->assertOk();
        $this->assertStringContainsString('no-store', $excel->headers->get('Cache-Control'));
        $file = tempnam(sys_get_temp_dir(), 'ns') . '.xlsx';
        file_put_contents($file, $excel->streamedContent());
        $rows = IOFactory::load($file)->getActiveSheet()->toArray(null, false, false, false);
        unlink($file);

        $this->assertSame(['Name', 'Role / description', 'Bank', 'Account number', 'Allowance (GHS)'], $rows[0]);
        $owusu = collect($rows)->firstWhere(0, 'Mr Owusu');
        $this->assertSame('0099887766', $owusu[3]);   // decrypted, kept as text
        $this->assertEquals(450.50, $owusu[4]);
        $this->assertContains('=Evil', array_column($rows, 0));
        $this->assertSame('TOTAL', $rows[3][0]);
        $this->assertEquals(550.50, $rows[3][4]);

        $pdf = $this->actingAs($this->kelvin)->get(route('non-staff.runs.vouchers.pdf', $run));
        $pdf->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        $html = view('non-staff.pdf.vouchers', ['run' => $run, 'lines' => $run->paidLines()->get(), 'headings' => config('weekly_report.church_headings')])->render();
        $this->assertStringContainsString('NON-STAFF ALLOWANCE VOUCHERS', $html);
        $this->assertStringContainsString('0099887766', $html);
        $this->assertStringContainsString('550.50', $html);

        // Kelvin cannot reopen; a Super Admin can, with a note.
        $this->actingAs($this->kelvin)->post(route('non-staff.runs.reopen', $run), ['note' => 'x'])->assertForbidden();
        $this->actingAs($this->admin)->post(route('non-staff.runs.reopen', $run), ['note' => ''])->assertSessionHasErrors('note');
        $this->actingAs($this->admin)->post(route('non-staff.runs.reopen', $run), ['note' => 'Fix'])->assertSessionHas('success');
        $this->assertSame('draft', $run->fresh()->status);
    }
}
