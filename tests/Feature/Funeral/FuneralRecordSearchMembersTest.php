<?php

namespace Tests\Feature\Funeral;

use App\Models\Member;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Stage 3b: /funeral/record also finds church members who have no funeral record (by NAME only), and what each role sees
 * when it picks one. "Today" is 15 Jan 2027.
 */
class FuneralRecordSearchMembersTest extends TestCase
{
    use FuneralFixtures;
    use RefreshDatabase;

    private const NOT_LISTED = 'Not on the funeral list yet, or not linked. Ask the Funeral Officer to check.';

    private int $churchNo = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-01-15 10:00:00');
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function as(string $role): User
    {
        return User::factory()->create(['name' => 'Zz '.$role])->assignRole($role);
    }

    private function church(array $o = []): Member
    {
        $this->churchNo++;

        return Member::create($o + ['first_name' => 'Zzmix', 'last_name' => 'Person'.$this->churchNo, 'membership_status' => 'Active']);
    }

    private function search(string $q, string $role = 'Finance Officer')
    {
        return $this->actingAs($this->as($role))->get(route('funeral.record', ['q' => $q]));
    }

    public function test_it_finds_church_members_with_no_funeral_record_by_name(): void
    {
        $m = $this->church(['first_name' => 'Zzabena', 'last_name' => 'Unlisted', 'membership_status' => 'Visitor']);

        $page = $this->search('Zzabena Unl')->assertOk();

        $page->assertSee('Zzabena Unlisted')->assertSee('Visitor')->assertSee('href="'.route('funeral.record', ['person' => $m->id]).'"', false);
        $this->assertSame([$m->id], array_column($page->viewData('results'), 'person'));
    }

    public function test_the_first_name_alone_and_the_last_name_alone_both_find_them(): void
    {
        $this->church(['first_name' => 'Zzabena', 'last_name' => 'Unlisted']);

        $this->search('abena')->assertSee('Zzabena Unlisted');
        $this->search('unlisted')->assertSee('Zzabena Unlisted');
    }

    public function test_it_never_matches_phone_member_id_or_envelope_number(): void
    {
        $m = $this->church(['first_name' => 'Zzabena', 'last_name' => 'Hidden', 'phone' => '0241112233', 'envelope_number' => 'ENV-ZZ-77']);

        foreach (['0241112233', '241112233', 'ENV-ZZ-77', $m->member_id] as $q) {
            $this->search($q)->assertDontSee('Zzabena Hidden');
        }
    }

    public function test_results_show_no_phone_no_member_id_and_no_envelope_number(): void
    {
        $m = $this->church(['first_name' => 'Zzabena', 'last_name' => 'Private', 'phone' => '0241112233', 'alt_phone' => '0249998877', 'envelope_number' => 'ENV-ZZ-78', 'email' => 'zzprivate@example.test']);

        $html = $this->search('Zzabena Private')->assertSee('Zzabena Private')->getContent();

        foreach (['0241112233', '0249998877', 'ENV-ZZ-78', 'zzprivate@example.test', (string) $m->member_id] as $secret) {
            $this->assertStringNotContainsString($secret, $html);
        }
    }

    public function test_a_member_who_has_a_funeral_record_is_listed_once_as_the_record(): void
    {
        $m = $this->church(['first_name' => 'Zzabena', 'last_name' => 'Listed']);
        $fm = $this->membership(['funeral_member_no' => 7001, 'member_id' => $m->id, 'full_name' => 'Zz Old Spelling']);

        $page = $this->search('Zzabena Listed');

        $results = $page->viewData('results');
        $this->assertCount(1, $results);
        $this->assertSame($fm->id, $results[0]['id']);
        $this->assertArrayNotHasKey('person', $results[0]);
        $page->assertSee('href="'.route('funeral.record', ['m' => $fm->id]).'"', false);
    }

    public function test_funeral_records_come_first_and_the_total_is_capped_at_ten(): void
    {
        foreach (range(1, 6) as $i) {
            $this->membership(['funeral_member_no' => 7000 + $i, 'full_name' => 'Zzmix Onlist '.$i]);
        }
        foreach (range(1, 8) as $i) {
            $this->church(['first_name' => 'Zzmix', 'last_name' => 'Offlist'.$i]);
        }

        $results = $this->search('Zzmix')->viewData('results');

        $this->assertCount(10, $results);
        $this->assertSame(array_fill(0, 6, true), array_map(fn ($r) => isset($r['id']), array_slice($results, 0, 6)));
        $this->assertSame(array_fill(0, 4, true), array_map(fn ($r) => isset($r['person']), array_slice($results, 6)));
    }

    public function test_deleted_members_are_not_found_and_deceased_ones_show_their_status(): void
    {
        $gone = $this->church(['first_name' => 'Zzgone', 'last_name' => 'Deleted']);
        $gone->delete();
        $this->church(['first_name' => 'Zzgone', 'last_name' => 'Departed', 'membership_status' => 'Deceased']);

        $this->search('Zzgone')->assertDontSee('Zzgone Deleted')->assertSee('Zzgone Departed')->assertSee('Deceased');
    }

    public function test_a_number_search_still_finds_only_funeral_records(): void
    {
        $this->membership(['funeral_member_no' => 7001, 'full_name' => 'Zz Numbered']);
        $this->church(['first_name' => 'Zz7001', 'last_name' => 'Digits']);

        $results = $this->search('7001')->viewData('results');

        $this->assertCount(1, $results);
        $this->assertSame(7001, $results[0]['no']);
    }

    // ── picking a church member with no funeral record ──────────────────────

    public function test_a_funeral_officer_sees_the_enrol_button(): void
    {
        $m = $this->church(['first_name' => 'Zzabena', 'last_name' => 'Pickme', 'membership_status' => 'Inactive']);

        $this->actingAs($this->as('Funeral Officer'))->get(route('funeral.record', ['person' => $m->id]))->assertOk()
            ->assertSee('Zzabena Pickme')->assertSee('Inactive')->assertDontSee(self::NOT_LISTED)->assertDontSee('name="amount"', false)
            ->assertSee('href="'.route('funeral.enrol.preview', ['person' => $m->id]).'"', false);
    }

    public function test_a_deceased_member_cannot_be_enrolled_from_the_screen(): void
    {
        $m = $this->church(['membership_status' => 'Deceased']);

        $this->actingAs($this->as('Funeral Officer'))->get(route('funeral.record', ['person' => $m->id]))->assertOk()
            ->assertSee('cannot be enrolled')->assertDontSee('href="'.route('funeral.enrol.preview', ['person' => $m->id]).'"', false);
    }

    public function test_a_finance_officer_gets_only_the_plain_message(): void
    {
        $m = $this->church(['first_name' => 'Zzabena', 'last_name' => 'Financeview', 'phone' => '0241112233']);
        $this->membership(['funeral_member_no' => 5555, 'full_name' => 'Zzabena Financeview']);     // an unlinked look-alike: must not be hinted at

        $page = $this->actingAs($this->as('Finance Officer'))->get(route('funeral.record', ['person' => $m->id]))->assertOk();

        $page->assertSee('Zzabena Financeview')->assertSee(self::NOT_LISTED)
            ->assertDontSee('name="amount"', false)->assertDontSee('Save payment')->assertDontSee('Preview')
            ->assertDontSee('5555')->assertDontSee('0241112233')->assertDontSee($m->member_id);
        $html = $page->getContent();
        $this->assertStringNotContainsString(route('funeral.enrol.preview'), $html);
        $this->assertStringNotContainsString('/funeral/'.DB::table('funeral_memberships')->value('id'), $html);
        $this->assertStringNotContainsString('Enrol', $html);
    }

    public function test_a_member_who_has_a_record_goes_to_the_record_screen_for_it(): void
    {
        $m = $this->church();
        $fm = $this->membership(['funeral_member_no' => 7001, 'member_id' => $m->id]);

        $this->actingAs($this->as('Finance Officer'))->get(route('funeral.record', ['person' => $m->id]))->assertRedirect(route('funeral.record', ['m' => $fm->id]));
    }

    public function test_a_missing_deleted_or_garbage_person_is_not_found(): void
    {
        $gone = $this->church();
        $gone->delete();
        $user = $this->as('Funeral Officer');

        foreach ([(string) $gone->id, '999999', 'abc', '99999999999999999999', '1 OR 1=1'] as $bad) {
            $this->actingAs($user)->get(route('funeral.record', ['person' => $bad]))->assertOk()->assertSee('That member was not found.');
        }
        $this->actingAs($user)->get(route('funeral.record', ['person' => ['1']]))->assertOk();
    }

    public function test_searching_and_picking_write_nothing_and_cost_a_flat_number_of_queries(): void
    {
        $user = $this->as('Finance Officer');
        foreach (range(1, 3) as $i) {
            $this->church(['first_name' => 'Zzfew', 'last_name' => 'Row'.$i]);
        }
        foreach (range(1, 9) as $i) {
            $this->church(['first_name' => 'Zzmany', 'last_name' => 'Row'.$i]);
        }
        $one = $this->church(['first_name' => 'Zzone', 'last_name' => 'Target']);
        $this->actingAs($user)->get(route('funeral.record'));
        $tables = ['funeral_memberships', 'funeral_changes', 'member_changes', 'members'];
        $before = array_map(fn ($t) => DB::table($t)->count(), $tables);

        $count = function (array $query) use ($user) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($user)->get(route('funeral.record', $query))->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };

        $this->assertSame($count(['q' => 'Zzfew']), $count(['q' => 'Zzmany']));
        $this->assertLessThanOrEqual(12, $count(['person' => $one->id]));
        $this->assertSame($before, array_map(fn ($t) => DB::table($t)->count(), $tables));
    }
}
