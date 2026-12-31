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
 * /funeral/arrears: who is behind, from FuneralStanding::forMany. Read-only; view funeral only.
 * "Today" is 15 Jan 2027 unless a test says otherwise.
 */
class FuneralArrearsPageTest extends TestCase
{
    use FuneralFixtures;
    use RefreshDatabase;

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

    private function user(string ...$permissions): User
    {
        $user = User::factory()->create();
        foreach ($permissions as $p) {
            $user->givePermissionTo(Permission::findOrCreate($p, 'web'));
        }

        return $user;
    }

    private function page(array $query = [], ?User $user = null)
    {
        return $this->actingAs($user ?? $this->user('view funeral'))->get(route('funeral.arrears', $query));
    }

    /** Records that run to 10 Jan 2027 (keeps the stale note away). The member it creates is in good standing. */
    private function freshRecords(): void
    {
        $this->paidDues($this->membership(['full_name' => 'Zz Fresh Payer', 'dues_start' => '2027-01']), '2027-01', null, 'COMPLETED', 'imported', '2027-01-10');
    }

    /** A holding-area member who started at $start and has paid nothing. */
    private function owing(string $name, ?string $start = '2026-11', array $o = []): FuneralMembership
    {
        return $this->membership($o + ['full_name' => $name, 'dues_start' => $start]);
    }

    private function names($response): array
    {
        return collect($response->viewData('rows')->items())->pluck('name')->all();
    }

    // ── access and the tab ──────────────────────────────────────────────────

    public function test_only_view_funeral_holders_reach_it(): void
    {
        $this->page([], $this->user('view funeral'))->assertOk();
        $this->page([], $this->user('record funeral payments'))->assertForbidden();
        $this->page([], User::factory()->create()->assignRole('Finance Officer'))->assertForbidden();
        $this->page([], User::factory()->create()->assignRole('Pastor'))->assertOk();
    }

    public function test_a_guest_is_sent_to_login(): void
    {
        $this->get(route('funeral.arrears'))->assertRedirect(route('login'));
    }

    public function test_the_arrears_tab_is_on_the_funeral_pages_without_a_count(): void
    {
        $this->owing('Zz One');
        $user = $this->user('view funeral');

        foreach (['funeral.index', 'funeral.holding', 'funeral.events', 'funeral.arrears'] as $route) {
            $this->actingAs($user)->get(route($route))->assertOk()->assertSee('Arrears')->assertSee(route('funeral.arrears'))->assertDontSee('Arrears (');
        }
    }

    public function test_the_response_is_no_store(): void
    {
        $this->assertStringContainsString('no-store', (string) $this->page()->headers->get('Cache-Control'));
    }

    // ── the list ────────────────────────────────────────────────────────────

    public function test_it_lists_only_members_in_arrears_highest_total_first(): void
    {
        $this->freshRecords();
        $this->owing('Zz Small', '2026-12');       // 1 month  = 10.00
        $this->owing('Zz Big', '2026-09');         // 4 months = 40.00
        $good = $this->owing('Zz Good', '2026-01');
        $this->paidDuesRange($good, '2026-01', '2026-12');
        $this->owing('Zz NoStart', null);

        $r = $this->page()->assertOk();

        $this->assertSame(['Zz Big', 'Zz Small'], $this->names($r));
        $r->assertDontSee('Zz Good')->assertDontSee('Zz NoStart');
    }

    public function test_each_row_shows_the_split_the_levies_and_the_total(): void
    {
        $this->freshRecords();
        Carbon::setTestNow('2027-03-05 10:00:00');
        $m = $this->owing('Zz Row', '2026-11');
        $this->paidDues($m, '2026-11');
        $e = $this->event(['deceased_name' => 'Zz Late']);
        $this->owes($m, $e);
        $this->paidLevy($m, $e, '4.00');

        $row = $this->page()->assertOk()->viewData('rows')->items()[0];

        $this->assertSame('Zz Row', $row['name']);
        $this->assertSame(3, $row['months']);
        $this->assertSame(['months' => 1, 'amount' => '10.00'], ['months' => $row['before']['months'], 'amount' => $row['before']['amount']]);
        $this->assertSame(['months' => 2, 'amount' => '20.00'], ['months' => $row['from']['months'], 'amount' => $row['from']['amount']]);
        $this->assertSame(1, $row['levy_count']);
        $this->assertSame('6.00', $row['levy_amount']);
        $this->assertSame('36.00', $row['total_amount']);
        $this->assertSame('2026-12', $row['oldest']);
    }

    public function test_the_page_prints_those_figures(): void
    {
        $this->freshRecords();
        $this->owing('Zz Printed', '2026-11');

        $this->page()->assertSee('Zz Printed')->assertSee('GH₵ 20.00')->assertSee('Nov 2026')->assertSee('Before 2027')->assertSee('From 2027');
    }

    public function test_the_summary_strip_counts_members_and_sums_before_and_from_2027_and_the_levies(): void
    {
        $this->freshRecords();
        Carbon::setTestNow('2027-03-05 10:00:00');
        $a = $this->owing('Zz A', '2026-11');   // Nov, Dec before; Jan, Feb from
        $b = $this->owing('Zz B', '2026-12');   // Dec before; Jan, Feb from
        $e = $this->event();
        $this->owes($a, $e);

        $r = $this->page()->assertOk();
        $s = $r->viewData('summary');

        // The fresh payer (paid Jan 2027 only) also owes February, so 3 members and one extra "from 2027" month.
        $this->assertSame(3, $s['in_arrears']);
        $this->assertSame(['months' => 3, 'amount' => '30.00'], ['months' => $s['before']['months'], 'amount' => $s['before']['amount']]);
        $this->assertSame(['months' => 5, 'amount' => '50.00'], ['months' => $s['from']['months'], 'amount' => $s['from']['amount']]);
        $this->assertSame(['count' => 1, 'amount' => '10.00'], ['count' => $s['levies']['count'], 'amount' => $s['levies']['amount']]);
        $r->assertSee('Members in arrears')->assertSee('GH₵ 30.00')->assertSee('GH₵ 50.00');
    }

    public function test_linked_and_not_linked_and_withdrawn_are_tagged_and_no_phone_or_member_id_appears(): void
    {
        $this->freshRecords();
        $member = Member::create(['first_name' => 'Ama', 'last_name' => 'Linkedname', 'phone' => '0241112222']);
        $this->assertNotEmpty($member->member_id);
        $this->owing('Zz Funeral Record Name', '2026-11', ['member_id' => $member->id, 'phone' => '0249998888']);
        $this->owing('Zz Holding Person', '2026-11', ['phone' => '0247776666']);
        $this->owing('Zz Left', '2026-01', ['is_active' => false, 'withdrawal_date' => '2026-03-10']);

        $r = $this->page()->assertOk();

        $rows = collect($r->viewData('rows')->items())->keyBy('name');
        $this->assertTrue($rows->has('Ama Linkedname'), 'a linked member shows the church name, as the Funeral index does');
        $this->assertFalse($rows->has('Zz Funeral Record Name'));
        $this->assertFalse($rows['Ama Linkedname']['not_linked']);
        $this->assertTrue($rows['Zz Holding Person']['not_linked']);
        $this->assertTrue($rows['Zz Left']['withdrawn']);
        $r->assertSee('Not linked')->assertSee('Withdrawn');
        foreach (['0241112222', '241112222', '0249998888', '249998888', '0247776666', '247776666', $member->member_id] as $secret) {
            $r->assertDontSee($secret);
        }
    }

    public function test_names_are_escaped(): void
    {
        $this->freshRecords();
        $this->owing('<i>Zz Tricky</i>');

        $this->page()->assertSee('&lt;i&gt;Zz Tricky&lt;/i&gt;', false)->assertDontSee('<i>Zz Tricky</i>', false);
    }

    // ── filters ─────────────────────────────────────────────────────────────

    public function test_search_finds_by_name_or_funeral_number_and_not_by_phone(): void
    {
        $this->freshRecords();
        $a = $this->owing('Zz Kwame Mensah', '2026-11', ['phone' => '0241234567']);
        $this->owing('Zz Abena Boateng', '2026-11');

        $this->assertSame(['Zz Kwame Mensah'], $this->names($this->page(['q' => 'kwame'])));
        $this->assertSame(['Zz Abena Boateng'], $this->names($this->page(['q' => 'Boateng'])));
        $this->assertSame(['Zz Kwame Mensah'], $this->names($this->page(['q' => (string) $a->funeral_member_no])));
        $this->assertSame([], $this->names($this->page(['q' => '0241234567'])));
    }

    public function test_minimum_months_behind(): void
    {
        $this->freshRecords();
        $this->owing('Zz Two', '2026-11');
        $this->owing('Zz Four', '2026-09');
        $this->owing('Zz One', '2026-12');

        $this->assertSame(['Zz Four', 'Zz Two'], $this->names($this->page(['min_months' => 2])));
        $this->assertSame(['Zz Four'], $this->names($this->page(['min_months' => 3])));
        $this->assertCount(3, $this->names($this->page(['min_months' => 1])));
    }

    public function test_levies_only_shows_members_with_an_unpaid_levy(): void
    {
        $this->freshRecords();
        $withLevy = $this->owing('Zz With Levy', '2026-01');
        $this->paidDuesRange($withLevy, '2026-01', '2026-12');      // dues are fine: only the levy is behind
        $this->owes($withLevy, $this->event());
        $this->owing('Zz Dues Only', '2026-11');

        $this->assertSame(['Zz With Levy'], $this->names($this->page(['levies_only' => '1'])));
        $this->assertCount(2, $this->names($this->page()));
    }

    public function test_never_paid_a_levy_means_owes_one_and_has_no_completed_levy_payment_ever(): void
    {
        $this->freshRecords();
        $e1 = $this->event(['deceased_name' => 'Zz Late One']);
        $e2 = $this->event(['deceased_name' => 'Zz Late Two']);
        $never = $this->owing('Zz Never', '2026-01');
        $voidOnly = $this->owing('Zz Void Only', '2026-01');
        $paidOne = $this->owing('Zz Paid One', '2026-01');
        $noLevies = $this->owing('Zz Owes None', '2026-11');   // owes no levy at all: no liability rows
        foreach ([$never, $voidOnly, $paidOne] as $m) {
            $this->owes($m, $e1);
            $this->owes($m, $e2);
        }
        $this->paidLevy($voidOnly, $e1, null, 'VOID');
        $this->paidLevy($paidOne, $e1);

        $this->assertSame(['Zz Never', 'Zz Void Only'], collect($this->names($this->page(['never_levy' => '1', 'sort' => 'name'])))->sort()->values()->all());
        $this->assertNotContains('Zz Owes None', $this->names($this->page(['never_levy' => '1'])));
    }

    public function test_filters_combine_and_odd_values_fall_back_quietly(): void
    {
        $this->freshRecords();
        $this->owing('Zz Kwame One', '2026-11');
        $this->owing('Zz Kwame Four', '2026-09');
        $this->owing('Zz Other Four', '2026-09');

        $this->assertSame(['Zz Kwame Four'], $this->names($this->page(['q' => 'kwame', 'min_months' => 3])));
        $r = $this->page(['min_months' => 'abc', 'sort' => 'nonsense', 'status' => 'whatever', 'levies_only' => 'maybe', 'page' => '-4'])->assertOk();
        $this->assertCount(3, $this->names($r));
    }

    public function test_the_filter_form_keeps_what_was_typed(): void
    {
        $this->freshRecords();
        $this->owing('Zz One');

        $this->page(['q' => 'zz', 'min_months' => 2, 'levies_only' => '1', 'never_levy' => '1', 'sort' => 'months'])
            ->assertSee('value="zz"', false)->assertSee('value="2"', false)->assertSee('name="levies_only"', false)->assertSee('name="never_levy"', false);
    }

    // ── sorting and paging ──────────────────────────────────────────────────

    public function test_sort_options(): void
    {
        $this->freshRecords();
        $b = $this->owing('Zz Bravo', '2026-10');    // 3 months, oldest Oct
        $a = $this->owing('Zz Alpha', '2026-12');    // 1 month, oldest Dec
        $c = $this->owing('Zz Charlie', '2026-01');  // 12 months, oldest Jan
        $this->paidDuesRange($c, '2026-01', '2026-10');   // 2 months left (Nov, Dec); oldest Nov
        $this->owes($a, $this->event());
        $this->owes($a, $this->event(['levy_amount' => '30.00']));

        $order = fn (string $sort) => $this->names($this->page(['sort' => $sort]));

        $this->assertSame(['Zz Alpha', 'Zz Bravo', 'Zz Charlie'], $order('total'), 'Alpha owes 10.00 dues + 40.00 levies = 50.00, Bravo 30.00, Charlie 20.00');
        $this->assertSame(['Zz Bravo', 'Zz Charlie', 'Zz Alpha'], $order('months'));
        $this->assertSame(['Zz Bravo', 'Zz Charlie', 'Zz Alpha'], $order('oldest'));
        $this->assertSame('Zz Alpha', $order('levies')[0]);
        $this->assertSame(['Zz Alpha', 'Zz Bravo', 'Zz Charlie'], $order('name'));
        $this->assertSame(['Zz Bravo', 'Zz Alpha', 'Zz Charlie'], $order('no'));
    }

    public function test_the_list_pages_at_50_and_keeps_the_filters_in_the_links(): void
    {
        $this->freshRecords();
        for ($i = 1; $i <= 120; $i++) {
            $this->owing(sprintf('Zz Person %03d', $i), '2026-11');
        }

        $first = $this->page(['sort' => 'name', 'min_months' => 1])->assertOk();
        $this->assertSame(120, $first->viewData('rows')->total());
        $this->assertCount(50, $first->viewData('rows')->items());
        $first->assertSee('min_months=1', false);

        $this->assertCount(50, $this->page(['sort' => 'name', 'page' => 2])->viewData('rows')->items());
        $last = $this->page(['sort' => 'name', 'page' => 3]);
        $this->assertCount(20, $last->viewData('rows')->items());
        $this->assertSame('Zz Person 120', last($last->viewData('rows')->items())['name']);
    }

    // ── needs attention, banner, notes, empty states ────────────────────────

    public function test_the_attention_strip_counts_and_links_each_filtered_view(): void
    {
        $this->freshRecords();
        $this->owing('Zz Start A', null);
        $this->owing('Zz Start B', null);
        $this->owing('Zz Review', '2020-01', ['is_active' => false]);
        $calc = $this->owing('Zz Uncalculated', '2026-01');
        $this->paidDuesRange($calc, '2026-01', '2026-12');
        $this->event();

        $r = $this->page()->assertOk();

        $this->assertSame(['start_needed' => 2, 'needs_review' => 1, 'levies_not_calculated' => 1], $r->viewData('attention'));
        $r->assertSee('Needs attention')
            ->assertSee(route('funeral.arrears', ['status' => 'start_needed']), false)
            ->assertSee(route('funeral.arrears', ['status' => 'needs_review']), false)
            ->assertSee(route('funeral.arrears', ['status' => 'levies_not_calculated']), false);
        $this->assertSame(['Zz Start A', 'Zz Start B'], collect($this->names($this->page(['status' => 'start_needed'])))->sort()->values()->all());
        $this->assertSame(['Zz Review'], $this->names($this->page(['status' => 'needs_review'])));
        $this->assertContains('Zz Uncalculated', $this->names($this->page(['status' => 'levies_not_calculated'])));
    }

    public function test_the_attention_views_show_no_money_and_say_why(): void
    {
        $this->freshRecords();
        $this->owing('Zz Start A', null);

        $r = $this->page(['status' => 'start_needed'])->assertSee('Zz Start A')->assertSee('No dues start month is on record');
        $row = $r->viewData('rows')->items()[0];
        $this->assertNull($row['total_amount']);
        $this->assertNull($row['months']);
    }

    public function test_the_not_calculated_banner_gives_a_count_only(): void
    {
        $this->freshRecords();
        $this->event();
        $this->owing('Zz Secretname One', '2026-01');
        $this->owing('Zz Secretname Two', '2026-01');

        $r = $this->page(['q' => 'nomatch']);

        $r->assertSee("2 members' levies have not been calculated, so levy figures are incomplete.")->assertDontSee('Secretname');
    }

    public function test_no_banner_when_every_levy_is_calculated(): void
    {
        $this->freshRecords();
        $this->owing('Zz One');

        $this->page()->assertDontSee('have not been calculated');
    }

    public function test_the_stale_records_note_matches_the_panels(): void
    {
        $this->owing('Zz One');
        $this->paidDues($this->membership(), '2026-10');   // 11 Oct 2026

        $this->page()->assertSee('These records stop on 11 Oct 2026, which is more than a month ago. Payments made since then are not counted, so arrears may be overstated.');
    }

    public function test_the_caption_says_what_the_records_run_to(): void
    {
        $this->freshRecords();

        $this->page()->assertSee('per records to 10 Jan 2027, as of 15 Jan 2027');
    }

    public function test_empty_states(): void
    {
        $this->page()->assertSee('No funeral records have been imported yet.');

        $this->freshRecords();
        $this->page()->assertSee('Nobody is in arrears per records to 10 Jan 2027.');
        $this->owing('Zz One');
        $this->page(['q' => 'nobody'])->assertSee('Nobody matches these filters.');
        $this->page(['status' => 'start_needed'])->assertSee('No member needs a start month.');
        $this->page(['status' => 'needs_review'])->assertSee('No member needs review.');
        $this->page(['status' => 'levies_not_calculated'])->assertSee('Every member has their levies calculated.');
    }

    // ── cost and safety ─────────────────────────────────────────────────────

    public function test_the_number_of_queries_does_not_grow_with_the_number_of_members(): void
    {
        $this->freshRecords();
        $e = $this->event();
        $user = $this->user('view funeral');
        $count = function () use ($user) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($user)->get(route('funeral.arrears'))->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        for ($i = 0; $i < 3; $i++) {
            $m = $this->owing("Zz Few {$i}");
            $this->owes($m, $e);
            $this->paidLevy($m, $e);
        }
        $count();          // warm-up: the first request also loads the permission cache
        $few = $count();

        for ($i = 0; $i < 57; $i++) {
            $m = $this->owing("Zz Many {$i}");
            $this->owes($m, $e);
            $this->paidLevy($m, $e);
        }

        $this->assertSame($few, $count());
        $this->assertLessThanOrEqual(30, $count());
    }

    public function test_viewing_it_writes_nothing(): void
    {
        $this->freshRecords();
        $this->owing('Zz One');
        $user = $this->user('view funeral');
        DB::enableQueryLog();

        $this->actingAs($user)->get(route('funeral.arrears', ['never_levy' => 1, 'sort' => 'name']))->assertOk();

        $writes = array_values(array_filter(array_column(DB::getQueryLog(), 'query'), fn ($q) => preg_match('/^\s*(insert|update|delete)/i', $q) && ! str_contains($q, '`sessions`')));
        $this->assertSame([], $writes);
    }

    // ── the live shape ──────────────────────────────────────────────────────

    /**
     * 181 synthetic memberships and 45 events: 8,145 levies owed and 4,325 paid, so 3,820 unpaid across 140
     * members; 65 of them never paid a levy; everyone's dues are paid to Dec 2026, so 41 are in good standing.
     */
    public function test_the_live_shape(): void
    {
        $events = [];
        for ($i = 0; $i < 45; $i++) {
            $events[] = $this->event(['date_recorded' => Carbon::parse('2026-03-29')->addDays($i % 29)->toDateString()]);
        }
        $now = now();
        $liabilities = $levies = $dues = [];
        for ($i = 0; $i < 181; $i++) {
            $m = $this->membership(['full_name' => sprintf('Zz Shape %03d', $i), 'dues_start' => '2026-01']);
            $pays = match (true) { $i < 41 => 45, $i < 115 => 33, $i === 115 => 38, default => 0 };
            foreach ($events as $k => $e) {
                $liabilities[] = ['funeral_event_id' => $e->id, 'funeral_membership_id' => $m->id, 'amount_due' => '10.00', 'source' => 'backfill', 'created_at' => $now, 'updated_at' => $now];
                if ($k < $pays) {
                    $levies[] = ['funeral_event_id' => $e->id, 'funeral_membership_id' => $m->id, 'amount' => '10.00', 'payment_date' => '2026-05-01', 'payment_method' => 'CASH', 'status' => 'COMPLETED', 'created_at' => $now, 'updated_at' => $now];
                }
            }
            for ($mo = 1; $mo <= 12; $mo++) {
                $dues[] = ['funeral_membership_id' => $m->id, 'period' => sprintf('2026-%02d', $mo), 'amount' => '10.00', 'payment_date' => '2027-01-10', 'payment_method' => 'CASH', 'status' => 'COMPLETED', 'created_at' => $now, 'updated_at' => $now];
            }
        }
        foreach ([['funeral_levy_liabilities', $liabilities], ['funeral_levy_payments', $levies], ['funeral_dues_payments', $dues]] as [$table, $rows]) {
            foreach (array_chunk($rows, 1000) as $chunk) {
                DB::table($table)->insert($chunk);
            }
        }

        $r = $this->page()->assertOk();
        $s = $r->viewData('summary');

        $this->assertSame(181, $s['members']);
        $this->assertSame(140, $s['in_arrears']);
        $this->assertSame(41, $s['good']);
        $this->assertSame(3820, $s['levies']['count']);
        $this->assertSame('38,200.00', $s['levies']['amount_formatted']);
        $this->assertSame(0, $s['before']['months'] + $s['from']['months'], 'dues are all paid');
        $this->assertSame(140, $r->viewData('rows')->total());
        $this->assertSame(50, count($r->viewData('rows')->items()));
        $r->assertSee('3,820')->assertSee('GH₵ 38,200.00');

        $this->assertSame(140, $this->page(['levies_only' => '1'])->viewData('rows')->total());
        $never = $this->page(['never_levy' => '1']);
        $this->assertSame(65, $never->viewData('rows')->total());
        $this->assertSame(['levy_count' => 45], ['levy_count' => $never->viewData('rows')->items()[0]['levy_count']]);
    }
}
