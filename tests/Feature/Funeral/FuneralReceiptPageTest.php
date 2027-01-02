<?php

namespace Tests\Feature\Funeral;

use App\Models\FuneralMembership;
use App\Models\FuneralReceipt;
use App\Models\Member;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * GET /funeral/receipts/{id}: the printable receipt. record funeral payments OR manage funeral OR view funeral open it.
 * It is built from the snapshot stored at save time, so it never changes afterwards. "Today" is 15 Jan 2027.
 */
class FuneralReceiptPageTest extends TestCase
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
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Saves 25.00 for a holding member (Oct 10, Nov 10, Dec part 5) and returns the receipt. */
    private function receipt(array $memberOverrides = [], array $form = []): FuneralReceipt
    {
        $m = $this->membership($memberOverrides + ['full_name' => 'Zz Receipt Payer', 'dues_start' => '2026-10', 'funeral_member_no' => 7100]);
        $this->saveReceipt($m, '25.00', $this->clerk('Finance Officer'), $form)->assertSessionHas('success');

        return FuneralReceipt::orderByDesc('id')->firstOrFail();
    }

    private function open(FuneralReceipt $r, string $role = 'Finance Officer', array $query = [])
    {
        return $this->actingAs($this->clerk($role))->get(route('funeral.receipts.show', ['receiptId' => $r->id] + $query));
    }

    // ── access ──────────────────────────────────────────────────────────────

    public function test_record_manage_or_view_funeral_can_open_it(): void
    {
        $r = $this->receipt();

        foreach (['Finance Officer', 'Funeral Officer', 'Pastor', 'Super Admin'] as $role) {
            $this->open($r, $role)->assertOk()->assertSee($r->number);
        }
    }

    public function test_other_roles_get_403_and_guests_go_to_login(): void
    {
        $r = $this->receipt();

        foreach (['Office Staff', 'Usher', 'Data Entry'] as $role) {
            $this->open($r, $role)->assertForbidden();
        }
        $this->actingAs(User::factory()->create())->get(route('funeral.receipts.show', ['receiptId' => $r->id]))->assertForbidden();
        auth()->logout();
        $this->flushSession();
        $this->get(route('funeral.receipts.show', ['receiptId' => $r->id]))->assertRedirect(route('login'));
    }

    public function test_a_forbidden_user_never_learns_whether_a_receipt_exists(): void
    {
        $user = $this->clerk('Usher');

        $this->actingAs($user)->get(route('funeral.receipts.show', ['receiptId' => 999999]))->assertForbidden();
    }

    public function test_an_unknown_receipt_is_404_for_someone_allowed_and_a_non_number_has_no_route(): void
    {
        $this->open($this->receipt(), 'Finance Officer');
        $user = $this->clerk('Finance Officer');

        $this->actingAs($user)->get(route('funeral.receipts.show', ['receiptId' => 999999]))->assertNotFound();
        $this->actingAs($user)->get('/funeral/receipts/abc')->assertNotFound();
        $this->actingAs($user)->get('/funeral/receipts/99999999999999999999')->assertNotFound();
    }

    public function test_the_response_is_no_store(): void
    {
        $this->assertStringContainsString('no-store', (string) $this->open($this->receipt())->headers->get('Cache-Control'));
    }

    // ── what it shows ───────────────────────────────────────────────────────

    public function test_it_shows_everything_a_receipt_needs(): void
    {
        $r = $this->receipt([], ['method' => 'MOBILE_MONEY', 'notes' => 'Internal note about the payer']);
        $clerk = User::find($r->created_by);

        $page = $this->open($r)->assertOk();

        $page->assertSee('Rhema AoG · Funeral Board')->assertSee($r->number)
            ->assertSee('Date paid')->assertSee('15 Jan 2027')->assertSee('Recorded on')
            ->assertSee('Received from')->assertSee('Zz Receipt Payer')->assertSee('7100')
            ->assertSee('Oct 2026')->assertSee('Nov 2026')->assertSee('Dec 2026')
            ->assertSee('part: GH₵ 5.00 of GH₵ 10.00')
            ->assertSee('GH₵ 25.00')->assertSee('Mobile money')
            ->assertSee('Received by')->assertSee($clerk->name)
            ->assertSee('Standing after payment')->assertSee('In arrears')->assertSee('GH₵ 5.00');
        $page->assertDontSee('VOID');
    }

    public function test_the_notes_show_on_screen_but_not_on_the_printed_page(): void
    {
        $r = $this->receipt([], ['notes' => 'Internal note about the payer']);

        $html = $this->open($r)->getContent();

        $this->assertStringContainsString('Internal note about the payer', $html);
        $this->assertMatchesRegularExpression('/class="[^"]*no-print[^"]*"[^>]*>[^<]*(<[^>]+>[^<]*)*Internal note about the payer/s', $html);
        $this->assertStringContainsString('.no-print { display: none', $html);
    }

    public function test_a_linked_member_shows_the_church_name_and_no_phone_or_member_id(): void
    {
        $church = Member::create(['first_name' => 'Zzama', 'last_name' => 'Linkedname', 'phone' => '0241112233']);
        $r = $this->receipt(['member_id' => $church->id, 'phone' => '0249998877']);

        $page = $this->open($r)->assertOk();

        $page->assertSee('Zzama Linkedname')->assertDontSee('Zz Receipt Payer');
        foreach (['0241112233', '0249998877', '024 111 2233', '233241112233', $church->member_id] as $secret) {
            $page->assertDontSee($secret);
        }
    }

    public function test_the_page_is_built_from_the_snapshot_so_it_never_changes_afterwards(): void
    {
        $church = Member::create(['first_name' => 'Zzama', 'last_name' => 'Original']);
        $r = $this->receipt(['member_id' => $church->id]);
        $m = FuneralMembership::find($r->payer_membership_id);
        $before = $this->open($r)->getContent();

        $church->update(['first_name' => 'Renamed', 'last_name' => 'Person']);           // the church member is renamed
        $m->update(['member_id' => null, 'full_name' => 'Zz Another Name']);             // unlinked and renamed
        $this->saveReceipt($m, '50.00', $this->clerk('Finance Officer'));                // later payments change the live standing
        $m->update(['dues_start' => '2026-12', 'is_active' => false, 'withdrawal_date' => '2026-12-31']);

        $after = $this->open($r)->getContent();

        $this->assertStringNotContainsString('Renamed', $after);
        $this->assertStringNotContainsString('Zz Another Name', $after);
        $this->assertStringContainsString('Zzama Original', $after);
        $this->assertStringContainsString('In arrears', $after);
        // Everything except the one-time "Payment recorded" flash (it belongs to whichever save came last) is identical.
        $strip = fn (string $html) => preg_replace('/<div class="flash no-print">.*?<\/div>/s', '', $html);
        $this->assertSame($strip($before), $strip($after));
    }

    // ── VOID, A5 and A4 ─────────────────────────────────────────────────────

    public function test_a_voided_receipt_shows_a_void_stamp_with_the_reason(): void
    {
        $r = $this->receipt();
        $r->forceFill(['status' => 'VOID', 'void_reason' => 'Entered for the wrong member', 'voided_at' => now(), 'voided_by' => 1])->save();

        $this->open($r)->assertOk()->assertSee('VOID')->assertSee('Entered for the wrong member')->assertSee($r->number);
    }

    public function test_the_default_is_a5_portrait_and_a_link_offers_a4(): void
    {
        $r = $this->receipt();

        $html = $this->open($r)->getContent();

        $this->assertStringContainsString('size: A5 portrait', $html);
        $this->assertStringNotContainsString('size: A4 portrait', $html);
        $this->assertStringContainsString(route('funeral.receipts.show', ['receiptId' => $r->id, 'size' => 'a4']), $html);
    }

    public function test_the_a4_link_switches_the_print_size_and_anything_else_is_a5(): void
    {
        $r = $this->receipt();

        $a4 = $this->open($r, 'Finance Officer', ['size' => 'a4'])->getContent();
        $this->assertStringContainsString('size: A4 portrait', $a4);
        $this->assertStringNotContainsString('size: A5 portrait', $a4);

        foreach (['a6', 'A4;', '<script>', '', 'a5'] as $junk) {
            $this->assertStringContainsString('size: A5 portrait', $this->open($r, 'Finance Officer', ['size' => $junk])->getContent(), $junk);
        }
        $this->actingAs($this->clerk())->get(route('funeral.receipts.show', ['receiptId' => $r->id, 'size' => ['x']]))->assertOk();
    }

    public function test_the_toolbar_links_only_to_pages_the_user_may_open(): void
    {
        $r = $this->receipt();

        $finance = $this->open($r, 'Finance Officer')->getContent();
        $this->assertStringContainsString(route('funeral.record'), $finance);
        $this->assertStringNotContainsString('href="'.route('funeral.show', $r->payer_membership_id).'"', $finance);

        $pastor = $this->open($r, 'Pastor')->getContent();
        $this->assertStringContainsString(route('funeral.show', $r->payer_membership_id), $pastor);
        $this->assertStringNotContainsString('href="'.route('funeral.record').'"', $pastor);
    }

    // ── cost and safety ─────────────────────────────────────────────────────

    public function test_viewing_writes_nothing_and_the_query_count_does_not_grow_with_the_months(): void
    {
        $short = $this->receipt();
        $m = $this->membership(['full_name' => 'Zz Long Receipt', 'dues_start' => '2026-01', 'funeral_member_no' => 7200]);
        $this->saveReceipt($m, '160.00', $this->clerk());
        $long = FuneralReceipt::orderByDesc('id')->firstOrFail();
        $viewer = $this->clerk('Finance Officer');
        $this->actingAs($viewer)->get(route('funeral.receipts.show', ['receiptId' => $short->id]));     // warm the permission cache

        $count = function (FuneralReceipt $r) use ($viewer) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($viewer)->get(route('funeral.receipts.show', ['receiptId' => $r->id]))->assertOk();
            $queries = array_column(DB::getQueryLog(), 'query');
            DB::disableQueryLog();

            return $queries;
        };
        $a = $count($short);
        $b = $count($long);

        $this->assertCount(count($a), $b);
        $this->assertLessThanOrEqual(8, count($a));
        $this->assertSame([], array_values(array_filter(array_merge($a, $b), fn ($q) => preg_match('/^\s*(insert|update|delete)/i', $q) && ! str_contains($q, '`sessions`'))));
    }
}
