<?php

namespace Tests\Feature\Funeral;

use App\Models\FuneralChange;
use App\Models\FuneralMembership;
use App\Models\FuneralReceipt;
use App\Models\Member;
use App\Models\User;
use App\Services\Funeral\FuneralFacts;
use App\Services\Funeral\FuneralStanding;
use Carbon\Carbon;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Stage 4b-1: POST /funeral/record saves a dues payment for real (switch ON here), with a receipt, one dues row per month,
 * a standing snapshot and an audit row. "Today" is 15 Jan 2027.
 */
class FuneralReceiptSaveTest extends TestCase
{
    use FuneralFixtures;
    use RecordsReceipts;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-01-15 10:00:00');
        config(['funeral.recording_enabled' => true]);
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    protected function tearDown(): void
    {
        FuneralChange::flushEventListeners();
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** A holding-area member who started in Oct 2026 and has paid nothing: Oct, Nov, Dec owe 30.00. */
    private function owing(array $o = []): FuneralMembership
    {
        return $this->membership($o + ['full_name' => 'Zz Save Owing', 'dues_start' => '2026-10']);
    }

    private function counts(): array
    {
        $tables = ['funeral_receipts', 'funeral_dues_payments', 'funeral_levy_payments', 'funeral_changes', 'funeral_levy_liabilities', 'funeral_memberships',
            'transactions', 'payment_receipts', 'pledges', 'pledge_payments', 'sms_logs'];

        return collect($tables)->filter(fn ($t) => Schema::hasTable($t))->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all();
    }

    private function rows(FuneralReceipt $r): array
    {
        return DB::table('funeral_dues_payments')->where('funeral_receipt_id', $r->id)->orderBy('period')->get()->map(fn ($x) => (array) $x)->all();
    }

    // ── the happy path ──────────────────────────────────────────────────────

    public function test_a_payment_makes_a_receipt_one_row_per_month_and_an_audit_row(): void
    {
        $m = $this->owing(['funeral_member_no' => 7001]);
        $user = $this->clerk();

        $response = $this->saveReceipt($m, '35.00', $user, ['method' => 'MOBILE_MONEY', 'notes' => 'Paid at the door']);

        $r = $this->lastReceipt();
        $response->assertRedirect(route('funeral.receipts.show', $r->id))->assertSessionHas('success');
        $this->assertSame('FRC-'.str_pad((string) $r->id, 5, '0', STR_PAD_LEFT), $r->number);
        $this->assertSame([$m->id, '2027-01-15', 'MOBILE_MONEY', '35.00', 'COMPLETED', $user->id, 'Paid at the door'],
            [$r->payer_membership_id, $r->payment_date->toDateString(), $r->payment_method, (string) $r->total, $r->status, (int) $r->created_by, $r->notes]);
        $this->assertNotNull($r->form_token);
        $this->assertNull($r->sms_log_id);

        $rows = $this->rows($r);
        $this->assertSame(['2026-10', '2026-11', '2026-12', '2027-01'], array_column($rows, 'period'));
        $this->assertSame(['10.00', '10.00', '10.00', '5.00'], array_column($rows, 'amount'));
        foreach ($rows as $row) {
            $this->assertSame(['recorded', 'COMPLETED', $r->number, 'MOBILE_MONEY', '2027-01-15', $user->id, $m->id],
                [$row['origin'], $row['status'], $row['receipt_number'], $row['payment_method'], $row['payment_date'], (int) $row['recorded_by'], (int) $row['funeral_membership_id']]);
            $this->assertNull($row['voided_by']);
        }

        $audit = FuneralChange::where('funeral_receipt_id', $r->id)->sole();
        $this->assertSame([$m->id, $user->id, $user->name, 'receipt', 'dues_receipt', null], [$audit->funeral_membership_id, $audit->user_id, $audit->user_name, $audit->source, $audit->field, $audit->old_value]);
        $this->assertSame($r->number.' · GH₵ 35.00 · 4 months', $audit->new_value);
        $this->assertStringNotContainsString('Zz Save Owing', $audit->new_value.$audit->reason);
    }

    public function test_the_standing_snapshot_is_stored_and_matches_the_live_standing_at_that_moment(): void
    {
        $m = $this->owing();
        $user = $this->clerk();

        $this->saveReceipt($m, '25.00', $user);          // Oct 10 + Nov 10 + Dec 5: Dec is 5.00 short

        $r = $this->lastReceipt();
        $live = app(FuneralStanding::class)->for($m);
        $s = $r->snapshot;
        $this->assertSame('arrears', $s['standing']['verdict']);
        $this->assertSame($live['verdict'], $s['standing']['verdict']);
        $this->assertSame('5.00', $s['standing']['dues_owed']);
        $this->assertSame(1, $s['standing']['dues_months']);
        $this->assertSame($live['total_owed']['amount'], $s['standing']['total_owed']);
        $this->assertSame('Zz Save Owing', $s['payer_name']);
        $this->assertSame($m->funeral_member_no, $s['funeral_no']);
        $this->assertSame($user->name, $s['received_by']);
        $this->assertSame(['2026-10', '2026-11', '2026-12'], array_column($s['lines'], 'period'));
        $this->assertSame([false, false, true], array_column($s['lines'], 'part'));
    }

    public function test_paying_everything_due_leaves_a_good_standing_snapshot(): void
    {
        $m = $this->owing();

        $this->saveReceipt($m, '30.00');

        $this->assertSame('good', $this->lastReceipt()->snapshot['standing']['verdict']);
        $this->assertSame('good', app(FuneralStanding::class)->for($m)['verdict']);
    }

    public function test_the_snapshot_never_holds_a_phone_or_a_member_id(): void
    {
        $church = Member::create(['first_name' => 'Zzama', 'last_name' => 'Snapshot', 'phone' => '0241112233']);
        $m = $this->owing(['member_id' => $church->id, 'phone' => '0249998877']);

        $this->saveReceipt($m, '10.00');

        $json = json_encode($this->lastReceipt()->snapshot);
        $this->assertStringContainsString('Zzama Snapshot', $json);                       // the name as the Funeral pages show a linked member
        foreach (['0241112233', '0249998877', '233241112233', $church->member_id] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
    }

    public function test_money_is_exact_to_the_pesewa(): void
    {
        $m = $this->membership(['full_name' => 'Zz Exact', 'dues_start' => '2026-12']);

        $this->saveReceipt($m, '10.07');

        $r = $this->lastReceipt();
        $this->assertSame('10.07', (string) $r->total);
        $this->assertSame(['10.00', '0.07'], array_column($this->rows($r), 'amount'));
    }

    public function test_the_recorded_rows_count_in_standing_and_in_the_next_preview(): void
    {
        $m = $this->owing();
        $user = $this->clerk();
        $this->saveReceipt($m, '10.00', $user);

        $next = $this->previewPage($m, '10.00', $user)->viewData('preview');

        $this->assertSame(['2026-11'], array_column($next['lines'], 'period'));
    }

    // ── part payments, top-ups, late entries ────────────────────────────────

    public function test_a_second_receipt_tops_up_a_part_paid_month_and_the_month_never_exceeds_its_rate(): void
    {
        $m = $this->owing(['dues_start' => '2026-12']);
        $user = $this->clerk();
        $this->saveReceipt($m, '5.00', $user);           // Dec part-paid
        $first = $this->lastReceipt();
        $this->saveReceipt($m, '5.00', $user);           // tops Dec up
        $second = $this->lastReceipt();

        $this->assertNotSame($first->id, $second->id);
        $dec = DB::table('funeral_dues_payments')->where('funeral_membership_id', $m->id)->where('period', '2026-12')->orderBy('id')->get();
        $this->assertSame(['5.00', '5.00'], $dec->pluck('amount')->all());
        $this->assertSame([$first->id, $second->id], $dec->pluck('funeral_receipt_id')->map(fn ($x) => (int) $x)->all());
        $this->assertTrue($second->snapshot['lines'][0]['completes']);
        $this->assertSame('good', $second->snapshot['standing']['verdict']);
        // Paying December again goes to January: a month is never paid past its rate.
        $this->saveReceipt($m, '3.00', $user);
        $this->assertSame(['2027-01'], array_column($this->rows($this->lastReceipt()), 'period'));
    }

    public function test_a_late_entry_keeps_its_real_date_and_records_to_never_moves_back(): void
    {
        $this->paidDues($this->membership(['full_name' => 'Zz Other', 'dues_start' => '2027-01']), '2027-01', null, 'COMPLETED', 'imported', '2027-01-10');
        $m = $this->owing();
        $facts = app(FuneralFacts::class);
        $this->assertSame('2027-01-10', $facts->recordsTo());

        $this->saveReceipt($m, '10.00', null, ['date' => '2027-01-14']);
        $this->assertSame('2027-01-14', $facts->recordsTo());

        Carbon::setTestNow('2027-01-20 09:00:00');
        $this->saveReceipt($m, '10.00', null, ['date' => '2027-01-05']);        // entered late, paid earlier
        $late = $this->lastReceipt();

        $this->assertSame('2027-01-05', $late->payment_date->toDateString());
        $this->assertSame('2027-01-20', $late->created_at->toDateString());
        $this->assertSame('2027-01-14', $facts->recordsTo());
        $this->assertSame(['2027-01-05'], array_unique(array_column($this->rows($late), 'payment_date')));
    }

    public function test_the_first_recorded_payment_moves_records_to_and_clears_the_stale_note(): void
    {
        $m = $this->owing();
        $this->paidDues($this->membership(['full_name' => 'Zz Old']), '2026-10');         // imported, 11 Oct 2026
        $facts = app(FuneralFacts::class);
        $this->assertSame('2026-10-11', $facts->recordsTo());

        $this->saveReceipt($m, '10.00', null, ['date' => '2027-01-15']);

        $this->assertSame('2027-01-15', $facts->recordsTo());
        $viewer = $this->clerk('Funeral Officer');
        $this->actingAs($viewer)->get(route('funeral.index'))->assertOk()->assertDontSee('more than a month ago');
    }

    public function test_a_manager_may_back_date_further_than_sixty_days(): void
    {
        Carbon::setTestNow('2027-04-01 10:00:00');
        $m = $this->owing(['dues_start' => '2027-01']);
        $clerk = $this->clerk();

        $this->saveReceipt($m, '10.00', $clerk, ['date' => '2027-01-30'])->assertSessionHas('error');
        $this->assertSame(0, FuneralReceipt::count());

        $this->saveReceipt($m, '10.00', $this->clerk('Funeral Officer'), ['date' => '2027-01-30'])->assertSessionHas('success');
        $this->assertSame(1, FuneralReceipt::count());
    }

    // ── refusals write nothing ──────────────────────────────────────────────

    public function test_bad_input_is_refused_and_nothing_is_written(): void
    {
        $m = $this->owing();
        $user = $this->clerk();
        $good = $this->formFor($m, '10.00', $user);
        $before = $this->counts();

        $bad = [
            'zero' => ['amount' => '0'], 'negative' => ['amount' => '-5'], 'three decimals' => ['amount' => '10.001'], 'words' => ['amount' => 'ten'],
            'empty amount' => ['amount' => ''], 'huge' => ['amount' => '99999999999999999999'], 'over the cap' => ['amount' => '160.01'],
            'future date' => ['date' => '2027-01-16'], 'before cut-over' => ['date' => '2026-12-31'], 'not a date' => ['date' => 'soon'], 'empty date' => ['date' => ''],
            'bad method' => ['method' => 'CHEQUE'], 'empty method' => ['method' => ''],
            'long notes' => ['notes' => str_repeat('a', 501)],
            'no token' => ['form_token' => null], 'short token' => ['form_token' => 'abc'], 'token with symbols' => ['form_token' => str_repeat('a', 19).'!'],
            'no member' => ['m' => ''], 'unknown member' => ['m' => '999999'], 'text member' => ['m' => 'abc'],
            'array amount' => ['amount' => ['1']], 'array date' => ['date' => ['x']], 'array token' => ['form_token' => ['x']],
        ];
        foreach ($bad as $label => $override) {
            $this->submit(array_replace($good, $override), $user)->assertRedirect()->assertSessionHas('error');
            $this->assertSame($before, $this->counts(), $label);
        }
    }

    public function test_a_refusal_goes_back_to_the_preview_with_what_was_typed(): void
    {
        $m = $this->owing();
        $user = $this->clerk();

        $response = $this->submit($this->formFor($m, '10.00', $user, ['amount' => '-5']), $user);

        $response->assertRedirect(route('funeral.record', ['m' => $m->id, 'amount' => '-5', 'date' => '2027-01-15', 'method' => 'CASH', 'notes' => '', 'preview' => 1]));
    }

    public function test_a_stale_preview_is_refused_when_the_member_changed_in_between(): void
    {
        $m = $this->owing();
        $user = $this->clerk();
        $form = $this->formFor($m, '35.00', $user);
        $this->paidDues($m, '2026-10', '10.00', 'COMPLETED', 'recorded');          // someone else paid October meanwhile
        $before = $this->counts();

        $response = $this->submit($form, $user);

        $response->assertSessionHas('error');
        $this->assertStringContainsString('standing changed', session('error'));
        $this->assertSame($before, $this->counts());
    }

    public function test_a_tampered_amount_does_not_match_the_previewed_split(): void
    {
        $m = $this->owing();
        $user = $this->clerk();
        $form = $this->formFor($m, '10.00', $user);
        $before = $this->counts();

        $this->submit(array_replace($form, ['amount' => '20.00']), $user)->assertSessionHas('error');

        $this->assertSame($before, $this->counts());
    }

    public function test_two_clerks_who_both_previewed_the_last_room_cannot_both_save(): void
    {
        $m = $this->owing();
        $a = $this->clerk();
        $b = $this->clerk();
        $formA = $this->formFor($m, '160.00', $a);        // Oct 2026 to Jan 2028: the most that fits
        $formB = $this->formFor($m, '160.00', $b);

        $this->submit($formA, $a)->assertSessionHas('success');
        $afterFirst = $this->counts();
        $this->submit($formB, $b)->assertSessionHas('error');

        $this->assertSame($afterFirst, $this->counts());
        $this->assertSame(1, FuneralReceipt::count());
        $this->assertSame(16, DB::table('funeral_dues_payments')->where('funeral_membership_id', $m->id)->count());
    }

    public function test_the_twelve_month_cap_holds_at_save_time(): void
    {
        $m = $this->owing();

        $this->saveReceipt($m, '160.00')->assertSessionHas('success');
        $this->assertSame('2028-01', array_key_last(array_column($this->rows($this->lastReceipt()), 'amount', 'period')));

        $other = $this->owing(['full_name' => 'Zz Over']);
        $user = $this->clerk();
        $form = $this->formFor($other, '160.00', $user);
        $this->submit(array_replace($form, ['amount' => '160.01']), $user)->assertSessionHas('error');
        $this->assertSame(1, FuneralReceipt::count());
    }

    public function test_voided_rows_do_not_count_against_a_month(): void
    {
        $m = $this->owing(['dues_start' => '2026-12']);
        $this->paidDues($m, '2026-12', '10.00', 'VOID', 'recorded');

        $this->saveReceipt($m, '10.00');

        $this->assertSame(['2026-12'], array_column($this->rows($this->lastReceipt()), 'period'));
        $this->assertSame('good', $this->lastReceipt()->snapshot['standing']['verdict']);
    }

    // ── members who cannot be recorded, even with a forged POST ─────────────

    public function test_forged_posts_for_blocked_members_are_refused(): void
    {
        $user = $this->clerk();
        $review = $this->owing(['is_active' => false]);
        $noStart = $this->owing(['dues_start' => null]);
        $good = $this->owing(['full_name' => 'Zz Good Shape']);
        $form = $this->formFor($good, '10.00', $user);
        $before = $this->counts();

        foreach ([$review, $noStart] as $m) {
            $this->submit(array_replace($form, ['m' => $m->id]), $user)->assertSessionHas('error');
        }
        $this->assertSame($before, $this->counts());
    }

    public function test_a_withdrawn_member_cannot_be_recorded_beyond_the_withdrawal_month(): void
    {
        $user = $this->clerk();
        $m = $this->owing(['dues_start' => '2026-09', 'is_active' => false, 'withdrawal_date' => '2026-11-20']);
        $this->paidDues($m, '2026-09');
        $good = $this->formFor($m, '20.00', $user);
        $before = $this->counts();

        $this->submit(array_replace($good, ['amount' => '20.01']), $user)->assertSessionHas('error');
        $this->assertSame($before, $this->counts());

        $this->submit($good, $user)->assertSessionHas('success');
        $this->assertSame(['2026-10', '2026-11'], array_column($this->rows($this->lastReceipt()), 'period'));

        $paidUp = $this->formFor($m, '10.00', $user);                          // nothing left to record
        $this->submit(array_replace($paidUp, ['form_token' => str_repeat('z', 40)]), $user)->assertSessionHas('error');
        $this->assertSame(1, FuneralReceipt::count());
    }

    // ── double submit ───────────────────────────────────────────────────────

    public function test_replaying_the_same_form_goes_to_the_same_receipt_and_saves_nothing_more(): void
    {
        $m = $this->owing();
        $user = $this->clerk();
        $form = $this->formFor($m, '35.00', $user);

        $first = $this->submit($form, $user);
        $afterFirst = $this->counts();
        $receipt = $this->lastReceipt();
        $second = $this->submit($form, $user);

        $first->assertRedirect(route('funeral.receipts.show', $receipt->id));
        $second->assertRedirect(route('funeral.receipts.show', $receipt->id))->assertSessionHas('success');
        $this->assertStringContainsString('Already recorded', session('success'));
        $this->assertSame($afterFirst, $this->counts());
    }

    public function test_the_same_token_for_another_member_or_another_user_is_refused(): void
    {
        $m = $this->owing();
        $other = $this->owing(['full_name' => 'Zz Other Member']);
        $user = $this->clerk();
        $form = $this->formFor($m, '10.00', $user);
        $this->submit($form, $user);
        $after = $this->counts();

        $this->submit(array_replace($form, ['m' => $other->id]), $user)->assertSessionHas('error');
        $this->submit($form, $this->clerk())->assertSessionHas('error');

        $this->assertSame($after, $this->counts());
    }

    public function test_two_different_forms_make_two_receipts_with_different_numbers(): void
    {
        $m = $this->owing();
        $user = $this->clerk();

        $this->saveReceipt($m, '10.00', $user);
        $a = $this->lastReceipt();
        $this->saveReceipt($m, '10.00', $user);
        $b = $this->lastReceipt();

        $this->assertNotSame($a->number, $b->number);
        $this->assertMatchesRegularExpression('/^FRC-\d{5}$/', $b->number);
    }

    // ── the switch, permissions, other tables ───────────────────────────────

    public function test_with_the_switch_off_the_post_refuses_and_writes_nothing(): void
    {
        $m = $this->owing();
        $user = $this->clerk();
        $form = $this->formFor($m, '35.00', $user);
        config(['funeral.recording_enabled' => false]);
        $before = $this->counts();

        $response = $this->submit($form, $user);

        $response->assertRedirect()->assertSessionHas('error', 'Recording is not switched on yet.');
        $this->assertSame($before, $this->counts());
    }

    public function test_only_record_funeral_payments_can_post(): void
    {
        $m = $this->owing();
        $form = $this->formFor($m, '10.00', $this->clerk());
        $before = $this->counts();

        foreach (['Pastor', 'Office Staff', 'Usher', 'Data Entry'] as $role) {
            $this->submit($form, $this->clerk($role))->assertForbidden();
        }
        $this->actingAs(User::factory()->create())->post(route('funeral.record.store'), $form)->assertForbidden();
        $this->assertSame($before, $this->counts());
    }

    public function test_a_guest_is_sent_to_login(): void
    {
        $this->post(route('funeral.record.store'), [])->assertRedirect(route('login'));
    }

    public function test_every_record_role_can_save(): void
    {
        foreach (['Finance Officer', 'Funeral Officer', 'Super Admin'] as $i => $role) {
            $m = $this->owing(['full_name' => 'Zz Role '.$i]);
            $this->saveReceipt($m, '10.00', $this->clerk($role))->assertSessionHas('success');
        }
        $this->assertSame(3, FuneralReceipt::count());
    }

    public function test_nothing_is_written_to_the_ledger_pledges_or_sms(): void
    {
        $m = $this->owing();
        $tables = collect(['transactions', 'payment_receipts', 'pledges', 'pledge_payments', 'sms_logs'])->filter(fn ($t) => Schema::hasTable($t))->values();
        $this->assertNotEmpty($tables);
        $before = $tables->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all();

        $this->saveReceipt($m, '35.00')->assertSessionHas('success');

        $this->assertSame($before, $tables->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all());
        $this->assertFalse(config('funeral.sms_receipts'));
        $this->assertNull($this->lastReceipt()->sms_log_id);
    }

    public function test_the_payer_is_never_an_imported_row_and_imported_rows_are_never_changed(): void
    {
        $m = $this->owing();
        $imported = $this->paidDues($m, '2026-10', '4.00');
        $before = DB::table('funeral_dues_payments')->where('id', $imported->id)->first();

        $this->saveReceipt($m, '16.00');

        $this->assertEquals($before, DB::table('funeral_dues_payments')->where('id', $imported->id)->first());
        $this->assertSame(['imported'], DB::table('funeral_dues_payments')->where('id', $imported->id)->pluck('origin')->all());
        $this->assertSame(['2026-10', '2026-11'], array_column($this->rows($this->lastReceipt()), 'period'));     // Oct top-up 6.00 + Nov 10.00
    }

    // ── the lock and atomicity ──────────────────────────────────────────────

    public function test_the_membership_row_is_locked_before_anything_is_inserted(): void
    {
        $m = $this->owing();
        $user = $this->clerk();
        $form = $this->formFor($m, '10.00', $user);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->submit($form, $user)->assertSessionHas('success');
        $sql = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $lock = null;
        $firstInsert = null;
        foreach ($sql as $i => $q) {
            if ($lock === null && preg_match('/from `funeral_memberships`.*for update/is', $q)) {
                $lock = $i;
            }
            if ($firstInsert === null && preg_match('/^\s*insert into `funeral_receipts`/i', $q)) {
                $firstInsert = $i;
            }
        }
        $this->assertNotNull($lock, 'no SELECT ... FOR UPDATE on funeral_memberships');
        $this->assertNotNull($firstInsert);
        $this->assertLessThan($firstInsert, $lock);
    }

    public function test_a_failure_after_the_receipt_is_inserted_leaves_nothing_behind(): void
    {
        $m = $this->owing();
        $user = $this->clerk();
        $form = $this->formFor($m, '35.00', $user);
        $before = $this->counts();
        FuneralChange::creating(function () {
            throw new \RuntimeException('forced failure after the receipt and the rows');
        });

        $response = $this->submit($form, $user);

        $response->assertRedirect()->assertSessionHas('error');
        $this->assertStringContainsString('Nothing was saved', session('error'));
        $this->assertSame($before, $this->counts());
        FuneralChange::flushEventListeners();

        // and the same form still works once the fault is gone: the failed attempt left no token behind
        $this->submit($form, $user)->assertSessionHas('success');
        $this->assertSame(1, FuneralReceipt::count());
    }

    // ── cost ────────────────────────────────────────────────────────────────

    public function test_the_save_does_not_run_more_queries_for_a_member_with_a_long_history(): void
    {
        $few = $this->owing(['full_name' => 'Zz Short History', 'dues_start' => '2026-10']);
        $long = $this->owing(['full_name' => 'Zz Long History', 'dues_start' => '2016-01']);
        $this->paidDuesRange($long, '2016-01', '2026-03');
        $user = $this->clerk();
        $count = function (FuneralMembership $m) use ($user) {
            $form = $this->formFor($m, '20.00', $user);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->submit($form, $user)->assertSessionHas('success');
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        $count($this->owing(['full_name' => 'Zz Warm Up']));

        $a = $count($few);
        $b = $count($long);

        $this->assertSame($a, $b);
        $this->assertLessThanOrEqual(45, $a);
    }
}
