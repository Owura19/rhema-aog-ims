<?php

namespace Tests\Feature\Members;

use App\Models\Member;
use App\Models\MemberChange;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Envelope numbers (shared ones warn, never block) and the edit page's allowed values. */
class EnvelopeNumberTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->staff = User::factory()->create();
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

    private function edit(Member $member, array $fields)
    {
        return $this->actingAs($this->staff)->from(route('members.edit', $member))
            ->put(route('members.update', $member), $fields + ['first_name' => 'Ama', 'last_name' => 'Mensah']);
    }

    private function add(array $fields)
    {
        return $this->actingAs($this->staff)->post(route('members.store'), $fields + [
            'first_name' => 'Yaw', 'last_name' => 'Boateng', 'gender' => 'Male',
            'membership_status' => 'Active', 'member_type' => 'Full Member',
        ]);
    }

    public function test_an_envelope_number_is_saved_shown_searched_and_recorded(): void
    {
        $member = $this->member();

        $this->edit($member, ['envelope_number' => 'ENV-204'])
            ->assertSessionHasNoErrors()
            ->assertSessionMissing('warning');
        $this->member(['first_name' => 'Kofi']);

        $this->assertSame('ENV-204', $member->refresh()->envelope_number);
        $this->actingAs($this->staff)->get(route('members.show', $member))->assertSee('ENV-204');
        $found = $this->get(route('members.index', ['search' => 'env-204']))->viewData('members');
        $this->assertSame([$member->id], $found->getCollection()->pluck('id')->all());
        $this->assertSame([null, 'ENV-204'], MemberChange::where('field', 'envelope_number')->get()
            ->map(fn ($c) => [$c->old_value, $c->new_value])->sole());
    }

    public function test_a_shared_number_is_saved_with_a_warning_naming_the_other_holder(): void
    {
        $holder = $this->member(['first_name' => 'Esi', 'envelope_number' => '17']);
        $member = $this->member();

        $this->edit($member, ['envelope_number' => '17'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('warning', "Envelope number 17 is also held by Esi Mensah ({$holder->member_id}).");
        $this->assertSame('17', $member->refresh()->envelope_number);

        $this->add(['envelope_number' => '17'])->assertSessionHasNoErrors()->assertSessionHas('warning');
        $this->assertSame(3, Member::where('envelope_number', '17')->count());

        $this->actingAs($this->staff)->get(route('members.show', $member))->assertSee('also held by Esi Mensah');
    }

    public function test_a_deleted_members_number_and_a_blank_one_raise_no_warning(): void
    {
        $this->member(['first_name' => 'Gone', 'envelope_number' => '9'])->delete();
        $this->member(['first_name' => 'Blank']);

        $this->add(['envelope_number' => '9'])->assertSessionMissing('warning');
        $this->edit($this->member(), ['envelope_number' => ''])->assertSessionMissing('warning');
    }

    public function test_a_number_that_is_too_long_is_a_form_error(): void
    {
        $member = $this->member();

        $this->edit($member, ['envelope_number' => str_repeat('1', 51)])->assertSessionHasErrors('envelope_number');
        $this->assertNull($member->refresh()->envelope_number);
    }

    public static function badChoices(): array
    {
        return ['gender' => ['gender', 'Other'], 'marital status' => ['marital_status', 'Complicated']];
    }

    #[DataProvider('badChoices')]
    public function test_a_choice_the_edit_page_does_not_offer_is_a_form_error(string $field, string $value): void
    {
        $member = $this->member(['marital_status' => 'Single']);

        $this->edit($member, [$field => $value])
            ->assertRedirect(route('members.edit', $member))
            ->assertSessionHasErrors($field);

        $this->assertSame(['Female', 'Single'], [$member->refresh()->gender, $member->marital_status]);
    }

    public function test_the_choices_can_still_be_left_blank(): void
    {
        $member = $this->member(['marital_status' => 'Single']);

        $this->edit($member, ['gender' => '', 'marital_status' => ''])->assertSessionHasNoErrors();

        $this->assertSame([null, null], [$member->refresh()->gender, $member->marital_status]);
    }
}
