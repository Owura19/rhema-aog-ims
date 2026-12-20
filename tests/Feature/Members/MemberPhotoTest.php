<?php

namespace Tests\Feature\Members;

use App\Models\Member;
use App\Models\User;
use App\Support\Members\MemberPhotos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Member photos: re-encoded, private, moved off the public disk, and removed with the member. */
class MemberPhotoTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Storage::fake('public');
        Storage::fake('local');

        $this->staff = User::factory()->create();
        foreach (['view members', 'create members', 'edit members', 'delete members'] as $permission) {
            $this->staff->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
    }

    private function member(array $more = []): Member
    {
        return Member::create($more + [
            'first_name' => 'Ama', 'last_name' => 'Mensah', 'gender' => 'Female',
            'membership_status' => 'Active', 'member_type' => 'Full Member',
        ]);
    }

    private function upload(Member $member, UploadedFile $file)
    {
        return $this->actingAs($this->staff)->from(route('members.edit', $member))
            ->put(route('members.update', $member), ['first_name' => 'Ama', 'last_name' => 'Mensah', 'photo' => $file]);
    }

    private function bytes(callable $draw): string
    {
        ob_start();
        $draw();

        return (string) ob_get_clean();
    }

    /** A JPEG, left half red and right half blue, optionally with an EXIF orientation tag. */
    private function jpeg(int $width, int $height, ?int $orientation = null): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefilledrectangle($image, 0, 0, intdiv($width, 2) - 1, $height, imagecolorallocate($image, 255, 0, 0));
        imagefilledrectangle($image, intdiv($width, 2), 0, $width, $height, imagecolorallocate($image, 0, 0, 255));
        $jpeg = $this->bytes(fn () => imagejpeg($image, null, 95));

        if ($orientation === null) {
            return $jpeg;
        }

        // A little-endian TIFF block with one tag (orientation), then a marker to prove it is dropped.
        $exif = "Exif\0\0" . 'II' . pack('vV', 42, 8) . pack('v', 1) . pack('vvVV', 0x0112, 3, 1, $orientation) . pack('V', 0) . 'GPS-SECRET';

        return substr($jpeg, 0, 2) . "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2);
    }

    /** @return array{0: int, 1: int, 2: int} width, height, type */
    private function stored(string $path): array
    {
        return getimagesizefromstring(Storage::disk('local')->get($path));
    }

    private function isRed(string $path, int $x, int $y): bool
    {
        $image = imagecreatefromstring(Storage::disk('local')->get($path));
        $rgb = imagecolorat($image, $x, $y);

        return (($rgb >> 16) & 0xFF) > 180 && ($rgb & 0xFF) < 80;
    }

    public static function pictureTypes(): array
    {
        return ['jpeg' => ['jpg'], 'png' => ['png'], 'webp' => ['webp']];
    }

    #[DataProvider('pictureTypes')]
    public function test_a_picture_is_stored_privately_as_a_small_jpeg_with_a_thumbnail(string $type): void
    {
        $member = $this->member();

        $this->upload($member, UploadedFile::fake()->image("face.{$type}", 1600, 1200))->assertSessionHasNoErrors();

        $path = $member->refresh()->photo;
        $this->assertStringStartsWith('member-photos/', $path);
        $this->assertSame([600, 450, IMAGETYPE_JPEG], array_slice($this->stored($path), 0, 3));
        $this->assertSame([160, 120, IMAGETYPE_JPEG], array_slice($this->stored(MemberPhotos::thumbPath($path)), 0, 3));
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_the_add_page_stores_photos_the_same_way(): void
    {
        $this->actingAs($this->staff)->post(route('members.store'), [
            'first_name' => 'Yaw', 'last_name' => 'Boateng', 'gender' => 'Male',
            'membership_status' => 'Active', 'member_type' => 'Full Member',
            'photo' => UploadedFile::fake()->image('face.png', 900, 900),
        ])->assertSessionHasNoErrors();

        $path = Member::sole()->photo;
        $this->assertSame([600, 600, IMAGETYPE_JPEG], array_slice($this->stored($path), 0, 3));
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_a_small_picture_is_not_enlarged(): void
    {
        $member = $this->member();

        $this->upload($member, UploadedFile::fake()->image('face.jpg', 200, 100));

        $this->assertSame([200, 100], array_slice($this->stored($member->refresh()->photo), 0, 2));
    }

    public function test_metadata_is_stripped_and_a_sideways_camera_photo_is_turned_upright(): void
    {
        $member = $this->member();
        $file = UploadedFile::fake()->createWithContent('phone.jpg', $this->jpeg(400, 200, 6));   // 6: turn 90° clockwise

        $this->upload($member, $file)->assertSessionHasNoErrors();

        $path = $member->refresh()->photo;
        $this->assertSame([200, 400], array_slice($this->stored($path), 0, 2));
        $this->assertTrue($this->isRed($path, 100, 40), 'the left half should now be at the top');
        $this->assertFalse($this->isRed($path, 100, 360));
        foreach ([$path, MemberPhotos::thumbPath($path)] as $file) {
            $this->assertStringNotContainsString('GPS-SECRET', Storage::disk('local')->get($file));
            $this->assertStringNotContainsString('Exif', Storage::disk('local')->get($file));
        }
    }

    public function test_the_content_decides_not_the_file_name(): void
    {
        $member = $this->member();
        $gif = $this->bytes(fn () => imagegif(imagecreatetruecolor(10, 10)));

        foreach (['anim.gif' => $gif, 'renamed.jpg' => $gif, 'text.jpg' => 'just words'] as $name => $content) {
            $this->upload($member, UploadedFile::fake()->createWithContent($name, $content))->assertSessionHasErrors('photo');
        }
        $this->assertNull($member->refresh()->photo);

        // A real JPEG under an odd name is still a JPEG.
        $this->upload($member, UploadedFile::fake()->createWithContent('scan.dat', $this->jpeg(50, 50)))->assertSessionHasNoErrors();
        $this->assertNotNull($member->refresh()->photo);
    }

    public function test_too_many_megapixels_or_too_many_bytes_is_refused(): void
    {
        $member = $this->member();

        config(['members.photos.max_megapixels' => 1]);
        $this->upload($member, UploadedFile::fake()->image('big.jpg', 1200, 1200))->assertSessionHasErrors('photo');

        config(['members.photos.max_kb' => 1]);
        $this->upload($member, UploadedFile::fake()->createWithContent('heavy.jpg', $this->jpeg(10, 10) . str_repeat('x', 3000)))
            ->assertSessionHasErrors('photo');

        $this->assertNull($member->refresh()->photo);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_replacing_a_photo_removes_the_old_files(): void
    {
        $member = $this->member();
        $this->upload($member, UploadedFile::fake()->image('one.jpg'));
        $first = $member->refresh()->photo;

        $this->upload($member, UploadedFile::fake()->image('two.jpg'));
        $second = $member->refresh()->photo;

        $this->assertNotSame($first, $second);
        $this->assertEqualsCanonicalizing([$second, MemberPhotos::thumbPath($second)], Storage::disk('local')->allFiles());
    }

    public function test_a_refused_replacement_keeps_the_old_photo(): void
    {
        $member = $this->member();
        $this->upload($member, UploadedFile::fake()->image('one.jpg'));
        $first = $member->refresh()->photo;

        $this->upload($member, UploadedFile::fake()->createWithContent('bad.jpg', 'no'))->assertSessionHasErrors('photo');

        $this->assertSame($first, $member->refresh()->photo);
        Storage::disk('local')->assertExists($first);
    }

    public function test_the_photo_is_served_only_to_staff_who_may_view_members(): void
    {
        $member = $this->member();
        $this->upload($member, UploadedFile::fake()->image('face.jpg', 800, 800));
        $member->refresh();

        auth()->logout();
        $this->get(route('members.photo', $member))->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create())->get(route('members.photo', $member))->assertForbidden();

        $full = $this->actingAs($this->staff)->get(route('members.photo', $member))->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg');
        $this->assertStringContainsString('private', $full->headers->get('Cache-Control'));
        $this->assertSame(600, getimagesizefromstring($full->streamedContent())[0]);

        $thumb = $this->get(route('members.photo', [$member, 'thumb']))->assertOk();
        $this->assertSame(160, getimagesizefromstring($thumb->streamedContent())[0]);

        $this->get(route('members.photo', $this->member(['first_name' => 'None'])))->assertNotFound();
    }

    public function test_the_list_profile_and_edit_pages_point_at_the_private_route(): void
    {
        $member = $this->member();
        $this->upload($member, UploadedFile::fake()->image('face.jpg'));
        $member->refresh();

        foreach ([route('members.index'), route('members.show', $member), route('members.edit', $member)] as $url) {
            $this->actingAs($this->staff)->get($url)->assertOk()
                ->assertSee("/members/{$member->id}/photo/", false)
                ->assertDontSee('storage/member', false);
        }
    }

    public function test_the_app_link_works_without_a_token_until_it_expires(): void
    {
        $member = $this->member();
        $this->upload($member, UploadedFile::fake()->image('face.jpg'));
        $member->refresh();
        auth()->logout();

        $url = MemberPhotos::signedUrl($member);
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg');

        $this->getJson("/api/v1/members/{$member->id}/photo")->assertForbidden();           // unsigned
        $other = $this->member(['first_name' => 'Other', 'photo' => $member->photo]);
        $this->getJson(str_replace("/members/{$member->id}/", "/members/{$other->id}/", $url))->assertForbidden();

        $this->travel(61)->minutes();
        $this->getJson($url)->assertForbidden();
    }

    public function test_deleting_a_member_deletes_the_photo_files(): void
    {
        $member = $this->member();
        $this->upload($member, UploadedFile::fake()->image('face.jpg'));
        $url = MemberPhotos::signedUrl($member->refresh());

        $this->actingAs($this->staff)->delete(route('members.destroy', $member))->assertRedirect(route('members.index'));

        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertNull(Member::withTrashed()->find($member->id)->photo);
        $this->getJson($url)->assertNotFound();
    }

    public function test_the_photo_field_lets_a_phone_offer_camera_and_gallery(): void
    {
        $member = $this->member();

        foreach ([route('members.create'), route('members.edit', $member)] as $url) {
            $page = $this->actingAs($this->staff)->get($url)->assertOk()->getContent();

            preg_match_all('/<input\b[^>]*\bname="photo"[^>]*>/', $page, $inputs);
            $this->assertCount(1, $inputs[0]);
            $this->assertStringContainsString('accept="image/*"', $inputs[0][0]);
            $this->assertStringNotContainsString('capture', $inputs[0][0]);   // would force the camera
        }
    }

    // ── members:move-photos ──────────────────────────────────────

    /** @return array{0: Member, 1: Member, 2: Member} living, deleted earlier, unreadable */
    private function oldPhotos(): array
    {
        Storage::disk('public')->put('members/photos/live.jpg', $this->jpeg(1000, 500));
        Storage::disk('public')->put('members/gone.jpg', $this->jpeg(100, 100));
        Storage::disk('public')->put('members/broken.jpg', 'not a picture');
        Storage::disk('public')->put('members/replaced-long-ago.jpg', $this->jpeg(10, 10));

        $live = $this->member(['photo' => 'members/photos/live.jpg']);
        $gone = $this->member(['first_name' => 'Gone']);
        $gone->delete();
        $gone->forceFill(['photo' => 'members/gone.jpg'])->saveQuietly();   // deleted before this change
        $broken = $this->member(['first_name' => 'Broken', 'photo' => 'members/broken.jpg']);

        return [$live, $gone, $broken];
    }

    public function test_photos_not_yet_moved_are_still_shown(): void
    {
        [$live] = $this->oldPhotos();

        $this->actingAs($this->staff)->get(route('members.photo', [$live, 'thumb']))->assertOk();
    }

    public function test_the_dry_run_changes_nothing(): void
    {
        [$live, $gone] = $this->oldPhotos();
        $before = Storage::disk('public')->allFiles();

        $this->artisan('members:move-photos', ['--dry-run' => true, '--delete-deleted' => true])
            ->expectsOutputToContain('Dry run, nothing changed. Would move 1, would delete 1, skipped 0, not moved 1.')
            ->expectsOutputToContain('1 file(s) in the public members folder belong to no member')
            ->assertSuccessful();

        $this->assertSame($before, Storage::disk('public')->allFiles());
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame('members/photos/live.jpg', $live->refresh()->photo);
    }

    public function test_the_move_makes_private_copies_and_removes_the_public_ones(): void
    {
        [$live, $gone, $broken] = $this->oldPhotos();

        $this->artisan('members:move-photos')
            ->expectsOutputToContain('Moved 1, deleted 0, skipped 1, not moved 1.')
            ->assertSuccessful();

        $path = $live->refresh()->photo;
        $this->assertSame([600, 300], array_slice($this->stored($path), 0, 2));
        Storage::disk('local')->assertExists(MemberPhotos::thumbPath($path));
        Storage::disk('public')->assertMissing('members/photos/live.jpg');
        // Left alone: a deleted member's (without the flag), an unreadable one and an unowned one.
        Storage::disk('public')->assertExists('members/gone.jpg');
        Storage::disk('public')->assertExists('members/broken.jpg');
        Storage::disk('public')->assertExists('members/replaced-long-ago.jpg');
        $this->assertSame('members/broken.jpg', $broken->refresh()->photo);

        // Running it again moves nothing twice.
        $this->artisan('members:move-photos', ['--delete-deleted' => true])
            ->expectsOutputToContain('Moved 0, deleted 1, skipped 0, not moved 1.')
            ->assertSuccessful();
        Storage::disk('public')->assertMissing('members/gone.jpg');
        $this->assertNull(Member::withTrashed()->find($gone->id)->photo);
        $this->assertSame($path, $live->refresh()->photo);
    }
}
