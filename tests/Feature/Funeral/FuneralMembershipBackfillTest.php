<?php

namespace Tests\Feature\Funeral;

use App\Models\FuneralChange;
use App\Models\User;
use App\Services\Funeral\FuneralLiabilityBackfill;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * FuneralLiabilityBackfill::previewFor / applyFor: the levies ONE membership should owe under the rule, which of them
 * are missing, and the confirm step that inserts only those. Existing liability rows are never updated or deleted.
 */
class FuneralMembershipBackfillTest extends TestCase
{
    use FuneralFixtures;
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-01-15 10:00:00');
        $this->user = User::factory()->create(['name' => 'Zz Officer']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function backfill(): FuneralLiabilityBackfill
    {
        return app(FuneralLiabilityBackfill::class);
    }

    private function rows(?int $membershipId = null): array
    {
        return DB::table('funeral_levy_liabilities')->when($membershipId, fn ($q) => $q->where('funeral_membership_id', $membershipId))
            ->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    public function test_the_preview_counts_what_is_missing_and_changes_nothing(): void
    {
        $e1 = $this->event(['date_recorded' => '2026-03-29', 'levy_amount' => '10.00']);
        $e2 = $this->event(['date_recorded' => '2026-08-10', 'levy_amount' => '15.50']);
        $m = $this->membership(['dues_start' => '2026-01']);
        $this->owes($m, $e1);
        $before = $this->rows();

        $p = $this->backfill()->previewFor($m->id);

        $this->assertSame(1, $p['to_add']);
        $this->assertSame('15.50', $p['amount']);
        $this->assertSame(1550, $p['cents']);
        $this->assertSame(0, $p['kept']);
        $this->assertSame($before, $this->rows());
        $this->assertSame(0, FuneralChange::count());
    }

    public function test_a_start_moved_earlier_makes_the_old_events_missing(): void
    {
        $e1 = $this->event(['date_recorded' => '2026-03-29']);
        $e2 = $this->event(['date_recorded' => '2026-08-10']);
        $m = $this->membership(['dues_start' => '2026-07']);
        $this->owes($m, $e2);
        $this->assertSame(0, $this->backfill()->previewFor($m->id)['to_add']);

        $m->update(['dues_start' => '2026-01']);

        $p = $this->backfill()->previewFor($m->id);
        $this->assertSame(1, $p['to_add']);
        $this->assertSame('10.00', $p['amount']);
    }

    public function test_a_start_moved_later_keeps_the_rows_and_counts_them(): void
    {
        $e1 = $this->event(['date_recorded' => '2026-03-29']);
        $e2 = $this->event(['date_recorded' => '2026-08-10']);
        $m = $this->membership(['dues_start' => '2026-01']);
        $this->owes($m, $e1);
        $this->owes($m, $e2);
        $m->update(['dues_start' => '2026-06']);          // e1 no longer applies
        $before = $this->rows();

        $p = $this->backfill()->previewFor($m->id);
        $this->assertSame(0, $p['to_add']);
        $this->assertSame(1, $p['kept']);
        $this->assertSame('10.00', $p['kept_amount']);

        $r = $this->backfill()->applyFor($m->id, $this->user);
        $this->assertSame(0, $r['added']);
        $this->assertSame($before, $this->rows());
        $this->assertSame(0, FuneralChange::count());       // nothing added, nothing logged
    }

    public function test_an_early_withdrawal_keeps_the_rows_too(): void
    {
        $e1 = $this->event(['date_recorded' => '2026-03-29']);
        $e2 = $this->event(['date_recorded' => '2026-08-10']);
        $m = $this->membership(['dues_start' => '2026-01']);
        $this->owes($m, $e1);
        $this->owes($m, $e2);
        $m->update(['is_active' => false, 'withdrawal_date' => '2026-05-01']);

        $p = $this->backfill()->previewFor($m->id);

        $this->assertSame(0, $p['to_add']);
        $this->assertSame(1, $p['kept']);     // e2, after the withdrawal
    }

    public function test_a_member_who_needs_review_or_has_no_start_owes_nothing_new(): void
    {
        $e = $this->event(['date_recorded' => '2026-03-29']);
        $review = $this->membership(['is_active' => false]);
        $noStart = $this->membership(['dues_start' => null]);

        $this->assertSame(0, $this->backfill()->previewFor($review->id)['to_add']);
        $this->assertSame(0, $this->backfill()->previewFor($noStart->id)['to_add']);
    }

    public function test_apply_inserts_only_the_missing_rows_and_never_changes_an_existing_one(): void
    {
        $e1 = $this->event(['date_recorded' => '2026-03-29', 'levy_amount' => '10.00']);
        $e2 = $this->event(['date_recorded' => '2026-08-10', 'levy_amount' => '15.00']);
        $m = $this->membership(['dues_start' => '2026-01']);
        $other = $this->membership(['dues_start' => '2026-01']);
        $this->owes($m, $e2, '12.00');                   // an old row at a different amount: must stay as it is
        $this->owes($other, $e1);
        $this->owes($other, $e2);
        DB::table('funeral_levy_liabilities')->where('funeral_membership_id', $m->id)->update(['updated_at' => '2026-10-01 08:00:00', 'created_at' => '2026-10-01 08:00:00']);
        $existing = $this->rows();

        $r = $this->backfill()->applyFor($m->id, $this->user);

        $this->assertSame(1, $r['added']);
        $this->assertSame('10.00', $r['amount']);
        $after = $this->rows();
        $this->assertCount(count($existing) + 1, $after);
        $this->assertSame($existing, array_slice($after, 0, count($existing)));      // every old row is identical, byte for byte
        $new = end($after);
        $this->assertSame([$e1->id, $m->id, '10.00', 'backfill', $this->user->id], [$new['funeral_event_id'], $new['funeral_membership_id'], $new['amount_due'], $new['source'], $new['created_by']]);
        $this->assertSame($this->rows($other->id), array_values(array_filter($after, fn ($x) => $x['funeral_membership_id'] === $other->id)));
    }

    public function test_apply_is_safe_to_repeat(): void
    {
        $e = $this->event(['date_recorded' => '2026-03-29']);
        $m = $this->membership(['dues_start' => '2026-01']);

        $first = $this->backfill()->applyFor($m->id, $this->user);
        $rows = $this->rows();
        $second = $this->backfill()->applyFor($m->id, $this->user);

        $this->assertSame([1, 0], [$first['added'], $second['added']]);
        $this->assertSame($rows, $this->rows());
        $this->assertSame(1, FuneralChange::where('field', 'levy_liabilities')->count());
    }

    public function test_apply_writes_one_audit_row_with_counts_only(): void
    {
        $this->event(['date_recorded' => '2026-03-29']);
        $this->event(['date_recorded' => '2026-04-29']);
        $m = $this->membership(['dues_start' => '2026-01', 'full_name' => 'Zz Secretname']);

        $this->backfill()->applyFor($m->id, $this->user);

        $c = FuneralChange::where('funeral_membership_id', $m->id)->sole();
        $this->assertSame(['start', 'levy_liabilities', null, 'Added 2 levies totalling GH₵ 20.00'], [$c->source, $c->field, $c->old_value, $c->new_value]);
        $this->assertSame([$this->user->id, 'Zz Officer'], [$c->user_id, $c->user_name]);
        $this->assertStringNotContainsString('Secretname', $c->new_value.$c->reason);
        $this->assertNotEmpty($c->reason);
    }

    public function test_only_the_events_the_backfill_uses_are_counted(): void
    {
        $m = $this->membership(['dues_start' => '2026-01']);
        $this->event(['date_recorded' => null]);                                  // no date
        $this->event(['date_recorded' => '2026-03-29', 'levy_amount' => '0.00']); // no levy
        $this->event(['date_recorded' => '2026-03-30', 'status' => 'VOID']);      // not active
        $recorded = $this->event(['date_recorded' => '2026-03-31']);
        DB::table('funeral_events')->where('id', $recorded->id)->update(['origin' => 'recorded']);   // raised in the app: writes its own rows
        $good = $this->event(['date_recorded' => '2026-04-01']);

        $p = $this->backfill()->previewFor($m->id);

        $this->assertSame(1, $p['to_add']);
        $this->backfill()->applyFor($m->id, $this->user);
        $this->assertSame([$good->id], array_column($this->rows($m->id), 'funeral_event_id'));
    }

    public function test_an_unknown_membership_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->backfill()->previewFor(999999);
    }

    public function test_the_global_backfill_still_agrees_with_the_per_membership_one(): void
    {
        $this->event(['date_recorded' => '2026-03-29']);
        $this->event(['date_recorded' => '2026-08-10']);
        $a = $this->membership(['dues_start' => '2026-01']);
        $b = $this->membership(['dues_start' => '2026-06']);
        $this->backfill()->applyFor($a->id, $this->user);
        $mine = $this->rows();

        $totals = $this->backfill()->run(false);

        $this->assertSame(0, count(array_filter($this->rows(), fn ($r) => $r['funeral_membership_id'] === $a->id)) - 2);
        $this->assertSame(1, $totals['created']);          // only b's August levy was missing; a's two rows were already there
        $this->assertSame($mine, array_slice($this->rows(), 0, count($mine)));
    }
}
