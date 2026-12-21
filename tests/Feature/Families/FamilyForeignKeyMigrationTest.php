<?php

namespace Tests\Feature\Families;

use App\Models\Family;
use App\Models\Member;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Migration 2026_12_21_120000_add_family_foreign_key_to_members. */
class FamilyForeignKeyMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_21_120000_add_family_foreign_key_to_members.php');
    }

    private function member(array $more = []): Member
    {
        return Member::create($more + [
            'first_name' => 'Ama', 'last_name' => 'Mensah', 'gender' => 'Female',
            'membership_status' => 'Active', 'member_type' => 'Full Member',
        ]);
    }

    public function test_the_link_stops_a_member_pointing_at_a_family_that_does_not_exist(): void
    {
        $this->expectException(\Illuminate\Database\QueryException::class);

        $this->member(['family_id' => 99999]);
    }

    public function test_deleting_a_family_empties_the_family_of_members_left_in_it_and_keeps_the_members(): void
    {
        $family = Family::create(['family_name' => 'Mensah Family']);
        $living = $this->member(['family_id' => $family->id, 'family_role' => 'Head']);
        $gone = $this->member(['first_name' => 'Yaw', 'family_id' => $family->id]);
        $gone->delete();   // soft-deleted, still points at the family

        DB::table('families')->where('id', $family->id)->delete();

        $this->assertNull($living->fresh()->family_id);
        $this->assertSame('Head', $living->fresh()->family_role);
        $this->assertNull(Member::withTrashed()->find($gone->id)->family_id);
        $this->assertSame(2, Member::withTrashed()->count());
    }

    public function test_it_empties_dead_family_ids_and_leaves_live_ones_and_everything_else_alone(): void
    {
        $family = Family::create(['family_name' => 'Mensah Family']);
        $migration = $this->migration();
        $migration->down();   // the state live is in: no link

        $good = $this->member(['family_id' => $family->id, 'phone' => '0244111222']);
        $none = $this->member(['first_name' => 'Kofi']);
        $dead = $this->member(['first_name' => 'Esi', 'family_id' => 99999, 'family_role' => 'Child', 'phone' => '0244333444']);

        $migration->up();

        $this->assertSame($family->id, (int) $good->fresh()->family_id);
        $this->assertNull($none->fresh()->family_id);
        $this->assertNull($dead->fresh()->family_id);
        $this->assertSame(['Child', '0244333444'], [$dead->fresh()->family_role, $dead->fresh()->phone]);
        $this->assertSame(3, Member::count());
    }

    public function test_it_changes_nothing_when_there_are_no_families_and_it_can_be_rolled_back_and_re_run(): void
    {
        $migration = $this->migration();
        $migration->down();
        $member = $this->member();
        $before = DB::table('members')->get()->toArray();

        $migration->up();
        $this->assertEquals($before, DB::table('members')->get()->toArray());

        $migration->down();
        $this->member(['first_name' => 'Yaw', 'family_id' => 12345]);   // no link, so this is allowed again
        $migration->up();
        $this->assertNull(Member::where('first_name', 'Yaw')->first()->family_id);
        $this->assertNotNull($member->fresh());
    }
}
