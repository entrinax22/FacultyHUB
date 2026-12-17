<?php

namespace App\Support;

use Illuminate\Validation\Rules\Password;

/**
 * Describes the active password rules, so the forms never disagree with them.
 */
class PasswordHint
{
    public static function text(): string
    {
        $rules = Password::default()->appliedRules();

        $needs = array_filter([
            $rules['mixedCase'] ? 'upper and lower case letters' : ($rules['letters'] ? 'a letter' : null),
            $rules['numbers'] ? 'a number' : null,
            $rules['symbols'] ? 'a symbol' : null,
        ]);

        $hint = "Use at least {$rules['min']} characters";

        if ($needs) {
            $hint .= ', with '.collect($needs)->join(', ', ' and ');
        }

        $hint .= '.';

        if ($rules['uncompromised']) {
            $hint .= ' Passwords found in known data leaks are not accepted.';
        }

        return $hint;
    }
}
