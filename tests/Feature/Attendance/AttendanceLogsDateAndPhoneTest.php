<?php

namespace Tests\Feature\Attendance;

use App\Models\AttendanceLog;
use App\Models\ChurchService;
use App\Models\Member;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AttendanceLogsDateAndPhoneTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, int> */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->actingAs(User::factory()->create()->assignRole('Super Admin'));

        $ama = Member::create(['first_name' => 'Ama', 'last_name' => 'Boateng', 'phone' => '024 400 0111', 'alt_phone' => '0277999888', 'emergency_contact_phone' => '0555123123']);
        foreach ([
            'before'        => ['2026-12-05', 'Present'],
            'sunday-first'  => ['2026-12-06', 'Present'],
            'sunday-second' => ['2026-12-06', 'Late'],
            'midweek'       => ['2026-12-09', 'Present'],
            'after'         => ['2026-12-13', 'Present'],
        ] as $key => [$date, $status]) {
            $service = ChurchService::create(['name' => $key, 'service_date' => $date, 'start_time' => '08:00']);
            $this->ids[$key] = AttendanceLog::create(['church_service_id' => $service->id, 'member_id' => $ama->id, 'status' => $status])->id;
        }
    }

    private function assertLists(array $keys, array $query): void
    {
        $logs = $this->get(route('attendance.index', $query))->assertOk()->viewData('logs');
        $this->assertEqualsCanonicalizing(array_map(fn ($k) => $this->ids[$k], $keys), collect($logs->items())->pluck('id')->all());
    }

    public function test_the_same_date_in_both_boxes_gives_every_service_that_day(): void
    {
        $this->assertLists(['sunday-first', 'sunday-second'], ['from' => '2026-12-06', 'to' => '2026-12-06']);
    }

    public function test_both_end_days_are_included_and_either_end_may_be_open(): void
    {
        $this->assertLists(['sunday-first', 'sunday-second', 'midweek'], ['from' => '2026-12-06', 'to' => '2026-12-09']);
        $this->assertLists(['midweek', 'after'], ['from' => '2026-12-09']);
        $this->assertLists(['before', 'sunday-first', 'sunday-second'], ['to' => '2026-12-06']);
        $this->assertLists(['before', 'sunday-first', 'sunday-second', 'midweek', 'after'], ['from' => '', 'to' => '']);
    }

    public function test_dates_combine_with_the_other_filters(): void
    {
        $this->assertLists(['sunday-second'], ['from' => '2026-12-06', 'to' => '2026-12-06', 'status' => 'Late']);
    }

    public function test_dates_that_cannot_be_used_list_nothing_and_say_why(): void
    {
        foreach ([
            [['from' => '2026-12-09', 'to' => '2026-12-06'], 'The From date is after the To date.'],
            [['from' => '2026-02-31'], 'The From date is not a valid date.'],
            [['to' => 'sunday'], 'The To date is not a valid date.'],
            [['from' => ['x']], 'The From date is not a valid date.'],
        ] as [$query, $message]) {
            $this->assertLists([], $query);
            $this->get(route('attendance.index', $query))->assertSee($message);
        }
    }

    public function test_the_phone_is_a_tap_to_call_link_in_its_column_and_under_the_member_id(): void
    {
        $html = $this->get(route('attendance.index', ['from' => '2026-12-09', 'to' => '2026-12-09']))
            ->assertOk()->assertSee('<th class="att-phone-col">Phone</th>', false)->getContent();

        $this->assertSame(2, substr_count($html, 'href="tel:0244000111">024 400 0111</a>'));
        $this->assertStringContainsString('class="att-phone-inline"><a', $html);
        // Only the main number.
        $this->assertStringNotContainsString('0277999888', $html);
        $this->assertStringNotContainsString('0555123123', $html);
    }

    public function test_a_member_with_no_number_gets_a_dash_and_no_link(): void
    {
        Member::query()->update(['phone' => null]);

        $html = $this->get(route('attendance.index'))->assertOk()->getContent();
        $this->assertStringNotContainsString('href="tel:', $html);
        $this->assertMatchesRegularExpression('/<td class="att-phone-col"[^>]*>\s*—\s*<\/td>/', $html);
    }

    public function test_every_role_that_can_open_the_page_sees_the_number(): void
    {
        foreach (['Pastor', 'HOD', 'Cell Leader', 'Data Entry', 'Usher', 'Office Staff'] as $role) {
            $this->actingAs(User::factory()->create()->assignRole($role))
                ->get(route('attendance.index'))->assertOk()->assertSee('024 400 0111');
        }
    }
}
