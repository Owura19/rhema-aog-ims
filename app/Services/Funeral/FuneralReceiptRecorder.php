<?php

namespace App\Services\Funeral;

use App\Models\FuneralChange;
use App\Models\FuneralMembership;
use App\Models\FuneralReceipt;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Saves a funeral dues payment (Stage 4b-1: the save path only; voiding comes in 4b-2).
 *
 * In ONE transaction: lock the membership row, recompute what it has paid, split the amount again, refuse if the split
 * is not the one the clerk previewed, then write the receipt, one dues row per month, the standing snapshot and the audit
 * row. Any failure rolls the lot back. Recorded rows are origin 'recorded'; imported rows are never touched.
 */
class FuneralReceiptRecorder
{
    public function __construct(private readonly FuneralDuesAllocator $allocator, private readonly FuneralDuesRates $rates, private readonly FuneralStanding $standing) {}

    /** What the preview stamps on the form and the save compares: the member and the exact month-by-month split. */
    public static function fingerprint(int $membershipId, array $lines): string
    {
        $parts = array_map(fn ($l) => $l['period'].':'.$l['pay_cents'], $lines);

        return hash_hmac('sha256', $membershipId.'|'.implode(',', $parts), (string) config('app.key'));
    }

    /** Whole pesewas as "1234.50": plain digits, safe to store in a decimal column (no thousands comma). */
    private static function plain(int $pesewas): string
    {
        return intdiv($pesewas, 100).'.'.str_pad((string) ($pesewas % 100), 2, '0', STR_PAD_LEFT);
    }

    public static function validToken(mixed $token): bool
    {
        return is_string($token) && preg_match('/^[A-Za-z0-9]{20,64}$/', $token) === 1;
    }

    /**
     * @param  array{m:int, amount:string, date:string, method:string, notes:string, form_token:string, expected:string}  $in
     * @return array{receipt: FuneralReceipt, replayed: bool}
     *
     * @throws FuneralRecordRefused
     */
    public function save(array $in, User $user): array
    {
        if (! config('funeral.recording_enabled')) {
            throw new FuneralRecordRefused('Recording is not switched on yet.');
        }
        $canBackdate = $user->can('manage funeral');
        $today = Carbon::today()->toDateString();
        $error = FuneralDuesAllocator::checkDate($in['date'], $today, $this->cutover(), $canBackdate) ?? FuneralDuesAllocator::checkMethod($in['method']);
        if ($error !== null) {
            throw new FuneralRecordRefused($error);
        }
        if (mb_strlen($in['notes']) > 500) {
            throw new FuneralRecordRefused('The notes are too long (500 characters at most).');
        }

        // The same form sent twice (a double click, a back button) goes to the receipt it already made.
        if (($again = $this->replay($in['form_token'], $in['m'], $user)) !== null) {
            return ['receipt' => $again, 'replayed' => true];
        }

        try {
            $receipt = DB::transaction(fn () => $this->write($in, $user, $today), 2);
        } catch (QueryException $e) {
            // A second request with the same token got in between our check and our insert (unique form_token).
            if (($e->errorInfo[1] ?? null) === 1062 && ($again = $this->replay($in['form_token'], $in['m'], $user)) !== null) {
                return ['receipt' => $again, 'replayed' => true];
            }
            throw $e;
        }

        return ['receipt' => $receipt, 'replayed' => false];
    }

    private function replay(string $token, int $membershipId, User $user): ?FuneralReceipt
    {
        $existing = FuneralReceipt::where('form_token', $token)->first();
        if ($existing === null) {
            return null;
        }
        if ((int) $existing->payer_membership_id !== $membershipId || (int) $existing->created_by !== (int) $user->id) {
            throw new FuneralRecordRefused('This form was already used. Preview the payment again to save it.');
        }

        return $existing;
    }

    private function write(array $in, User $user, string $today): FuneralReceipt
    {
        // 1. Lock the member so two clerks cannot both use the same room, then look at what is true now.
        $row = DB::table('funeral_memberships')->where('id', $in['m'])->lockForUpdate()->first();
        if ($row === null) {
            throw new FuneralRecordRefused('That member was not found.');
        }
        $start = FuneralLevyRule::validMonth($row->dues_start) ? $row->dues_start : null;
        if (! $row->is_active && $row->withdrawal_date === null) {
            throw new FuneralRecordRefused('This member is marked not active and has no date of leaving, so dues cannot be recorded until that is fixed.');
        }
        if ($start === null) {
            throw new FuneralRecordRefused('This member has no dues start month on record, so dues cannot be recorded until one is set.');
        }

        $split = $this->allocator->allocate([
            'start' => $start, 'withdrawal_month' => $row->withdrawal_date !== null ? substr((string) $row->withdrawal_date, 0, 7) : null,
            'paid' => $this->paidByPeriod((int) $row->id), 'rate' => fn (string $p) => $this->rates->centsFor($p),
        ], $in['amount'], $today);
        if ($split['error'] !== null) {
            throw new FuneralRecordRefused($split['error']);
        }
        if (! hash_equals(self::fingerprint((int) $row->id, $split['lines']), $in['expected'])) {
            throw new FuneralRecordRefused("This member's standing changed since the preview, so the split would be different now. Check it again and save.");
        }

        // 2. The receipt, then its number (FRC-00012 once the id is known).
        $now = now();
        $receipt = (new FuneralReceipt)->forceFill([
            'form_token' => $in['form_token'], 'payer_membership_id' => $row->id, 'payment_date' => $in['date'], 'payment_method' => $in['method'],
            'total' => self::plain($split['allocated']), 'status' => 'COMPLETED', 'notes' => $in['notes'] !== '' ? $in['notes'] : null,
            'created_by' => $user->id,
        ]);
        $receipt->save();
        $number = sprintf('FRC-%05d', $receipt->id);
        $receipt->forceFill(['number' => $number])->save();

        // 3. One dues row per month, origin 'recorded'.
        DB::table('funeral_dues_payments')->insert(array_map(fn ($l) => [
            'funeral_membership_id' => $row->id, 'period' => $l['period'], 'amount' => self::plain($l['pay_cents']), 'payment_date' => $in['date'],
            'payment_method' => $in['method'], 'receipt_number' => $number, 'status' => 'COMPLETED', 'origin' => 'recorded', 'funeral_receipt_id' => $receipt->id,
            'recorded_by' => $user->id, 'created_at' => $now, 'updated_at' => $now,
        ], $split['lines']));

        // 4. What the member looks like after this payment, kept on the receipt for good.
        $model = (new FuneralMembership)->newFromBuilder((array) $row);
        $after = $this->standing->for($model);
        $receipt->forceFill(['snapshot' => $this->snapshot($row, $user, $split, $after)])->save();

        // 5. The audit row. No payer name in it: the receipt and the membership id already say who.
        $months = count($split['lines']);
        FuneralChange::create([
            'funeral_membership_id' => $row->id, 'member_id' => $row->member_id, 'user_id' => $user->id, 'user_name' => $user->name,
            'source' => 'receipt', 'field' => 'dues_receipt', 'old_value' => null,
            'new_value' => $number.' · GH₵ '.self::plain($split['allocated']).' · '.$months.' '.($months === 1 ? 'month' : 'months'),
            'funeral_receipt_id' => $receipt->id,
        ]);

        return $receipt;
    }

    private function snapshot(object $row, User $user, array $split, array $after): array
    {
        $name = $row->member_id !== null
            ? trim((string) DB::table('members')->where('id', $row->member_id)->selectRaw("CONCAT(first_name, ' ', last_name) as n")->value('n'))
            : trim((string) $row->full_name);

        return [
            'payer_name' => $name !== '' ? $name : '—',
            'funeral_no' => (int) $row->funeral_member_no,
            'received_by' => $user->name,
            'standing' => [
                'verdict' => $after['verdict'], 'dues_owed' => $after['dues']['arrears_total']['amount'], 'dues_months' => $after['dues']['months_unpaid'],
                'levies_unpaid' => $after['levies']['unpaid_count'], 'levies_owed' => $after['levies']['unpaid_amount'],
                'total_owed' => $after['total_owed']['amount'], 'paid_through' => $after['dues']['paid_through'], 'per_records_to' => $after['per_records_to'],
            ],
            'lines' => array_map(fn ($l) => [
                'period' => $l['period'], 'kind' => $l['kind'], 'rate' => self::plain($l['rate_cents']), 'paid_before' => self::plain($l['paid_cents']),
                'pay' => self::plain($l['pay_cents']), 'after' => self::plain($l['after_cents']),
                'completes' => (bool) $l['completes'], 'part' => ! $l['completes'],
            ], $split['lines']),
        ];
    }

    /** Pesewas held per period by completed rows, imported and recorded alike (the same sums FuneralStanding uses). */
    private function paidByPeriod(int $membershipId): array
    {
        $out = [];
        foreach (DB::table('funeral_dues_payments')->where('funeral_membership_id', $membershipId)->where('status', 'COMPLETED')->groupBy('period')
            ->selectRaw('period, CAST(SUM(ROUND(amount * 100)) AS SIGNED) as cents')->get() as $r) {
            $out[$r->period] = (int) $r->cents;
        }

        return $out;
    }

    private function cutover(): string
    {
        try {
            return Carbon::parse((string) config('funeral.cutover_date'))->toDateString();
        } catch (\Throwable) {
            return '2027-01-01';
        }
    }
}
