<?php

namespace Tests\Feature\Funeral;

use App\Models\FuneralChange;
use App\Models\FuneralDuesPayment;
use App\Models\FuneralEvent;
use App\Models\FuneralLevyPayment;
use App\Models\FuneralMembership;
use App\Models\Member;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Pinned before the collections schema exists: every funeral surface (Finance Report card, Giving
 * Statement section, Funeral pages, member profile card) must show exactly the same figures after
 * the new columns and tables arrive. The snapshot holds no ids and no timestamps.
 */
class FuneralSurfacesPinnedTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Member $member;

    private FuneralMembership $linked;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->admin = User::factory()->create()->assignRole('Super Admin');
        $this->member = Member::create(['first_name' => 'Ama', 'last_name' => 'Pinned']);

        $this->linked = FuneralMembership::create([
            'funeral_member_no' => 11, 'full_name' => 'Ama Pinned', 'member_id' => $this->member->id, 'enrolled_date' => '2023-05-01',
            'monthly_dues_amount' => '10.00', 'is_active' => true, 'dues_start' => '2023-05', 'import_batch' => 1,
        ]);
        $holding = FuneralMembership::create([
            'funeral_member_no' => 12, 'full_name' => 'Kofi Holding', 'phone' => '0244000000', 'is_active' => false,
            'withdrawal_date' => '2025-06-30', 'withdrawal_reason' => 'Moved away', 'import_batch' => 2,
        ]);
        $e1 = FuneralEvent::create(['deceased_name' => 'Late Alpha', 'date_recorded' => '2026-08-10', 'levy_amount' => '10.00']);
        $e2 = FuneralEvent::create(['deceased_name' => 'Late Beta', 'date_recorded' => '2026-09-01', 'levy_amount' => '15.00']);

        foreach ([['2026-01', '10.00', '2026-08-02'], ['2026-02', '10.00', '2026-08-20'], ['2026-03', '10.00', '2026-09-05'], ['2024-01', '5.00', '2025-01-10']] as [$p, $a, $d]) {
            FuneralDuesPayment::create(['funeral_membership_id' => $this->linked->id, 'period' => $p, 'amount' => $a, 'payment_date' => $d, 'payment_method' => 'CASH', 'receipt_number' => 'OLD-'.$p]);
        }
        FuneralDuesPayment::create(['funeral_membership_id' => $this->linked->id, 'period' => '2026-04', 'amount' => '10.00', 'payment_date' => '2026-08-03', 'status' => 'VOID', 'void_reason' => 'Entered twice']);
        FuneralDuesPayment::create(['funeral_membership_id' => $holding->id, 'period' => '2025-02', 'amount' => '10.00', 'payment_date' => '2025-03-01']);
        FuneralLevyPayment::create(['funeral_membership_id' => $this->linked->id, 'funeral_event_id' => $e1->id, 'amount' => '10.00', 'payment_date' => '2026-08-12']);
        FuneralLevyPayment::create(['funeral_membership_id' => $this->linked->id, 'funeral_event_id' => $e2->id, 'amount' => '15.00', 'payment_date' => '2026-09-01', 'payment_method' => 'MOBILE_MONEY']);
        FuneralLevyPayment::create(['funeral_membership_id' => $holding->id, 'funeral_event_id' => $e1->id, 'amount' => '10.00', 'payment_date' => '2026-08-15']);
        FuneralChange::create(['funeral_membership_id' => $this->linked->id, 'member_id' => $this->member->id, 'source' => 'import', 'field' => 'funeral_membership', 'new_value' => 'Imported']);
    }

    /** JSON round trip, then drop every id and timestamp key so the snapshot is stable between runs. */
    private function clean(mixed $value): mixed
    {
        $value = json_decode(json_encode($value), true);
        $strip = function (&$node) use (&$strip) {
            if (! is_array($node)) {
                return;
            }
            foreach (array_keys($node) as $key) {
                if (is_string($key) && (str_ends_with($key, 'id') || in_array($key, ['created_at', 'updated_at', 'linked_at'], true))) {
                    unset($node[$key]);
                }
            }
            foreach ($node as &$child) {
                $strip($child);
            }
        };
        $strip($value);

        return $value;
    }

    private function page(string $name, array $params = [])
    {
        return $this->actingAs($this->admin)->get(route($name, $params))->assertOk();
    }

    private function snapshot(): array
    {
        $finance = $this->page('finance.report', ['year' => 2026])->viewData('funeral');
        $financeAll = $this->page('finance.report', ['date_from' => '2020-01-01'])->viewData('funeral');
        $statement = $this->page('member-ledger.show', ['member' => $this->member, 'from' => '2020-01-01', 'to' => '2026-12-31'])->viewData('funeral');
        $print = $this->page('member-ledger.print', ['member' => $this->member, 'from' => '2020-01-01', 'to' => '2026-12-31'])->viewData('funeral');
        $profile = $this->page('members.show', ['member' => $this->member])->viewData('funeral');
        $index = $this->page('funeral.index');
        $holding = $this->page('funeral.holding');
        $events = $this->page('funeral.events');
        $show = $this->page('funeral.show', ['membership' => $this->linked]);

        return $this->clean([
            'finance' => $finance, 'finance_all' => $financeAll, 'statement' => $statement, 'print' => $print,
            'profile' => $profile,
            'index' => $index->viewData('rows')->items(), 'index_counts' => [$index->viewData('linkedCount'), $index->viewData('holdingCount')],
            'holding' => $holding->viewData('rows')->items(),
            'events' => $events->viewData('events'),
            'show_facts' => $show->viewData('facts'), 'show_records_to' => $show->viewData('recordsTo'),
            'show_dues' => $show->viewData('dues'), 'show_levies' => $show->viewData('levies')->values(), 'show_changes' => $show->viewData('changes'),
        ]);
    }

    public function test_every_funeral_surface_shows_the_pinned_figures(): void
    {
        $extras = [];
        $snapshot = $this->restrict($this->snapshot(), self::EXPECTED, $extras);

        $this->assertSame(self::EXPECTED, $snapshot);
        // Whatever the collections schema added to a row must still hold its "nothing happened" default.
        foreach ($extras as $path => $value) {
            $key = substr($path, strrpos($path, '.') + 1);
            $this->assertArrayHasKey($key, self::NEW_COLUMN_DEFAULTS, "unexpected new key {$path}");
            $this->assertSame(self::NEW_COLUMN_DEFAULTS[$key], $value, "new column {$path} is not at its default");
        }
    }

    /** What the collections schema (stage 1) may add to an existing row, and the value it must hold. */
    private const NEW_COLUMN_DEFAULTS = [
        'origin' => 'imported', 'status' => 'ACTIVE', 'raised_by' => null, 'recorded_by' => null, 'voided_by' => null,
        'void_reason' => null, 'voided_at' => null, 'notes' => null, 'withdrawn_by' => null, 'reason' => null,
    ];

    /** The snapshot cut back to the keys of $expected; every other key is reported in $extras by path. */
    private function restrict(array $actual, array $expected, array &$extras, string $path = ''): array
    {
        $out = [];
        foreach ($actual as $key => $value) {
            $here = $path === '' ? (string) $key : $path.'.'.$key;
            if (! array_key_exists($key, $expected)) {
                $extras[$here] = $value;

                continue;
            }
            $out[$key] = is_array($value) && is_array($expected[$key]) ? $this->restrict($value, $expected[$key], $extras, $here) : $value;
        }

        return $out;
    }

    public function test_the_surfaces_render_the_money_a_reader_sees(): void
    {
        $this->actingAs($this->admin)->get(route('finance.report', ['year' => 2026]))->assertSee('Funeral Board')->assertSee('30.00');
        $this->actingAs($this->admin)->get(route('funeral.show', $this->linked))->assertSee('Ama Pinned');
        $this->actingAs($this->admin)->get(route('members.show', $this->member))->assertSee('Funeral Board');
        $this->actingAs($this->admin)->get(route('member-ledger.show', ['member' => $this->member, 'from' => '2020-01-01', 'to' => '2026-12-31']))->assertSee('Funeral');
    }

    private const EXPECTED = array (
  'finance' => 
  array (
    'dues_count' => 3,
    'dues_total' => '30.00',
    'levy_count' => 3,
    'levy_total' => '35.00',
    'per_year' => 
    array (
      0 => 
      array (
        'year' => 2026,
        'count' => 3,
        'total' => '30.00',
      ),
    ),
    'records_to' => '2026-09-05',
  ),
  'finance_all' => 
  array (
    'dues_count' => 5,
    'dues_total' => '45.00',
    'levy_count' => 3,
    'levy_total' => '35.00',
    'per_year' => 
    array (
      0 => 
      array (
        'year' => 2025,
        'count' => 2,
        'total' => '15.00',
      ),
      1 => 
      array (
        'year' => 2026,
        'count' => 3,
        'total' => '30.00',
      ),
    ),
    'records_to' => '2026-09-05',
  ),
  'statement' => 
  array (
    'records_to' => '2026-09-05',
    'blocks' => 
    array (
      0 => 
      array (
        'label' => 'Ama Pinned',
        'funeral_member_no' => 11,
        'dues_count' => 4,
        'dues_total' => '35.00',
        'periods' => 'Jan 2024, Jan 2026 to Mar 2026',
        'levy_count' => 2,
        'levy_total' => '25.00',
        'events' => 
        array (
          0 => 'Late Alpha',
          1 => 'Late Beta',
        ),
        'rows' => 
        array (
          0 => 
          array (
            'date' => '2025-01-10T00:00:00.000000Z',
            'type' => 'Dues',
            'what' => 'Jan 2024',
            'amount' => '5.00',
            'sort' => 0,
          ),
          1 => 
          array (
            'date' => '2026-08-02T00:00:00.000000Z',
            'type' => 'Dues',
            'what' => 'Jan 2026',
            'amount' => '10.00',
            'sort' => 0,
          ),
          2 => 
          array (
            'date' => '2026-08-12T00:00:00.000000Z',
            'type' => 'Levy',
            'what' => 'Late Alpha',
            'amount' => '10.00',
            'sort' => 1,
          ),
          3 => 
          array (
            'date' => '2026-08-20T00:00:00.000000Z',
            'type' => 'Dues',
            'what' => 'Feb 2026',
            'amount' => '10.00',
            'sort' => 0,
          ),
          4 => 
          array (
            'date' => '2026-09-01T00:00:00.000000Z',
            'type' => 'Levy',
            'what' => 'Late Beta',
            'amount' => '15.00',
            'sort' => 1,
          ),
          5 => 
          array (
            'date' => '2026-09-05T00:00:00.000000Z',
            'type' => 'Dues',
            'what' => 'Mar 2026',
            'amount' => '10.00',
            'sort' => 0,
          ),
        ),
      ),
    ),
  ),
  'print' => 
  array (
    'records_to' => '2026-09-05',
    'blocks' => 
    array (
      0 => 
      array (
        'label' => 'Ama Pinned',
        'funeral_member_no' => 11,
        'dues_count' => 4,
        'dues_total' => '35.00',
        'periods' => 'Jan 2024, Jan 2026 to Mar 2026',
        'levy_count' => 2,
        'levy_total' => '25.00',
        'events' => 
        array (
          0 => 'Late Alpha',
          1 => 'Late Beta',
        ),
        'rows' => 
        array (
          0 => 
          array (
            'date' => '2025-01-10T00:00:00.000000Z',
            'type' => 'Dues',
            'what' => 'Jan 2024',
            'amount' => '5.00',
            'sort' => 0,
          ),
          1 => 
          array (
            'date' => '2026-08-02T00:00:00.000000Z',
            'type' => 'Dues',
            'what' => 'Jan 2026',
            'amount' => '10.00',
            'sort' => 0,
          ),
          2 => 
          array (
            'date' => '2026-08-12T00:00:00.000000Z',
            'type' => 'Levy',
            'what' => 'Late Alpha',
            'amount' => '10.00',
            'sort' => 1,
          ),
          3 => 
          array (
            'date' => '2026-08-20T00:00:00.000000Z',
            'type' => 'Dues',
            'what' => 'Feb 2026',
            'amount' => '10.00',
            'sort' => 0,
          ),
          4 => 
          array (
            'date' => '2026-09-01T00:00:00.000000Z',
            'type' => 'Levy',
            'what' => 'Late Beta',
            'amount' => '15.00',
            'sort' => 1,
          ),
          5 => 
          array (
            'date' => '2026-09-05T00:00:00.000000Z',
            'type' => 'Dues',
            'what' => 'Mar 2026',
            'amount' => '10.00',
            'sort' => 0,
          ),
        ),
      ),
    ),
  ),
  'profile' => 
  array (
    'records_to' => '2026-09-05',
    'memberships' => 
    array (
      0 => 
      array (
        'membership' => 
        array (
          'funeral_member_no' => 11,
          'linked_by' => NULL,
          'full_name' => 'Ama Pinned',
          'phone' => NULL,
          'enrolled_date' => '2023-05-01T00:00:00.000000Z',
          'monthly_dues_amount' => '10.00',
          'enrollment_status' => NULL,
          'is_active' => true,
          'dues_start' => '2023-05',
          'withdrawal_date' => NULL,
          'withdrawal_reason' => NULL,
          'notes' => NULL,
          'import_batch' => 1,
        ),
        'facts' => 
        array (
          'first_period' => '2024-01',
          'last_period' => '2026-03',
          'gaps' => 
          array (
            0 => '2024-02',
            1 => '2024-03',
            2 => '2024-04',
            3 => '2024-05',
            4 => '2024-06',
            5 => '2024-07',
            6 => '2024-08',
            7 => '2024-09',
            8 => '2024-10',
            9 => '2024-11',
            10 => '2024-12',
            11 => '2025-01',
            12 => '2025-02',
            13 => '2025-03',
            14 => '2025-04',
            15 => '2025-05',
            16 => '2025-06',
            17 => '2025-07',
            18 => '2025-08',
            19 => '2025-09',
            20 => '2025-10',
            21 => '2025-11',
            22 => '2025-12',
          ),
          'gap_count' => 23,
          'last_payment_date' => '2026-09-05',
          'levies_total' => '25.00',
          'events_total' => 2,
        ),
      ),
    ),
  ),
  'index' => 
  array (
    0 => 
    array (
      'funeral_member_no' => 11,
      'linked_by' => NULL,
      'full_name' => 'Ama Pinned',
      'phone' => NULL,
      'enrolled_date' => '2023-05-01T00:00:00.000000Z',
      'monthly_dues_amount' => '10.00',
      'enrollment_status' => NULL,
      'is_active' => true,
      'dues_start' => '2023-05',
      'withdrawal_date' => NULL,
      'withdrawal_reason' => NULL,
      'notes' => NULL,
      'import_batch' => 1,
      'm_first' => 'Ama',
      'm_last' => 'Pinned',
      'm_code' => 'GW-00001',
    ),
  ),
  'index_counts' => 
  array (
    0 => 1,
    1 => 1,
  ),
  'holding' => 
  array (
    0 => 
    array (
      'funeral_member_no' => 12,
      'linked_by' => NULL,
      'full_name' => 'Kofi Holding',
      'phone' => '0244000000',
      'enrolled_date' => NULL,
      'monthly_dues_amount' => '0.00',
      'enrollment_status' => NULL,
      'is_active' => false,
      'dues_start' => NULL,
      'withdrawal_date' => '2025-06-30T00:00:00.000000Z',
      'withdrawal_reason' => 'Moved away',
      'notes' => NULL,
      'import_batch' => 2,
      'dues_payments_count' => 1,
      'levy_payments_count' => 1,
    ),
  ),
  'events' => 
  array (
    0 => 
    array (
      'deceased_name' => 'Late Beta',
      'date_of_death' => NULL,
      'date_recorded' => '2026-09-01T00:00:00.000000Z',
      'levy_amount' => '15.00',
      'notes' => NULL,
      'levy_payments_count' => 1,
      'levy_payments_sum_amount' => '15.00',
    ),
    1 => 
    array (
      'deceased_name' => 'Late Alpha',
      'date_of_death' => NULL,
      'date_recorded' => '2026-08-10T00:00:00.000000Z',
      'levy_amount' => '10.00',
      'notes' => NULL,
      'levy_payments_count' => 2,
      'levy_payments_sum_amount' => '20.00',
    ),
  ),
  'show_facts' => 
  array (
    'first_period' => '2024-01',
    'last_period' => '2026-03',
    'gaps' => 
    array (
      0 => '2024-02',
      1 => '2024-03',
      2 => '2024-04',
      3 => '2024-05',
      4 => '2024-06',
      5 => '2024-07',
      6 => '2024-08',
      7 => '2024-09',
      8 => '2024-10',
      9 => '2024-11',
      10 => '2024-12',
      11 => '2025-01',
      12 => '2025-02',
      13 => '2025-03',
      14 => '2025-04',
      15 => '2025-05',
      16 => '2025-06',
      17 => '2025-07',
      18 => '2025-08',
      19 => '2025-09',
      20 => '2025-10',
      21 => '2025-11',
      22 => '2025-12',
    ),
    'gap_count' => 23,
    'last_payment_date' => '2026-09-05',
    'levies_total' => '25.00',
    'events_total' => 2,
  ),
  'show_records_to' => '2026-09-05',
  'show_dues' => 
  array (
    0 => 
    array (
      'period' => '2026-04',
      'amount' => '10.00',
      'payment_date' => '2026-08-03T00:00:00.000000Z',
      'payment_method' => 'CASH',
      'payment_number' => NULL,
      'receipt_number' => NULL,
      'status' => 'VOID',
      'void_reason' => 'Entered twice',
      'voided_at' => NULL,
      'notes' => NULL,
    ),
    1 => 
    array (
      'period' => '2026-03',
      'amount' => '10.00',
      'payment_date' => '2026-09-05T00:00:00.000000Z',
      'payment_method' => 'CASH',
      'payment_number' => NULL,
      'receipt_number' => 'OLD-2026-03',
      'status' => 'COMPLETED',
      'void_reason' => NULL,
      'voided_at' => NULL,
      'notes' => NULL,
    ),
    2 => 
    array (
      'period' => '2026-02',
      'amount' => '10.00',
      'payment_date' => '2026-08-20T00:00:00.000000Z',
      'payment_method' => 'CASH',
      'payment_number' => NULL,
      'receipt_number' => 'OLD-2026-02',
      'status' => 'COMPLETED',
      'void_reason' => NULL,
      'voided_at' => NULL,
      'notes' => NULL,
    ),
    3 => 
    array (
      'period' => '2026-01',
      'amount' => '10.00',
      'payment_date' => '2026-08-02T00:00:00.000000Z',
      'payment_method' => 'CASH',
      'payment_number' => NULL,
      'receipt_number' => 'OLD-2026-01',
      'status' => 'COMPLETED',
      'void_reason' => NULL,
      'voided_at' => NULL,
      'notes' => NULL,
    ),
    4 => 
    array (
      'period' => '2024-01',
      'amount' => '5.00',
      'payment_date' => '2025-01-10T00:00:00.000000Z',
      'payment_method' => 'CASH',
      'payment_number' => NULL,
      'receipt_number' => 'OLD-2024-01',
      'status' => 'COMPLETED',
      'void_reason' => NULL,
      'voided_at' => NULL,
      'notes' => NULL,
    ),
  ),
  'show_levies' => 
  array (
    0 => 
    array (
      'amount' => '15.00',
      'payment_date' => '2026-09-01T00:00:00.000000Z',
      'payment_method' => 'MOBILE_MONEY',
      'receipt_number' => NULL,
      'status' => 'COMPLETED',
      'event' => 
      array (
        'deceased_name' => 'Late Beta',
        'date_of_death' => NULL,
        'date_recorded' => '2026-09-01T00:00:00.000000Z',
        'levy_amount' => '15.00',
        'notes' => NULL,
      ),
    ),
    1 => 
    array (
      'amount' => '10.00',
      'payment_date' => '2026-08-12T00:00:00.000000Z',
      'payment_method' => 'CASH',
      'receipt_number' => NULL,
      'status' => 'COMPLETED',
      'event' => 
      array (
        'deceased_name' => 'Late Alpha',
        'date_of_death' => NULL,
        'date_recorded' => '2026-08-10T00:00:00.000000Z',
        'levy_amount' => '10.00',
        'notes' => NULL,
      ),
    ),
  ),
  'show_changes' => 
  array (
    0 => 
    array (
      'user_name' => NULL,
      'source' => 'import',
      'field' => 'funeral_membership',
      'old_value' => NULL,
      'new_value' => 'Imported',
    ),
  ),
);
}
