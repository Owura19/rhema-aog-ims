<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Member;
use App\Support\Members\MemberPhotos;
use Symfony\Component\HttpFoundation\Response;

/**
 * GET /members/{member}/photo?v=&expires=&signature=
 *
 * Reached only through a signed link handed to the member in GET /me/profile, so the app's
 * image component can load it without the bearer token. Deleted members are a 404.
 */
class MemberPhotoController extends Controller
{
    public function show(MemberPhotos $photos, Member $member): Response
    {
        $found = $photos->locate($member->photo, 'full');
        abort_if($found === null, 404);
        [$disk, $path] = $found;

        return $disk->response($path, null, [
            'Cache-Control'          => 'private, max-age=' . ((int) config('members.photos.url_minutes') * 60),
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
