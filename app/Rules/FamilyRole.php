<?php

namespace App\Rules;

use App\Support\Families\FamilyRoles;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** Head, Spouse, Child or Other. A value already stored on the member is accepted unchanged, so old data cannot block a save. */
class FamilyRole implements ValidationRule
{
    public function __construct(private readonly ?string $stored = null)
    {
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (blank($value) || in_array($value, FamilyRoles::ALL, true) || ($this->stored !== null && $value === $this->stored)) {
            return;
        }

        $fail('Choose a role in the family from the list: ' . implode(', ', FamilyRoles::ALL) . '.');
    }
}
