<?php

namespace Tests\Feature\Payroll;

use App\Models\PayrollRateSet;
use App\Models\PayrollRun;
use App\Models\PayrollSetting;
use App\Models\PayrollStaff;
use App\Models\User;
use App\Services\Payroll\PayrollRunException;
use App\Services\Payroll\PayrollRunService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** A month's payroll: draft, exclusions, finalise, lock, reopen, audit trail. Placeholder rates only. */
class PayrollRunWorkflowTest extends TestCase
{
    use PayrollConfigTrait;
    use RefreshDatabase;

    private User $kelvin;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        // Kelvin holds the permissions directly (payroll:grant); the admin through the Super Admin role.
        $this->kelvin = User::factory()->create(['name' => 'Kelvin']);
        $this->kelvin->givePermissionTo(['manage payroll', 'manage non-staff emoluments']);

        Role::findOrCreate('Super Admin', 'web')->givePermissionTo(['manage payroll', 'manage non-staff emoluments']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->admin = User::factory()->create(['name' => 'Admin'])->assignRole('Super Admin');
    }

    private function person(string $name = 'Ama Mensah', string $basic = '3000.00', array $o = []): PayrollStaff
    {
        return PayrollStaff::create($o + [
            'full_name' => $name, 'job_title' => 'Secretary', 'category' => 'Office and admin staff', 'basic_salary' => $basic,
            'bank_name' => 'GCB', 'bank_account_no' => '0012345678', 'ssnit_no' => 'C1', 'tin' => 'P1', 'start_date' => '2026-06-01',
        ]);
    }

    private function service(): PayrollRunService
    {
        return app(PayrollRunService::class);
    }

    private function draft(string $period = '2027-01'): PayrollRun
    {
        return $this->service()->create($period, $this->kelvin);
    }

    public function test_a_draft_takes_everyone_payable_and_calculates_their_pay(): void
    {
        $this->seedRates();
        $this->person('Ama Mensah', '3000.00');
        $this->person('Inactive One', '1000.00', ['is_active' => false]);

        $run = $this->draft();

        $this->assertSame('draft', $run->status);
        $this->assertSame($this->kelvin->id, $run->created_by);
        $this->assertSame(['Ama Mensah'], $run->lines->pluck('full_name')->all());
        $line = $run->lines->first();
        $this->assertSame(['165.00', '390.00', '405.00', '150.00', '2835.00', '369.73', '2465.27'],
            [$line->ssnit_employee, $line->ssnit_employer, $line->tier1, $line->tier2, $line->taxable, $line->paye, $line->net]);
        $this->assertSame(['3000.00', '165.00', '390.00', '369.73', '2465.27'],
            [$run->total_basic, $run->total_ssnit_employee, $run->total_ssnit_employer, $run->total_paye, $run->total_net]);
        $this->assertSame(['created'], $run->events->pluck('action')->all());
    }

    public function test_totals_add_up_across_people(): void
    {
        $this->seedRates();
        $this->person('A', '3000.00');
        $this->person('B', '1500.50');

        $run = $this->draft();

        $this->assertSame('4500.50', $run->total_basic);
        $this->assertSame(
            number_format($run->lines->sum(fn ($l) => (float) $l->net), 2, '.', ''),
            $run->total_net
        );
    }

    public function test_no_run_before_the_start_month_and_none_twice(): void
    {
        $this->seedRates();

        try {
            $this->draft('2026-12');
            $this->fail('A run before the start month must be refused.');
        } catch (PayrollRunException $e) {
            $this->assertStringContainsString('January 2027', $e->getMessage());
        }

        $this->draft('2027-01');
        $this->expectException(PayrollRunException::class);
        $this->draft('2027-01');
    }

    public function test_the_start_month_setting_is_respected(): void
    {
        PayrollSetting::setStartMonth('2027-04');

        $this->expectException(PayrollRunException::class);
        $this->draft('2027-03');
    }

    public function test_finalising_is_blocked_when_no_bands_or_rates_are_in_force(): void
    {
        $this->seedRates('2027-03-01');   // nothing in force for January
        $this->person();
        $run = $this->draft('2027-01');

        $this->assertSame('0.00', $run->lines->first()->net);   // nothing could be calculated
        $this->assertNotEmpty($this->service()->blockers($run));

        try {
            $this->service()->finalise($run, $this->kelvin);
            $this->fail('Finalising without rates must be refused.');
        } catch (PayrollRunException $e) {
            $this->assertStringContainsString('No PAYE bands', $e->getMessage());
        }
        $this->assertSame('draft', $run->fresh()->status);
    }

    public function test_finalising_with_nobody_to_pay_is_blocked(): void
    {
        $this->seedRates();
        $run = $this->draft();

        $this->expectException(PayrollRunException::class);
        $this->service()->finalise($run, $this->kelvin);
    }

    public function test_finalise_records_who_when_and_the_rates_used(): void
    {
        $this->seedRates();
        $this->person();
        $run = $this->draft();

        $done = $this->service()->finalise($run, $this->admin);

        $this->assertSame('finalised', $done->status);
        $this->assertSame($this->kelvin->id, $done->created_by);
        $this->assertSame($this->admin->id, $done->finalised_by);
        $this->assertNotNull($done->finalised_at);
        $this->assertSame('5.5000', $done->rates_snapshot['ssnit_employee_pct']);
        $this->assertCount(5, $done->rates_snapshot['bands']);
        $this->assertSame(['created', 'finalised'], $done->events->pluck('action')->all());
        $this->assertSame($this->admin->id, $done->events->last()->user_id);
    }

    public function test_a_finalised_run_is_locked_and_later_changes_do_not_alter_it(): void
    {
        $this->seedRates();
        $ama = $this->person();
        $run = $this->service()->finalise($this->draft(), $this->kelvin);
        $line = $run->lines->first();

        // The staff record and the rates change afterwards...
        $ama->update(['basic_salary' => '9000.00', 'bank_account_no' => '999']);
        PayrollRateSet::query()->update(['ssnit_employee_pct' => '9']);

        // ...every edit of the run is refused...
        foreach ([
            fn () => $this->service()->regenerate($run, $this->kelvin),
            fn () => $this->service()->exclude($run, $line, 'x', $this->kelvin),
            fn () => $this->service()->include($run, $line, $this->kelvin),
            fn () => $this->service()->finalise($run, $this->kelvin),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('A finalised run must refuse edits.');
            } catch (PayrollRunException $e) {
                $this->assertStringContainsString('locked', $e->getMessage());
            }
        }

        // ...and the run still shows what was paid.
        $fresh = $run->fresh()->lines->first();
        $this->assertSame('3000.00', $fresh->basic);
        $this->assertSame('0012345678', $fresh->bank_account_no);
        $this->assertSame('165.00', $fresh->ssnit_employee);
        $this->assertSame('2465.27', $fresh->net);
    }

    public function test_a_draft_that_no_longer_matches_the_staff_list_cannot_be_finalised_until_refreshed(): void
    {
        $this->seedRates();
        $ama = $this->person();
        $run = $this->draft();

        $ama->update(['basic_salary' => '3500.00']);
        $this->person('New Starter', '2000.00');

        $blockers = implode(' ', $this->service()->blockers($run));
        $this->assertStringContainsString("Ama Mensah's details changed", $blockers);
        $this->assertStringContainsString('New Starter is not on this run', $blockers);
        try {
            $this->service()->finalise($run, $this->kelvin);
            $this->fail('A stale draft must not finalise.');
        } catch (PayrollRunException $e) {
            $this->assertStringContainsString('Refresh from staff list', $e->getMessage());
        }

        $run = $this->service()->regenerate($run, $this->kelvin);

        $this->assertSame([], $this->service()->blockers($run));
        $this->assertSame(['New Starter' => '2000.00', 'Ama Mensah' => '3500.00'], $run->lines->pluck('basic', 'full_name')->sortBy(fn ($v) => $v)->all());
        $this->assertSame('5500.00', $run->total_basic);
    }

    public function test_someone_who_left_drops_out_on_refresh(): void
    {
        $this->seedRates();
        $ama = $this->person();
        $this->person('Kofi', '1000.00');
        $run = $this->draft();

        $ama->update(['is_active' => false]);
        $run = $this->service()->regenerate($run, $this->kelvin);

        $this->assertSame(['Kofi'], $run->lines->pluck('full_name')->all());
    }

    public function test_excluding_needs_a_note_leaves_them_out_of_the_totals_and_is_recorded(): void
    {
        $this->seedRates();
        $ama = $this->person('Ama Mensah', '3000.00');
        $this->person('Kofi', '1000.00');
        $run = $this->draft();
        $line = $run->lines->firstWhere('payroll_staff_id', $ama->id);

        try {
            $this->service()->exclude($run, $line, '   ', $this->kelvin);
            $this->fail('A note is required.');
        } catch (PayrollRunException $e) {
            $this->assertStringContainsString('note is required', $e->getMessage());
        }

        $run = $this->service()->exclude($run, $line, 'On unpaid leave', $this->kelvin);

        $this->assertSame('1000.00', $run->total_basic);
        $this->assertSame($run->lines()->where('full_name', 'Kofi')->first()->net, $run->total_net);
        $event = $run->events->firstWhere('action', 'excluded');
        $this->assertSame($ama->id, $event->payroll_staff_id);
        $this->assertSame('On unpaid leave', $event->note);
        $this->assertSame($this->kelvin->id, $event->user_id);
        $this->assertTrue($ama->fresh()->is_active);   // still on the staff list

        // Survives a refresh, and "include again" puts them back.
        $run = $this->service()->regenerate($run, $this->kelvin);
        $this->assertSame('1000.00', $run->total_basic);
        $line = $run->lines->firstWhere('payroll_staff_id', $ama->id);
        $this->assertNotNull($line->excluded_at);

        $run = $this->service()->include($run, $line, $this->kelvin);
        $this->assertSame('4000.00', $run->total_basic);
        $this->assertSame('included', $run->events->last()->action);
    }

    public function test_an_excluded_person_is_back_in_next_months_run(): void
    {
        $this->seedRates();
        $ama = $this->person();
        $jan = $this->draft('2027-01');
        $this->service()->exclude($jan, $jan->lines->first(), 'Away', $this->kelvin);

        $feb = $this->draft('2027-02');

        $this->assertSame([$ama->id], $feb->paidLines()->pluck('payroll_staff_id')->all());
    }

    public function test_an_excluded_person_does_not_block_finalising_and_stays_out_of_paid_lines(): void
    {
        $this->seedRates();
        $this->person('Ama', '3000.00');
        $this->person('Kofi', '1000.00');
        $run = $this->draft();
        $run = $this->service()->exclude($run, $run->lines->first(), 'Away', $this->kelvin);

        $done = $this->service()->finalise($run, $this->kelvin);

        $this->assertSame(1, $done->paidLines()->count());
        $this->assertSame($done->paidLines()->first()->basic, $done->total_basic);
    }

    public function test_reopening_needs_a_note_goes_back_to_draft_and_is_recorded(): void
    {
        $this->seedRates();
        $this->person();
        $run = $this->service()->finalise($this->draft(), $this->kelvin);

        try {
            $this->service()->reopen($run, '', $this->admin);
            $this->fail('A note is required.');
        } catch (PayrollRunException $e) {
            $this->assertStringContainsString('note is required', $e->getMessage());
        }

        $run = $this->service()->reopen($run, 'Wrong salary for Ama', $this->admin);

        $this->assertSame('draft', $run->status);
        $this->assertNull($run->finalised_by);
        $event = $run->events->last();
        $this->assertSame(['reopened', 'Wrong salary for Ama', $this->admin->id], [$event->action, $event->note, $event->user_id]);

        // It can be edited again, and finalised again.
        $this->assertSame('finalised', $this->service()->finalise($run, $this->kelvin)->status);
    }

    public function test_only_a_finalised_run_can_be_reopened(): void
    {
        $this->seedRates();
        $this->expectException(PayrollRunException::class);
        $this->service()->reopen($this->draft(), 'why', $this->admin);
    }

    public function test_the_pages_walk_through_the_whole_workflow(): void
    {
        $this->seedRates();
        $this->person();

        $this->actingAs($this->kelvin)->post(route('payroll.runs.store'), ['period' => '2027-01'])->assertRedirect();
        $run = PayrollRun::firstOrFail();

        $this->actingAs($this->kelvin)->get(route('payroll.runs.index'))->assertOk()->assertSee('January 2027');
        $this->actingAs($this->kelvin)->get(route('payroll.runs.show', $run))->assertOk()->assertSee('Ama Mensah')->assertSee('GH₵ 2,465.27');

        $line = $run->lines->first();
        $this->actingAs($this->kelvin)->post(route('payroll.runs.lines.exclude', [$run, $line]), ['note' => ''])->assertSessionHasErrors('note');
        $this->actingAs($this->kelvin)->post(route('payroll.runs.lines.exclude', [$run, $line]), ['note' => 'Away'])->assertSessionHas('success');
        $this->actingAs($this->kelvin)->post(route('payroll.runs.lines.include', [$run, $line]))->assertSessionHas('success');

        $this->actingAs($this->kelvin)->post(route('payroll.runs.finalise', $run))->assertSessionHas('success');
        $this->assertSame('finalised', $run->fresh()->status);

        // A finalised run: edits are refused with a message.
        $this->actingAs($this->kelvin)->post(route('payroll.runs.regenerate', $run))->assertSessionHas('error');

        // Kelvin cannot reopen; a Super Admin can, with a note.
        $this->actingAs($this->kelvin)->post(route('payroll.runs.reopen', $run), ['note' => 'x'])->assertForbidden();
        $this->actingAs($this->admin)->post(route('payroll.runs.reopen', $run), ['note' => ''])->assertSessionHasErrors('note');
        $this->actingAs($this->admin)->post(route('payroll.runs.reopen', $run), ['note' => 'Fix salary'])->assertSessionHas('success');
        $this->assertSame('draft', $run->fresh()->status);
    }

    public function test_the_run_page_shows_why_it_cannot_be_finalised(): void
    {
        $this->person();
        $run = $this->draft();   // no rates or bands entered at all

        $this->actingAs($this->kelvin)->get(route('payroll.runs.show', $run))
            ->assertOk()->assertSee('cannot be finalised yet')->assertSee('No SSNIT rates')->assertSee('No PAYE bands');
    }

    public function test_the_page_refuses_a_month_before_the_start_month(): void
    {
        $this->actingAs($this->kelvin)->post(route('payroll.runs.store'), ['period' => '2026-11'])->assertSessionHasErrors('period');
        $this->assertSame(0, PayrollRun::count());
    }

    public function test_nothing_is_posted_to_the_finance_ledger(): void
    {
        $ledger = ['transactions', 'journal_entries', 'journal_lines', 'payment_vouchers', 'accounts'];
        $before = collect($ledger)->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all();

        $this->seedRates();
        $this->person();
        $run = $this->service()->finalise($this->draft(), $this->kelvin);
        $this->service()->reopen($run, 'check', $this->admin);

        $after = collect($ledger)->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all();
        $this->assertSame($before, $after);
    }
}
