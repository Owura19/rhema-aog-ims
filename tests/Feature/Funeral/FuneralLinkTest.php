<?php

namespace Tests\Feature\Funeral;

use App\Models\FuneralChange;
use App\Models\FuneralMembership;
use App\Models\Member;
use App\Models\MemberChange;
use App\Models\User;
use App\Services\Funeral\FuneralLinker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class FuneralLinkTest extends TestCase
{
    use RefreshDatabase;

    private function membership(int $no = 1): FuneralMembership
    {
        return FuneralMembership::create(['funeral_member_no' => $no, 'full_name' => 'Zzyzx Person']);
    }

    private function member(): Member
    {
        return Member::create(['first_name' => 'Ama', 'last_name' => 'Test']);
    }

    public function test_linking_sets_the_member_and_writes_both_audit_rows_without_names(): void
    {
        $user = User::factory()->create();
        $f = $this->membership();
        $m = $this->member();

        app(FuneralLinker::class)->link($f->id, $m->id, $user);

        $this->assertSame($m->id, $f->fresh()->member_id);
        $this->assertNotNull($f->fresh()->linked_at);
        $this->assertSame($user->id, $f->fresh()->linked_by);
        $fc = FuneralChange::where('funeral_membership_id', $f->id)->get();
        $this->assertCount(1, $fc);
        $this->assertSame('link', $fc[0]->source);
        $mc = MemberChange::where('member_id', $m->id)->where('field', 'funeral_membership')->get();
        $this->assertCount(1, $mc);
        $this->assertSame('Funeral member no. 1 linked', $mc[0]->new_value);
        $this->assertStringNotContainsString('Zzyzx', $fc[0]->new_value.$mc[0]->new_value);
    }

    public function test_it_refuses_a_deleted_member_a_missing_member_and_an_already_linked_membership(): void
    {
        $linker = app(FuneralLinker::class);
        $f = $this->membership();
        $gone = $this->member();
        $gone->delete();

        foreach ([[$f->id, $gone->id], [$f->id, 999999], [999999, $this->member()->id]] as [$fid, $mid]) {
            try {
                $linker->link($fid, $mid);
                $this->fail('link accepted');
            } catch (InvalidArgumentException) {
                $this->assertNull($f->fresh()->member_id);
            }
        }

        $a = $this->member();
        $linker->link($f->id, $a->id);
        $this->expectException(InvalidArgumentException::class);
        $linker->link($f->id, $this->member()->id);
    }

    public function test_several_funeral_memberships_may_link_to_one_member_and_the_warning_count_shows_it(): void
    {
        $linker = app(FuneralLinker::class);
        $m = $this->member();
        $one = $this->membership(1);
        $two = $this->membership(2);

        $linker->link($one->id, $m->id);
        $this->assertSame(1, $linker->othersLinkedTo($m->id, $two->id));
        $linker->link($two->id, $m->id);

        $this->assertSame(2, FuneralMembership::where('member_id', $m->id)->count());
    }

    public function test_unlinking_needs_a_note_and_keeps_the_history(): void
    {
        $user = User::factory()->create();
        $linker = app(FuneralLinker::class);
        $f = $this->membership();
        $m = $this->member();
        $linker->link($f->id, $m->id, $user);

        try {
            $linker->unlink($f->id, $user, '  ');
            $this->fail('unlinked without a note');
        } catch (InvalidArgumentException) {
            $this->assertSame($m->id, $f->fresh()->member_id);
        }

        $linker->unlink($f->id, $user, 'Wrong person');

        $this->assertNull($f->fresh()->member_id);
        $this->assertNull($f->fresh()->linked_at);
        $this->assertSame(['link', 'unlink'], FuneralChange::orderBy('id')->pluck('source')->all());
        $this->assertStringContainsString('Wrong person', FuneralChange::where('source', 'unlink')->value('new_value'));
        $this->assertSame(2, MemberChange::where('member_id', $m->id)->count());
    }

    public function test_the_artisan_command_links_one_pair_and_by_the_member_id_text(): void
    {
        $f = $this->membership(7);
        $m = $this->member();

        $this->artisan('funeral:link', ['funeral_member_no' => 7, 'rhema_member_id' => $m->member_id])->assertSuccessful();

        $this->assertSame($m->id, $f->fresh()->member_id);
    }

    public function test_a_csv_is_all_or_nothing_and_dry_run_writes_nothing(): void
    {
        $a = $this->membership(1);
        $b = $this->membership(2);
        $m1 = $this->member();
        $m2 = $this->member();
        $file = tempnam(sys_get_temp_dir(), 'fl');

        file_put_contents($file, "funeral_member_no,rhema_member_id\n1,{$m1->member_id}\n2,{$m2->member_id}\n");
        $this->artisan('funeral:link', ['--from' => $file, '--dry-run' => true])->assertSuccessful();
        $this->assertNull($a->fresh()->member_id);
        $this->assertSame(0, FuneralChange::count());

        file_put_contents($file, "funeral_member_no,rhema_member_id\n1,{$m1->member_id}\n2,NOPE-1\n");
        $this->artisan('funeral:link', ['--from' => $file])->assertFailed();
        $this->assertNull($a->fresh()->member_id);
        $this->assertSame(0, MemberChange::count());

        file_put_contents($file, "funeral_member_no,rhema_member_id\n1,{$m1->member_id}\n2,{$m2->member_id}\n");
        $this->artisan('funeral:link', ['--from' => $file])->assertSuccessful();
        $this->assertSame($m1->id, $a->fresh()->member_id);
        $this->assertSame($m2->id, $b->fresh()->member_id);
        unlink($file);
    }

    public function test_the_member_change_label_is_readable(): void
    {
        $this->assertSame('Funeral membership', \App\Support\Members\MemberAudit::label('funeral_membership'));
    }
}
