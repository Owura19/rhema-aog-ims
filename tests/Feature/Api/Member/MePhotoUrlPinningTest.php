<?php

namespace Tests\Feature\Api\Member;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Api\Member\Concerns\MemberApiHelpers;
use Tests\TestCase;

/**
 * What the mobile app relies on in photo_url, whatever the address looks like:
 * null without a photo, otherwise an absolute web address. Keep unedited.
 */
class MePhotoUrlPinningTest extends TestCase
{
    use RefreshDatabase, MemberApiHelpers;

    public function test_photo_url_is_null_without_a_photo(): void
    {
        $this->signInAsMember();

        $this->api('GET', '/me/profile')->assertOk()->assertJsonPath('data.photo_url', null);
    }

    public function test_photo_url_is_an_absolute_address_with_a_photo(): void
    {
        $this->signInAsMember(['photo' => 'members/ama.jpg']);

        $url = $this->api('GET', '/me/profile')->assertOk()->json('data.photo_url');

        $this->assertIsString($url);
        $this->assertMatchesRegularExpression('#^https?://#', $url);
    }
}
