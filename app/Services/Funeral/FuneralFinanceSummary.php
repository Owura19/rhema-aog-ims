<?php

namespace App\Services\Funeral;

use App\Models\FuneralDuesPayment;
use App\Models\FuneralLevyPayment;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The funeral board's dues and levies for the Finance Report's "Funeral Board" card. Reads only the funeral_*
 * tables and writes nothing. It is shown next to the Finance figures, never added to them.
 *
 * The period is applied to the funeral payment_date. The imported data has many months entered in bulk, so
 * payment_date is the date the payment was entered, not necessarily the month it was for.
 */
class FuneralFinanceSummary
{
    /**
     * @param  ?CarbonInterface  $from  inclusive; null = open
     * @param  ?CarbonInterface  $to  inclusive; null = open
     * @return null|array{
     *   dues_count: int, dues_total: string, levy_count: int, levy_total: string, members_paid: int,
     *   per_year: list<array{year: int, count: int, total: string}>, records_to: ?string
     * }  null when no funeral payments have been imported at all
     */
    public function for(?CarbonInterface $from = null, ?CarbonInterface $to = null, ?int $year = null, ?int $month = null): ?array
    {
        $recordsTo = app(FuneralFacts::class)->recordsTo();
        if ($recordsTo === null) {
            return null;
        }

        $scope = function (Builder $q) use ($from, $to, $year, $month) {
            $q->where('status', 'COMPLETED');
            if ($from || $to) {
                $from && $q->whereDate('payment_date', '>=', $from->toDateString());
                $to && $q->whereDate('payment_date', '<=', $to->toDateString());
            } elseif ($year !== null) {
                $q->whereYear('payment_date', $year);
                $month && $q->whereMonth('payment_date', $month);
            }
        };

        $dues = FuneralDuesPayment::query()->tap($scope);
        $levies = FuneralLevyPayment::query()->tap($scope);

        $payers = (clone $dues)->select('funeral_membership_id')
            ->union((clone $levies)->select('funeral_membership_id'))
            ->get()->count();

        $perYear = FuneralDuesPayment::query()->tap($scope)
            ->selectRaw('YEAR(payment_date) as yr, COUNT(*) as n, SUM(amount) as total')
            ->groupBy('yr')->orderBy('yr')->get()
            ->map(fn ($r) => ['year' => (int) $r->yr, 'count' => (int) $r->n, 'total' => $this->money($r->total)])->all();

        return [
            'dues_count' => (clone $dues)->count(),
            'dues_total' => $this->money((clone $dues)->sum('amount')),
            'levy_count' => (clone $levies)->count(),
            'levy_total' => $this->money((clone $levies)->sum('amount')),
            'members_paid' => $payers,
            'per_year' => $perYear,
            'records_to' => $recordsTo,
        ];
    }

    private function money(mixed $amount): string
    {
        $pesewas = (int) round(((float) $amount) * 100);

        return intdiv($pesewas, 100).'.'.str_pad((string) ($pesewas % 100), 2, '0', STR_PAD_LEFT);
    }
}
