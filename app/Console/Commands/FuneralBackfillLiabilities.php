<?php

namespace App\Console\Commands;

use App\Services\Funeral\FuneralLiabilityBackfill;
use Illuminate\Console\Command;

/**
 * Writes the levy liabilities for the imported funeral events (see FuneralLiabilityBackfill).
 * Run it after funeral:import, and again after every later import (Batch 2, the Oct-Dec export).
 * Inserts only and safe to repeat. Prints counts only, never a name.
 */
class FuneralBackfillLiabilities extends Command
{
    protected $signature = 'funeral:backfill-liabilities
        {--dry-run : Count what would be written, write nothing}';

    protected $description = 'Write the levy liabilities for the imported funeral events (inserts only, safe to repeat)';

    public function handle(FuneralLiabilityBackfill $backfill): int
    {
        $dry = (bool) $this->option('dry-run');
        $c = $backfill->run($dry);
        $n = fn (int $value) => number_format($value);

        $this->line('Funeral levy liabilities backfill');
        $this->line($dry ? 'Mode: DRY RUN (nothing is written)' : 'Mode: live');
        $this->line('Events considered: '.$n($c['events']));
        $this->line("Events left out: {$n($c['events_no_date'])} without a date, {$n($c['events_no_levy'])} with no levy amount");
        $this->line('Memberships considered: '.$n($c['memberships']));
        $this->line('Pairs checked: '.$n($c['pairs']));
        $this->line('Owed by the rule: '.$n($c['owed']));
        $this->line('Already have a row: '.$n($c['existing']));
        $this->line($dry ? 'Rows to create: '.$n($c['to_create']) : 'Rows created: '.$n($c['created']));
        $this->line("Not owed: {$n($c['not_owed'])} (starts after the event month: {$n($c['starts_after'])}, withdrawn before the event: {$n($c['withdrawn_before'])})");
        $this->line('Memberships with no valid start month: '.$n($c['no_start_memberships']));
        $this->line('Memberships inactive with no withdrawal date (need review): '.$n($c['review_memberships']));
        $this->line('Existing rows whose amount differs from the event levy (left unchanged): '.$n($c['amount_differs']));
        $this->line('Existing rows the rule no longer produces (left in place): '.$n($c['not_in_rule']));
        $this->line('Liability rows for these events now: '.$n($c['rows_now']));
        if (! $dry) {
            $this->line('Run recorded.');
        }

        return self::SUCCESS;
    }
}
