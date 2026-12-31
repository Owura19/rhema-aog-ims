<?php

namespace Tests\Feature\Funeral;

use App\Models\FuneralMembership;
use App\Services\Funeral\FuneralStanding;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** FuneralStanding::forMany(): same answers as for(), a fixed number of queries, and the live data shape. */
class FuneralStandingManyTest extends TestCase
{
    use FuneralFixtures;
    use RefreshDatabase;

    private const AS_OF = '2027-01-15';

    private function people(int $n): array
    {
        $rows = [];
        $events = [$this->event(['date_recorded' => '2026-03-29']), $this->event(['date_recorded' => '2026-04-10'])];
        for ($i = 0; $i < $n; $i++) {
            $m = $this->membership(['dues_start' => $i % 3 === 0 ? null : '2026-0'.(1 + $i % 5)]);
            if ($i % 2 === 0) {
                $this->paidDuesRange($m, '2026-01', '2026-0'.(3 + $i % 6));
            }
            foreach ($events as $e) {
                $this->owes($m, $e);
                if ($i % 4 === 0) {
                    $this->paidLevy($m, $e);
                }
            }
            $rows[] = $m;
        }

        return $rows;
    }

    public function test_for_many_gives_exactly_what_for_gives_keyed_by_membership_id(): void
    {
        $people = $this->people(12);
        $service = app(FuneralStanding::class);

        $many = $service->forMany($people, Carbon::parse(self::AS_OF));

        $this->assertSame(array_map(fn ($m) => $m->id, $people), array_keys($many));
        foreach ($people as $m) {
            $this->assertEquals($service->for($m, Carbon::parse(self::AS_OF)), $many[$m->id], "membership {$m->id}");
        }
    }

    public function test_for_many_accepts_a_collection_and_an_empty_list(): void
    {
        $people = $this->people(3);

        $this->assertCount(3, app(FuneralStanding::class)->forMany(collect($people), Carbon::parse(self::AS_OF)));
        $this->assertSame([], app(FuneralStanding::class)->forMany([], Carbon::parse(self::AS_OF)));
    }

    public function test_the_number_of_queries_does_not_grow_with_the_number_of_memberships(): void
    {
        $few = $this->people(3);
        $many = array_merge($few, $this->people(40));
        $count = function (array $people) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            app(FuneralStanding::class)->forMany($people, Carbon::parse(self::AS_OF));
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };

        $this->assertSame($count($few), $count($many));
        $this->assertLessThanOrEqual(12, $count($many));
    }

    public function test_a_large_list_is_read_in_chunks_without_changing_any_answer(): void
    {
        $people = $this->people(30);
        $service = app(FuneralStanding::class);
        $whole = $service->forMany($people, Carbon::parse(self::AS_OF));

        $service->chunkSize = 7;

        $this->assertEquals($whole, $service->forMany($people, Carbon::parse(self::AS_OF)));
    }

    /**
     * The shape of the real records with synthetic people: 181 memberships, 45 events, 8,145 liabilities,
     * 4,325 levies paid (41 members paid all 45, 75 paid some, 65 paid none), everyone's dues paid to Dec 2026.
     */
    public function test_the_live_shape_gives_3820_unpaid_levies_across_140_members_and_41_in_good_standing(): void
    {
        $events = [];
        for ($i = 0; $i < 45; $i++) {
            $events[] = $this->event(['date_recorded' => Carbon::parse('2026-03-29')->addDays($i % 29)->toDateString()]);
        }
        $now = now();
        $members = [];
        $liabilities = [];
        $levies = [];
        $dues = [];
        for ($i = 0; $i < 181; $i++) {
            $m = $this->membership(['dues_start' => '2026-01']);
            $members[] = $m;
            // 0-40 pay all 45; 41-114 pay 33 each; 115 pays 38; 116-180 pay none
            $pays = match (true) { $i < 41 => 45, $i < 115 => 33, $i === 115 => 38, default => 0 };
            foreach ($events as $k => $e) {
                $liabilities[] = ['funeral_event_id' => $e->id, 'funeral_membership_id' => $m->id, 'amount_due' => '10.00', 'source' => 'backfill', 'created_at' => $now, 'updated_at' => $now];
                if ($k < $pays) {
                    $levies[] = ['funeral_event_id' => $e->id, 'funeral_membership_id' => $m->id, 'amount' => '10.00', 'payment_date' => '2026-05-01', 'payment_method' => 'CASH', 'status' => 'COMPLETED', 'created_at' => $now, 'updated_at' => $now];
                }
            }
            for ($mo = 1; $mo <= 12; $mo++) {
                $dues[] = ['funeral_membership_id' => $m->id, 'period' => sprintf('2026-%02d', $mo), 'amount' => '10.00', 'payment_date' => '2026-10-11', 'payment_method' => 'CASH', 'status' => 'COMPLETED', 'created_at' => $now, 'updated_at' => $now];
            }
        }
        foreach (array_chunk($liabilities, 1000) as $c) {
            DB::table('funeral_levy_liabilities')->insert($c);
        }
        foreach (array_chunk($levies, 1000) as $c) {
            DB::table('funeral_levy_payments')->insert($c);
        }
        foreach (array_chunk($dues, 1000) as $c) {
            DB::table('funeral_dues_payments')->insert($c);
        }
        $this->assertSame(8145, DB::table('funeral_levy_liabilities')->count());
        $this->assertSame(4325, DB::table('funeral_levy_payments')->count());

        $results = app(FuneralStanding::class)->forMany(FuneralMembership::orderBy('id')->get(), Carbon::parse(self::AS_OF));

        $this->assertCount(181, $results);
        $this->assertSame(3820, array_sum(array_column(array_column($results, 'levies'), 'unpaid_count')));
        $this->assertSame(140, count(array_filter($results, fn ($r) => $r['levies']['unpaid_count'] > 0)));
        $this->assertSame(41, count(array_filter($results, fn ($r) => $r['verdict'] === 'good')));
        $this->assertSame(140, count(array_filter($results, fn ($r) => $r['verdict'] === 'arrears')));
        $this->assertSame(3820 * 1000, array_sum(array_column(array_column($results, 'total_owed'), 'cents')));
        $this->assertSame([], array_filter($results, fn ($r) => ! $r['levies']['calculated']));
    }
}
