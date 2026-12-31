<?php

namespace Tests\Feature\Funeral;

use App\Services\Funeral\FuneralLevyRule;
use Carbon\Carbon;
use Tests\TestCase;

/**
 * The one rule for "does this membership owe this event's levy", shared by standing and the backfill:
 * owed if dues_start is on or before the event's month and the member had not withdrawn before the
 * event's date_recorded. No database is used.
 */
class FuneralLevyRuleTest extends TestCase
{
    private function decide(?string $start, ?string $withdrawn, bool $active, ?string $eventDate): string
    {
        return (new FuneralLevyRule)->decide($start, $withdrawn, $active, $eventDate);
    }

    public function test_owes_when_dues_start_is_on_or_before_the_event_month(): void
    {
        $this->assertSame('owes', $this->decide('2016-01', null, true, '2026-03-29'));
        $this->assertSame('owes', $this->decide('2026-03', null, true, '2026-03-29'), 'same month counts, even when the start is later in the month than the date');
        $this->assertSame('owes', $this->decide('2026-03', null, true, '2026-03-01'));
    }

    public function test_does_not_owe_when_dues_start_is_after_the_event_month(): void
    {
        $this->assertSame('starts_after', $this->decide('2026-04', null, true, '2026-03-29'));
        $this->assertSame('starts_after', $this->decide('2027-01', null, true, '2026-12-31'));
    }

    public function test_a_withdrawal_before_the_event_date_ends_the_duty_but_one_on_or_after_it_does_not(): void
    {
        $this->assertSame('withdrawn_before', $this->decide('2020-01', '2026-03-28', false, '2026-03-29'));
        $this->assertSame('owes', $this->decide('2020-01', '2026-03-29', false, '2026-03-29'), 'withdrew on the day: still owes');
        $this->assertSame('owes', $this->decide('2020-01', '2026-04-30', false, '2026-03-29'));
    }

    public function test_an_inactive_member_with_no_withdrawal_date_is_not_charged_but_is_reported(): void
    {
        $this->assertSame('inactive_undated', $this->decide('2020-01', null, false, '2026-03-29'));
    }

    public function test_a_missing_or_bad_dues_start_means_no_levy_and_a_missing_event_date_means_no_levy(): void
    {
        $this->assertSame('no_start', $this->decide(null, null, true, '2026-03-29'));
        $this->assertSame('no_start', $this->decide('', null, true, '2026-03-29'));
        $this->assertSame('no_start', $this->decide('2026-13', null, true, '2026-03-29'));
        $this->assertSame('no_start', $this->decide('26-01', null, true, '2026-03-29'));
        $this->assertSame('no_event_date', $this->decide('2020-01', null, true, null));
    }

    public function test_only_owes_is_true_for_owes(): void
    {
        $rule = new FuneralLevyRule;

        $this->assertTrue($rule->owes('2020-01', null, true, '2026-03-29'));
        $this->assertFalse($rule->owes('2027-01', null, true, '2026-03-29'));
    }

    public function test_it_accepts_dates_as_carbon_objects_or_with_a_time(): void
    {
        $this->assertSame('owes', $this->decide('2020-01', Carbon::parse('2026-04-30'), false, Carbon::parse('2026-03-29')->toDateTimeString()));
    }

    /** The shape of the real records, with synthetic people: every dues_start is Jan 2026 or earlier, all 45 events fall in Mar-Apr 2026. */
    public function test_the_live_shape_gives_72_times_45_and_181_times_45_liabilities(): void
    {
        $rule = new FuneralLevyRule;
        $starts = array_merge(array_fill(0, 121, '2016-01'), array_fill(0, 13, '2019-01'), array_fill(0, 8, '2023-01'), array_fill(0, 7, '2018-01'), array_fill(0, 5, '2026-01'), array_fill(0, 27, '2017-01'));
        $this->assertCount(181, $starts);
        $events = [];
        for ($i = 0; $i < 45; $i++) {
            $events[] = Carbon::parse('2026-03-29')->addDays($i % 29)->toDateString();
        }

        $count = fn (array $people) => array_sum(array_map(fn ($start) => count(array_filter($events, fn ($d) => $rule->owes($start, null, true, $d))), $people));

        $this->assertSame(181 * 45, $count($starts));
        $this->assertSame(72 * 45, $count(array_slice($starts, 0, 72)));
    }
}
