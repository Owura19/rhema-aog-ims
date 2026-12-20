<?php

namespace App\Console\Commands;

use App\Models\Member;
use App\Support\Members\MemberPhotos;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Moves photos uploaded before photos were private off the public disk. Each one is re-encoded
 * like a new upload; the public file is removed only once the private copy is saved and recorded.
 * Safe to run again.
 */
class MoveMemberPhotos extends Command
{
    protected $signature = 'members:move-photos
        {--dry-run : List what would happen and change nothing}
        {--delete-deleted : Also delete the photos of members who were deleted earlier}';

    protected $description = 'Move member photos from the public disk to private storage';

    public function handle(MemberPhotos $photos): int
    {
        $dry = (bool) $this->option('dry-run');
        $public = Storage::disk('public');
        $count = ['moved' => 0, 'deleted' => 0, 'skipped' => 0, 'failed' => 0];

        $members = Member::withTrashed()
            ->whereNotNull('photo')->where('photo', '!=', '')
            ->where('photo', 'not like', MemberPhotos::FOLDER . '%')
            ->orderBy('id')->get();

        foreach ($members as $member) {
            $old = $member->photo;
            $who = "{$member->member_id} ({$old})";

            if ($member->trashed()) {
                if (! $this->option('delete-deleted')) {
                    $this->line("skip     {$who}: deleted member (use --delete-deleted to remove the file)");
                    $count['skipped']++;
                    continue;
                }
                $this->line("delete   {$who}: deleted member");
                if (! $dry) {
                    $photos->delete($old);
                    $member->forceFill(['photo' => null])->saveQuietly();
                }
                $count['deleted']++;
                continue;
            }

            if (! $public->exists($old)) {
                $this->warn("missing  {$who}: no file on the public disk, left as it is");
                $count['failed']++;
                continue;
            }

            if ($problem = MemberPhotos::problem($public->path($old))) {
                $this->warn("cannot   {$who}: {$problem} Left as it is.");
                $count['failed']++;
                continue;
            }

            $this->line("move     {$who}");
            if (! $dry) {
                try {
                    $new = $photos->store($public->path($old));
                } catch (ValidationException $e) {
                    $this->warn("cannot   {$who}: {$e->getMessage()} Left as it is.");
                    $count['failed']++;
                    continue;
                }
                $member->forceFill(['photo' => $new])->saveQuietly();
                $photos->delete($old);
            }
            $count['moved']++;
        }

        // Files nobody points to any more (replaced photos used to be kept). Reported, never removed here.
        $used = Member::withTrashed()->pluck('photo')->filter()->flip();
        $orphans = collect($public->allFiles('members'))->reject(fn ($file) => $used->has($file))->count();

        $this->info(($dry ? 'Dry run, nothing changed. Would move ' : 'Moved ') . "{$count['moved']}, "
            . ($dry ? 'would delete ' : 'deleted ') . "{$count['deleted']}, skipped {$count['skipped']}, not moved {$count['failed']}.");
        if ($orphans > 0) {
            $this->line("{$orphans} file(s) in the public members folder belong to no member; check and remove them by hand.");
        }

        return self::SUCCESS;
    }
}
