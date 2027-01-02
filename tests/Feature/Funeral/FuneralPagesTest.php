<?php

namespace Tests\Feature\Funeral;

use App\Models\FuneralChange;
use App\Models\FuneralDuesPayment;
use App\Models\FuneralEvent;
use App\Models\FuneralLevyPayment;
use App\Models\FuneralMembership;
use App\Models\Member;
use App\Models\MemberChange;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class FuneralPagesTest extends TestCase
{
    use RefreshDatabase;

    private FuneralMembership $holding;

    private FuneralMembership $linked;

    private Member $member;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->member = Member::create(['first_name' => 'Abena', 'last_name' => 'Boateng', 'phone' => '0241234567']);
        $this->linked = FuneralMembership::create(['funeral_member_no' => 1, 'full_name' => 'Linked Person', 'member_id' => $this->member->id]);
        $this->holding = FuneralMembership::create(['funeral_member_no' => 2, 'full_name' => 'Abena Boateng', 'phone' => '0241234567']);
        FuneralDuesPayment::create(['funeral_membership_id' => $this->holding->id, 'period' => '2026-01', 'amount' => '10.00', 'payment_date' => '2026-02-01']);
        $event = FuneralEvent::create(['deceased_name' => 'Late Someone', 'date_recorded' => '2026-03-29', 'levy_amount' => '10.00', 'notes' => 'n']);
        FuneralLevyPayment::create(['funeral_membership_id' => $this->holding->id, 'funeral_event_id' => $event->id, 'amount' => '10.00', 'payment_date' => '2026-04-19']);
    }

    private function as(string $role): User
    {
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);

        return User::factory()->create()->assignRole($role);
    }

    private function routeTable(): array
    {
        return [
            // name => [method, parameters, permission]
            'funeral.index' => ['get', [], 'view funeral'],
            'funeral.holding' => ['get', [], 'view funeral'],
            'funeral.events' => ['get', [], 'view funeral'],
            'funeral.arrears' => ['get', [], 'view funeral'],
            'funeral.show' => ['get', ['membership' => $this->holding->id], 'view funeral'],
            'funeral.link' => ['post', ['membership' => $this->holding->id], 'manage funeral'],
            'funeral.unlink' => ['post', ['membership' => $this->linked->id], 'manage funeral'],
            'funeral.record' => ['get', [], 'record funeral payments'],
            'funeral.record.store' => ['post', [], 'record funeral payments'],
            'funeral.receipts.show' => ['get', ['receiptId' => 1], 'record funeral payments|manage funeral|view funeral'],
            'funeral.withdraw' => ['post', ['membership' => $this->holding->id], 'manage funeral'],
            'funeral.reinstate' => ['post', ['membership' => $this->holding->id], 'manage funeral'],
            'funeral.start' => ['post', ['membership' => $this->holding->id], 'manage funeral'],
            'funeral.levies.preview' => ['get', ['membership' => $this->holding->id], 'manage funeral'],
            'funeral.levies.confirm' => ['post', ['membership' => $this->holding->id], 'manage funeral'],
            'funeral.enrol.preview' => ['get', [], 'manage funeral'],
            'funeral.enrol.store' => ['post', [], 'manage funeral'],
        ];
    }

    public function test_the_route_table_matches_every_registered_funeral_route(): void
    {
        $registered = collect(Route::getRoutes()->getRoutesByName())->keys()->filter(fn ($n) => str_starts_with($n, 'funeral.'))->sort()->values()->all();
        $expected = array_keys($this->routeTable());
        sort($expected);

        $this->assertSame($expected, $registered);
    }

    public function test_every_funeral_route_is_permission_guarded_and_no_store(): void
    {
        foreach ($this->routeTable() as $name => [$method, $params, $permission]) {
            $route = Route::getRoutes()->getByName($name);
            $middleware = $route->gatherMiddleware();
            $this->assertContains('permission:'.$permission, $middleware, $name);
            $this->assertContains('auth', $middleware, $name);
            $this->assertContains('no-store', $middleware, $name);
        }
    }

    public function test_guests_are_sent_to_login_and_roles_without_the_permission_get_403(): void
    {
        foreach ($this->routeTable() as $name => [$method, $params]) {
            $this->{$method}(route($name, $params))->assertRedirect(route('login'));
        }

        foreach (['Office Staff', 'Usher', 'Data Entry'] as $role) {
            $user = $this->as($role);
            foreach ($this->routeTable() as $name => [$method, $params]) {
                $this->actingAs($user)->{$method}(route($name, $params))->assertForbidden();
            }
        }
    }

    public function test_pastor_can_view_but_not_link_or_unlink(): void
    {
        $pastor = $this->as('Pastor');

        foreach (['funeral.index', 'funeral.holding', 'funeral.events'] as $name) {
            $this->actingAs($pastor)->get(route($name))->assertOk();
        }
        $this->actingAs($pastor)->get(route('funeral.show', $this->holding))->assertOk()->assertDontSee('Link to a church member');
        $this->actingAs($pastor)->post(route('funeral.link', $this->holding), ['member_id' => $this->member->id])->assertForbidden();
        $this->actingAs($pastor)->post(route('funeral.unlink', $this->linked), ['note' => 'x'])->assertForbidden();
        $this->assertNull($this->holding->fresh()->member_id);
        $this->assertSame($this->member->id, $this->linked->fresh()->member_id);
    }

    public function test_responses_are_no_store(): void
    {
        $response = $this->actingAs($this->as('Funeral Officer'))->get(route('funeral.index'));

        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_the_funeral_officer_sees_the_lists_events_and_suggestions(): void
    {
        $officer = $this->as('Funeral Officer');

        $this->actingAs($officer)->get(route('funeral.index'))->assertOk()->assertSee('Abena Boateng');
        $this->actingAs($officer)->get(route('funeral.holding'))->assertOk()->assertSee('Abena Boateng');
        $this->actingAs($officer)->get(route('funeral.events'))->assertOk()->assertSee('Late Someone')->assertSee('29 Mar 2026');
        $this->actingAs($officer)->get(route('funeral.show', $this->holding))->assertOk()
            ->assertSee('Possible matches')->assertSee($this->member->member_id);
    }

    public function test_the_officer_can_link_and_unlink_with_audit_rows(): void
    {
        $officer = $this->as('Funeral Officer');
        $other = Member::create(['first_name' => 'Kofi', 'last_name' => 'Mensah']);

        $this->actingAs($officer)->post(route('funeral.link', $this->holding), ['member_id' => $other->id])->assertRedirect(route('funeral.show', $this->holding));
        $this->assertSame($other->id, $this->holding->fresh()->member_id);
        $this->assertSame(1, MemberChange::where('member_id', $other->id)->count());

        $this->actingAs($officer)->post(route('funeral.unlink', $this->holding), ['note' => ''])->assertSessionHasErrors('note');
        $this->actingAs($officer)->post(route('funeral.unlink', $this->holding), ['note' => 'Wrong person'])->assertRedirect();
        $this->assertNull($this->holding->fresh()->member_id);
        $this->assertSame(['link', 'unlink'], FuneralChange::where('funeral_membership_id', $this->holding->id)->orderBy('id')->pluck('source')->all());
    }

    public function test_linking_to_a_member_who_already_has_one_needs_the_confirmation_box(): void
    {
        $officer = $this->as('Funeral Officer');

        $this->actingAs($officer)->post(route('funeral.link', $this->holding), ['member_id' => $this->member->id])->assertSessionHas('error');
        $this->assertNull($this->holding->fresh()->member_id);

        $this->actingAs($officer)->post(route('funeral.link', $this->holding), ['member_id' => $this->member->id, 'confirm_existing' => 1]);
        $this->assertSame($this->member->id, $this->holding->fresh()->member_id);
    }

    public function test_linking_to_a_deleted_member_is_refused(): void
    {
        $gone = Member::create(['first_name' => 'Gone', 'last_name' => 'Member']);
        $gone->delete();

        $this->actingAs($this->as('Funeral Officer'))->post(route('funeral.link', $this->holding), ['member_id' => $gone->id])->assertSessionHas('error');

        $this->assertNull($this->holding->fresh()->member_id);
    }

    public function test_member_search_for_linking_finds_by_name(): void
    {
        $this->actingAs($this->as('Funeral Officer'))->get(route('funeral.show', $this->holding).'?find=Boateng')
            ->assertOk()->assertSee($this->member->member_id);
    }

    public function test_the_sidebar_entry_shows_only_to_view_funeral_holders(): void
    {
        $this->actingAs($this->as('Pastor'))->get(route('funeral.index'))->assertSee('Funeral Board');
        $this->actingAs($this->as('Office Staff'))->get(route('members.index'))->assertDontSee('Funeral Board');
    }
}
