<?php

namespace Tests\Feature\Members;

use App\Models\Member;
use App\Models\MemberChange;
use App\Models\User;
use App\Support\Members\MemberPhotos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** The photo endpoints of "Complete profile": saved at once, checked on the server, removable. */
class CompleteProfilePhotoTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Storage::fake('local');
        Storage::fake('public');

        $this->staff = User::factory()->create();
        foreach (['view members', 'edit members'] as $permission) {
            $this->staff->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
    }

    private function member(): Member
    {
        return Member::create(['first_name' => 'Ama', 'last_name' => 'Mensah', 'membership_status' => 'Active']);
    }

    private function send(Member $member, ?UploadedFile $file)
    {
        return $this->actingAs($this->staff)->post(
            route('members.complete.photo', $member),
            $file ? ['photo' => $file] : [],
            ['Accept' => 'application/json'],
        );
    }

    public function test_the_photo_is_saved_at_once_and_the_new_thumbnail_address_returned(): void
    {
        $member = $this->member();

        $response = $this->send($member, UploadedFile::fake()->image('photo.jpg', 800, 600))->assertOk();

        $member->refresh();
        $this->assertStringStartsWith('member-photos/', $member->photo);
        Storage::disk('local')->assertExists([$member->photo, MemberPhotos::thumbPath($member->photo)]);
        $response->assertExactJson(['thumb' => MemberPhotos::url($member, 'thumb'), 'message' => 'Photo saved.']);
        $this->get($response->json('thumb'))->assertOk()->assertHeader('Content-Type', 'image/jpeg');

        $change = MemberChange::sole();
        $this->assertSame(['profile', 'photo', null, 'photo changed'], [$change->source, $change->field, $change->old_value, $change->new_value]);
    }

    public function test_a_replacement_removes_the_old_files(): void
    {
        $member = $this->member();
        $this->send($member, UploadedFile::fake()->image('one.jpg'));
        $this->send($member, UploadedFile::fake()->image('two.jpg'))->assertOk();

        $path = $member->refresh()->photo;
        $this->assertEqualsCanonicalizing([$path, MemberPhotos::thumbPath($path)], Storage::disk('local')->allFiles());
    }

    public function test_the_server_checks_the_type_size_and_megapixels_itself(): void
    {
        $member = $this->member();

        ob_start();
        imagegif(imagecreatetruecolor(5, 5));
        $gif = (string) ob_get_clean();

        $this->send($member, null)->assertStatus(422)->assertJsonValidationErrors('photo');
        $this->send($member, UploadedFile::fake()->createWithContent('photo.jpg', $gif))->assertStatus(422)->assertJsonValidationErrors('photo');
        $this->send($member, UploadedFile::fake()->createWithContent('photo.jpg', 'not a picture'))->assertStatus(422);

        config(['members.photos.max_megapixels' => 1]);
        $this->send($member, UploadedFile::fake()->image('big.jpg', 1200, 1200))->assertStatus(422);
        config(['members.photos.max_megapixels' => 40, 'members.photos.max_kb' => 1]);
        $this->send($member, UploadedFile::fake()->image('heavy.jpg', 900, 900))->assertStatus(422);

        $this->assertNull($member->refresh()->photo);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame(0, MemberChange::count());
    }

    public function test_without_edit_members_neither_saving_nor_removing_works(): void
    {
        $member = $this->member();
        $this->send($member, UploadedFile::fake()->image('one.jpg'));
        $path = $member->refresh()->photo;

        $viewer = User::factory()->create();
        $viewer->givePermissionTo('view members');
        $this->staff = $viewer;

        $this->send($member, UploadedFile::fake()->image('two.jpg'))->assertForbidden();
        $this->actingAs($viewer)->deleteJson(route('members.complete.photo.remove', $member))->assertForbidden();

        $this->assertSame($path, $member->refresh()->photo);
        Storage::disk('local')->assertExists($path);
    }

    public function test_removing_deletes_the_files_and_records_it(): void
    {
        $member = $this->member();
        $this->send($member, UploadedFile::fake()->image('one.jpg'));

        $this->actingAs($this->staff)->deleteJson(route('members.complete.photo.remove', $member))
            ->assertOk()->assertExactJson(['thumb' => null, 'message' => 'Photo removed.']);

        $this->assertNull($member->refresh()->photo);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame(['photo changed', 'photo removed'], MemberChange::orderBy('id')->pluck('new_value')->all());

        // Removing again is harmless and records nothing.
        $this->deleteJson(route('members.complete.photo.remove', $member))->assertOk();
        $this->assertSame(2, MemberChange::count());
    }

    public function test_both_routes_have_csrf_protection_the_permission_and_a_rate_limit(): void
    {
        foreach (['members.complete.photo', 'members.complete.photo.remove'] as $name) {
            $middleware = Route::getRoutes()->getByName($name)->gatherMiddleware();

            $this->assertContains('web', $middleware);   // the group that checks the CSRF token
            $this->assertContains('permission:edit members', $middleware);
            $this->assertContains('throttle:30,1,member-photo', $middleware);
        }
    }

    public function test_too_many_uploads_in_a_minute_are_refused(): void
    {
        $member = $this->member();

        foreach (range(1, 30) as $i) {
            $this->actingAs($this->staff)->deleteJson(route('members.complete.photo.remove', $member))->assertOk();
        }

        $this->send($member, UploadedFile::fake()->image('one.jpg'))->assertStatus(429);
        $this->assertNull($member->refresh()->photo);
    }

    public function test_the_screen_always_offers_both_buttons_and_the_file_chooser_has_no_capture(): void
    {
        $member = $this->member();

        $html = $this->actingAs($this->staff)->get(route('members.complete', $member))->assertOk()
            ->assertSee('Take photo')->assertSee('Choose from phone/computer')
            ->assertSee('Switch camera')->assertSee('Capture')->assertSee('Retake')->assertSee('Use photo')
            ->assertSee('js/member-photo.js', false)
            ->getContent();

        preg_match_all('/<input\b[^>]*type="file"[^>]*>/', $html, $inputs);
        $this->assertCount(1, $inputs[0]);
        $this->assertStringContainsString('accept="image/*"', $inputs[0][0]);
        $this->assertStringNotContainsString('capture', $inputs[0][0]);
        // The camera panel names the member too.
        $this->assertMatchesRegularExpression('/class="cp-camera-who">Ama Mensah<span>' . $member->member_id . '</', $html);
    }
}
