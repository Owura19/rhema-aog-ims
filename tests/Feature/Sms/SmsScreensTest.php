<?php

namespace Tests\Feature\Sms;

use App\Models\Member;
use App\Models\SmsLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** The "Do not send SMS" box on members, and the Super Admin SMS log (access: RoutePermissionsTest). */
class SmsScreensTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function userWith(array $permissions = [], ?string $role = null): User
    {
        $user = User::factory()->create();
        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        if ($role) {
            $user->assignRole(Role::findOrCreate($role, 'web'));
        }

        return $user;
    }

    private function member(): Member
    {
        return Member::create(['first_name' => 'Ama', 'last_name' => 'Mensah', 'phone' => '0241234567']);
    }

    private function form(array $more): array
    {
        return ['first_name' => 'Ama', 'last_name' => 'Mensah', 'phone' => '0241234567', 'gender' => 'Female'] + $more;
    }

    public function test_staff_who_can_edit_members_can_stop_and_allow_texts(): void
    {
        $member = $this->member();
        $staff = $this->userWith(['edit members', 'view members']);
        $this->assertFalse($member->refresh()->sms_opt_out);

        $this->travelTo(now()->startOfSecond());
        $this->actingAs($staff)->put(route('members.update', $member), $this->form(['sms_opt_out' => '1']))
            ->assertRedirect(route('members.show', $member));

        $member->refresh();
        $this->assertTrue($member->sms_opt_out);
        $this->assertTrue($member->sms_opted_out_at->equalTo(now()));
        $this->actingAs($staff)->get(route('members.show', $member))->assertOk()->assertSee('Do not send SMS (since ');

        // Saving again keeps the original date.
        $since = $member->sms_opted_out_at;
        $this->travel(2)->days();
        $this->actingAs($staff)->put(route('members.update', $member), $this->form(['sms_opt_out' => '1']));
        $this->assertTrue($member->refresh()->sms_opted_out_at->equalTo($since));

        $this->actingAs($staff)->put(route('members.update', $member), $this->form(['sms_opt_out' => '0']));
        $member->refresh();
        $this->assertFalse($member->sms_opt_out);
        $this->assertNull($member->sms_opted_out_at);
        $this->actingAs($staff)->get(route('members.show', $member))->assertDontSee('Do not send SMS');
    }

    public function test_the_edit_form_shows_the_box_ticked_for_an_opted_out_member(): void
    {
        $member = $this->member();
        $member->update(['sms_opt_out' => true]);

        $this->actingAs($this->userWith(['edit members']))->get(route('members.edit', $member))
            ->assertOk()
            ->assertSee('Do not send SMS')
            ->assertSee('name="sms_opt_out" value="1" checked', false);
    }

    public function test_an_update_that_does_not_mention_the_box_leaves_the_choice_alone(): void
    {
        $member = $this->member();
        $member->update(['sms_opt_out' => true]);

        $this->actingAs($this->userWith(['edit members']))->put(route('members.update', $member), $this->form([]));

        $this->assertTrue($member->refresh()->sms_opt_out);
    }

    public function test_without_edit_members_the_choice_cannot_be_changed(): void
    {
        $member = $this->member();

        $this->actingAs($this->userWith(['view members']))
            ->put(route('members.update', $member), $this->form(['sms_opt_out' => '1']))
            ->assertForbidden();

        $this->assertFalse($member->refresh()->sms_opt_out);
    }

    private function log(string $status, string $type, string $message, string $phone = '233241234567'): SmsLog
    {
        return SmsLog::create([
            'type' => $type, 'status' => $status, 'message' => $message, 'phone' => $phone,
            'segments' => 1, 'dedupe_key' => $message,
        ]);
    }

    public function test_the_log_shows_masked_numbers_only(): void
    {
        $this->log(SmsLog::SENT, 'tithe', 'First message');

        $this->actingAs($this->userWith(role: 'Super Admin'))->get(route('sms-log.index'))
            ->assertOk()
            ->assertSee('First message')
            ->assertSee('*********567')
            ->assertDontSee('233241234567')
            ->assertDontSee('241234');
    }

    public function test_the_log_filters_by_status_and_type(): void
    {
        $this->log(SmsLog::SENT, 'tithe', 'Alpha text');
        $this->log(SmsLog::FAILED, 'tithe', 'Bravo text');
        $this->log(SmsLog::FAILED, 'birthday', 'Charlie text');
        $admin = $this->userWith(role: 'Super Admin');

        $this->actingAs($admin)->get(route('sms-log.index', ['status' => 'failed']))
            ->assertSee('Bravo text')->assertSee('Charlie text')->assertDontSee('Alpha text');
        $this->actingAs($admin)->get(route('sms-log.index', ['type' => 'tithe']))
            ->assertSee('Alpha text')->assertSee('Bravo text')->assertDontSee('Charlie text');
        $this->actingAs($admin)->get(route('sms-log.index', ['status' => 'failed', 'type' => 'birthday']))
            ->assertSee('Charlie text')->assertDontSee('Bravo text');
        // Nonsense filters are ignored.
        $this->actingAs($admin)->get(route('sms-log.index', ['status' => 'x', 'type' => ['y']]))
            ->assertOk()->assertSee('Alpha text');
    }

    public function test_only_a_super_admin_sees_the_sidebar_link(): void
    {
        $link = route('sms-log.index');

        $this->actingAs($this->userWith(['manage users', 'view members'], 'Super Admin'))
            ->get(route('members.index'))->assertSee($link, false);
        $this->actingAs($this->userWith(['manage users', 'view members']))
            ->get(route('members.index'))->assertDontSee($link, false);
    }
}
