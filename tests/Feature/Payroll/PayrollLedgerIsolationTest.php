<?php

namespace Tests\Feature\Payroll;

use App\Models\NonStaffRecipient;
use App\Models\PayrollStaff;
use App\Models\User;
use App\Services\Payroll\NonStaffRunService;
use App\Services\Payroll\PayrollRunService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Payroll and non-staff emoluments keep their OWN records. A whole month of work on both (create, leave someone
 * out, finalise, download, reopen) must not add, change or remove a single row in any table outside them:
 * not the ledger, journal entries, vouchers or the Weekly Report's sources, not anything.
 */
class PayrollLedgerIsolationTest extends TestCase
{
    use PayrollConfigTrait;
    use RefreshDatabase;

    /** @return array<string, string> table => fingerprint of every row in it */
    private function snapshot(): array
    {
        $own = fn (string $t) => str_starts_with($t, 'payroll_') || str_starts_with($t, 'non_staff_') || in_array($t, ['sessions', 'cache', 'cache_locks', 'jobs'], true);

        // getTables() lists every database on the server: keep only this (test) database's tables.
        return collect(Schema::getTables())
            ->where('schema', DB::getDatabaseName())
            ->pluck('name')
            ->reject($own)
            ->mapWithKeys(fn ($t) => [$t => md5(json_encode(DB::table($t)->get()))])
            ->all();
    }

    public function test_a_full_month_of_payroll_and_emoluments_changes_nothing_outside_their_own_tables(): void
    {
        $user = User::factory()->create();
        $user->givePermissionTo(['manage payroll', 'manage non-staff emoluments']);
        $this->seedRates();
        PayrollStaff::create([
            'full_name' => 'Ama', 'job_title' => 'Clerk', 'category' => 'Pastors', 'basic_salary' => 3000,
            'bank_name' => 'GCB', 'bank_account_no' => '123', 'start_date' => '2026-01-01',
        ]);
        NonStaffRecipient::create(['name' => 'Mr O', 'role_description' => 'Security', 'bank_name' => 'GCB', 'bank_account_no' => '456', 'monthly_allowance' => 400]);

        $before = $this->snapshot();

        $payroll = app(PayrollRunService::class);
        $run = $payroll->create('2027-01', $user);
        $run = $payroll->finalise($run, $user);
        foreach (['payroll.runs.payslips', 'payroll.runs.bank', 'payroll.runs.paye', 'payroll.runs.ssnit'] as $name) {
            $this->actingAs($user)->get(route($name, $run))->assertOk();
        }
        $payroll->reopen($run, 'check', $user);

        $nonStaff = app(NonStaffRunService::class);
        $ns = $nonStaff->finalise($nonStaff->create('2027-01', $user), $user);
        foreach (['non-staff.runs.vouchers.excel', 'non-staff.runs.vouchers.pdf'] as $name) {
            $this->actingAs($user)->get(route($name, $ns))->assertOk();
        }
        $nonStaff->reopen($ns, 'check', $user);

        $this->assertSame($before, $this->snapshot());
    }
}
