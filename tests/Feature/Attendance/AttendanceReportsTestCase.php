<?php

namespace Tests\Feature\Attendance;

use App\Models\AttendanceLog;
use App\Models\CellGroup;
use App\Models\CellGroupMember;
use App\Models\ChurchService;
use App\Models\Member;
use App\Models\Visitor;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The shared fixture of the attendance report tests. Today is Tuesday 2026-12-08.
 *
 * Sundays:  8 Nov   First (07:00) and "2nd Service" (10:00), no records  -> no data
 *           15 Nov  First and Second, no records                         -> no data
 *           22 Nov  First, Second, and a Youth Rally (14:00)
 *           29 Nov  First, Second, and a CANCELLED special service
 *           6 Dec   one Joint Service (09:00)
 *           13 Dec  First and Second, in the future (never listed)
 * Also a Wednesday midweek service on 25 Nov (never listed).
 *
 * Members (unique people per Sunday in brackets: 22 Nov 8, 29 Nov 5, 6 Dec 6):
 *   A Regular      22 First, 29 First, 6 Dec Late
 *   B TwoServices  22 First AND 22 Second (one person), nothing after
 *   C Gone         22 First, then removed from the list
 *   D AbsentMark   22 First, 29 marked Absent, 6 Dec
 *   F NoFinger     no fingerprint id; manual marks 29 First and 6 Dec
 *   G Inactive     Inactive member: 22 and 29
 *   H MissedOne    22 and 29 (has an Active and an Inactive cell group, and phones)
 *   I MissedTwo    22 only
 *   J Never        no records, no fingerprint id
 *   L Newcomer     first record 6 Dec
 *   M JoinedLate   date_joined 29 Nov: 29 Second, 6 Dec
 *   O OtherService 22 Youth Rally only
 *   P CancelledOnly only a record on the cancelled service
 *   V VisitorKind  membership_status Visitor: 6 Dec
 * plus a Visitor row (no member record, never in any report).
 */
abstract class AttendanceReportsTestCase extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, ChurchService> */
    protected array $svc = [];

    /** @var array<string, Member> */
    protected array $m = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-08 10:00:00'));
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->buildFixture();
    }

    protected function service(string $key, string $name, string $date, string $start, string $status = 'Completed'): ChurchService
    {
        return $this->svc[$key] = ChurchService::create([
            'name' => $name, 'service_type' => 'Sunday Service', 'service_date' => $date,
            'start_time' => $start . ':00', 'status' => $status, 'biometric_enabled' => true,
        ]);
    }

    protected function member(string $key, string $first, array $attrs = []): Member
    {
        static $n = 0;

        return $this->m[$key] = Member::create($attrs + [
            'first_name' => $first, 'last_name' => 'Tester', 'gender' => 'Male', 'membership_status' => 'Active',
            'member_id' => 'T-' . str_pad((string) ++$n, 4, '0', STR_PAD_LEFT) . '-' . $key,
            'fingerprint_id' => 100 + $n,
        ]);
    }

    protected function log(string $member, string $service, string $status = 'Present', string $method = 'Biometric'): AttendanceLog
    {
        return AttendanceLog::create([
            'church_service_id' => $this->svc[$service]->id, 'member_id' => $this->m[$member]->id,
            'status' => $status, 'check_in_method' => $method, 'check_in_time' => Carbon::parse('2026-11-22 08:00:00'),
        ]);
    }

    private function buildFixture(): void
    {
        $this->service('n08a', 'Sunday Service', '2026-11-08', '07:00');
        $this->service('n08b', '2nd Service', '2026-11-08', '10:00');
        $this->service('n15a', 'Sunday First Service', '2026-11-15', '07:00');
        $this->service('n15b', 'Sunday Second Service', '2026-11-15', '09:30');
        $this->service('n22a', 'Sunday First Service', '2026-11-22', '07:00');
        $this->service('n22b', 'Sunday Second Service', '2026-11-22', '09:30');
        $this->service('n22o', 'Youth Rally', '2026-11-22', '14:00');
        $this->service('n29a', 'Sunday First Service', '2026-11-29', '07:00');
        $this->service('n29b', 'Sunday Second Service', '2026-11-29', '09:30');
        $this->service('n29x', 'Special Thanksgiving', '2026-11-29', '11:00', 'Cancelled');
        $this->service('d06', 'Joint Service', '2026-12-06', '09:00');
        $this->service('d13a', 'Sunday First Service', '2026-12-13', '07:00', 'Scheduled');
        $this->service('d13b', 'Sunday Second Service', '2026-12-13', '09:30', 'Scheduled');
        $this->service('mid', 'Midweek Service', '2026-11-25', '18:00');

        $this->member('A', 'Regular');
        $this->member('B', 'TwoServices');
        $this->member('C', 'Gone');
        $this->member('D', 'AbsentMark');
        $this->member('F', 'NoFinger', ['fingerprint_id' => null]);
        $this->member('G', 'Inactive', ['membership_status' => 'Inactive']);
        $this->member('H', 'MissedOne', ['phone' => '0240000001', 'alt_phone' => '0200000001']);
        $this->member('I', 'MissedTwo');
        $this->member('J', 'Never', ['fingerprint_id' => null]);
        $this->member('L', 'Newcomer');
        $this->member('M', 'JoinedLate', ['date_joined' => '2026-11-29']);
        $this->member('O', 'OtherService');
        $this->member('P', 'CancelledOnly');
        $this->member('V', 'VisitorKind', ['membership_status' => 'Visitor']);
        Visitor::create(['first_name' => 'Walk', 'last_name' => 'In', 'visit_date' => '2026-12-06']);

        // 22 Nov
        $this->log('A', 'n22a');
        $this->log('B', 'n22a');
        $this->log('B', 'n22b', 'Late');
        $this->log('C', 'n22a');
        $this->log('D', 'n22a');
        $this->log('G', 'n22a');
        $this->log('H', 'n22a');
        $this->log('I', 'n22a', 'Late');
        $this->log('O', 'n22o');
        // 29 Nov
        $this->log('A', 'n29a');
        $this->log('D', 'n29a', 'Absent', 'Manual');
        $this->log('F', 'n29a', 'Present', 'Manual');
        $this->log('G', 'n29a');
        $this->log('H', 'n29a');
        $this->log('M', 'n29b');
        $this->log('P', 'n29x');
        // 6 Dec (joint)
        $this->log('A', 'd06', 'Late');
        $this->log('D', 'd06');
        $this->log('F', 'd06', 'Present', 'Manual');
        $this->log('L', 'd06');
        $this->log('M', 'd06');
        $this->log('V', 'd06');
        // a record on a midweek service: never counted in a Sunday report
        $this->log('A', 'mid');

        $this->m['C']->delete();

        $active = CellGroup::create(['name' => 'Joy Cell', 'code' => 'JOY', 'type' => 'Cell Group', 'status' => 'Active']);
        $old = CellGroup::create(['name' => 'Old Cell', 'code' => 'OLD', 'type' => 'Cell Group', 'status' => 'Active']);
        CellGroupMember::create(['cell_group_id' => $active->id, 'member_id' => $this->m['H']->id, 'status' => 'Active']);
        CellGroupMember::create(['cell_group_id' => $old->id, 'member_id' => $this->m['H']->id, 'status' => 'Inactive']);
    }
}
