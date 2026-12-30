<?php

namespace App\Console\Commands;

use App\Models\FuneralMembership;
use App\Models\Member;
use App\Services\Funeral\FuneralLinker;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Links funeral memberships from the holding area to Rhema members, one pair or a CSV of pairs.
 * The CSV needs funeral_member_no and rhema_member_id (the text on the member, e.g. RIMS-0356).
 * All pairs succeed or none do. Prints numbers and ids only, never names.
 */
class FuneralLink extends Command
{
    protected $signature = 'funeral:link
        {funeral_member_no? : The funeral member number}
        {rhema_member_id? : The Rhema member_id text}
        {--from= : CSV file of pairs instead}
        {--dry-run : Check everything, then roll back}';

    protected $description = 'Link funeral memberships to Rhema members';

    public function handle(FuneralLinker $linker): int
    {
        $pairs = $this->pairs();
        if ($pairs === null) {
            return self::FAILURE;
        }

        DB::beginTransaction();
        $errors = [];
        foreach ($pairs as [$no, $text]) {
            $membership = FuneralMembership::where('funeral_member_no', $no)->first();
            $member = Member::where('member_id', $text)->first();
            if (! $membership || ! $member) {
                $errors[] = "funeral member $no: ".(! $membership ? 'no such funeral membership' : "no Rhema member with member_id $text");

                continue;
            }
            try {
                $linker->link($membership->id, $member->id, null, 'link');
            } catch (\InvalidArgumentException $e) {
                $errors[] = "funeral member $no: ".$e->getMessage();
            }
        }

        if ($errors !== [] || $this->option('dry-run')) {
            DB::rollBack();
        } else {
            DB::commit();
        }

        foreach ($errors as $error) {
            $this->error($error);
        }
        if ($errors !== []) {
            $this->error('Nothing was linked.');

            return self::FAILURE;
        }
        $this->info(($this->option('dry-run') ? 'Dry run: ' : '').count($pairs).' link(s) '.($this->option('dry-run') ? 'would be made; nothing was written.' : 'made.'));

        return self::SUCCESS;
    }

    /** @return list<array{0: int, 1: string}>|null */
    private function pairs(): ?array
    {
        if ($file = $this->option('from')) {
            if (! is_file($file) || ($h = fopen($file, 'rb')) === false) {
                $this->error('Cannot read the file.');

                return null;
            }
            $header = array_map(fn ($c) => trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $c)), fgetcsv($h) ?: []);
            $a = array_search('funeral_member_no', $header, true);
            $b = array_search('rhema_member_id', $header, true);
            if ($a === false || $b === false) {
                $this->error('The file needs funeral_member_no and rhema_member_id columns.');

                return null;
            }
            $pairs = [];
            while (($row = fgetcsv($h)) !== false) {
                if (trim((string) ($row[$a] ?? '')) !== '' && trim((string) ($row[$b] ?? '')) !== '') {
                    $pairs[] = [(int) trim($row[$a]), trim($row[$b])];
                }
            }
            fclose($h);

            return $pairs ?: (fn () => $this->error('The file has no pairs.') ?: null)();
        }

        if (! $this->argument('funeral_member_no') || ! $this->argument('rhema_member_id')) {
            $this->error('Give a funeral member number and a Rhema member_id, or --from=file.csv.');

            return null;
        }

        return [[(int) $this->argument('funeral_member_no'), (string) $this->argument('rhema_member_id')]];
    }
}
