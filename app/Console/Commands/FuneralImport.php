<?php

namespace App\Console\Commands;

use App\Services\Funeral\FuneralImporter;
use App\Services\Funeral\FuneralLinker;
use Illuminate\Console\Command;

/**
 * Imports the funeral board's exported history (dues, levies, events) into the standalone funeral_* tables.
 * The files stay where they are: this reads them and prints only counts and ids, never names.
 */
class FuneralImport extends Command
{
    protected $signature = 'funeral:import
        {directory : Folder holding the funeral CSV exports}
        {--batch= : 1 (matched, linked), 2 (holding area) or all}
        {--batch-dir= : Folder holding funeral_batch1_matched.csv and funeral_batch2_not_matched.csv (default: the directory)}
        {--expect= : Manifest JSON with the expected totals per batch}
        {--dry-run : Do everything, print the reconciliation, then roll back}';

    protected $description = 'Import the funeral board history into the standalone funeral tables';

    public function handle(): int
    {
        $batch = (string) $this->option('batch');
        $batches = match ($batch) {
            '1' => [1], '2' => [2], 'all' => [1, 2],
            default => null,
        };
        if ($batches === null) {
            $this->error('--batch is required: 1, 2 or all.');

            return self::FAILURE;
        }

        $manifest = null;
        if ($this->option('expect')) {
            $path = (string) $this->option('expect');
            $manifest = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
            if (! is_array($manifest)) {
                $this->error('The --expect manifest is missing or is not valid JSON.');

                return self::FAILURE;
            }
        }

        $dry = (bool) $this->option('dry-run');
        // Batch 1 is linked through the same linker the screen and funeral:link use, so it gets the same audit rows.
        $linker = app(FuneralLinker::class);
        $importer = new FuneralImporter(fn ($membership, int $memberId) => $linker->link((int) $membership->id, $memberId, null, 'import'));
        $result = $importer->run(
            (string) $this->argument('directory'), $batches, $dry, $manifest, $this->option('batch-dir') ?: null,
        );

        $t = $result['totals'];
        if (isset($t['source'])) {
            $this->line('Source events: '.$t['source']['events']);
            foreach ($t['source']['batches'] as $n => $s) {
                $this->line("Batch $n source:   {$s['memberships']} memberships, {$s['dues_count']} dues = {$s['dues_total']}, {$s['levy_count']} levies = {$s['levy_total']}");
                if (isset($t['database']['batches'][$n])) {
                    $d = $t['database']['batches'][$n];
                    $this->line("Batch $n database: {$d['memberships']} memberships, {$d['dues_count']} dues = {$d['dues_total']}, {$d['levy_count']} levies = {$d['levy_total']}, {$d['linked']} linked");
                }
            }
        }
        if (isset($t['added'])) {
            $this->line('Added: '.json_encode($t['added']).'; already imported: '.$t['already_imported'].'; changed in source: '.$t['changed_in_source']);
        }
        foreach ($result['notes'] as $note) {
            $this->warn($note);
        }

        if (! $result['ok']) {
            foreach ($result['errors'] as $error) {
                $this->error($error);
            }
            $this->error('Nothing was written.');

            return self::FAILURE;
        }

        $this->info($dry ? 'Dry run: everything reconciles; nothing was written.' : 'Imported and reconciled.');

        return self::SUCCESS;
    }
}
