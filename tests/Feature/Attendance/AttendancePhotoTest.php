<?php

namespace Tests\Feature\Attendance;

use App\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;

/** Attendance lists show a member's photo only to those who may view member records. */
class AttendancePhotoTest extends AttendanceReportsTestCase
{
    public static function pages(): array
    {
        return [
            'attendance log'  => ['attendance.index', null, 'A'],
            'one service'     => ['services.show', 'n22a', 'A'],
            'member record'   => ['attendance.reports.members', null, 'A'],
            'follow-up list'  => ['attendance.reports.absentees', null, 'H'],
        ];
    }

    private function user(bool $viewsMembers): User
    {
        $user = User::factory()->create();
        foreach (['view attendance', 'view attendance follow-up', 'manage attendance'] as $permission) {
            $user->givePermissionTo(Permission::findByName($permission, 'web'));
        }
        if ($viewsMembers) {
            $user->givePermissionTo('view members');
        }

        return $user;
    }

    #[DataProvider('pages')]
    public function test_the_photo_needs_view_members(string $route, ?string $service, string $who): void
    {
        $member = $this->m[$who];
        $member->update(['photo' => 'member-photos/2026/face.jpg']);
        $url = route($route, $service ? [$this->svc[$service]] : []);
        $photo = "/members/{$member->id}/photo/thumb";

        $this->actingAs($this->user(true))->get($url)->assertOk()
            ->assertSee($member->first_name)->assertSee($photo, false);

        $this->actingAs($this->user(false))->get($url)->assertOk()
            ->assertSee($member->first_name)->assertDontSee($photo, false)
            ->assertSee('class="member-avatar-placeholder"', false);
    }
}
