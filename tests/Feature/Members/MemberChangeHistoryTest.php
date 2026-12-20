<?php

namespace Tests\Feature\Members;

use App\Models\Family;
use App\Models\Member;
use App\Models\MemberChange;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Who changed which member field: recorded on add and edit, readable by Super Admin only. */
class MemberChangeHistoryTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Storage::fake('local');
        Storage::fake('public');

        $this->staff = User::factory()->create(['name' => 'Office Person']);
        foreach (['view members', 'create members', 'edit members'] as $permission) {
            $this->staff->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
    }

    private function member(array $more = []): Member
    {
        return Member::create($more + [
            'first_name' => 'Ama', 'last_name' => 'Mensah', 'gender' => 'Female',
            'membership_status' => 'Active', 'member_type' => 'Full Member',
        ]);
    }

    /** @return array<string, array{0: ?string, 1: ?string}> field => [old, new] */
    private function changes(Member $member): array
    {
        return MemberChange::where('member_id', $member->id)->orderBy('id')->get()
            ->mapWithKeys(fn ($c) => [$c->field => [$c->old_value, $c->new_value]])->all();
    }

    private function edit(Member $member, array $fields)
    {
        return $this->actingAs($this->staff)
            ->put(route('members.update', $member), $fields + ['first_name' => 'Ama', 'last_name' => 'Mensah']);
    }

    public function test_adding_a_member_records_what_was_filled_in(): void
    {
        $this->actingAs($this->staff)->post(route('members.store'), [
            'first_name' => 'Yaw', 'last_name' => 'Boateng', 'gender' => 'Male', 'phone' => '0241234567',
            'occupation' => '', 'membership_status' => 'Active', 'member_type' => 'Full Member',
        ])->assertSessionHasNoErrors();

        $member = Member::sole();
        $this->assertSame([
            'first_name'        => [null, 'Yaw'],
            'last_name'         => [null, 'Boateng'],
            'gender'            => [null, 'Male'],
            'phone'             => [null, '0241234567'],
            'membership_status' => [null, 'Active'],
            'member_type'       => [null, 'Full Member'],
        ], $this->changes($member));

        $first = MemberChange::first();
        $this->assertSame(['add', $this->staff->id, 'Office Person'], [$first->source, (int) $first->user_id, $first->user_name]);
    }

    public function test_an_edit_records_only_the_fields_that_changed_with_old_and_new_values(): void
    {
        $family = Family::create(['family_name' => 'Owusu']);
        $member = $this->member(['phone' => '0241111111', 'date_of_birth' => '1990-04-12', 'occupation' => 'Teacher']);

        $this->edit($member, [
            'phone' => '0242222222', 'date_of_birth' => '1990-04-12', 'occupation' => '',
            'family_id' => (string) $family->id, 'other_name' => '',
        ])->assertSessionHasNoErrors();

        $this->assertSame([
            'occupation' => ['Teacher', null],
            'phone'      => ['0241111111', '0242222222'],
            'family_id'  => [null, 'Owusu'],
        ], $this->changes($member));
        $this->assertSame(['edit'], MemberChange::distinct()->pluck('source')->all());
    }

    public function test_saving_without_changing_anything_records_nothing(): void
    {
        $member = $this->member(['phone' => '0241111111']);

        $this->edit($member, ['phone' => '0241111111', 'sms_opt_out' => '0'])->assertSessionHasNoErrors();

        $this->assertSame(0, MemberChange::count());
    }

    public function test_do_not_send_sms_changes_are_recorded_both_ways(): void
    {
        $member = $this->member();

        $this->edit($member, ['sms_opt_out' => '1']);
        $this->edit($member, ['sms_opt_out' => '0']);

        $this->assertSame(
            [['No', 'Yes'], ['Yes', 'No']],
            MemberChange::where('field', 'sms_opt_out')->orderBy('id')->get()->map(fn ($c) => [$c->old_value, $c->new_value])->all(),
        );
    }

    public function test_a_photo_change_is_noted_without_any_file_details(): void
    {
        $member = $this->member();

        $this->edit($member, ['photo' => UploadedFile::fake()->image('one.jpg')]);
        $this->edit($member->refresh(), ['photo' => UploadedFile::fake()->image('two.jpg')]);

        $rows = MemberChange::where('field', 'photo')->get();
        $this->assertCount(2, $rows);
        foreach ($rows as $row) {
            $this->assertSame([null, 'photo changed'], [$row->old_value, $row->new_value]);
        }
    }

    public function test_a_refused_save_records_nothing(): void
    {
        $member = $this->member();

        $this->edit($member, ['email' => 'not-an-address', 'occupation' => 'Nurse'])->assertSessionHasErrors('email');

        $this->assertSame(0, MemberChange::count());
    }

    public function test_only_a_super_admin_can_read_the_history_or_see_the_link(): void
    {
        $member = $this->member();
        $this->edit($member, ['occupation' => 'Sample job <b>']);
        auth()->logout();

        $this->get(route('members.changes', $member))->assertRedirect(route('login'));
        $this->actingAs($this->staff)->get(route('members.changes', $member))->assertForbidden();
        $this->actingAs($this->staff)->get(route('members.show', $member))->assertOk()
            ->assertDontSee(route('members.changes', $member), false);

        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('Super Admin', 'web'));
        $admin->givePermissionTo('view members');

        $this->actingAs($admin)->get(route('members.changes', $member))->assertOk()
            ->assertSee('Office Person')->assertSee('Occupation')->assertSee('Sample job <b>')->assertDontSee('<b>', false);
        $this->actingAs($admin)->get(route('members.show', $member))->assertOk()
            ->assertSee(route('members.changes', $member), false);
    }
}
