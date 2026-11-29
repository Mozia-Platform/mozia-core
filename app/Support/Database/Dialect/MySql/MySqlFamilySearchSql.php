<?php

namespace App\Support\Database\Dialect\MySql;

use App\Support\Database\Dialect\Contracts\SearchSql;
use App\Support\Database\Dialect\Engine;
use App\Support\Database\Dialect\HiddenFieldSubject;
use App\Support\Database\Dialect\Postgres\PostgresSearchSql;
use App\Support\Database\Dialect\SqlFragment;
use Closure;

/**
 * Search on MySQL 8.4 and MariaDB 10.11 / 11.4 (D1), option M1 of contract 4.4.
 *
 *  - Keys: JSON_KEYS(data), walked with JSON_TABLE ... FOR ORDINALITY; a non-object has no
 *    keys and matches nothing.
 *  - Key names: LIKE under an accent-sensitive, case-insensitive collation.
 *  - Strings at any depth under a key: JSON_SEARCH over that key's value, which compares
 *    unescaped string scalars only (never keys, numbers or booleans), under the same
 *    collation -- so MariaDB's verbatim text, where `é` may be stored as an escape, still
 *    matches the term `é` (PRB-14).
 *  - Hidden names: the same entries as PostgreSQL, gathered into JSON arrays with
 *    JSON_EXTRACT over quoted paths (object key and list index) and JSON_MERGE_PRESERVE.
 *    Rows whose ACL carries no hidden_fields skip all of it.
 *
 * Contract 4.12 (C1): JSON-function text is utf8mb4_bin, which the engines refuse to compare
 * with a literal or parameter in the connection collation. Type tests and name comparisons
 * are binary (form B); a quoted key or slug that builds a path is converted at the CONCAT
 * (form T); JSON constants are JSON_ARRAY() (form J). The key name that meets
 * `LIKE ? COLLATE <ci>` stays bare: its explicit collation decides (rule 2).
 *
 * Every element is read back with JSON_EXTRACT, never through a JSON_TABLE value column,
 * so it keeps its JSON type on both engines (as MySqlFamilyRecordAclSql does).
 */
class MySqlFamilySearchSql implements SearchSql
{
    /** Accent-sensitive, case-insensitive collation per engine (contract 4.4, M1). */
    public const COLLATIONS = [
        'mysql' => 'utf8mb4_0900_as_ci',
        'mariadb' => 'utf8mb4_uca1400_as_ci',
    ];

    protected const MAP = '$."field_access"."hidden_fields"';

    /**
     * @param  (Closure(): Engine)|null  $engine  the connection's engine, asked only when SQL is built
     */
    public function __construct(protected ?Closure $engine = null) {}

    public function carriesHiddenFields(string $acl): SqlFragment
    {
        return new SqlFragment("(JSON_EXTRACT({$acl}, '".self::MAP."') IS NOT NULL)");
    }

    public function visibleTermMatch(string $data, string $acl, string $term, ?HiddenFieldSubject $subject): SqlFragment
    {
        $pattern = PostgresSearchSql::likePattern($term);
        $open = $this->fieldsMatch($data, null);

        if ($subject === null) {
            return new SqlFragment($this->topLevel($open), [$pattern, $pattern]);
        }

        [$typed, $untyped] = $this->hiddenEntries($acl, $subject);

        $poisoned = $this->poisoned($typed, $untyped);
        $redacted = $this->fieldsMatch($data, $this->merge([$typed, $untyped]));

        // Probe run 175, PRB-14 (MariaDB): MariaDB keeps record JSON as written, so a key or
        // string stored with an escape (\u00e9, \", \\) is enumerated and searched as that
        // escaped text, while a hidden name read from the ACL is decoded. The two never
        // compare equal, so a hidden key was not excluded and its field matched. A row
        // whose data holds any backslash therefore matches nothing for a subject with
        // hidden fields there: fail closed, as a poisoned row. Rows with no hidden fields
        // keep the open match. MySQL normalises its JSON and needs no such guard.
        // The ACL counts too (run 175, item 1): it is written with escapes (`array` cast),
        // and a role path built from a raw slug such as `é-role` does not find the stored
        // `\u00e9-role` entry, so that role's hidden names were missed.
        $escaped = $this->engine() === Engine::MariaDb
            ? "LOCATE(X'5C', CAST({$data} AS BINARY)) = 0 AND LOCATE(X'5C', CAST({$acl} AS BINARY)) = 0 AND "
            : '';

        return new SqlFragment(
            '(CASE WHEN '.$this->carriesHiddenFields($acl)->sql." THEN ({$escaped}NOT {$poisoned} AND {$redacted}) ELSE {$open} END)",
            [$pattern, $pattern, $pattern, $pattern],
        );
    }

    /**
     * A top-level key of $data, not named by $names (a JSON array of hidden entries; null:
     * none), whose name or one of whose strings at any depth contains the pattern. Takes
     * two bindings: the pattern, twice.
     */
    protected function fieldsMatch(string $data, ?string $names): string
    {
        $ci = $this->collation();
        $keys = "COALESCE(JSON_KEYS({$data}), JSON_ARRAY())";
        $key = "JSON_UNQUOTE(JSON_EXTRACT({$keys}, CONCAT('\$[', search_keys.i - 1, ']')))";
        // Form T where the quoted key builds a path; $key itself stays bare, because it also
        // meets `LIKE ? COLLATE <ci>` below (contract 4.12 rule 2).
        $value = "JSON_EXTRACT({$data}, CONCAT('\$.', CONVERT(JSON_QUOTE({$key}) USING utf8mb4) COLLATE utf8mb4_bin))";
        $visible = '';

        if ($names !== null) {
            $name = $this->element($names, 'hidden_names');
            $visible = "NOT EXISTS (SELECT 1 FROM JSON_TABLE({$names}, '\$[*]' COLUMNS (i FOR ORDINALITY)) AS hidden_names"
                ." WHERE {$this->nameable($name)}"
                ." AND (CAST(JSON_UNQUOTE({$name}) AS BINARY) = CAST({$key} AS BINARY)"
                ." OR SUBSTRING_INDEX(CAST(JSON_UNQUOTE({$name}) AS BINARY), '.', 1) = CAST({$key} AS BINARY))) AND ";
        }

        return "(EXISTS (SELECT 1 FROM JSON_TABLE({$keys}, '\$[*]' COLUMNS (i FOR ORDINALITY)) AS search_keys"
            ." WHERE {$visible}({$key} LIKE ? COLLATE {$ci} ESCAPE '!'"
            .' OR '.$this->stringsMatch($value, $ci).')))';
    }

    /**
     * One JSON string at any depth of $value (level 0 included) contains the pattern, under
     * the as_ci collation. Takes one binding: the pattern.
     *
     * MySQL: JSON_SEARCH, which compares string scalars only, under the pattern's collation
     * (PRB-14). MariaDB (probe run 175): its JSON_SEARCH ignores the collation (it matched
     * case-sensitively) and also matched numbers, booleans and null by their text. There
     * the values are enumerated instead -- the value itself, every object member and every
     * list element at any depth -- and only JSON strings are compared, unquoted (escapes
     * decoded), by LIKE under the collation, as the key names are.
     */
    protected function stringsMatch(string $value, string $ci): string
    {
        if ($this->engine() !== Engine::MariaDb) {
            return "JSON_SEARCH({$value}, 'one', ? COLLATE {$ci}, '!') IS NOT NULL";
        }

        $all = "COALESCE(JSON_EXTRACT({$value}, '\$', '\$**.*', '\$**[*]'), JSON_ARRAY())";
        $element = $this->element($all, 'search_values');

        return "EXISTS (SELECT 1 FROM JSON_TABLE({$all}, '\$[*]' COLUMNS (i FOR ORDINALITY)) AS search_values"
            ." WHERE CAST(JSON_TYPE({$element}) AS BINARY) = 'STRING'"
            ." AND JSON_UNQUOTE({$element}) LIKE ? COLLATE {$ci} ESCAPE '!')";
    }

    /**
     * An entry that can name no field poisons the row: a number that is not an integer of
     * at most 18 digits in a typed space (strings and numbers are kept there, the rest is
     * ignored, as restrictedFieldsIn() filters), and anything but a string or such an
     * integer in an untyped (role) entry, which getHiddenFieldsForUser() merges raw.
     */
    protected function poisoned(string $typed, string $untyped): string
    {
        $t = $this->element($typed, 'hidden_typed');
        $u = $this->element($untyped, 'hidden_untyped');

        return "(EXISTS (SELECT 1 FROM JSON_TABLE({$typed}, '\$[*]' COLUMNS (i FOR ORDINALITY)) AS hidden_typed"
            ." WHERE CAST(JSON_TYPE({$t}) AS BINARY) IN ('INTEGER', 'UNSIGNED INTEGER', 'DOUBLE', 'DECIMAL') AND NOT {$this->nameableInteger($t)})"
            ." OR EXISTS (SELECT 1 FROM JSON_TABLE({$untyped}, '\$[*]' COLUMNS (i FOR ORDINALITY)) AS hidden_untyped"
            ." WHERE NOT {$this->nameable($u)}))";
    }

    /**
     * The entries naming fields hidden from $subject: [typed, untyped], each a JSON array
     * of the children of every matching entry. See PostgresSearchSql::hiddenEntries().
     *
     * No bindings: ids are integers, and the role slug goes in as a hex literal, which no
     * SQL mode can read as anything but those bytes.
     *
     * @return array{0: string, 1: string}
     */
    protected function hiddenEntries(string $acl, HiddenFieldSubject $subject): array
    {
        if ($subject->kind === HiddenFieldSubject::PUBLIC_KEY) {
            // Level 3 under the map, over objects (.*) and lists ([*]) at every level:
            // everyRestrictedFieldIn()'s three foreach loops.
            $paths = [];

            foreach (['.*', '[*]'] as $a) {
                foreach (['.*', '[*]'] as $b) {
                    foreach (['.*', '[*]'] as $c) {
                        $paths[] = "'".self::MAP.$a.$b.$c."'";
                    }
                }
            }

            return ["COALESCE(JSON_EXTRACT({$acl}, ".implode(', ', $paths).'), JSON_ARRAY())', 'JSON_ARRAY()'];
        }

        $typedKey = $subject->kind === HiddenFieldSubject::APP_USER ? 'app_users' : 'dashboard_users';
        $id = (int) $subject->id;
        $typed = [];

        foreach ([$typedKey, 'users'] as $space) {
            // $map[$space]["<id>"]: an object key, or element <id> of a list.
            $typed[] = $this->children("JSON_EXTRACT({$acl}, '".self::MAP.".\"{$space}\".\"{$id}\"')");
            $typed[] = $this->children("JSON_EXTRACT({$acl}, '".self::MAP.".\"{$space}\"[{$id}]')");
        }

        if ($subject->kind !== HiddenFieldSubject::DASHBOARD_USER || $subject->roleSlug === null) {
            return [$this->merge($typed), 'JSON_ARRAY()'];
        }

        $slug = $subject->roleSlug;
        $quoted = 'JSON_QUOTE(CONVERT(X\''.bin2hex($slug).'\' USING utf8mb4))';
        $roles = [$this->children("JSON_EXTRACT({$acl}, CONCAT('".self::MAP.".\"roles\".', CONVERT({$quoted} USING utf8mb4) COLLATE utf8mb4_bin))")];

        if (preg_match('/^[1-9][0-9]{0,8}$/', $slug) === 1) {
            $roles[] = $this->children("JSON_EXTRACT({$acl}, '".self::MAP.".\"roles\"[{$slug}]')");
        }

        return [$this->merge($typed), $this->merge($roles)];
    }

    /** The values of a JSON list or object, as a JSON array; [] for anything else. */
    protected function children(string $entry): string
    {
        return "(CASE CAST(JSON_TYPE({$entry}) AS BINARY) WHEN 'ARRAY' THEN {$entry} WHEN 'OBJECT' THEN COALESCE(JSON_EXTRACT({$entry}, '\$.*'), JSON_ARRAY()) ELSE JSON_ARRAY() END)";
    }

    /** @param  array<int, string>  $arrays */
    protected function merge(array $arrays): string
    {
        return 'JSON_MERGE_PRESERVE(JSON_ARRAY(), '.implode(', ', $arrays).')';
    }

    /** One element of a JSON array walked by JSON_TABLE ... FOR ORDINALITY as $alias. */
    protected function element(string $array, string $alias): string
    {
        return "JSON_EXTRACT({$array}, CONCAT('\$[', {$alias}.i - 1, ']'))";
    }

    protected function nameable(string $value): string
    {
        return "(CAST(JSON_TYPE({$value}) AS BINARY) = 'STRING' OR {$this->nameableInteger($value)})";
    }

    protected function nameableInteger(string $value): string
    {
        return "(CAST(JSON_TYPE({$value}) AS BINARY) IN ('INTEGER', 'UNSIGNED INTEGER') AND CHAR_LENGTH(REPLACE(CAST({$value} AS CHAR), '-', '')) <= 18)";
    }

    protected function collation(): string
    {
        return self::COLLATIONS[$this->engine() === Engine::MariaDb ? 'mariadb' : 'mysql'];
    }

    /**
     * The open match when it is the whole search condition (no subject: master and secret
     * keys, super admins), so it sits AND-ed at the top of the WHERE clause.
     *
     * F1 on MySQL 8.4 (run 4ca0c93f): there the master-key search returned the right 16 rows
     * but COUNT(*) over the same WHERE returned 0. A top-level correlated EXISTS over
     * JSON_TABLE is a semijoin candidate on MySQL, and the count lost every row; the same
     * EXISTS inside CASE or OR (the redacted branch, the record ACL) was not affected. On
     * MySQL it is therefore asked as a scalar count, which the optimizer does not turn into
     * a semijoin; same rows, same bindings. MariaDB was right and keeps the EXISTS.
     */
    protected function topLevel(string $exists): string
    {
        if ($this->engine() !== Engine::MySql) {
            return $exists;
        }

        $subquery = preg_replace('/^\(EXISTS \(SELECT 1 FROM /', '(SELECT COUNT(*) FROM ', $exists, 1, $replaced);

        if ($replaced !== 1 || ! str_ends_with($subquery, ')')) {
            throw new \LogicException('The open search match no longer starts with (EXISTS (SELECT 1 FROM.');
        }

        // "(EXISTS (SELECT ...))" -> "((SELECT COUNT(*) ...) > 0)": the outer parenthesis stays,
        // the subquery's own one now closes the scalar.
        return '('.substr($subquery, 0, -1).' > 0)';
    }

    protected function engine(): Engine
    {
        return $this->engine === null ? Engine::MySql : ($this->engine)();
    }
}
