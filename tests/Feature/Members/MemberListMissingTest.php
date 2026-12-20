<?php

namespace Tests\Feature\Members;

use App\Models\Member;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** The member list's "Missing" filter, and searching by full name or a spaced phone number. */
class MemberListMissingTest extends TestCase
{
    use RefreshDatabase;

    private const KEYS = [
        'photo', 'phone', 'date_of_birth', 'address', 'occupation',
        'emergency_contact', 'date_joined', 'date_baptized', 'envelope_number',
    ];

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->staff = User::factory()->create();
        $this->staff->givePermissionTo(Permission::findOrCreate('view members', 'web'));
    }

    private function member(array $more = []): Member
    {
        return Member::create($more + [
            'first_name' => 'Ama', 'last_name' => 'Mensah', 'gender' => 'Female',
            'membership_status' => 'Active', 'member_type' => 'Full Member',
        ]);
    }

    private function complete(array $more = []): Member
    {
        return $this->member($more + [
            'first_name' => 'Full', 'photo' => 'member-photos/2026/x.jpg', 'phone' => '0240000000',
            'date_of_birth' => '1990-01-01', 'residential_address' => 'Here', 'occupation' => 'Nurse',
            'emergency_contact_name' => 'Kin', 'emergency_contact_phone' => '0200000000',
            'date_joined' => '2015-01-01', 'date_baptized' => '2016-01-01', 'envelope_number' => '1',
        ]);
    }

    private function page(array $query = [])
    {
        return $this->actingAs($this->staff)->get(route('members.index', $query))->assertOk();
    }

    /** @return list<string> */
    private function listed(array $query): array
    {
        $names = $this->page($query)->viewData('members')->getCollection()->pluck('first_name')->all();
        sort($names);

        return $names;
    }

    public static function keys(): array
    {
        return array_combine(self::KEYS, array_map(fn ($key) => [$key], self::KEYS));
    }

    #[DataProvider('keys')]
    public function test_each_choice_lists_the_active_members_missing_it(string $key): void
    {
        $this->complete();
        $this->member(['first_name' => 'Bare']);
        $this->member(['first_name' => 'Left', 'membership_status' => 'Inactive']);

        $this->assertSame(['Bare'], $this->listed(['missing' => $key, 'status' => '']));
        $this->assertSame(1, $this->page()->viewData('missingCounts')[$key]);
    }

    public function test_counts_follow_the_other_filters_and_default_to_active(): void
    {
        $this->complete();
        $this->member(['first_name' => 'Esi']);
        $this->member(['first_name' => 'Kofi', 'gender' => 'Male']);
        $this->member(['first_name' => 'Yaw', 'gender' => 'Male', 'membership_status' => 'Inactive']);
        $this->member(['first_name' => 'Gone'])->delete();

        $count = fn (array $query) => $this->page($query)->viewData('missingCounts')['photo'];

        $this->assertSame(2, $count([]));
        $this->assertSame(1, $count(['gender' => 'Male']));
        $this->assertSame(1, $count(['status' => 'Inactive']));
        $this->assertSame(3, $count(['status' => 'all']));
        $this->assertSame(['Esi', 'Kofi', 'Yaw'], $this->listed(['missing' => 'photo', 'status' => 'all']));
        $this->assertSame(['Yaw'], $this->listed(['missing' => 'photo', 'status' => 'Inactive']));
        // Without a "Missing" choice the list is as before: every status.
        $this->assertSame(['Esi', 'Full', 'Kofi', 'Yaw'], $this->listed([]));
    }

    public function test_blank_text_counts_as_missing_and_either_address_is_enough(): void
    {
        $this->complete(['first_name' => 'Digital', 'residential_address' => null, 'digital_address' => 'GA-1']);
        $this->complete(['first_name' => 'Spaces', 'occupation' => '   ']);
        $this->complete(['first_name' => 'NoNumber', 'emergency_contact_phone' => null]);

        $counts = $this->page()->viewData('missingCounts');

        $this->assertSame([0, 1, 1], [$counts['address'], $counts['occupation'], $counts['emergency_contact']]);
    }

    public function test_the_counts_come_from_one_query_and_show_in_the_dropdown(): void
    {
        $this->member();
        $this->actingAs($this->staff);

        DB::enableQueryLog();
        $page = $this->get(route('members.index'))->assertOk();
        $counting = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'SUM(CASE WHEN'));
        DB::disableQueryLog();

        $this->assertCount(1, $counting);
        $page->assertSee('Photo (1)')->assertSee('Envelope number (1)')->assertSee('Date baptised (1)');
    }

    public function test_an_unknown_choice_is_ignored(): void
    {
        $this->member(['first_name' => 'Left', 'membership_status' => 'Inactive']);

        $this->assertSame(['Left'], $this->listed(['missing' => 'notes']));
    }

    public static function searches(): array
    {
        return [
            'full name'                  => ['Ama Mensah', ['Ama']],
            'surname first'              => ['mensah ama', ['Ama']],
            'all three names'            => ['Ama Serwaa Mensah', ['Ama']],
            'other name alone'           => ['Serwaa', ['Ama']],
            'part of each'               => ['Am Men', ['Ama']],
            'words from two people'      => ['Ama Boateng', []],
            'spaced search, plain phone' => ['024 111 1111', ['Ama']],
            'plain search, spaced phone' => ['0242222222', ['Kofi']],
            'dashes'                     => ['024-222-2222', ['Kofi']],
            'alternative phone'          => ['055 333 3333', ['Kofi']],
        ];
    }

    #[DataProvider('searches')]
    public function test_search_by_full_name_and_by_phone_however_spaced(string $search, array $expected): void
    {
        $this->member(['other_name' => 'Serwaa', 'phone' => '0241111111']);
        $this->member(['first_name' => 'Kofi', 'last_name' => 'Boateng', 'gender' => 'Male', 'phone' => '024 222 2222', 'alt_phone' => '0553333333']);

        $this->assertSame($expected, $this->listed(['search' => $search]));
    }
}
