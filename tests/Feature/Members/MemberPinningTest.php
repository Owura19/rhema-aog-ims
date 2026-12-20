<?php

namespace Tests\Feature\Members;

use App\Models\Family;
use App\Models\Member;
use App\Models\MemberRelationship;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * How adding, editing, listing and viewing members behaved before the biodata work.
 * Written against the unchanged code; these must keep passing without edits.
 */
class MemberPinningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Storage::fake('public');
        Storage::fake('local');
    }

    private function staff(string ...$permissions): User
    {
        $user = User::factory()->create();
        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user;
    }

    private function member(array $more = []): Member
    {
        return Member::create($more + [
            'first_name' => 'Ama', 'last_name' => 'Mensah', 'gender' => 'Female',
            'membership_status' => 'Active', 'member_type' => 'Full Member',
        ]);
    }

    /** The smallest form the add page accepts. */
    private function minimum(array $more = []): array
    {
        return $more + [
            'first_name' => 'Yaw', 'last_name' => 'Boateng', 'gender' => 'Male',
            'membership_status' => 'Active', 'member_type' => 'Full Member',
        ];
    }

    private function add(User $user, array $fields): TestResponse
    {
        return $this->actingAs($user)->from(route('members.create'))->post(route('members.store'), $fields);
    }

    // ── Add ──────────────────────────────────────────────────────

    public function test_every_field_typed_on_the_add_page_is_saved(): void
    {
        $user = $this->staff('create members');
        $form = [
            'first_name' => 'Akosua', 'last_name' => 'Owusu', 'other_name' => 'Serwaa',
            'email' => 'akosua@example.test', 'phone' => '0241234567', 'alt_phone' => '0551234567',
            'gender' => 'Female', 'date_of_birth' => '1990-04-12', 'occupation' => 'Teacher',
            'employer' => 'Example School', 'marital_status' => 'Married',
            'residential_address' => '12 Example Street', 'digital_address' => 'GA-123-4567',
            'emergency_contact_name' => 'Kofi Owusu', 'emergency_contact_phone' => '0201234567',
            'date_joined' => '2015-01-18', 'date_baptized' => '2016-06-05',
            'membership_status' => 'Inactive', 'member_type' => 'Associate',
            'family_id' => (string) Family::create(['family_name' => 'Owusu'])->id,
            'family_role' => 'Spouse', 'fingerprint_id' => '42', 'notes' => 'Sings in the choir.',
        ];

        $response = $this->add($user, $form)->assertSessionHasNoErrors();

        $member = Member::sole();
        $response->assertRedirect(route('members.show', $member))
            ->assertSessionHas('success', "Member Akosua Serwaa Owusu added successfully! ID: {$member->member_id}");

        $saved = [];
        foreach ($form as $field => $value) {
            $stored = $member->{$field};
            $saved[$field] = $stored instanceof \DateTimeInterface ? $stored->format('Y-m-d') : (string) $stored;
        }
        $this->assertSame($form, $saved);
        $this->assertSame($user->id, (int) $member->created_by);
        $this->assertMatchesRegularExpression('/^GW-\d{5}$/', $member->member_id);
        $this->assertNull($member->photo);
    }

    public function test_the_add_page_requires_the_basic_fields(): void
    {
        $this->add($this->staff('create members'), [])
            ->assertRedirect(route('members.create'))
            ->assertSessionHasErrors(['first_name', 'last_name', 'gender', 'membership_status', 'member_type']);

        $this->assertSame(0, Member::count());
    }

    public static function badAddValues(): array
    {
        return [
            'gender'         => ['gender', 'Other'],
            'marital status' => ['marital_status', 'Complicated'],
            'status'         => ['membership_status', 'Suspended'],
            'member type'    => ['member_type', 'Guest'],
            'email'          => ['email', 'not-an-address'],
            'birth date'     => ['date_of_birth', 'someday'],
        ];
    }

    #[DataProvider('badAddValues')]
    public function test_a_bad_value_on_the_add_page_is_a_form_error(string $field, string $value): void
    {
        $this->add($this->staff('create members'), $this->minimum([$field => $value]))
            ->assertSessionHasErrors($field);

        $this->assertSame(0, Member::count());
    }

    public function test_a_photo_can_be_added_with_the_member(): void
    {
        $this->add($this->staff('create members'), $this->minimum(['photo' => UploadedFile::fake()->image('face.jpg')]))
            ->assertSessionHasNoErrors();

        $this->assertNotEmpty(Member::sole()->photo);
    }

    public function test_a_file_that_is_not_a_picture_is_refused_on_add(): void
    {
        $file = UploadedFile::fake()->create('letter.pdf', 20, 'application/pdf');

        $this->add($this->staff('create members'), $this->minimum(['photo' => $file]))
            ->assertSessionHasErrors('photo');

        $this->assertSame(0, Member::count());
    }

    public function test_adding_needs_the_create_permission(): void
    {
        $user = $this->staff('view members', 'edit members');

        $this->actingAs($user)->get(route('members.create'))->assertForbidden();
        $this->add($user, $this->minimum())->assertForbidden();

        $this->assertSame(0, Member::count());
    }

    // ── Edit (see also MemberEditFormTest) ───────────────────────

    public function test_the_edit_page_shows_the_current_values(): void
    {
        $member = $this->member(['phone' => '0247654321', 'occupation' => 'Nurse', 'residential_address' => '3 Sample Road']);

        $this->actingAs($this->staff('edit members'))->get(route('members.edit', $member))
            ->assertOk()
            ->assertSee('value="0247654321"', false)
            ->assertSee('value="Nurse"', false)
            ->assertSee('3 Sample Road');
    }

    public function test_saving_without_a_new_file_keeps_the_photo(): void
    {
        $member = $this->member(['photo' => 'members/ama.jpg']);

        $this->actingAs($this->staff('edit members'))
            ->put(route('members.update', $member), ['first_name' => 'Ama', 'last_name' => 'Mensah', 'occupation' => 'Nurse'])
            ->assertSessionHasNoErrors();

        $this->assertSame(['members/ama.jpg', 'Nurse'], [$member->refresh()->photo, $member->occupation]);
    }

    public function test_do_not_send_sms_can_be_turned_on_and_off(): void
    {
        $member = $this->member();
        $user = $this->staff('edit members');
        $base = ['first_name' => 'Ama', 'last_name' => 'Mensah'];

        $this->actingAs($user)->put(route('members.update', $member), $base + ['sms_opt_out' => '1']);
        $this->assertTrue($member->refresh()->sms_opt_out);
        $this->assertNotNull($member->sms_opted_out_at);

        $this->actingAs($user)->put(route('members.update', $member), $base + ['sms_opt_out' => '0']);
        $this->assertFalse($member->refresh()->sms_opt_out);
        $this->assertNull($member->sms_opted_out_at);
    }

    public function test_a_file_that_is_not_a_picture_is_refused_on_edit(): void
    {
        $member = $this->member();

        $this->actingAs($this->staff('edit members'))->from(route('members.edit', $member))
            ->put(route('members.update', $member), [
                'first_name' => 'Ama', 'last_name' => 'Mensah',
                'photo' => UploadedFile::fake()->create('letter.pdf', 20, 'application/pdf'),
            ])
            ->assertSessionHasErrors('photo');

        $this->assertNull($member->refresh()->photo);
    }

    public function test_editing_needs_the_edit_permission(): void
    {
        $member = $this->member();
        $user = $this->staff('view members', 'create members');

        $this->actingAs($user)->get(route('members.edit', $member))->assertForbidden();
        $this->actingAs($user)
            ->put(route('members.update', $member), ['first_name' => 'Changed', 'last_name' => 'Mensah'])
            ->assertForbidden();

        $this->assertSame('Ama', $member->refresh()->first_name);
    }

    // ── Delete ───────────────────────────────────────────────────

    public function test_deleting_a_member_is_a_soft_delete_that_removes_relationship_links(): void
    {
        $member = $this->member();
        $other = $this->member(['first_name' => 'Kojo', 'gender' => 'Male']);
        MemberRelationship::create(['member_id' => $member->id, 'related_member_id' => $other->id, 'relationship_type' => 'sibling']);

        $this->actingAs($this->staff('delete members'))->delete(route('members.destroy', $member))
            ->assertRedirect(route('members.index'))
            ->assertSessionHas('success', 'Member Ama Mensah deleted.');

        $this->assertSoftDeleted($member);
        $this->assertSame(0, MemberRelationship::count());
    }

    // ── List filters ─────────────────────────────────────────────

    /** @return list<string> the first names on the list, sorted */
    private function listed(array $query): array
    {
        $page = $this->actingAs($this->staff('view members'))->get(route('members.index', $query))->assertOk();
        $names = $page->viewData('members')->getCollection()->pluck('first_name')->all();
        sort($names);

        return $names;
    }

    private function threeMembers(): void
    {
        $this->member([
            'first_name' => 'Abena', 'last_name' => 'Asante', 'phone' => '0241111111',
            'email' => 'abena@example.test',
        ]);
        $this->member([
            'first_name' => 'Kofi', 'last_name' => 'Boateng', 'gender' => 'Male', 'phone' => '0242222222',
            'membership_status' => 'Inactive', 'member_type' => 'Associate',
        ]);
        $this->member([
            'first_name' => 'Yaa', 'last_name' => 'Darko', 'phone' => '0243333333',
            'membership_status' => 'Visitor', 'member_type' => 'Visitor',
        ]);
    }

    public static function filters(): array
    {
        return [
            'no filter'     => [[], ['Abena', 'Kofi', 'Yaa']],
            'status'        => [['status' => 'Inactive'], ['Kofi']],
            'gender'        => [['gender' => 'Female'], ['Abena', 'Yaa']],
            'member type'   => [['member_type' => 'Visitor'], ['Yaa']],
            'combined'      => [['gender' => 'Female', 'status' => 'Active'], ['Abena']],
            'first name'    => [['search' => 'aben'], ['Abena']],
            'last name'     => [['search' => 'Boateng'], ['Kofi']],
            'email'         => [['search' => 'abena@example'], ['Abena']],
            'phone'         => [['search' => '0243333333'], ['Yaa']],
            'nothing found' => [['search' => 'zzzz'], []],
            'search within a filter' => [['search' => '024', 'gender' => 'Male'], ['Kofi']],
        ];
    }

    #[DataProvider('filters')]
    public function test_the_list_filters(array $query, array $expected): void
    {
        $this->threeMembers();

        $this->assertSame($expected, $this->listed($query));
    }

    public function test_the_list_can_be_searched_by_member_id(): void
    {
        $this->threeMembers();
        $code = Member::where('first_name', 'Kofi')->value('member_id');

        $this->assertSame(['Kofi'], $this->listed(['search' => $code]));
    }

    public function test_the_list_shows_twenty_a_page_counts_by_status_and_hides_deleted_members(): void
    {
        foreach (range(1, 22) as $i) {
            $this->member(['first_name' => "Member{$i}"]);
        }
        $this->member(['membership_status' => 'Inactive']);
        $this->member(['membership_status' => 'Visitor']);
        $this->member(['first_name' => 'Gone'])->delete();

        $page = $this->actingAs($this->staff('view members'))->get(route('members.index'))->assertOk();

        $this->assertSame(24, $page->viewData('members')->total());
        $this->assertCount(20, $page->viewData('members')->items());
        $this->assertSame(['total' => 24, 'active' => 22, 'visitors' => 1, 'inactive' => 1], $page->viewData('stats'));
        $this->assertNotContains('Gone', $page->viewData('members')->getCollection()->pluck('first_name'));
    }

    // ── Profile page ─────────────────────────────────────────────

    public function test_the_profile_page_shows_the_members_details(): void
    {
        $member = $this->member([
            'phone' => '0247654321', 'alt_phone' => '0551112222', 'email' => 'ama@example.test',
            'date_of_birth' => '1990-04-12', 'marital_status' => 'Married',
            'occupation' => 'Nurse', 'employer' => 'Example Clinic',
            'residential_address' => '3 Sample Road', 'digital_address' => 'GA-000-1111',
            'emergency_contact_name' => 'Kofi Sample', 'emergency_contact_phone' => '0200000000',
            'date_joined' => '2015-01-18', 'date_baptized' => '2016-06-05',
        ]);

        $page = $this->actingAs($this->staff('view members'))->get(route('members.show', $member))->assertOk();

        foreach ([
            $member->member_id, '0247654321', '0551112222', 'ama@example.test', 'Married', 'Nurse', 'Example Clinic',
            '3 Sample Road', 'GA-000-1111', 'Kofi Sample', '0200000000', 'Jan 18, 2015', 'Jun 05, 2016', 'Allowed',
        ] as $shown) {
            $page->assertSee($shown);
        }
    }

    public function test_the_profile_page_opens_for_a_member_with_a_photo(): void
    {
        $member = $this->member(['photo' => 'members/ama.jpg']);

        $this->actingAs($this->staff('view members'))->get(route('members.show', $member))->assertOk();
    }

    public function test_the_list_and_profile_need_the_view_permission(): void
    {
        $member = $this->member();
        $user = $this->staff('edit members');

        $this->actingAs($user)->get(route('members.index'))->assertForbidden();
        $this->actingAs($user)->get(route('members.show', $member))->assertForbidden();
    }
}
