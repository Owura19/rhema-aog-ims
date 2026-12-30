<?php

namespace Tests\Feature\Funeral;

use App\Models\FuneralDuesPayment;
use App\Models\FuneralEvent;
use App\Models\FuneralLevyPayment;
use App\Models\FuneralMembership;
use App\Models\Member;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/** The read-only "Funeral Board" section of the member Giving Statement and its Print view. */
class FuneralGivingStatementTest extends TestCase
{
    use RefreshDatabase;

    private Member $member;

    private FuneralMembership $one;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->member = Member::create(['first_name' => 'Ama', 'last_name' => 'Test']);
        $this->one = FuneralMembership::create(['funeral_member_no' => 1, 'full_name' => 'Ama Funeral One', 'member_id' => $this->member->id]);
        $e1 = FuneralEvent::create(['deceased_name' => 'Late Alpha', 'levy_amount' => '10.00']);
        $e2 = FuneralEvent::create(['deceased_name' => 'Late Beta', 'levy_amount' => '10.00']);

        $this->due($this->one, '2026-01', '10.00', '2026-08-02');
        $this->due($this->one, '2026-02', '10.00', '2026-08-02');
        $this->due($this->one, '2026-03', '10.00', '2026-08-20');
        $this->due($this->one, '2026-05', '10.00', '2026-09-05');
        $this->due($this->one, '2026-06', '10.00', '2026-08-03', 'VOID');
        $this->due($this->one, '2019-01', '5.00', '2025-01-10');
        $this->levy($this->one, $e1, '2026-08-12');
        $this->levy($this->one, $e2, '2026-09-01');
    }

    private function due(FuneralMembership $m, string $period, string $amount, string $date, string $status = 'COMPLETED'): void
    {
        FuneralDuesPayment::create(['funeral_membership_id' => $m->id, 'period' => $period, 'amount' => $amount, 'payment_date' => $date, 'status' => $status]);
    }

    private function levy(FuneralMembership $m, FuneralEvent $e, string $date): void
    {
        FuneralLevyPayment::create(['funeral_membership_id' => $m->id, 'funeral_event_id' => $e->id, 'amount' => '10.00', 'payment_date' => $date]);
    }

    private function user(array $permissions): User
    {
        $user = User::factory()->create();
        foreach ($permissions as $p) {
            $user->givePermissionTo(Permission::findOrCreate($p, 'web'));
        }

        return $user;
    }

    private function statement(User $user, array $query = [], string $route = 'member-ledger.show')
    {
        return $this->actingAs($user)->get(route($route, ['member' => $this->member] + $query))->assertOk();
    }

    public function test_shown_with_view_funeral_with_the_label_and_hidden_without(): void
    {
        $query = ['from' => '2026-01-01', 'to' => '2026-12-31'];

        $this->statement($this->user(['view finance', 'view funeral']), $query)
            ->assertSee('Funeral Board: per imported records, to 5 Sep 2026. Not part of the giving totals.')
            ->assertSee('Ama Funeral One');

        $this->statement($this->user(['view finance']), $query)->assertDontSee('per imported records')->assertDontSee('Ama Funeral One')->assertViewHas('funeral', null);
        $this->actingAs($this->user(['view funeral']))->get(route('member-ledger.show', ['member' => $this->member] + $query))->assertForbidden();
    }

    public function test_the_numbers_match_the_fixture_rows(): void
    {
        $f = $this->statement($this->user(['view finance', 'view funeral']), ['from' => '2026-01-01', 'to' => '2026-12-31'])->viewData('funeral');
        $b = $f['blocks'][0];

        $this->assertCount(1, $f['blocks']);
        $this->assertSame(4, $b['dues_count']);                     // the voided one and the 2025 one are out
        $this->assertSame('40.00', $b['dues_total']);
        $this->assertSame('Jan 2026 to Mar 2026, May 2026', $b['periods']);
        $this->assertSame(2, $b['levy_count']);
        $this->assertSame('20.00', $b['levy_total']);
        $this->assertSame(['Late Alpha', 'Late Beta'], $b['events']);
        $this->assertCount(6, $b['rows']);
        $this->assertSame(['Dues', 'Dues', 'Levy', 'Dues', 'Levy', 'Dues'], array_column($b['rows'], 'type'));
        $this->assertSame('Jan 2026', $b['rows'][0]['what']);
    }

    public function test_from_and_to_apply_to_the_payment_date_and_include_both_ends(): void
    {
        $user = $this->user(['view finance', 'view funeral']);

        $b = $this->statement($user, ['from' => '2026-08-20', 'to' => '2026-09-01'])->viewData('funeral')['blocks'][0];
        $this->assertSame(1, $b['dues_count']);                     // 20 Aug in, 2 Aug and 5 Sep out
        $this->assertSame('Mar 2026', $b['periods']);
        $this->assertSame(1, $b['levy_count']);                     // 1 Sep included

        $b = $this->statement($user, ['from' => '2025-01-10', 'to' => '2025-01-10'])->viewData('funeral')['blocks'][0];
        $this->assertSame(1, $b['dues_count']);
        $this->assertSame('5.00', $b['dues_total']);

        $b = $this->statement($user, ['from' => '2030-01-01', 'to' => '2030-12-31'])->viewData('funeral')['blocks'][0];
        $this->assertSame(0, $b['dues_count']);
        $this->assertSame([], $b['rows']);
    }

    public function test_a_couple_shows_one_block_per_funeral_membership(): void
    {
        $spouse = FuneralMembership::create(['funeral_member_no' => 2, 'full_name' => 'Kofi Funeral Two', 'member_id' => $this->member->id]);
        $this->due($spouse, '2026-04', '10.00', '2026-08-10');

        $response = $this->statement($this->user(['view finance', 'view funeral']), ['from' => '2026-01-01', 'to' => '2026-12-31']);

        $blocks = $response->viewData('funeral')['blocks'];
        $this->assertSame(['Ama Funeral One', 'Kofi Funeral Two'], array_column($blocks, 'label'));
        $this->assertSame(1, $blocks[1]['dues_count']);
        $response->assertSee('Ama Funeral One')->assertSee('Kofi Funeral Two');
    }

    public function test_hidden_when_the_member_has_no_funeral_membership_and_for_other_members_memberships(): void
    {
        $other = Member::create(['first_name' => 'Kwame', 'last_name' => 'Other']);

        $this->actingAs($this->user(['view finance', 'view funeral']))->get(route('member-ledger.show', ['member' => $other]))
            ->assertOk()->assertViewHas('funeral', null)->assertDontSee('per imported records')->assertDontSee('Ama Funeral One');
    }

    public function test_the_print_view_carries_the_section_when_shown_and_not_otherwise(): void
    {
        $query = ['from' => '2026-01-01', 'to' => '2026-12-31'];

        $this->statement($this->user(['view finance', 'view funeral']), $query, 'member-ledger.print')
            ->assertSee('Not part of the giving totals.')->assertSee('Ama Funeral One')->assertSee('Jan 2026 to Mar 2026, May 2026');

        $this->statement($this->user(['view finance']), $query, 'member-ledger.print')
            ->assertDontSee('per imported records')->assertDontSee('Ama Funeral One');
    }

    public function test_it_is_not_in_the_api(): void
    {
        foreach (Route::getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'api/')) {
                $this->assertStringNotContainsString('FuneralGivingSummary', $route->getActionName());
            }
        }
        foreach (glob(app_path('Http/Resources/**/*.php')) ?: [] as $file) {
            $this->assertStringNotContainsString('FuneralGivingSummary', file_get_contents($file));
        }
        $this->assertTrue(true);
    }
}
