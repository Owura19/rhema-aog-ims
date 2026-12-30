<?php

namespace Tests\Feature\Funeral;

use App\Models\FuneralDuesPayment;
use App\Models\FuneralEvent;
use App\Models\FuneralLevyPayment;
use App\Models\FuneralMembership;
use App\Models\Member;
use App\Models\User;
use App\Services\Funeral\FuneralFacts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class FuneralProfileCardTest extends TestCase
{
    use RefreshDatabase;

    private Member $member;

    private FuneralMembership $funeral;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->member = Member::create(['first_name' => 'Ama', 'last_name' => 'Test']);
        $this->funeral = FuneralMembership::create(['funeral_member_no' => 12, 'full_name' => 'Hidden Funeral Name', 'member_id' => $this->member->id]);
    }

    private function pay(string $period, string $amount = '10.00', string $status = 'COMPLETED', string $date = '2026-06-01'): void
    {
        FuneralDuesPayment::create(['funeral_membership_id' => $this->funeral->id, 'period' => $period, 'amount' => $amount, 'payment_date' => $date, 'status' => $status]);
    }

    private function userWith(array $permissions): User
    {
        $user = User::factory()->create();
        foreach ($permissions as $p) {
            $user->givePermissionTo(Permission::findOrCreate($p, 'web'));
        }

        return $user;
    }

    public function test_facts_count_months_total_gaps_and_the_grid_from_completed_payments_only(): void
    {
        $this->pay('2026-01', '5.00');
        $this->pay('2026-02', '10.00');
        $this->pay('2026-05', '10.00', 'COMPLETED', '2026-10-11');
        $this->pay('2026-03', '10.00', 'VOID');
        $event = FuneralEvent::create(['deceased_name' => 'D', 'levy_amount' => '10.00']);
        FuneralEvent::create(['deceased_name' => 'E', 'levy_amount' => '10.00']);
        FuneralLevyPayment::create(['funeral_membership_id' => $this->funeral->id, 'funeral_event_id' => $event->id, 'amount' => '10.00', 'payment_date' => '2026-04-19']);

        $f = app(FuneralFacts::class)->for($this->funeral);

        $this->assertSame(3, $f['months_paid']);
        $this->assertSame('2026-01', $f['first_period']);
        $this->assertSame('2026-05', $f['last_period']);
        $this->assertSame(['2026-03', '2026-04'], $f['gaps']);
        $this->assertSame('25.00', $f['total_paid']);
        $this->assertSame('2026-10-11', $f['last_payment_date']);
        $this->assertSame([1 => true, 2 => true, 5 => true], $f['grid'][2026]);
        $this->assertSame(1, $f['levies_paid']);
        $this->assertSame(2, $f['events_total']);
        $this->assertSame('2026-10-11', app(FuneralFacts::class)->recordsTo());
    }

    public function test_facts_for_a_membership_with_no_payments_do_not_fail(): void
    {
        $f = app(FuneralFacts::class)->for($this->funeral);

        $this->assertSame(0, $f['months_paid']);
        $this->assertNull($f['first_period']);
        $this->assertSame('0.00', $f['total_paid']);
        $this->assertNull(app(FuneralFacts::class)->recordsTo());
    }

    public function test_a_view_funeral_holder_sees_the_card_with_the_cutoff_and_no_verdict(): void
    {
        $this->pay('2026-01');
        $this->pay('2026-02', '10.00', 'COMPLETED', '2026-10-11');

        $response = $this->actingAs($this->userWith(['view members', 'view funeral']))->get(route('members.show', $this->member));

        $response->assertOk()
            ->assertSee('Funeral Board')
            ->assertSee('Funeral member no. 12')
            ->assertSee('to 11 Oct 2026')
            ->assertSee('Months paid')
            ->assertDontSee('good standing', false)
            ->assertDontSee('arrears', false)
            ->assertDontSee('Hidden Funeral Name');
    }

    public function test_someone_without_view_funeral_does_not_see_the_card_or_its_data(): void
    {
        $this->pay('2026-01');

        $this->actingAs($this->userWith(['view members']))->get(route('members.show', $this->member))
            ->assertOk()
            ->assertDontSee('Funeral Board')
            ->assertDontSee('Funeral member no. 12');
    }

    public function test_a_member_with_no_funeral_membership_has_no_card(): void
    {
        $other = Member::create(['first_name' => 'Kofi', 'last_name' => 'Test']);

        $this->actingAs($this->userWith(['view members', 'view funeral']))->get(route('members.show', $other))
            ->assertOk()->assertDontSee('Per imported funeral board records')->assertDontSee('Funeral member no.');   // the sidebar says 'Funeral Board' for view funeral holders
    }

    public function test_funeral_data_is_not_in_the_api_me_resource(): void
    {
        $this->assertStringNotContainsString('funeral', strtolower(file_get_contents(app_path('Http/Resources/V1/MeResource.php'))));
    }
}
