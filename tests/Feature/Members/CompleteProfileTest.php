<?php

namespace Tests\Feature\Members;

use App\Models\Family;
use App\Models\Member;
use App\Models\MemberChange;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** The "Complete profile" screen: what it saves, what it refuses, and which member comes next. */
class CompleteProfileTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->staff = User::factory()->create();
        foreach (['view members', 'edit members'] as $permission) {
            $this->staff->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
    }

    private function member(array $more = []): Member
    {
        return Member::create($more + [
            'first_name' => 'Ama', 'last_name' => 'Mensah',
            'membership_status' => 'Active', 'member_type' => 'Full Member',
        ]);
    }

    /** Opens the screen and returns what its form would send unchanged. */
    private function open(Member $member, array $queue = []): array
    {
        $page = $this->actingAs($this->staff)->get(route('members.complete', ['member' => $member] + $queue))->assertOk();
        $values = $page->viewData('values');

        return $values + ['was' => $values, 'version' => $page->viewData('version')];
    }

    private function save(Member $member, array $form, array $queue = [])
    {
        return $this->actingAs($this->staff)->put(route('members.complete.save', ['member' => $member] + $queue), $form);
    }

    public function test_it_needs_the_edit_members_permission(): void
    {
        $member = $this->member();
        $viewer = User::factory()->create();
        $viewer->givePermissionTo('view members');

        $this->actingAs($viewer)->get(route('members.complete', $member))->assertForbidden();
        $this->actingAs($viewer)->put(route('members.complete.save', $member), ['occupation' => 'Nurse'])->assertForbidden();
        $this->actingAs($viewer)->get(route('members.index'))->assertOk()->assertDontSee('Complete profile');
        $this->actingAs($viewer)->get(route('members.show', $member))->assertOk()->assertDontSee('Complete profile');

        $this->assertNull($member->refresh()->occupation);
    }

    public function test_the_list_and_profile_have_a_button_for_staff_who_may_edit(): void
    {
        $member = $this->member();

        $this->actingAs($this->staff)->get(route('members.index', ['missing' => 'phone']))
            ->assertSee(route('members.complete', ['member' => $member, 'missing' => 'phone']));
        $this->actingAs($this->staff)->get(route('members.show', $member))->assertSee(route('members.complete', $member), false);
    }

    public function test_the_screen_says_who_it_is_and_marks_what_is_missing(): void
    {
        $member = $this->member(['phone' => '0241234567']);

        $page = $this->actingAs($this->staff)->get(route('members.complete', $member))->assertOk()
            ->assertSee('Ama Mensah')->assertSee($member->member_id)
            ->assertSee('A blank box never erases')
            ->assertSee('Receipts and church texts go to the phone number')
            ->getContent();

        $this->assertMatchesRegularExpression('/id="cp-occupation"[^>]*is-missing/', $page);
        $this->assertDoesNotMatchRegularExpression('/id="cp-phone"[^>]*is-missing/', $page);
        $this->assertDoesNotMatchRegularExpression('/id="cp-other_name"[^>]*is-missing/', $page);
    }

    public function test_what_is_typed_is_saved_and_recorded_as_profile(): void
    {
        $member = $this->member();
        $family = Family::create(['family_name' => 'Mensah']);

        $this->save($member, [
            'phone' => '0241234567', 'gender' => 'Female', 'date_of_birth' => '1990-04-12',
            'envelope_number' => '12', 'family_id' => (string) $family->id, 'family_role' => 'Head',
            'then' => 'profile',
        ] + $this->open($member))->assertSessionHasNoErrors()->assertRedirect(route('members.show', $member));

        $member->refresh();
        $this->assertSame(
            ['0241234567', 'Female', '1990-04-12', '12', $family->id, 'Head'],
            [$member->phone, $member->gender, $member->date_of_birth->format('Y-m-d'), $member->envelope_number, (int) $member->family_id, $member->family_role],
        );
        $this->assertSame(['profile'], MemberChange::distinct()->pluck('source')->all());
        $this->assertEqualsCanonicalizing(
            ['phone', 'gender', 'date_of_birth', 'envelope_number', 'family_id', 'family_role'],
            MemberChange::pluck('field')->all(),
        );
    }

    public function test_blank_boxes_erase_nothing(): void
    {
        $details = [
            'other_name' => 'Serwaa', 'gender' => 'Female', 'phone' => '0241234567', 'email' => 'ama@example.test',
            'date_of_birth' => '1990-04-12', 'occupation' => 'Nurse', 'family_role' => 'Aunt', 'envelope_number' => '7',
        ];
        $member = $this->member($details);
        $blank = array_fill_keys(array_keys($this->open($member)['was']), '');

        // Even a hand-built request with every box blank, and no "was" values, changes nothing.
        $this->save($member, $blank + ['version' => $this->open($member)['version']])->assertSessionHasNoErrors();

        $member->refresh();
        foreach ($details as $field => $value) {
            $stored = $member->{$field};
            $this->assertSame($value, $stored instanceof \DateTimeInterface ? $stored->format('Y-m-d') : $stored, $field);
        }
        $this->assertSame(['Ama', 'Mensah'], [$member->first_name, $member->last_name]);
        $this->assertSame(0, MemberChange::count());
    }

    public function test_saving_untouched_keeps_do_not_send_sms(): void
    {
        $member = $this->member(['sms_opt_out' => true]);
        $since = $member->refresh()->sms_opted_out_at;
        $this->travel(2)->days();

        $this->save($member, ['occupation' => 'Nurse'] + $this->open($member))->assertSessionHasNoErrors();

        $member->refresh();
        $this->assertTrue($member->sms_opt_out);
        $this->assertTrue($since->equalTo($member->sms_opted_out_at));

        // Unticking the box on purpose does change it (the form then sends the hidden 0).
        $this->save($member, ['sms_opt_out' => '0'] + $this->open($member));
        $this->assertFalse($member->refresh()->sms_opt_out);
    }

    public function test_the_edit_page_rules_apply_and_typed_values_are_kept(): void
    {
        $this->member(['first_name' => 'Yaw', 'email' => 'yaw@example.test']);
        $member = $this->member();

        $this->save($member, ['email' => 'YAW@example.test', 'occupation' => 'Nurse'] + $this->open($member))
            ->assertRedirect(route('members.complete', $member))
            ->assertSessionHasErrors('email')
            ->assertSessionHasInput('occupation', 'Nurse');
        $this->save($member, ['gender' => 'Other'] + $this->open($member))->assertSessionHasErrors('gender');
        $this->save($member, ['envelope_number' => str_repeat('9', 51)] + $this->open($member))->assertSessionHasErrors('envelope_number');

        $this->assertNull($member->refresh()->occupation);
        $this->assertSame(0, MemberChange::count());
    }

    public function test_a_shared_envelope_number_warns(): void
    {
        $other = $this->member(['first_name' => 'Esi', 'envelope_number' => '5']);
        $member = $this->member();

        $this->save($member, ['envelope_number' => '5'] + $this->open($member))
            ->assertSessionHas('warning', "Envelope number 5 is also held by Esi Mensah ({$other->member_id}).");
    }

    public function test_a_save_is_refused_if_someone_else_changed_the_member_and_nothing_of_theirs_is_undone(): void
    {
        $member = $this->member(['phone' => '0241111111']);
        $mine = ['occupation' => 'Nurse'] + $this->open($member);

        $member->update(['phone' => '0242222222']);   // a colleague, meanwhile

        $this->save($member, $mine)
            ->assertRedirect(route('members.complete', $member));
        $this->assertSame(['0242222222', null], [$member->refresh()->phone, $member->occupation]);
        $this->assertSame(0, MemberChange::count());

        // The page they land on says why, keeps their typing and shows the colleague's value.
        $html = $this->actingAs($this->staff)->get(route('members.complete', $member))
            ->assertSee('Someone else changed this member')->assertSee('(Phone)', false)->assertSee('value="Nurse"', false)->assertSee('value="0242222222"', false)
            ->getContent();
        preg_match('/name="version" value="([0-9a-f]+)"/', $html, $version);

        $this->save($member, ['version' => $version[1], 'occupation' => 'Nurse', 'phone' => '0242222222', 'was' => ['phone' => '0242222222', 'occupation' => '']])
            ->assertSessionHasNoErrors();
        $this->assertSame(['0242222222', 'Nurse'], [$member->refresh()->phone, $member->occupation]);
    }

    public function test_a_change_to_something_not_on_this_screen_is_not_a_conflict(): void
    {
        $member = $this->member();
        $mine = ['occupation' => 'Nurse'] + $this->open($member);
        $member->update(['notes' => 'Visited', 'photo' => 'member-photos/2026/x.jpg']);

        $this->save($member, $mine)->assertSessionHasNoErrors();

        $this->assertSame(['Nurse', 'Visited'], [$member->refresh()->occupation, $member->notes]);
    }

    public function test_save_and_next_walks_the_active_members_without_a_photo_and_ends_cleanly(): void
    {
        $this->member(['first_name' => 'HasPhoto', 'photo' => 'member-photos/2026/x.jpg']);
        $this->member(['first_name' => 'Left', 'membership_status' => 'Inactive']);
        $third = $this->member(['first_name' => 'Third']);
        $this->travel(1)->minutes();
        $second = $this->member(['first_name' => 'Second']);
        $this->travel(1)->minutes();
        $first = $this->member(['first_name' => 'First']);

        // Nothing is filled in for them, yet each is offered only once.
        $this->save($first, ['then' => 'next'] + $this->open($first))->assertRedirect(route('members.complete', $second));
        $this->save($second, ['then' => 'next'] + $this->open($second))->assertRedirect(route('members.complete', $third));
        $this->save($third, ['then' => 'next'] + $this->open($third))
            ->assertRedirect(route('members.index'))
            ->assertSessionHas('success', 'Third Mensah saved. That was the last one: the queue is empty.');
    }

    public function test_the_queue_follows_the_missing_choice_and_filters_in_the_address(): void
    {
        $queue = ['missing' => 'occupation', 'status' => 'Inactive', 'gender' => 'Male'];
        $current = $this->member(['first_name' => 'Current', 'gender' => 'Female']);
        $this->member(['first_name' => 'Woman', 'gender' => 'Female', 'membership_status' => 'Inactive']);
        $this->member(['first_name' => 'Working', 'gender' => 'Male', 'membership_status' => 'Inactive', 'occupation' => 'Driver']);
        $wanted = $this->member(['first_name' => 'Wanted', 'gender' => 'Male', 'membership_status' => 'Inactive']);

        // The form's own "gender" box (Female here) must not steer the queue.
        $this->save($current, ['then' => 'next'] + $this->open($current, $queue), $queue)
            ->assertRedirect(route('members.complete', ['member' => $wanted] + $queue));
    }

    public function test_members_can_be_found_from_the_screen(): void
    {
        $member = $this->member();
        $other = $this->member(['first_name' => 'Kofi', 'last_name' => 'Boateng', 'phone' => '024 222 2222', 'envelope_number' => 'E-9']);

        foreach (['Kofi Boateng', '0242222222', 'E-9', $other->member_id] as $term) {
            $found = $this->actingAs($this->staff)->get(route('members.complete', ['member' => $member, 'find' => $term]))->viewData('found');
            $this->assertSame([$other->id], $found->pluck('id')->all(), $term);
        }
        $this->actingAs($this->staff)->get(route('members.complete', ['member' => $member, 'find' => 'nobody']))->assertSee('Nobody found');
    }
}
