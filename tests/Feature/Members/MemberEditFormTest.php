<?php

namespace Tests\Feature\Members;

use App\Models\Family;
use App\Models\Member;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Everything typed into the member edit form must be saved. */
class MemberEditFormTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->staff = User::factory()->create();
        $this->staff->givePermissionTo(Permission::findOrCreate('edit members', 'web'));
    }

    private function member(array $more = []): Member
    {
        return Member::create($more + [
            'first_name' => 'Ama', 'last_name' => 'Mensah', 'gender' => 'Female',
            'email' => 'ama@example.test', 'membership_status' => 'Active', 'member_type' => 'Full Member',
        ]);
    }

    /** What the edit page submits for a member, with every field filled in. */
    private function fullForm(): array
    {
        return [
            'first_name'              => 'Akosua',
            'last_name'               => 'Owusu',
            'other_name'              => 'Serwaa',
            'gender'                  => 'Female',
            'date_of_birth'           => '1990-04-12',
            'marital_status'          => 'Married',
            'occupation'              => 'Teacher',
            'employer'                => 'Example School',
            'photo'                   => UploadedFile::fake()->image('face.jpg'),
            'phone'                   => '0241234567',
            'alt_phone'               => '0551234567',
            'email'                   => 'akosua@example.test',
            'residential_address'     => '12 Example Street',
            'digital_address'         => 'GA-123-4567',
            'emergency_contact_name'  => 'Kofi Owusu',
            'emergency_contact_phone' => '0201234567',
            'membership_status'       => 'Inactive',
            'member_type'             => 'Associate',
            'date_joined'             => '2015-01-18',
            'date_baptized'           => '2016-06-05',
            'family_id'               => (string) Family::create(['family_name' => 'Owusu'])->id,
            'family_role'             => 'Spouse',
            'fingerprint_id'          => '42',
            'envelope_number'         => 'ENV-017',
            'sms_opt_out'             => '1',
            'notes'                   => "Sings in the choir.\nPrefers calls after 5pm.",
        ];
    }

    private function save(Member $member, array $fields): TestResponse
    {
        return $this->actingAs($this->staff)
            ->from(route('members.edit', $member))
            ->put(route('members.update', $member), $fields);
    }

    public function test_the_test_form_covers_every_field_on_the_edit_page(): void
    {
        Storage::fake('public');
        $page = $this->actingAs($this->staff)->get(route('members.edit', $this->member()))->assertOk()->getContent();

        preg_match('#<form method="POST" action="[^"]*/members/\d+"[^>]*>(.*?)</form>#s', $page, $form);
        $this->assertNotEmpty($form, 'edit form not found');
        preg_match_all('/<(?:input|select|textarea)\b[^>]*\bname="([a-z_]+)"/', $form[1], $names);

        $this->assertEqualsCanonicalizing(
            array_keys($this->fullForm()),
            array_values(array_diff(array_unique($names[1]), ['_token', '_method', 'new_family_name'])),   // the new-family box is not a stored field: NewFamilyBoxTest covers it
        );
    }

    public function test_every_field_on_the_edit_form_is_saved(): void
    {
        Storage::fake('local');
        $member = $this->member();
        $form = $this->fullForm();

        $this->save($member, $form)->assertSessionHasNoErrors()->assertRedirect(route('members.show', $member));

        $member->refresh();
        $saved = [];
        $expected = [];
        foreach (array_diff_key($form, ['photo' => 1]) as $field => $value) {
            $stored = $member->{$field};
            $saved[$field] = $stored instanceof \DateTimeInterface ? $stored->format('Y-m-d') : (string) $stored;
            $expected[$field] = $value;
        }
        $this->assertSame($expected, $saved);
        $this->assertNotNull($member->photo);
        Storage::disk('local')->assertExists($member->photo);
    }

    public static function leavingStatuses(): array
    {
        return ['Deceased' => ['Deceased'], 'Transferred' => ['Transferred']];
    }

    #[DataProvider('leavingStatuses')]
    public function test_marking_a_member_as_left_is_saved(string $status): void
    {
        $member = $this->member();

        $this->save($member, ['first_name' => 'Ama', 'last_name' => 'Mensah', 'membership_status' => $status])
            ->assertSessionHasNoErrors();

        $this->assertSame($status, $member->refresh()->membership_status);
    }

    public static function badStatuses(): array
    {
        return ['not offered' => ['Suspended'], 'blank' => ['']];
    }

    #[DataProvider('badStatuses')]
    public function test_a_status_the_form_does_not_offer_is_a_form_error(string $status): void
    {
        $member = $this->member();

        $this->save($member, ['first_name' => 'Ama', 'last_name' => 'Mensah', 'membership_status' => $status])
            ->assertRedirect(route('members.edit', $member))
            ->assertSessionHasErrors('membership_status');

        $this->assertSame('Active', $member->refresh()->membership_status);
    }

    public function test_saving_without_changing_the_email_works(): void
    {
        $member = $this->member();

        $this->save($member, ['first_name' => 'Ama', 'last_name' => 'Mensah', 'email' => 'ama@example.test', 'notes' => 'Updated'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('members.show', $member));

        $this->assertSame(['ama@example.test', 'Updated'], [$member->refresh()->email, $member->notes]);
    }

    public function test_another_members_email_is_a_form_error_not_a_server_error(): void
    {
        $member = $this->member();
        $this->member(['first_name' => 'Yaw', 'email' => 'yaw@example.test']);
        $this->member(['first_name' => 'Gone', 'email' => 'gone@example.test'])->delete();   // still holds the address

        foreach (['yaw@example.test', 'YAW@example.test', 'gone@example.test'] as $taken) {
            $this->save($member, ['first_name' => 'Ama', 'last_name' => 'Mensah', 'email' => $taken])
                ->assertRedirect(route('members.edit', $member))
                ->assertSessionHasErrors('email');
        }

        $this->assertSame('ama@example.test', $member->refresh()->email);
    }

    public function test_a_member_with_a_long_emergency_phone_can_still_be_saved(): void
    {
        $long = '0241234567 / 0551234567 (aunt)';
        $this->assertGreaterThan(20, strlen($long));
        $member = $this->member(['emergency_contact_phone' => $long]);

        // Unchanged, with another edit…
        $this->save($member, ['first_name' => 'Ama', 'last_name' => 'Mensah', 'emergency_contact_phone' => $long, 'occupation' => 'Nurse'])
            ->assertSessionHasNoErrors();
        $this->assertSame([$long, 'Nurse'], [$member->refresh()->emergency_contact_phone, $member->occupation]);

        // …and changed to another long value.
        $this->save($member, ['first_name' => 'Ama', 'last_name' => 'Mensah', 'emergency_contact_phone' => $long . ' new'])
            ->assertSessionHasNoErrors();
        $this->assertSame($long . ' new', $member->refresh()->emergency_contact_phone);
    }
}
