<?php

namespace Tests\Support\Differential;

use App\Support\Database\Dialect\DialectResolver;
use App\Support\Database\Dialect\Engine;
use App\Support\Database\Dialect\HiddenFieldSubject;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * The D1 reference (contract 4.4), in PHP, for the DB-7 differential test only.
 *
 * It judges the record AS READ BACK FROM THE ENGINE: the raw `data` and `acl` text that
 * engine returns, decoded here, so a number jsonb normalised to an integer, or that MySQL
 * keeps as a double, is judged as what it is on that engine (contract rule 5).
 *
 * A record matches when the term, case folded by simple lowercase mapping (one code point
 * to one code point, MB_CASE_LOWER_SIMPLE, as contract 4.4 defines it), is a substring of the
 * folded name of a visible top-level key, or of a folded JSON string at any depth under a
 * visible top-level key. Visible: not hidden from the subject on this row, where a dotted
 * hidden name also hides its top-level key, and an entry that cannot name a field makes
 * the row match nothing (see hiddenNames()). Data that is not a JSON object matches
 * nothing. The fold is exact for the guaranteed repertoire only (Latin, Greek, Cyrillic,
 * caseless scripts); the differential corpus stays inside it.
 */
final class SearchOracle
{
    public static function matches(?string $rawData, ?string $rawAcl, ?HiddenFieldSubject $subject, string $term): bool
    {
        $data = $rawData === null ? null : json_decode($rawData);

        if (! $data instanceof stdClass) {
            return false;
        }

        $hidden = [];

        if ($subject !== null) {
            $names = self::hiddenNames($rawAcl, $subject);

            if ($names === null || self::escapedOnMariaDb($rawData, $rawAcl)) {
                return false;
            }

            foreach ($names as $name) {
                $hidden[$name] = true;
                $hidden[explode('.', $name, 2)[0]] = true;
            }
        }

        $needle = self::fold($term);

        foreach (get_object_vars($data) as $key => $value) {
            $key = (string) $key;

            if (isset($hidden[$key])) {
                continue;
            }

            if (str_contains(self::fold($key), $needle)) {
                return true;
            }

            foreach (self::strings($value) as $string) {
                if (str_contains(self::fold($string), $needle)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The names hidden from $subject on this row, or null when an entry poisons it.
     *
     *  - Only an ACL carrying field_access.hidden_fields hides anything.
     *  - Public key: every value three levels under the map (space, subject, name).
     *  - App user / dashboard member: the entry for the id in the typed space and in the
     *    legacy `users` space; a dashboard member also the entry for the role slug.
     *  - Typed entries keep strings and numbers and ignore the rest; a number that is not an
     *    integer of at most 18 digits poisons. Role entries keep everything, and anything
     *    that is not a string or such an integer poisons.
     *
     * @return array<int, string>|null
     */
    public static function hiddenNames(?string $rawAcl, HiddenFieldSubject $subject): ?array
    {
        $acl = $rawAcl === null ? null : json_decode($rawAcl, true);

        if (! is_array($acl) || ! is_array($acl['field_access'] ?? null) || ! array_key_exists('hidden_fields', $acl['field_access'])) {
            return [];
        }

        $map = $acl['field_access']['hidden_fields'];
        $typed = [];
        $untyped = [];

        if ($subject->kind === HiddenFieldSubject::PUBLIC_KEY) {
            foreach (self::children($map) as $space) {
                foreach (self::children($space) as $entry) {
                    array_push($typed, ...self::children($entry));
                }
            }
        } else {
            $typedKey = $subject->kind === HiddenFieldSubject::APP_USER ? 'app_users' : 'dashboard_users';

            foreach ([$typedKey, 'users'] as $space) {
                array_push($typed, ...self::children(self::entry($map, $space, (string) $subject->id)));
            }

            if ($subject->kind === HiddenFieldSubject::DASHBOARD_USER && $subject->roleSlug !== null) {
                $untyped = self::children(self::entry($map, 'roles', $subject->roleSlug));
            }
        }

        $names = [];

        foreach ($typed as $value) {
            if (is_string($value)) {
                $names[] = $value;
            } elseif (is_int($value) && self::nameableInteger($value)) {
                $names[] = (string) $value;
            } elseif (is_int($value) || is_float($value)) {
                return null;
            }
        }

        foreach ($untyped as $value) {
            if (is_string($value)) {
                $names[] = $value;
            } elseif (is_int($value) && self::nameableInteger($value)) {
                $names[] = (string) $value;
            } else {
                return null;
            }
        }

        return $names;
    }

    /**
     * MariaDB keeps record JSON as written and matches escaped keys and strings as their
     * escaped text, so a row carrying hidden fields whose data or ACL holds a backslash
     * matches nothing there (fail closed, probe run 175). PostgreSQL and MySQL normalise and are
     * judged by the D1 rule alone.
     */
    protected static function escapedOnMariaDb(string $rawData, ?string $rawAcl): bool
    {
        $acl = $rawAcl === null ? null : json_decode($rawAcl, true);
        $carries = is_array($acl) && is_array($acl['field_access'] ?? null) && array_key_exists('hidden_fields', $acl['field_access']);

        return $carries
            && (str_contains($rawData, '\\') || str_contains((string) $rawAcl, '\\'))
            && app(DialectResolver::class)->for(DB::connection())->engine() === Engine::MariaDb;
    }

    /** $map[$space][$key] as PHP reads it: an object key, or a list index. */
    protected static function entry(mixed $map, string $space, string $key): mixed
    {
        return is_array($map) && is_array($map[$space] ?? null) ? ($map[$space][$key] ?? null) : null;
    }

    /** @return array<int, mixed> */
    protected static function children(mixed $value): array
    {
        return is_array($value) ? array_values($value) : [];
    }

    protected static function nameableInteger(int $value): bool
    {
        return strlen(ltrim((string) $value, '-')) <= 18;
    }

    /**
     * Every JSON string at any depth of a decoded value, the value itself included.
     *
     * @return array<int, string>
     */
    protected static function strings(mixed $value): array
    {
        if (is_string($value)) {
            return [$value];
        }

        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
        }

        if (! is_array($value)) {
            return [];
        }

        $strings = [];

        foreach ($value as $child) {
            array_push($strings, ...self::strings($child));
        }

        return $strings;
    }

    protected static function fold(string $text): string
    {
        // Simple mapping, not mb_strtolower()'s full mapping: `İ` lowers to one code point,
        // as on PostgreSQL, instead of `i` plus a combining dot.
        return mb_convert_case($text, MB_CASE_LOWER_SIMPLE, 'UTF-8');
    }
}
