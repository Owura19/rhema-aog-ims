<?php

namespace App\Services\Harvest;

use App\Models\Harvest;
use App\Models\Pledge;
use Illuminate\Support\Collection;

/**
 * The pledger list of a harvest campaign: the one place the Harvest page and its PDF and
 * Excel exports get their rows and totals from, so the three can never disagree.
 *
 * Read-only. A pledger's paid amount is the sum of the pledge's payments (Finance-linked
 * harvest money is a payment on the pledge too), exactly as Pledge::total_paid; balance and
 * percent follow Pledge::balance and Pledge::progress_percent. The payments are loaded once
 * for the whole list, so a long list costs two queries instead of several per pledger.
 */
class HarvestPledgerList
{
    /** @var Collection<int, array<string, mixed>> */
    private Collection $all;

    public function __construct(private readonly Harvest $harvest, private readonly ?string $term = null)
    {
        $this->all = $harvest->pledges()
            ->with(['member', 'payments'])
            ->where('status', '!=', 'Cancelled')
            ->get()
            ->map(fn (Pledge $pledge) => $this->row($pledge))
            // Largest pledge first; equal amounts by name, then by id, so the order never wobbles.
            ->sort(fn (array $a, array $b) => [$b['pledged'], mb_strtolower($a['name']), $a['pledge']->id]
                <=> [$a['pledged'], mb_strtolower($b['name']), $b['pledge']->id])
            ->values();
    }

    public static function for(Harvest $harvest, ?string $term = null): self
    {
        return new self($harvest, $term);
    }

    /** The typed search, trimmed and limited to 100 characters; null when nothing was typed. */
    public static function cleanTerm(mixed $term): ?string
    {
        $term = mb_substr(trim((string) $term), 0, 100);

        return $term === '' ? null : $term;
    }

    /** @return array<string, mixed> */
    private function row(Pledge $pledge): array
    {
        $pledged = (float) $pledge->amount_pledged;
        $paid    = (float) $pledge->payments->sum('amount');

        return [
            'pledge'    => $pledge,
            'name'      => $pledge->pledger_label,
            'reference' => (string) $pledge->reference,
            'pledged'   => $pledged,
            'paid'      => $paid,
            'balance'   => max(0, $pledged - $paid),
            'percent'   => $pledged <= 0 ? 0 : min(100, round(($paid / $pledged) * 100, 1)),
            'status'    => $pledge->status === 'Fulfilled' ? 'Fulfilled' : 'Active',
        ];
    }

    /** Every pledger of the campaign, Cancelled pledges left out. */
    public function everyone(): Collection
    {
        return $this->all;
    }

    /** The pledgers shown: all of them, or those whose name or reference contains the search term. */
    public function rows(): Collection
    {
        $term = self::cleanTerm($this->term);
        if ($term === null) {
            return $this->all;
        }

        return $this->all->filter(fn (array $row) => mb_stripos($row['name'] . ' ' . $row['reference'], $term) !== false)->values();
    }

    public function isFiltered(): bool
    {
        return self::cleanTerm($this->term) !== null;
    }

    public function term(): ?string
    {
        return self::cleanTerm($this->term);
    }

    /** The campaign's four figures: always the whole campaign, whatever is searched. */
    public function campaignTotals(): array
    {
        return [
            'target'      => (float) $this->harvest->target_amount,
            'pledged'     => $this->harvest->total_pledged,
            'collected'   => $this->harvest->total_paid,
            'outstanding' => $this->harvest->outstanding,
        ];
    }

    /** Totals of the rows shown, added up in pesewas. */
    public function rowTotals(): array
    {
        $rows  = $this->rows();
        $cents = fn (string $key) => (float) ($rows->sum(fn (array $r) => (int) round($r[$key] * 100)) / 100);

        return ['pledged' => $cents('pledged'), 'paid' => $cents('paid'), 'balance' => $cents('balance'), 'count' => $rows->count()];
    }
}
