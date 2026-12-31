<?php

namespace Tests\Feature\Funeral;

use App\Models\FuneralDuesPayment;
use App\Models\FuneralEvent;
use App\Models\FuneralLevyPayment;
use App\Models\FuneralMembership;
use Illuminate\Support\Facades\DB;

/** Builders shared by the funeral standing tests. Synthetic people only. */
trait FuneralFixtures
{
    private int $fixtureNo = 0;

    protected function membership(array $overrides = []): FuneralMembership
    {
        $this->fixtureNo++;

        return FuneralMembership::create($overrides + [
            'funeral_member_no' => 1000 + $this->fixtureNo, 'full_name' => 'Zz Person '.$this->fixtureNo,
            'is_active' => true, 'dues_start' => '2026-01',
        ]);
    }

    protected function event(array $overrides = []): FuneralEvent
    {
        $event = FuneralEvent::create($overrides + ['deceased_name' => 'Zz Late '.(++$this->fixtureNo), 'levy_amount' => '10.00', 'date_recorded' => '2026-03-29']);

        return $event;
    }

    /** A liability row: this membership owes this event's levy. */
    protected function owes(FuneralMembership $m, FuneralEvent $e, ?string $amount = null): void
    {
        DB::table('funeral_levy_liabilities')->insert([
            'funeral_event_id' => $e->id, 'funeral_membership_id' => $m->id, 'amount_due' => $amount ?? $e->levy_amount,
            'source' => 'backfill', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** One dues payment; the amount defaults to the schedule rate (GHS 5 before 2024-01, GHS 10 after). */
    protected function paidDues(FuneralMembership $m, string $period, ?string $amount = null, string $status = 'COMPLETED', string $origin = 'imported', string $date = '2026-10-11'): FuneralDuesPayment
    {
        $payment = new FuneralDuesPayment(['funeral_membership_id' => $m->id, 'period' => $period, 'amount' => $amount ?? ($period >= '2024-01' ? '10.00' : '5.00'), 'payment_date' => $date, 'status' => $status]);
        $payment->origin = $origin;
        $payment->save();

        return $payment;
    }

    protected function paidLevy(FuneralMembership $m, FuneralEvent $e, ?string $amount = null, string $status = 'COMPLETED', string $date = '2026-05-01'): FuneralLevyPayment
    {
        return FuneralLevyPayment::create(['funeral_membership_id' => $m->id, 'funeral_event_id' => $e->id, 'amount' => $amount ?? $e->levy_amount, 'payment_date' => $date, 'status' => $status]);
    }

    /** Dues paid in full for every month from $from to $to inclusive (YYYY-MM). */
    protected function paidDuesRange(FuneralMembership $m, string $from, string $to): void
    {
        for ($p = $from; $p <= $to; $p = date('Y-m', strtotime($p.'-01 +1 month'))) {
            $this->paidDues($m, $p);
        }
    }
}
