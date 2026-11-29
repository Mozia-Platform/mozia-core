<?php

namespace App\Support\Records;

use JsonSerializable;

/**
 * The JSON shapes record payloads keep on every engine (Stage 2, contract 4.11, G1-G5).
 *
 * Request bodies and the stored column are both decoded with json_decode(..., true), so a
 * JSON object and a JSON array are one PHP array type. Without a rule, a map with keys
 * 0..n-1 written out of order read back as a list on PostgreSQL and MySQL (they sort
 * object keys) and as an object on MariaDB (it keeps the text as written), and a record
 * whose `data` held such keys reached clients as a list. These are the rules instead:
 *
 *   G1  top-level record `data` is a JSON object, on the wire and in storage
 *   G2  the `included` container is a JSON object, whatever the relation field names
 *   G3  below the top level, keys exactly 0..n-1 in any order are a list
 *   G5  -0.0 is stored as zero: PostgreSQL numeric has no negative zero, and MariaDB would
 *       keep "-0" verbatim. Encoding has no JSON_PRESERVE_ZERO_FRACTION (as in 1.1.2), so
 *       zero and any float with a zero fraction are written, and read back, as integers
 *
 * The A8 limitation stays (1.3 item): a nested `{}` is `[]`, and a nested map with keys
 * exactly 0..n-1 is a list.
 */
final class RecordJsonShape
{
    /**
     * G3, G5: the value as it is stored. The same PHP on every engine, so every engine
     * stores the same thing and the write response equals every later read.
     */
    public static function canonical(mixed $value): mixed
    {
        if (is_float($value)) {
            // -0.0 === 0.0 in PHP, so this returns the positive zero for both.
            return $value === 0.0 ? 0.0 : $value;
        }

        if (! is_array($value)) {
            return $value;
        }

        $value = array_map(self::canonical(...), $value);

        if (! array_is_list($value) && self::isPermutedList($value)) {
            ksort($value);

            return array_values($value);
        }

        return $value;
    }

    /**
     * G1: a value that encodes as a JSON object at its first level only; nested values
     * keep their own shapes. Being JsonSerializable, it is also out of reach of
     * JsonResource's filter, which would pass numeric-keyed arrays through array_values().
     *
     * @param  array<array-key, mixed>  $value
     */
    public static function object(array $value): JsonSerializable
    {
        return new class($value) implements JsonSerializable
        {
            /**
             * @param  array<array-key, mixed>  $value
             */
            public function __construct(private readonly array $value) {}

            public function jsonSerialize(): object
            {
                return (object) $this->value;
            }
        };
    }

    /**
     * G2 and G1 for `included`: the container is an object keyed by relation field name,
     * each included entry's `data` is an object, and a many-mode value stays a list of
     * entries.
     *
     * @param  array<array-key, mixed>  $included
     */
    public static function included(array $included): JsonSerializable
    {
        return self::object(array_map(self::includedValue(...), $included));
    }

    protected static function includedValue(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (self::isEntry($value)) {
            return self::entry($value);
        }

        return array_map(
            static fn (mixed $item): mixed => is_array($item) && self::isEntry($item) ? self::entry($item) : $item,
            $value,
        );
    }

    /**
     * @param  array<array-key, mixed>  $value
     */
    protected static function isEntry(array $value): bool
    {
        return array_key_exists('id', $value) && array_key_exists('data', $value);
    }

    /**
     * @param  array<array-key, mixed>  $entry
     * @return array<array-key, mixed>
     */
    protected static function entry(array $entry): array
    {
        if (is_array($entry['data'])) {
            $entry['data'] = (object) $entry['data'];
        }

        return $entry;
    }

    /**
     * Keys that are exactly the integers 0..n-1, in some order other than the list order
     * (the caller has already ruled that out).
     *
     * @param  array<array-key, mixed>  $value
     */
    protected static function isPermutedList(array $value): bool
    {
        $count = count($value);

        foreach (array_keys($value) as $key) {
            if (! is_int($key) || $key < 0 || $key >= $count) {
                return false;
            }
        }

        // Distinct keys (array keys always are), all in [0, n), and n of them.
        return true;
    }
}
