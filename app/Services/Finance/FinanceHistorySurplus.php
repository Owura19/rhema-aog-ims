<?php

namespace App\Services\Finance;

use App\Models\FinanceHistoryImport;
use App\Models\FinanceHistoryLine;

/**
 * The surplus of the imported half-year report (Jan to Jun 2026), in pesewas, for the Balance Sheet memo line.
 * Read-only: it reads finance_history_lines of the active (not superseded) imports and writes nothing.
 *
 * Only line-level rows count (sub-lines just break a line down). The Harvest and Project expense lines repeat
 * the same income lines, so they cancel out and are left out of both sides.
 */
class FinanceHistorySurplus
{
    /** The surplus in pesewas (negative for a deficit), or null when no history has been imported. */
    public function pesewas(): ?int
    {
        $rows = FinanceHistoryLine::query()
            ->whereIn('import_id', FinanceHistoryImport::active()->select('id'))
            ->where('sub_line', '')
            ->get(['section', 'ref', 'amount_pesewas']);

        if ($rows->isEmpty()) {
            return null;
        }

        $mirrors = array_column(array_filter(config('weekly_report.excel.expense'), fn ($d) => ! empty($d['mirror'])), 'mirror', 'ref');
        $mirrored = array_values($mirrors);   // income refs that the expense side repeats

        $surplus = 0;
        foreach ($rows as $row) {
            if ($row->section === 'income') {
                $surplus += in_array($row->ref, $mirrored, true) ? 0 : $row->amount_pesewas;
            } elseif (! isset($mirrors[$row->ref])) {
                $surplus -= $row->amount_pesewas;
            }
        }

        return $surplus;
    }
}
