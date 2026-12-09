<?php

namespace Tests\Feature\Payroll;

use App\Models\NonStaffRecipient;
use App\Models\PayrollSetting;
use App\Models\PayrollStaff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** The payroll tables: sensitive numbers are encrypted in the database, money is exact, the start month defaults. */
class PayrollSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_bank_ssnit_and_tin_are_stored_encrypted_and_read_back_plain(): void
    {
        $staff = PayrollStaff::create([
            'full_name' => 'Ama Mensah', 'job_title' => 'Secretary', 'category' => 'Office and admin staff',
            'basic_salary' => '3000.00', 'bank_name' => 'GCB', 'bank_account_no' => '0012345678901',
            'ssnit_no' => 'C123456789012', 'tin' => 'P0012345678', 'start_date' => '2027-01-01',
        ]);

        $raw = DB::table('payroll_staff')->where('id', $staff->id)->first();
        foreach (['bank_account_no' => '0012345678901', 'ssnit_no' => 'C123456789012', 'tin' => 'P0012345678'] as $column => $plain) {
            $this->assertStringNotContainsString($plain, $raw->{$column}, "{$column} must not be plain text in the database");
        }

        $fresh = PayrollStaff::find($staff->id);
        $this->assertSame('0012345678901', $fresh->bank_account_no);
        $this->assertSame('C123456789012', $fresh->ssnit_no);
        $this->assertSame('P0012345678', $fresh->tin);
        $this->assertSame('3000.00', $fresh->basic_salary);
    }

    public function test_non_staff_account_numbers_are_encrypted_too(): void
    {
        $r = NonStaffRecipient::create(['name' => 'Mr Owusu', 'role_description' => 'Security', 'bank_name' => 'GCB', 'bank_account_no' => '9988776655', 'monthly_allowance' => '450.50']);

        $this->assertStringNotContainsString('9988776655', DB::table('non_staff_recipients')->where('id', $r->id)->value('bank_account_no'));
        $this->assertSame('9988776655', $r->fresh()->bank_account_no);
        $this->assertSame('450.50', $r->fresh()->monthly_allowance);
    }

    public function test_start_month_defaults_to_january_2027_and_can_change(): void
    {
        $this->assertSame('2027-01', PayrollSetting::startMonth());

        PayrollSetting::setStartMonth('2027-03');
        PayrollSetting::setStartMonth('2027-04');

        $this->assertSame('2027-04', PayrollSetting::startMonth());
        $this->assertSame(1, PayrollSetting::count());
    }

    public function test_payroll_tables_reference_nothing_in_the_finance_ledger(): void
    {
        $ledger = ['transactions', 'journal_entries', 'journal_lines', 'accounts', 'payment_vouchers'];
        $tables = ['payroll_staff', 'payroll_rate_sets', 'payroll_tax_band_sets', 'payroll_tax_bands', 'payroll_settings', 'payroll_runs',
                   'payroll_run_lines', 'payroll_run_events', 'non_staff_recipients', 'non_staff_runs', 'non_staff_run_lines', 'non_staff_run_events'];

        foreach ($tables as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
            foreach (Schema::getForeignKeys($table) as $fk) {
                $this->assertNotContains($fk['foreign_table'], $ledger, "{$table} must not reference {$fk['foreign_table']}");
            }
        }
    }
}
