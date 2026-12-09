<?php

namespace Tests\Feature\Payroll;

use App\Models\PayrollRun;
use App\Models\PayrollStaff;
use App\Models\User;
use App\Services\Payroll\PayrollRunService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/** Payslips (PDF) and the bank, PAYE and SSNIT schedules (Excel) of a finalised run. Placeholder rates only. */
class PayrollOutputsTest extends TestCase
{
    use PayrollConfigTrait;
    use RefreshDatabase;

    private User $user;

    private PayrollRun $run;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->user->givePermissionTo('manage payroll');

        $this->seedRates();
        $this->person('Ama Mensah', '3000.00', ['bank_account_no' => '0012345678901', 'ssnit_no' => 'C123456789012', 'tin' => 'P0012345678']);
        $this->person('=SUM(A1) Evil', '1500.50', ['bank_account_no' => '0099', 'ssnit_no' => '', 'tin' => null]);
        $this->person('Left Out', '1000.00');

        $service = app(PayrollRunService::class);
        $run = $service->create('2027-01', $this->user);
        $service->exclude($run, $run->lines->firstWhere('full_name', 'Left Out'), 'Away', $this->user);
        $this->run = $service->finalise($run->fresh(), $this->user);
    }

    private function person(string $name, string $basic, array $o = []): PayrollStaff
    {
        return PayrollStaff::create($o + [
            'full_name' => $name, 'job_title' => 'Secretary', 'category' => 'Office and admin staff', 'basic_salary' => $basic,
            'bank_name' => 'GCB Bank', 'bank_account_no' => '5551112222', 'start_date' => '2026-06-01',
        ]);
    }

    /** @return list<list<mixed>> the sheet's rows as downloaded */
    private function sheet(string $routeName): array
    {
        $response = $this->actingAs($this->user)->get(route($routeName, $this->run));
        $response->assertOk();
        $file = tempnam(sys_get_temp_dir(), 'pay') . '.xlsx';
        file_put_contents($file, $response->streamedContent());
        $rows = IOFactory::load($file)->getActiveSheet()->toArray(null, false, false, false);
        unlink($file);

        return $rows;
    }

    public function test_the_bank_schedule_has_decrypted_account_numbers_and_an_exact_total(): void
    {
        $rows = $this->sheet('payroll.runs.bank');

        $this->assertSame(['Name', 'Bank', 'Account number', 'Net pay (GHS)'], $rows[0]);
        $this->assertCount(4, $rows);                                   // header + 2 paid + total ("Left Out" is excluded)
        $ama = collect($rows)->firstWhere(0, 'Ama Mensah');
        $this->assertSame(['Ama Mensah', 'GCB Bank', '0012345678901'], array_slice($ama, 0, 3));   // account kept as text
        $this->assertEquals(2465.27, $ama[3]);
        $this->assertSame('TOTAL', $rows[3][0]);
        $this->assertEquals((float) $this->run->total_net, $rows[3][3]);
    }

    public function test_a_name_that_looks_like_a_formula_stays_text(): void
    {
        $this->assertContains('=SUM(A1) Evil', array_column($this->sheet('payroll.runs.bank'), 0));
    }

    public function test_the_paye_schedule(): void
    {
        $rows = $this->sheet('payroll.runs.paye');

        $this->assertSame(['Name', 'TIN', 'Basic salary (GHS)', 'SSNIT employee (GHS)', 'Taxable income (GHS)', 'PAYE (GHS)'], $rows[0]);
        $ama = collect($rows)->firstWhere(0, 'Ama Mensah');
        $this->assertSame('P0012345678', $ama[1]);
        $this->assertEquals([3000.00, 165.00, 2835.00, 369.73], array_slice($ama, 2));
        $this->assertEquals((float) $this->run->total_paye, $rows[3][5]);
    }

    public function test_the_ssnit_schedule_headings_carry_the_rates_the_run_used(): void
    {
        $rows = $this->sheet('payroll.runs.ssnit');

        $this->assertSame(['Name', 'SSNIT number', 'Basic salary (GHS)', 'Employee 5.5% (GHS)', 'Employer 13% (GHS)', 'Tier 1 13.5% (GHS)', 'Tier 2 5% (GHS)'], $rows[0]);
        $ama = collect($rows)->firstWhere(0, 'Ama Mensah');
        $this->assertSame('C123456789012', $ama[1]);
        $this->assertEquals([3000.00, 165.00, 390.00, 405.00, 150.00], array_slice($ama, 2));
        $this->assertEquals((float) $this->run->total_ssnit_employer, $rows[3][4]);
    }

    public function test_the_payslip_pdf_is_a_real_pdf_for_one_or_all(): void
    {
        $all = $this->actingAs($this->user)->get(route('payroll.runs.payslips', $this->run));
        $all->assertOk();
        $this->assertSame('application/pdf', $all->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $all->getContent());

        $line = $this->run->paidLines()->first();
        $one = $this->actingAs($this->user)->get(route('payroll.runs.payslip', [$this->run, $line]));
        $one->assertOk();
        $this->assertStringStartsWith('%PDF', $one->getContent());
    }

    public function test_the_payslip_shows_the_month_church_name_and_the_figures(): void
    {
        $html = view('payroll.pdf.payslips', [
            'run' => $this->run, 'lines' => $this->run->paidLines()->get(), 'headings' => config('weekly_report.church_headings'),
        ])->render();

        $this->assertStringContainsString('RHEMA ASSEMBLY, ATONSU CENTRAL', $html);
        $this->assertStringContainsString('PAYSLIP', $html);
        $this->assertStringContainsString('January 2027', $html);
        $this->assertStringContainsString('Ama Mensah', $html);
        foreach (['3,000.00', '165.00', '369.73', '2,465.27'] as $figure) {
            $this->assertStringContainsString($figure, $html);
        }
        $this->assertStringContainsString('account ending 8901', $html);            // decrypted, then masked
        $this->assertStringNotContainsString('0012345678901', $html);              // the full number is not printed
        $this->assertStringNotContainsString('Left Out', $html);                   // an excluded person has no payslip
        $this->assertStringNotContainsString('390.00', $html);                     // the employer share is not the worker's concern
    }

    public function test_a_draft_run_has_no_downloads(): void
    {
        $draft = app(PayrollRunService::class)->create('2027-02', $this->user);

        foreach (['payroll.runs.payslips', 'payroll.runs.bank', 'payroll.runs.paye', 'payroll.runs.ssnit'] as $name) {
            $this->actingAs($this->user)->get(route($name, $draft))->assertRedirect(route('payroll.runs.show', $draft))->assertSessionHas('error');
        }
    }

    public function test_an_excluded_line_has_no_payslip_and_one_from_another_run_is_refused(): void
    {
        $excluded = $this->run->lines()->whereNotNull('excluded_at')->first();
        $this->actingAs($this->user)->get(route('payroll.runs.payslip', [$this->run, $excluded]))->assertNotFound();

        $other = app(PayrollRunService::class)->create('2027-02', $this->user);
        $foreign = $other->lines()->first();
        $this->actingAs($this->user)->get(route('payroll.runs.payslip', [$this->run, $foreign]))->assertNotFound();
    }

    public function test_downloads_are_never_cached(): void
    {
        $response = $this->actingAs($this->user)->get(route('payroll.runs.bank', $this->run));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }
}
