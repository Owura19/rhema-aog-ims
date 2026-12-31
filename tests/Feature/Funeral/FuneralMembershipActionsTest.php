<?php

namespace Tests\Feature\Funeral;

use App\Models\FuneralChange;
use App\Models\FuneralMembership;
use App\Models\Member;
use App\Models\MemberChange;
use App\Models\User;
use App\Services\Funeral\FuneralMembershipActions;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Withdraw, reinstate and set the dues start month: the rules, the audit rows, and "never touches the liability rows".
 * "Today" is 15 Jan 2027.
 */
class FuneralMembershipActionsTest extends TestCase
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

    private function actions(): FuneralMembershipActions
    {
        return app(FuneralMembershipActions::class);
    }

    private function refuses(callable $fn, string $contains): void
    {
        try {
            $fn();
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString($contains, $e->getMessage());

            return;
        }
        $this->fail("Expected a refusal containing: {$contains}");
    }

    private function liabilities(): array
    {
        return DB::table('funeral_levy_liabilities')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    // ── the column ──────────────────────────────────────────────────────────

    public function test_funeral_changes_has_a_nullable_reason_and_old_rows_have_none(): void
    {
        $this->assertTrue(Schema::hasColumn('funeral_changes', 'reason'));
        $m = $this->membership();
        $row = FuneralChange::create(['funeral_membership_id' => $m->id, 'source' => 'import', 'field' => 'x', 'new_value' => 'y']);

        $this->assertNull($row->fresh()->reason);
    }

    // ── withdraw ────────────────────────────────────────────────────────────

    public function test_withdraw_marks_the_member_left_and_writes_one_audit_row(): void
    {
        $m = $this->membership(['dues_start' => '2026-01']);

        $this->actions()->withdraw($m->id, '2027-01-10', '  Moved away  ', $this->user);

        $m = $m->fresh();
        $this->assertFalse($m->is_active);
        $this->assertSame('2027-01-10', $m->withdrawal_date->toDateString());
        $this->assertSame('Moved away', $m->withdrawal_reason);
        $this->assertSame($this->user->id, (int) $m->withdrawn_by);
        $rows = FuneralChange::where('funeral_membership_id', $m->id)->get();
        $this->assertCount(1, $rows);
        $c = $rows[0];
        $this->assertSame(['withdraw', 'withdrawal', 'Active', 'Withdrawn 2027-01-10', 'Moved away'], [$c->source, $c->field, $c->old_value, $c->new_value, $c->reason]);
        $this->assertSame([$this->user->id, 'Zz Officer'], [$c->user_id, $c->user_name]);
        $this->assertNotNull($c->created_at);
    }

    public function test_withdraw_fixes_a_needs_review_member_and_keeps_them_inactive(): void
    {
        $m = $this->membership(['is_active' => false]);

        $this->actions()->withdraw($m->id, '2026-12-31', 'Left the church', $this->user);

        $m = $m->fresh();
        $this->assertFalse($m->is_active);
        $this->assertSame('2026-12-31', $m->withdrawal_date->toDateString());
        $this->assertSame('Not active, no date of leaving', FuneralChange::where('funeral_membership_id', $m->id)->value('old_value'));
    }

    public function test_withdraw_limits(): void
    {
        $m = $this->membership(['dues_start' => '2026-03']);
        $id = $m->id;

        $this->refuses(fn () => $this->actions()->withdraw($id, '2027-01-16', 'x', $this->user), 'future');
        $this->refuses(fn () => $this->actions()->withdraw($id, '2026-02-28', 'x', $this->user), 'before');
        $this->refuses(fn () => $this->actions()->withdraw($id, 'soon', 'x', $this->user), 'date');
        $this->refuses(fn () => $this->actions()->withdraw($id, '2027-02-30', 'x', $this->user), 'date');
        $this->refuses(fn () => $this->actions()->withdraw($id, '2027-01-10', '   ', $this->user), 'reason');
        $this->refuses(fn () => $this->actions()->withdraw($id, '2027-01-10', str_repeat('a', 501), $this->user), 'reason');
        $this->assertSame(0, FuneralChange::count());
        $this->assertTrue($m->fresh()->is_active);

        $this->actions()->withdraw($id, '2026-03-01', 'Same day as the start month', $this->user);   // today and the first day of the start month are allowed
        $this->assertFalse($m->fresh()->is_active);
    }

    public function test_withdraw_today_is_allowed_and_without_a_start_month_the_floor_does_not_apply(): void
    {
        $a = $this->membership(['dues_start' => null]);
        $b = $this->membership();

        $this->actions()->withdraw($a->id, '2015-05-05', 'Old leaver', $this->user);
        $this->actions()->withdraw($b->id, '2027-01-15', 'Today', $this->user);

        $this->assertSame('2015-05-05', $a->fresh()->withdrawal_date->toDateString());
        $this->assertSame('2027-01-15', $b->fresh()->withdrawal_date->toDateString());
    }

    public function test_an_already_withdrawn_member_cannot_be_withdrawn_again(): void
    {
        $m = $this->membership(['is_active' => false, 'withdrawal_date' => '2026-06-30', 'withdrawal_reason' => 'Moved']);

        $this->refuses(fn () => $this->actions()->withdraw($m->id, '2026-07-31', 'x', $this->user), 'already');
        $this->assertSame('2026-06-30', $m->fresh()->withdrawal_date->toDateString());
        $this->assertSame(0, FuneralChange::count());
    }

    public function test_an_unknown_membership_is_refused(): void
    {
        $this->refuses(fn () => $this->actions()->withdraw(999999, '2027-01-10', 'x', $this->user), 'does not exist');
        $this->refuses(fn () => $this->actions()->reinstate(999999, null, 'x', $this->user), 'does not exist');
        $this->refuses(fn () => $this->actions()->setStart(999999, '2027-01', 'x', $this->user), 'does not exist');
    }

    // ── reinstate ───────────────────────────────────────────────────────────

    private function withdrawn(array $o = []): FuneralMembership
    {
        $m = $this->membership($o + ['dues_start' => '2026-01', 'is_active' => false, 'withdrawal_date' => '2026-06-30', 'withdrawal_reason' => 'Moved']);
        $m->forceFill(['withdrawn_by' => $this->user->id])->save();

        return $m;
    }

    public function test_reinstate_with_a_new_start_clears_the_withdrawal_and_writes_two_rows(): void
    {
        $m = $this->withdrawn();

        $this->actions()->reinstate($m->id, '2027-01', 'Came back', $this->user);

        $m = $m->fresh();
        $this->assertTrue($m->is_active);
        $this->assertNull($m->withdrawal_date);
        $this->assertNull($m->withdrawal_reason);
        $this->assertNull($m->withdrawn_by);
        $this->assertSame('2027-01', $m->dues_start);
        $rows = FuneralChange::where('funeral_membership_id', $m->id)->orderBy('id')->get();
        $this->assertSame(['reinstate', 'reinstate'], $rows->pluck('source')->all());
        $this->assertSame(['withdrawal', 'dues_start'], $rows->pluck('field')->all());
        $this->assertSame(['Withdrawn 2026-06-30', '2026-01'], $rows->pluck('old_value')->all());
        $this->assertSame(['Reinstated', '2027-01'], $rows->pluck('new_value')->all());
        $this->assertSame(['Came back', 'Came back'], $rows->pluck('reason')->all());
    }

    public function test_reinstate_may_keep_the_old_start_and_writes_one_row(): void
    {
        $m = $this->withdrawn();

        $this->actions()->reinstate($m->id, null, 'Came back', $this->user);

        $this->assertSame('2026-01', $m->fresh()->dues_start);
        $this->assertTrue($m->fresh()->is_active);
        $this->assertSame(['withdrawal'], FuneralChange::where('funeral_membership_id', $m->id)->pluck('field')->all());
    }

    public function test_reinstate_fixes_a_needs_review_member(): void
    {
        $m = $this->membership(['is_active' => false]);

        $this->actions()->reinstate($m->id, null, 'Still a member', $this->user);

        $this->assertTrue($m->fresh()->is_active);
        $this->assertSame('Not active, no date of leaving', FuneralChange::where('funeral_membership_id', $m->id)->value('old_value'));
    }

    public function test_reinstate_refusals(): void
    {
        $active = $this->membership();
        $left = $this->withdrawn();
        $noStart = $this->withdrawn(['dues_start' => null]);

        $this->refuses(fn () => $this->actions()->reinstate($active->id, null, 'x', $this->user), 'already active');
        $this->refuses(fn () => $this->actions()->reinstate($left->id, null, '  ', $this->user), 'reason');
        $this->refuses(fn () => $this->actions()->reinstate($left->id, '2028-02', 'x', $this->user), 'start');
        $this->refuses(fn () => $this->actions()->reinstate($left->id, '1999-12', 'x', $this->user), 'start');
        $this->refuses(fn () => $this->actions()->reinstate($left->id, 'nope', 'x', $this->user), 'start');
        $this->refuses(fn () => $this->actions()->reinstate($noStart->id, null, 'x', $this->user), 'start month');
        $this->assertSame(0, FuneralChange::count());
        $this->assertFalse($left->fresh()->is_active);
    }

    // ── set the start month ─────────────────────────────────────────────────

    public function test_set_start_changes_it_and_writes_one_audit_row(): void
    {
        $m = $this->membership(['dues_start' => '2026-01']);

        $this->actions()->setStart($m->id, '2027-03', 'Joined later than the book says', $this->user);

        $this->assertSame('2027-03', $m->fresh()->dues_start);
        $c = FuneralChange::where('funeral_membership_id', $m->id)->sole();
        $this->assertSame(['start', 'dues_start', '2026-01', '2027-03', 'Joined later than the book says'], [$c->source, $c->field, $c->old_value, $c->new_value, $c->reason]);
        $this->assertSame([$this->user->id, 'Zz Officer'], [$c->user_id, $c->user_name]);
    }

    public function test_set_start_fills_in_a_missing_start_month(): void
    {
        $m = $this->membership(['dues_start' => null]);

        $this->actions()->setStart($m->id, '2026-05', 'Found in the book', $this->user);

        $this->assertSame('2026-05', $m->fresh()->dues_start);
        $this->assertNull(FuneralChange::where('funeral_membership_id', $m->id)->value('old_value'));
    }

    public function test_set_start_limits(): void
    {
        $m = $this->membership();
        $id = $m->id;

        foreach (['1999-12', '2028-02', '2027-13', '2027-00', '2027-1', '27-01', 'abc', '', '2027-01-01'] as $bad) {
            $this->refuses(fn () => $this->actions()->setStart($id, $bad, 'x', $this->user), 'start');
        }
        $this->refuses(fn () => $this->actions()->setStart($id, '2027-01', '', $this->user), 'reason');
        $this->refuses(fn () => $this->actions()->setStart($id, '2026-01', 'x', $this->user), 'already');
        $this->assertSame(0, FuneralChange::count());

        $this->actions()->setStart($id, '2000-01', 'Earliest', $this->user);
        $this->assertSame('2000-01', $m->fresh()->dues_start);
        $this->actions()->setStart($id, '2028-01', 'Latest (12 months ahead)', $this->user);
        $this->assertSame('2028-01', $m->fresh()->dues_start);
    }

    public function test_set_start_works_for_a_withdrawn_member_too(): void
    {
        $m = $this->withdrawn();

        $this->actions()->setStart($m->id, '2026-02', 'Correction', $this->user);

        $this->assertSame('2026-02', $m->fresh()->dues_start);
        $this->assertFalse($m->fresh()->is_active);
    }

    // ── the member-history line ─────────────────────────────────────────────

    public function test_a_linked_member_gets_a_history_line_with_no_name_or_phone(): void
    {
        $member = Member::create(['first_name' => 'Ama', 'last_name' => 'Lined', 'phone' => '0241112233']);
        $m = $this->membership(['member_id' => $member->id, 'funeral_member_no' => 77, 'dues_start' => '2026-01']);

        $this->actions()->withdraw($m->id, '2027-01-10', 'Moved away', $this->user);
        $this->actions()->reinstate($m->id, '2027-01', 'Back', $this->user);
        $this->actions()->setStart($m->id, '2027-02', 'Fix', $this->user);

        $lines = MemberChange::where('member_id', $member->id)->where('field', 'funeral_membership')->orderBy('id')->get();
        $this->assertCount(3, $lines);
        $this->assertSame(['funeral', $this->user->id], [$lines[0]->source, $lines[0]->user_id]);
        foreach ($lines as $line) {
            $text = $line->old_value.' '.$line->new_value;
            $this->assertStringNotContainsString('Ama', $text);
            $this->assertStringNotContainsString('Lined', $text);
            $this->assertStringNotContainsString('0241112233', $text);
            $this->assertStringContainsString('77', $text);
        }
        foreach (FuneralChange::where('funeral_membership_id', $m->id)->get() as $c) {
            $this->assertStringNotContainsString('Lined', $c->old_value.$c->new_value.$c->reason);
        }
    }

    public function test_an_unlinked_member_gets_no_history_line(): void
    {
        $m = $this->membership();

        $this->actions()->setStart($m->id, '2026-06', 'Fix', $this->user);

        $this->assertSame(0, MemberChange::count());
    }

    // ── liability rows are never changed ────────────────────────────────────

    public function test_no_action_ever_touches_a_liability_row(): void
    {
        $e1 = $this->event(['date_recorded' => '2026-03-29']);
        $e2 = $this->event(['date_recorded' => '2026-08-10']);
        $m = $this->membership(['dues_start' => '2026-01']);
        $other = $this->membership(['dues_start' => '2026-01']);
        foreach ([$m, $other] as $x) {
            $this->owes($x, $e1);
            $this->owes($x, $e2);
        }
        $before = $this->liabilities();

        $this->actions()->setStart($m->id, '2026-06', 'Later', $this->user);      // e1 no longer applies, its row must stay
        $this->actions()->withdraw($m->id, '2026-07-01', 'Left', $this->user);     // e2 no longer applies, its row must stay
        $this->actions()->reinstate($m->id, '2027-01', 'Back', $this->user);
        $this->actions()->setStart($m->id, '2026-01', 'Earlier again', $this->user);

        $this->assertSame($before, $this->liabilities());
    }

    public function test_a_failed_action_changes_nothing(): void
    {
        $m = $this->membership();
        $before = $m->fresh()->getAttributes();

        try {
            $this->actions()->withdraw($m->id, '2999-01-01', 'x', $this->user);
        } catch (InvalidArgumentException) {
        }

        $this->assertSame($before, $m->fresh()->getAttributes());
        $this->assertSame(0, FuneralChange::count());
    }
}
