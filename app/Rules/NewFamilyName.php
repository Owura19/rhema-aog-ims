<?php

namespace App\Rules;

use App\Support\Families\FamilyNames;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The "New family" box on the member screens. Needs 'edit members'. A look-alike name is a
 * warning: it is refused once, with a "Create it anyway" tick box (confirm_new_family) to go ahead.
 */
class NewFamilyName implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $name = FamilyNames::clean(is_string($value) ? $value : '');
        if ($name === '') {
            return;
        }

        if (! auth()->user()?->can('edit members')) {
            $fail('You are not allowed to create families.');

            return;
        }

        if (mb_strlen($name) > 255) {
            $fail('The family name may not be longer than 255 characters.');

            return;
        }

        if (($other = FamilyNames::lookAlike($name)) && ! request()->boolean('confirm_new_family')) {
            session()->flash('duplicate', true);
            $fail(FamilyNames::warning($name, $other));
        }
    }
}
