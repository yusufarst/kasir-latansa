<?php

namespace App\Concerns;

use Illuminate\Validation\Rules\Password;

trait PasswordValidationRules
{
    /** At least 8 characters (COMMON-STANDARD §4). @return array<int, mixed> */
    protected function passwordRules(): array
    {
        return ['required', 'string', 'max:72', Password::min(8), 'confirmed'];
    }

    /** @return array<int, string> */
    protected function currentPasswordRules(): array
    {
        return ['required', 'string', 'current_password'];
    }
}
