<?php

namespace Tests\Feature\Funeral;

use App\Models\FuneralMembership;
use App\Models\Member;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * The Standing column and filter on the Funeral index (linked) and the holding page. "Today" is 15 Jan 2027.
 * Standing is a separate view variable keyed by membership id; it is never set on a model.
 */
class FuneralStandingColumnTest extends TestCase
{
    use FuneralFixtures;
    use RefreshDatabase;

    private const STALE = 'which is more than a month ago. Payments made since then are not counted, so arrears may be overstated.';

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

    private function viewer(): User
    {
        $user = User::factory()->create();
        $user->givePermissionTo(Permission::findOrCreate('view funeral', 'web'));

        return $user;
    }

    private function page(string $route, array $query = [])
    {
        return $this->actingAs($this->viewer())->get(route($route, $query));
    }

    /** Records that run to 10 Jan 2027 (keeps the stale note away); its member is a holding-area member in good standing. */
    private function freshRecords(): void
    {
        $this->paidDues($this->membership(['full_name' => 'Zz Fresh Payer', 'dues_start' => '2027-01']), '2027-01', null, 'COMPLETED', 'imported', '2027-01-10');
    }

    private function linked(string $first, string $last, array $o = []): FuneralMembership
    {
        $member = Member::create(['first_name' => $first, 'last_name' => $last, 'phone' => '0249998877']);

        return $this->membership($o + ['member_id' => $member->id, 'full_name' => 'Zz Records '.$last]);
    }

    private function names($response): array
    {
        return collect($response->viewData('rows')->items())->map(fn ($r) => trim(($r->m_first ?? '').' '.($r->m_last ?? '')) ?: $r->full_name)->all();
    }

    private function insertRows(int $n, bool $linked): void
    {
        $now = now();
        $rows = [];
        for ($i = 0; $i < $n; $i++) {
            $this->fixtureNo++;
            $rows[] = ['funeral_member_no' => 5000 + $this->fixtureNo, 'full_name' => 'Zz Bulk '.$this->fixtureNo, 'is_active' => 1, 'dues_start' => '2026-11', 'created_at' => $now, 'updated_at' => $now];
        }
        DB::table('funeral_memberships')->insert($rows);
        if ($linked) {
            foreach (DB::table('funeral_memberships')->where('full_name', 'like', 'Zz Bulk%')->whereNull('member_id')->pluck('id') as $id) {
                $m = Member::create(['first_name' => 'Bulk', 'last_name' => 'Linked'.$id, 'phone' => '0241110000']);
                DB::table('funeral_memberships')->where('id', $id)->update(['member_id' => $m->id]);
            }
        }
    }

    // ── the column ──────────────────────────────────────────────────────────

    public function test_the_index_shows_a_standing_column_with_the_badge_and_the_amount_owed(): void
    {
        $this->freshRecords();
        $this->linked('Ama', 'Owing', ['dues_start' => '2026-11']);     // Nov + Dec = 20.00
        $good = $this->linked('Kofi', 'Settled');
        $this->paidDuesRange($good, '2026-01', '2026-12');

        $r = $this->page('funeral.index')->assertOk();

        $r->assertSee('Standing')->assertSee('In arrears')->assertSee('GH₵ 20.00 owed')->assertSee('In good standing');
    }

    public function test_the_holding_page_shows_the_same_column_and_keeps_what_it_showed(): void
    {
        $this->freshRecords();
        $this->membership(['full_name' => 'Zz Holding Owing', 'dues_start' => '2026-11', 'phone' => '0241234567']);

        $r = $this->page('funeral.holding')->assertOk();

        $r->assertSee('Standing')->assertSee('In arrears')->assertSee('GH₵ 20.00 owed')
            ->assertSee('Name on funeral records')->assertSee('Phone')->assertSee('Dues payments')->assertSee('Zz Holding Owing');
    }

    public function test_no_phone_number_is_added_to_the_index_and_the_standing_cell_has_none(): void
    {
        $this->freshRecords();
        $this->linked('Ama', 'Phoned', ['dues_start' => '2026-11', 'phone' => '0241112233']);

        $r = $this->page('funeral.index')->assertOk();

        $r->assertDontSee('0249998877')->assertDontSee('024 999 8877')->assertDontSee('233249998877')->assertDontSee('0241112233');
        preg_match_all('/<td class="standing-cell">(.*?)<\/td>/s', $r->getContent(), $cells);
        $this->assertNotEmpty($cells[1]);
        foreach ($cells[1] as $cell) {
            $this->assertDoesNotMatchRegularExpression('/\d{9,}/', $cell);
        }
    }

    public function test_the_standing_cell_for_each_verdict(): void
    {
        $this->freshRecords();
        $this->event();
        $this->linked('Ann', 'Nostart', ['dues_start' => null]);
        $this->linked('Rae', 'Review', ['is_active' => false]);
        $paid = $this->linked('Lee', 'Nolevy', ['dues_start' => '2026-01']);   // dues all paid, so only the missing levies show
        $this->paidDuesRange($paid, '2026-01', '2026-12');

        $r = $this->page('funeral.index')->assertOk();

        $r->assertSee('Start month needed')->assertSee('Needs review')->assertSee('Levies not calculated');
        $this->assertStringNotContainsString('GH₵ 0.00 owed', $r->getContent());
        $this->assertStringNotContainsString(' owed', preg_replace('/<th.*?<\/th>/s', '', (string) strstr($r->getContent(), '<tbody>')) ?: '');
    }

    // ── the filter ──────────────────────────────────────────────────────────

    public function test_the_filter_bar_has_the_four_standing_choices_and_keeps_the_chosen_one(): void
    {
        $this->freshRecords();

        foreach (['funeral.index', 'funeral.holding'] as $route) {
            $r = $this->page($route, ['standing' => 'good'])->assertOk();
            $r->assertSee('name="standing"', false)->assertSee('All standings')->assertSee('In arrears')->assertSee('In good standing')->assertSee('Needs attention');
            $this->assertMatchesRegularExpression('/<option value="good" selected>/', $r->getContent());
        }
    }

    public function test_the_index_filter_selects_by_standing_and_pages_the_matches(): void
    {
        $this->freshRecords();
        $this->event();
        $this->linked('Ama', 'Owing');                                    // start 2026-01 → in arrears (and no levy liabilities yet)
        $this->linked('Kofi', 'Nostart', ['dues_start' => null]);
        $this->linked('Esi', 'Review', ['is_active' => false]);

        $this->assertSame(['Ama Owing'], array_values(array_intersect($this->names($this->page('funeral.index', ['standing' => 'arrears'])), ['Ama Owing', 'Kofi Nostart', 'Esi Review'])));
        $attention = $this->names($this->page('funeral.index', ['standing' => 'attention']));
        $this->assertContains('Kofi Nostart', $attention);
        $this->assertContains('Esi Review', $attention);
        $this->assertNotContains('Ama Owing', $attention);
        $good = $this->page('funeral.index', ['standing' => 'good'])->assertOk();
        $this->assertSame(0, $good->viewData('rows')->total());
    }

    public function test_the_good_standing_filter_finds_only_those_in_good_standing(): void
    {
        $this->freshRecords();
        $good = $this->linked('Kofi', 'Settled');
        $this->paidDuesRange($good, '2026-01', '2026-12');
        $this->linked('Ama', 'Owing', ['dues_start' => '2026-11']);

        $this->assertSame(['Kofi Settled'], $this->names($this->page('funeral.index', ['standing' => 'good'])));
        $this->assertSame(['Ama Owing'], $this->names($this->page('funeral.index', ['standing' => 'arrears'])));
    }

    public function test_the_search_works_together_with_the_filter(): void
    {
        $this->freshRecords();
        $this->linked('Ama', 'Alpha', ['dues_start' => '2026-11']);
        $this->linked('Ama', 'Beta', ['dues_start' => '2026-11']);
        $good = $this->linked('Ama', 'Gamma');
        $this->paidDuesRange($good, '2026-01', '2026-12');

        $this->assertSame(['Ama Beta'], $this->names($this->page('funeral.index', ['standing' => 'arrears', 'q' => 'Beta'])));
        $this->assertSame([], $this->names($this->page('funeral.index', ['standing' => 'good', 'q' => 'Beta'])));
        $this->assertSame(['Ama Gamma'], $this->names($this->page('funeral.index', ['standing' => 'good', 'q' => 'Ama'])));
    }

    public function test_the_holding_filter_and_search_work_together(): void
    {
        $this->freshRecords();
        $this->membership(['full_name' => 'Zz Hold Alpha', 'dues_start' => '2026-11']);
        $this->membership(['full_name' => 'Zz Hold Beta', 'dues_start' => '2026-11']);
        $good = $this->membership(['full_name' => 'Zz Hold Settled']);
        $this->paidDuesRange($good, '2026-01', '2026-12');

        $this->assertEqualsCanonicalizing(['Zz Fresh Payer'], array_diff($this->names($this->page('funeral.holding', ['standing' => 'good'])), ['Zz Hold Settled']));
        $this->assertSame(['Zz Hold Beta'], $this->names($this->page('funeral.holding', ['standing' => 'arrears', 'q' => 'Beta'])));
        $this->assertSame([], $this->names($this->page('funeral.holding', ['standing' => 'attention'])));
    }

    public function test_an_odd_filter_value_means_all(): void
    {
        $this->freshRecords();
        $this->linked('Ama', 'Owing', ['dues_start' => '2026-11']);

        $this->assertSame(['Ama Owing'], $this->names($this->page('funeral.index', ['standing' => 'nonsense'])));
        $this->page('funeral.index', ['standing' => ['x']])->assertOk();
    }

    public function test_a_filtered_list_pages_in_php_at_fifty_and_keeps_the_filter_in_the_links(): void
    {
        $this->freshRecords();
        $this->insertRows(60, true);

        $first = $this->page('funeral.index', ['standing' => 'arrears'])->assertOk();
        $this->assertSame(60, $first->viewData('rows')->total());
        $this->assertCount(50, $first->viewData('rows')->items());
        $first->assertSee('standing=arrears', false);

        $second = $this->page('funeral.index', ['standing' => 'arrears', 'page' => 2])->assertOk();
        $this->assertCount(10, $second->viewData('rows')->items());
    }

    public function test_an_unfiltered_list_pages_in_sql_and_only_the_rows_shown_get_a_standing(): void
    {
        $this->freshRecords();
        $this->insertRows(60, false);

        $r = $this->page('funeral.holding')->assertOk();

        $this->assertSame(61, $r->viewData('rows')->total());
        $this->assertCount(50, $r->viewData('rows')->items());
        $this->assertCount(50, $r->viewData('standings'));
    }

    // ── the footer ──────────────────────────────────────────────────────────

    public function test_the_footer_says_what_the_records_run_to_on_both_pages(): void
    {
        $this->freshRecords();
        $this->linked('Ama', 'Owing');

        foreach (['funeral.index', 'funeral.holding'] as $route) {
            $this->page($route)->assertSee('Standing per records to 10 Jan 2027. Later payments are not counted yet.')->assertDontSee(self::STALE);
        }
    }

    public function test_the_stale_note_appears_when_the_records_stop_more_than_31_days_ago(): void
    {
        $this->paidDues($this->membership(), '2026-10');            // 11 Oct 2026
        $this->linked('Ama', 'Owing');

        foreach (['funeral.index', 'funeral.holding'] as $route) {
            $this->page($route)->assertSee('These records stop on 11 Oct 2026, '.self::STALE)->assertSee('Standing per records to 11 Oct 2026. Later payments are not counted yet.');
        }
    }

    public function test_with_nothing_imported_no_verdict_is_shown_and_it_says_so(): void
    {
        $this->linked('Ama', 'Owing');
        $this->membership(['full_name' => 'Zz Holding One']);

        foreach (['funeral.index', 'funeral.holding'] as $route) {
            $r = $this->page($route, ['standing' => 'arrears'])->assertOk();
            $r->assertSee('No funeral records have been imported yet, so no standing is shown.')
                ->assertSee('No records yet')->assertDontSee('Later payments are not counted yet.');
            preg_match_all('/<td class="standing-cell">(.*?)<\/td>/s', $r->getContent(), $cells);
            $this->assertNotEmpty($cells[1]);
            foreach ($cells[1] as $cell) {
                $this->assertStringNotContainsString('In arrears', $cell);
                $this->assertStringNotContainsString('In good standing', $cell);
                $this->assertStringNotContainsString(' owed', $cell);
            }
        }
        $this->assertSame(['Ama Owing'], $this->names($this->page('funeral.index', ['standing' => 'arrears'])));   // the filter is ignored, so nobody is hidden
    }

    // ── cost and safety ─────────────────────────────────────────────────────

    public function test_the_query_count_is_the_same_for_3_and_50_rows(): void
    {
        $this->freshRecords();
        $e = $this->event();
        $user = $this->viewer();
        $count = function (string $route, array $query = []) use ($user) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($user)->get(route($route, $query))->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        $shapes = [['funeral.index', []], ['funeral.index', ['standing' => 'arrears']], ['funeral.holding', []], ['funeral.holding', ['standing' => 'arrears']]];
        foreach ($shapes as [$route, $query]) {
            $count($route, $query);   // warm-up: the first request also loads the permission cache
        }

        $few = [];
        for ($i = 0; $i < 3; $i++) {
            $m = $this->linked('Few', "L{$i}", ['dues_start' => '2026-11']);
            $this->owes($m, $e);
            $this->paidLevy($m, $e);
        }
        foreach ($shapes as $k => [$route, $query]) {
            $few[$k] = $count($route, $query);
        }

        for ($i = 0; $i < 47; $i++) {
            $m = $this->linked('Many', "L{$i}", ['dues_start' => '2026-11']);
            $this->owes($m, $e);
            $this->paidLevy($m, $e);
        }
        foreach ($shapes as $k => [$route, $query]) {
            $this->assertSame($few[$k], $count($route, $query), "{$route} ".json_encode($query));
            $this->assertLessThanOrEqual(30, $few[$k]);
        }
    }

    public function test_viewing_writes_nothing(): void
    {
        $this->freshRecords();
        $this->linked('Ama', 'Owing');
        $user = $this->viewer();

        DB::flushQueryLog();
        DB::enableQueryLog();
        foreach ([['funeral.index', []], ['funeral.index', ['standing' => 'arrears']], ['funeral.holding', []], ['funeral.holding', ['standing' => 'good']]] as [$route, $query]) {
            $this->actingAs($user)->get(route($route, $query))->assertOk();
        }
        $writes = array_values(array_filter(array_column(DB::getQueryLog(), 'query'), fn ($q) => preg_match('/^\s*(insert|update|delete)/i', $q) && ! str_contains($q, '`sessions`')));
        DB::disableQueryLog();

        $this->assertSame([], $writes);
    }

    public function test_standing_is_a_separate_variable_and_never_set_on_a_model(): void
    {
        $this->freshRecords();
        $this->linked('Ama', 'Owing', ['dues_start' => '2026-11']);

        foreach (['funeral.index', 'funeral.holding'] as $route) {
            $r = $this->page($route)->assertOk();
            $this->assertIsArray($r->viewData('standings'));
            foreach ($r->viewData('rows')->items() as $row) {
                $this->assertArrayHasKey($row->id, $r->viewData('standings'));
                $this->assertArrayNotHasKey('standing', $row->getAttributes());
                $this->assertArrayNotHasKey('verdict', $row->getAttributes());
                $this->assertArrayNotHasKey('owed', $row->getAttributes());
            }
        }
    }

    public function test_access_is_unchanged(): void
    {
        $this->get(route('funeral.index', ['standing' => 'arrears']))->assertRedirect(route('login'));
        $finance = User::factory()->create();
        $finance->givePermissionTo(Permission::findOrCreate('record funeral payments', 'web'));
        $this->actingAs($finance)->get(route('funeral.holding', ['standing' => 'arrears']))->assertForbidden();
    }
}
