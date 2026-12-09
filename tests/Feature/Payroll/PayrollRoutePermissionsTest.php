<?php

namespace Tests\Feature\Payroll;

use App\Models\NonStaffRecipient;
use App\Models\NonStaffRun;
use App\Models\NonStaffRunLine;
use App\Models\PayrollRateSet;
use App\Models\PayrollRun;
use App\Models\PayrollRunLine;
use App\Models\PayrollStaff;
use App\Models\PayrollTaxBandSet;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Salaries are confidential: every payroll and non-staff route, export and PDF is closed to everyone except
 * Super Admin and users given the permission by name (payroll:grant). Reopening is Super Admin only.
 */
class PayrollRoutePermissionsTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 'Super Admin';
    private const KELVIN = 'Office Staff + both permissions given directly (Kelvin)';
    private const PAYROLL_ONLY = 'Office Staff + manage payroll only';
    private const NONSTAFF_ONLY = 'Office Staff + manage non-staff emoluments only';

    /** name => [HTTP method, route params, actors who must be ALLOWED]. Everyone else gets 403. */
    private const ROUTES = [
        // Staff payroll: 'manage payroll'
        'payroll.staff.index'         => ['GET',   [],                  [self::ADMIN, self::KELVIN, self::PAYROLL_ONLY]],
        'payroll.staff.create'        => ['GET',   [],                  [self::ADMIN, self::KELVIN, self::PAYROLL_ONLY]],
        'payroll.staff.store'         => ['POST',  [],                  [self::ADMIN, self::KELVIN, self::PAYROLL_ONLY]],
        'payroll.staff.edit'          => ['GET',   ['staff'],           [self::ADMIN, self::KELVIN, self::PAYROLL_ONLY]],
        'payroll.staff.update'        => ['PUT',   ['staff'],           [self::ADMIN, self::KELVIN, self::PAYROLL_ONLY]],
        'payroll.staff.toggle-active' => ['PATCH', ['staff'],           [self::ADMIN, self::KELVIN, self::PAYROLL_ONLY]],
        'payroll.runs.index'          => ['GET',   [],                  [self::ADMIN, self::KELVIN, self::PAYROLL_ONLY]],
        'payroll.runs.store'          => ['POST',  [],                  [self::ADMIN, self::KELVIN, self::PAYROLL_ONLY]],
        'payroll.runs.show'           => ['GET',   ['run'],             [self::ADMIN, self::KELVIN, self::PAYROLL_ONLY]],
        'payroll.runs.regenerate'     => ['POST',  ['run'],             [self::ADMIN, self::KELVIN, self::PAYROLL_ONLY]],
        'payroll.runs.lines.exclude'  => ['POST',  ['run', 'line'],     [self::ADMIN, self::KELVIN, self::PAYROLL_ONLY]],
        'payroll.runs.lines.include'  => ['POST',  ['run', 'line'],     [self::ADMIN, self::KELVIN, self::PAYROLL_ONLY]],
        'payroll.runs.finalise'       => ['POST',  ['run'],             [self::ADMIN, self::KELVIN, self::PAYROLL_ONLY]],
        'payroll.runs.payslips'       => ['GET',   ['run'],             [self::ADMIN, self::KELVIN, self::PAYROLL_ONLY]],
        'payroll.runs.payslip'        => ['GET',   ['run', 'line'],     [self::ADMIN, self::KELVIN, self::PAYROLL_ONLY]],
        'payroll.runs.bank'           => ['GET',   ['run'],             [self::ADMIN, self::KELVIN, self::PAYROLL_ONLY]],
        'payroll.runs.paye'           => ['GET',   ['run'],             [self::ADMIN, self::KELVIN, self::PAYROLL_ONLY]],
        'payroll.runs.ssnit'          => ['GET',   ['run'],             [self::ADMIN, self::KELVIN, self::PAYROLL_ONLY]],
        'payroll.settings'            => ['GET',   [],                  [self::ADMIN, self::KELVIN, self::PAYROLL_ONLY]],
        'payroll.settings.start-month' => ['PUT',  [],                  [self::ADMIN, self::KELVIN, self::PAYROLL_ONLY]],
        'payroll.settings.rates.store' => ['POST', [],                  [self::ADMIN, self::KELVIN, self::PAYROLL_ONLY]],
        'payroll.settings.rates.destroy' => ['DELETE', ['rateSet'],     [self::ADMIN, self::KELVIN, self::PAYROLL_ONLY]],
        'payroll.settings.bands.store' => ['POST', [],                  [self::ADMIN, self::KELVIN, self::PAYROLL_ONLY]],
        'payroll.settings.bands.destroy' => ['DELETE', ['bandSet'],     [self::ADMIN, self::KELVIN, self::PAYROLL_ONLY]],
        // Reopen a finalised staff run: Super Admin only
        'payroll.runs.reopen'         => ['POST',  ['run'],             [self::ADMIN]],

        // Non-staff emoluments: 'manage non-staff emoluments'
        'non-staff.recipients.index'         => ['GET',   [],              [self::ADMIN, self::KELVIN, self::NONSTAFF_ONLY]],
        'non-staff.recipients.create'        => ['GET',   [],              [self::ADMIN, self::KELVIN, self::NONSTAFF_ONLY]],
        'non-staff.recipients.store'         => ['POST',  [],              [self::ADMIN, self::KELVIN, self::NONSTAFF_ONLY]],
        'non-staff.recipients.edit'          => ['GET',   ['recipient'],   [self::ADMIN, self::KELVIN, self::NONSTAFF_ONLY]],
        'non-staff.recipients.update'        => ['PUT',   ['recipient'],   [self::ADMIN, self::KELVIN, self::NONSTAFF_ONLY]],
        'non-staff.recipients.toggle-active' => ['PATCH', ['recipient'],   [self::ADMIN, self::KELVIN, self::NONSTAFF_ONLY]],
        'non-staff.runs.index'               => ['GET',   [],              [self::ADMIN, self::KELVIN, self::NONSTAFF_ONLY]],
        'non-staff.runs.store'               => ['POST',  [],              [self::ADMIN, self::KELVIN, self::NONSTAFF_ONLY]],
        'non-staff.runs.show'                => ['GET',   ['nsrun'],       [self::ADMIN, self::KELVIN, self::NONSTAFF_ONLY]],
        'non-staff.runs.regenerate'          => ['POST',  ['nsrun'],       [self::ADMIN, self::KELVIN, self::NONSTAFF_ONLY]],
        'non-staff.runs.lines.exclude'       => ['POST',  ['nsrun', 'nsline'], [self::ADMIN, self::KELVIN, self::NONSTAFF_ONLY]],
        'non-staff.runs.lines.include'       => ['POST',  ['nsrun', 'nsline'], [self::ADMIN, self::KELVIN, self::NONSTAFF_ONLY]],
        'non-staff.runs.finalise'            => ['POST',  ['nsrun'],       [self::ADMIN, self::KELVIN, self::NONSTAFF_ONLY]],
        'non-staff.runs.vouchers.excel'      => ['GET',   ['nsrun'],       [self::ADMIN, self::KELVIN, self::NONSTAFF_ONLY]],
        'non-staff.runs.vouchers.pdf'        => ['GET',   ['nsrun'],       [self::ADMIN, self::KELVIN, self::NONSTAFF_ONLY]],
        'non-staff.runs.reopen'              => ['POST',  ['nsrun'],       [self::ADMIN]],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);   // the real roles: Pastor, Finance Officer, Office Staff, ...
    }

    /** @return array<string, array{string}> actor label => [label] */
    public static function actors(): array
    {
        $labels = [
            self::ADMIN, self::KELVIN, self::PAYROLL_ONLY, self::NONSTAFF_ONLY,
            'Pastor', 'HOD', 'Cell Leader', 'Data Entry', 'Usher', 'Member', 'Finance Officer', 'Office Staff', 'Pledge Officer', 'Devotion Translator',
        ];

        return array_combine($labels, array_map(fn ($l) => [$l], $labels));
    }

    private function actor(string $label): User
    {
        $user = User::factory()->create();

        return match ($label) {
            self::ADMIN => $user->assignRole('Super Admin'),
            self::KELVIN => tap($user->assignRole('Office Staff'))->givePermissionTo(['manage payroll', 'manage non-staff emoluments']),
            self::PAYROLL_ONLY => tap($user->assignRole('Office Staff'))->givePermissionTo('manage payroll'),
            self::NONSTAFF_ONLY => tap($user->assignRole('Office Staff'))->givePermissionTo('manage non-staff emoluments'),
            default => $user->assignRole($label),
        };
    }

    public function test_route_table_matches_the_registered_payroll_routes(): void
    {
        $registered = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => preg_match('#^(payroll|non-staff)(/|$)#', $route->uri()))
            ->map(fn ($route) => $route->getName())->sort()->values()->all();

        $this->assertSame(collect(array_keys(self::ROUTES))->sort()->values()->all(), $registered);

        foreach (self::ROUTES as $name => [$method]) {
            $this->assertContains($method, Route::getRoutes()->getByName($name)->methods(), "{$name} should accept {$method}");
        }
    }

    public function test_every_route_is_permission_guarded_and_never_cached(): void
    {
        foreach (self::ROUTES as $name => [, , $allowed]) {
            $middleware = Route::getRoutes()->getByName($name)->gatherMiddleware();

            $this->assertContains('auth', $middleware, "{$name} needs a login");
            $this->assertContains('no-store', $middleware, "{$name} must not be cached");
            $this->assertNotEmpty(array_filter($middleware, fn ($m) => is_string($m) && (str_starts_with($m, 'permission:manage payroll') || str_starts_with($m, 'permission:manage non-staff emoluments'))), "{$name} needs a payroll permission");
            if ($allowed === [self::ADMIN]) {
                $this->assertContains('role:Super Admin', $middleware, "{$name} is Super Admin only");
            }
        }
    }

    public function test_guest_is_redirected_to_login_on_every_route(): void
    {
        $failures = [];
        foreach (self::ROUTES as $name => [$method, $params]) {
            $response = $this->call($method, $this->urlFor($name, $params));
            if (! $response->isRedirect(route('login'))) {
                $failures[] = "{$method} {$name}: expected redirect to login, got {$response->status()}";
            }
        }

        $this->assertSame([], $failures, implode("\n", $failures));
    }

    #[DataProvider('actors')]
    public function test_access_matches_the_matrix(string $label): void
    {
        $user = $this->actor($label);
        $failures = [];

        foreach (self::ROUTES as $name => [$method, $params, $allowed]) {
            $response = $this->actingAs($user)->call($method, $this->urlFor($name, $params));
            $status = $response->getStatusCode();

            if (in_array($label, $allowed, true)) {
                if ($status === 403 || $status >= 500) {
                    $error = $response->exception ? ' — ' . $response->exception->getMessage() : '';
                    $failures[] = "{$method} {$name}: expected ALLOWED, got {$status}{$error}";
                }
            } elseif ($status !== 403) {
                $failures[] = "{$method} {$name}: expected 403, got {$status}";
            }
        }

        $this->assertSame([], $failures, "[{$label}]\n" . implode("\n", $failures));
    }

    public function test_the_sidebar_link_shows_only_to_those_who_may_open_payroll(): void
    {
        $this->actingAs($this->actor(self::KELVIN))->get(route('dashboard'))->assertOk()->assertSee(route('payroll.runs.index'), false);
        $this->actingAs($this->actor(self::NONSTAFF_ONLY))->get(route('dashboard'))->assertOk()->assertSee(route('non-staff.runs.index'), false)->assertDontSee(route('payroll.runs.index'), false);
        $this->actingAs($this->actor('Office Staff'))->get(route('dashboard'))->assertOk()
            ->assertDontSee(route('payroll.runs.index'), false)->assertDontSee(route('non-staff.runs.index'), false);
        $this->actingAs($this->actor('Finance Officer'))->get(route('dashboard'))->assertOk()->assertDontSee(route('payroll.runs.index'), false);
    }

    public function test_the_tab_bar_shows_each_tab_only_to_its_permission(): void
    {
        $page = $this->actingAs($this->actor(self::PAYROLL_ONLY))->get(route('payroll.runs.index'))->assertOk();
        $page->assertSee(route('payroll.staff.index'), false)->assertDontSee(route('non-staff.runs.index'), false);

        $page = $this->actingAs($this->actor(self::KELVIN))->get(route('payroll.runs.index'))->assertOk();
        $page->assertSee(route('payroll.staff.index'), false)->assertSee(route('non-staff.runs.index'), false)->assertSee(route('non-staff.recipients.index'), false);
    }

    private function urlFor(string $name, array $params): string
    {
        // Fresh fixtures for every request (a delete or finalise in one must not affect the next); period and
        // effective-from dates are unique, so clear the last request's first.
        PayrollRun::query()->delete();
        NonStaffRun::query()->delete();
        PayrollRateSet::query()->delete();
        PayrollTaxBandSet::query()->delete();

        $values = [];
        $run = null;
        $nsRun = null;

        foreach ($params as $param) {
            $values[$param === 'nsrun' ? 'run' : ($param === 'nsline' ? 'line' : $param)] = match ($param) {
                'staff' => PayrollStaff::create([
                    'full_name' => 'Test Person', 'job_title' => 'Clerk', 'category' => 'Pastors', 'basic_salary' => 1000,
                    'bank_name' => 'GCB', 'bank_account_no' => '123456789', 'start_date' => '2026-01-01',
                ]),
                'run' => $run = PayrollRun::create(['period' => '2027-01', 'status' => 'finalised']),
                'line' => PayrollRunLine::create([
                    'run_id' => ($run ??= PayrollRun::create(['period' => '2027-01', 'status' => 'finalised']))->id,
                    'payroll_staff_id' => PayrollStaff::create([
                        'full_name' => 'Line Person', 'job_title' => 'Clerk', 'category' => 'Pastors', 'basic_salary' => 1000,
                        'bank_name' => 'GCB', 'bank_account_no' => '987654321', 'start_date' => '2026-01-01',
                    ])->id,
                    'full_name' => 'Line Person', 'job_title' => 'Clerk', 'category' => 'Pastors', 'bank_name' => 'GCB', 'bank_account_no' => '987654321', 'basic' => 1000,
                ]),
                'recipient' => NonStaffRecipient::create(['name' => 'R', 'role_description' => 'x', 'bank_name' => 'GCB', 'bank_account_no' => '111', 'monthly_allowance' => 100]),
                'nsrun' => $nsRun = NonStaffRun::create(['period' => '2027-01', 'status' => 'finalised']),
                'nsline' => NonStaffRunLine::create([
                    'run_id' => ($nsRun ??= NonStaffRun::create(['period' => '2027-01', 'status' => 'finalised']))->id,
                    'recipient_id' => NonStaffRecipient::create(['name' => 'L', 'role_description' => 'x', 'bank_name' => 'GCB', 'bank_account_no' => '222', 'monthly_allowance' => 100])->id,
                    'name' => 'L', 'role_description' => 'x', 'bank_name' => 'GCB', 'bank_account_no' => '222', 'amount' => 100,
                ]),
                'rateSet' => PayrollRateSet::create(['effective_from' => '2027-01-01', 'ssnit_employee_pct' => 5.5, 'ssnit_employer_pct' => 13, 'tier1_pct' => 13.5, 'tier2_pct' => 5]),
                'bandSet' => PayrollTaxBandSet::create(['effective_from' => '2027-01-01']),
            };
        }

        return route($name, $values);
    }
}
