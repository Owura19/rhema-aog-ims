<?php

namespace App\Rules;

use App\Support\Members\MemberPhotos;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;

/** A profile photo, judged by what the file holds rather than its name or declared type. */
class MemberPhoto implements ValidationRule
{
    /** The one set of rules for a member photo, wherever it is uploaded. */
    public static function rules(): array
    {
        return ['nullable', 'file', 'max:' . (int) config('members.photos.max_kb'), new self()];
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $problem = $value instanceof UploadedFile
            ? MemberPhotos::problem((string) $value->getRealPath())
            : MemberPhotos::NOT_A_PICTURE;

        if ($problem !== null) {
            $fail($problem);
        }
    }
}
