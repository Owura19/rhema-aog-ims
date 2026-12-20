<?php

namespace App\Support\Members;

use App\Models\Member;
use GdImage;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Member profile photos.
 *  - JPEG, PNG and WebP only, judged by content; anything over members.photos.max_megapixels
 *    is refused before decoding.
 *  - Re-encoded to JPEG (plus a thumbnail) with GD, which drops all metadata, GPS included.
 *    A camera's "this way up" tag is applied first, so portraits don't end up sideways.
 *  - Stored on the private disk as member-photos/{yyyy}/{uuid}.jpg and {uuid}_thumb.jpg.
 *
 * Photos uploaded before this lived on the public disk (members/...). They are still shown
 * until `php artisan members:move-photos` moves them.
 */
final class MemberPhotos
{
    public const FOLDER = 'member-photos/';

    public const NOT_A_PICTURE = 'The photo must be a JPEG, PNG or WebP picture.';

    private const TYPES = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP];

    /** Why this file can't be a member photo, or null if it can. */
    public static function problem(string $source): ?string
    {
        $info = $source !== '' && is_file($source) ? @getimagesize($source) : false;

        if ($info === false || ! in_array($info[2], self::TYPES, true)) {
            return self::NOT_A_PICTURE;
        }

        [$width, $height] = $info;
        if ($width < 1 || $height < 1 || $width * $height > config('members.photos.max_megapixels') * 1_000_000) {
            return 'This photo is too large. Please choose a smaller one.';
        }

        return null;
    }

    /**
     * Writes the photo and its thumbnail; returns the path to keep in members.photo.
     *
     * @throws ValidationException on the 'photo' field
     */
    public function store(string $source): string
    {
        if ($problem = self::problem($source)) {
            throw ValidationException::withMessages(['photo' => $problem]);
        }

        [$width, $height, $type] = getimagesize($source);
        $this->ensureMemory();

        $image = match ($type) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($source),
            IMAGETYPE_PNG  => @imagecreatefrompng($source),
            IMAGETYPE_WEBP => @imagecreatefromwebp($source),
        };
        if (! $image instanceof GdImage) {
            throw ValidationException::withMessages(['photo' => 'This photo could not be read. Please try another one.']);
        }

        $full = $this->shrink($image, (int) config('members.photos.long_side'));
        imagedestroy($image);

        if ($type === IMAGETYPE_JPEG) {
            $full = $this->upright($full, $this->orientation($source));
        }
        $thumb = $this->shrink($full, (int) config('members.photos.thumb_side'));

        $path = self::FOLDER . now()->format('Y') . '/' . Str::uuid()->toString() . '.jpg';
        $saved = $this->disk()->put($path, $this->jpeg($full)) && $this->disk()->put(self::thumbPath($path), $this->jpeg($thumb));
        imagedestroy($full);
        imagedestroy($thumb);

        if (! $saved) {
            $this->delete($path);
            throw ValidationException::withMessages(['photo' => 'The photo could not be saved. Please try again.']);
        }

        return $path;
    }

    /** Removes a photo's files, wherever that photo is kept. */
    public function delete(?string $path): void
    {
        if (! $path) {
            return;
        }

        if (self::isPrivate($path)) {
            $this->disk()->delete([$path, self::thumbPath($path)]);
        } else {
            Storage::disk('public')->delete($path);
        }
    }

    /** @return array{0: Filesystem, 1: string}|null the disk and file to send, or null if there is none */
    public function locate(?string $path, string $variant): ?array
    {
        if (! $path) {
            return null;
        }

        if (! self::isPrivate($path)) {
            $public = Storage::disk('public');

            return $public->exists($path) ? [$public, $path] : null;
        }

        $file = $variant === 'thumb' ? self::thumbPath($path) : $path;

        return $this->disk()->exists($file) ? [$this->disk(), $file] : null;
    }

    public static function isPrivate(string $path): bool
    {
        return str_starts_with($path, self::FOLDER);
    }

    public static function thumbPath(string $path): string
    {
        return preg_replace('/\.jpg$/', '_thumb.jpg', $path);
    }

    /** The address staff pages use. It changes when the photo does, so a browser never shows the old one. */
    public static function url(Member $member, string $variant = 'full'): string
    {
        return route('members.photo', ['member' => $member, 'variant' => $variant, 'v' => substr(md5((string) $member->photo), 0, 8)]);
    }

    /** A short-lived link the mobile app can load without its token. Signed relative to the path, like PhotoUrls. */
    public static function signedUrl(Member $member): string
    {
        return url(URL::temporarySignedRoute(
            'api.v1.members.photo',
            now()->addMinutes((int) config('members.photos.url_minutes')),
            ['member' => $member->id, 'v' => substr(md5((string) $member->photo), 0, 8)],
            absolute: false,
        ));
    }

    private function disk(): Filesystem
    {
        return Storage::disk(config('members.photos.disk'));
    }

    /** A copy no larger than $longSide on the long side (never upscaled), transparency turned white. */
    private function shrink(GdImage $image, int $longSide): GdImage
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1, $longSide / max($width, $height));
        $w = max(1, (int) round($width * $scale));
        $h = max(1, (int) round($height * $scale));

        $canvas = imagecreatetruecolor($w, $h);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $image, 0, 0, 0, 0, $w, $h, $width, $height);

        return $canvas;
    }

    private function jpeg(GdImage $image): string
    {
        ob_start();
        imagejpeg($image, null, (int) config('members.photos.quality'));

        return (string) ob_get_clean();
    }

    /** Applies the EXIF orientation value (1-8). */
    private function upright(GdImage $image, int $orientation): GdImage
    {
        // imagerotate turns anticlockwise.
        $turn = [3 => 180, 4 => 180, 5 => 270, 6 => 270, 7 => 90, 8 => 90][$orientation] ?? 0;
        if ($turn !== 0) {
            $turned = imagerotate($image, $turn, 0);
            imagedestroy($image);
            $image = $turned;
        }
        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        }

        return $image;
    }

    /** Reads the orientation tag from a JPEG's EXIF block (the exif extension isn't assumed). 1 = as stored. */
    private function orientation(string $source): int
    {
        $head = (string) file_get_contents($source, false, null, 0, 131072);
        $start = strpos($head, "Exif\0\0");
        if ($start === false) {
            return 1;
        }

        $tiff = substr($head, $start + 6);
        $little = str_starts_with($tiff, 'II');
        if (! $little && ! str_starts_with($tiff, 'MM')) {
            return 1;
        }

        $number = function (int $at, int $bytes) use ($tiff, $little): int {
            $raw = substr($tiff, $at, $bytes);

            return strlen($raw) === $bytes ? unpack($bytes === 2 ? ($little ? 'v' : 'n') : ($little ? 'V' : 'N'), $raw)[1] : 0;
        };

        $directory = $number(4, 4);
        for ($i = 0, $entries = min($number($directory, 2), 200); $i < $entries; $i++) {
            $entry = $directory + 2 + $i * 12;
            if ($number($entry, 2) === 0x0112) {
                $value = $number($entry + 8, 2);

                return $value >= 1 && $value <= 8 ? $value : 1;
            }
        }

        return 1;
    }

    /** A 40 MP photo needs about 160 MB decoded; raise a lower memory_limit for this request. */
    private function ensureMemory(): void
    {
        $limit = (string) ini_get('memory_limit');
        if ($limit === '' || $limit === '-1') {
            return;
        }

        $bytes = (int) $limit * match (strtolower(substr(trim($limit), -1))) {
            'g' => 1024 ** 3, 'm' => 1024 ** 2, 'k' => 1024, default => 1,
        };

        if ($bytes < 384 * 1024 ** 2) {
            ini_set('memory_limit', '384M');
        }
    }
}
