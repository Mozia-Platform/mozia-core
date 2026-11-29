<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Arr;
use Illuminate\Validation\Validator;

/**
 * O24 (Core 1.2.0): input may not carry a NUL character (U+0000).
 *
 * PostgreSQL refuses it in a bound text parameter (22021) and in jsonb (22P05), and either
 * escaped as a 500; MySQL and MariaDB stored it. Refused at validation instead, with a 422
 * that names the field and never echoes the value.
 *
 * Two ways in, one definition:
 * - every string that a Laravel validator has a rule for, everywhere: AppServiceProvider
 *   registers reportStrings() as an after-hook on every validator the factory makes
 *   (form requests, $request->validate(), Validator::make()). A field that already failed
 *   another rule keeps that error alone.
 * - free-form arrays stored as JSON (an analytics payload, device_info): this rule, added
 *   to the field, which reads keys and strings at any depth.
 * Record data and record ACLs have their own, more precise checks (RecordSchemaValidator,
 * NormalizesRecordAcl); the after-hook leaves arrays alone, so it never answers for them.
 */
class NoNulCharacter implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (self::contains($value)) {
            $fail(self::message($attribute));
        }
    }

    /**
     * Report each ruled string attribute of $validator that holds a NUL.
     */
    public static function reportStrings(Validator $validator): void
    {
        $errors = $validator->errors();

        foreach (array_keys($validator->getRules()) as $attribute) {
            $attribute = (string) $attribute;
            $value = Arr::get($validator->getData(), $attribute);

            if (is_string($value) && str_contains($value, "\0") && ! $errors->has($attribute)) {
                $errors->add($attribute, self::message($attribute));
            }
        }
    }

    public static function contains(mixed $value): bool
    {
        if (is_string($value)) {
            return str_contains($value, "\0");
        }

        if (is_array($value)) {
            foreach ($value as $key => $item) {
                if ((is_string($key) && str_contains($key, "\0")) || self::contains($item)) {
                    return true;
                }
            }
        }

        return false;
    }

    public static function message(string $attribute): string
    {
        return "The {$attribute} field must not contain the NUL character (\\u0000).";
    }
}
