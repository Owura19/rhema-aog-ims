<?php

namespace App\Http\Controllers;

use App\Models\Member;
use App\Support\Members\MemberPhotos;
use Symfony\Component\HttpFoundation\Response;

/** A member's profile photo, for signed-in staff ('view members'). The file itself is never public. */
class MemberPhotoController extends Controller
{
    public function show(MemberPhotos $photos, Member $member, string $variant = 'full'): Response
    {
        $found = $photos->locate($member->photo, $variant);
        abort_if($found === null, 404);
        [$disk, $path] = $found;

        return $disk->response($path, null, [
            'Cache-Control'          => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
