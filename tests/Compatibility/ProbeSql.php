<?php

namespace Tests\Compatibility;

use App\Support\Database\Dialect\HiddenFieldSubject;
use App\Support\Database\Dialect\SqlFragment;
use Illuminate\Database\Query\Builder;

/**
 * The MySQL-family SQL the engine probes run, copied verbatim from the code (DB-15, DB-15c).
 *
 * A probe must test the SQL Core actually sends, not a paraphrase of it. These methods are
 * copies of every SQL-building method of the mirrored dialect classes at
 * integration/stage2-01 `a08f9dd` (after the probe run 173 C1 fixes, contract 4.12 forms
 * B/T/J), one per source method, with only `$this`/`self` calls redirected to this class;
 * MySqlFamilySearchSql::visibleTermMatch(), fieldsMatch() and stringsMatch() are re-copied
 * from `96c9163` (probe run 175: the MariaDB escape guard on data and ACL, and MariaDB string
 * matching without JSON_SEARCH); MySqlFamilyRelationReferenceSql::number() and truncatedId()
 * from `d01f0ab` (PRB-17: exponent text through DOUBLE on MySQL). SOURCE is the merged state,
 * integration `b9bdde1` plus `d01f0ab`. Each docblock names its source.
 *
 * Drift guard (ruling R-C1-ci-1): output equivalence, no pinned hashes. Where the real
 * classes are in the tree, Prb00MirrorTest builds the same calls with the real class and
 * with this copy and requires identical SQL text and bindings. COVERAGE names, for every
 * mirrored method, the PRB-00 cases whose output passes through it; NOT_MIRRORED lists the
 * methods of those classes that build no SQL, with the reason. PRB-00 fails if a method of
 * a mirrored class is in neither list, so a new method (for example RecordAclSql::aclColumn()
 * when FileService merges) cannot be missed.
 */
final class ProbeSql
{
    public const SOURCE = 'b9bdde1+d01f0ab';

    private const JSON = 'App\Support\Database\Dialect\MySql\MySqlFamilyJsonSql';

    private const ACL = 'App\Support\Database\Dialect\MySql\MySqlFamilyRecordAclSql';

    private const SHAPE = 'App\Support\Database\Dialect\MySql\MySqlFamilyRecordShapeSql';

    private const REGEX = 'App\Support\Database\Dialect\MySql\MySqlFamilyRegexSql';

    private const SEARCH = 'App\Support\Database\Dialect\MySql\MySqlFamilySearchSql';

    private const PG_SEARCH = 'App\Support\Database\Dialect\Postgres\PostgresSearchSql';

    private const PG_ACL = 'App\Support\Database\Dialect\Postgres\PostgresRecordAclSql';

    private const REFS = 'App\Support\Database\Dialect\MySql\MySqlFamilyRelationReferenceSql';

    private const LOCKS = 'App\Support\Database\Dialect\MySql\MySqlFamilyLockingSql';

    /** The classes PRB-00 checks for completeness (every method covered or listed as not mirrored). */
    public const MIRRORED_CLASSES = [self::JSON, self::ACL, self::SHAPE, self::REGEX, self::SEARCH, self::REFS, self::LOCKS];

    /**
     * Source method => the PRB-00 cases whose SQL or bindings pass through it. A private or
     * protected helper is reached through a public entry point; each listed case's output
     * contains the helper's text.
     */
    public const COVERAGE = [
        self::JSON.'::textPath' => ['json.stringValue', 'json.textSortKey.dotted'],
        self::JSON.'::jsonPath' => ['json.jsonPath', 'json.keyMissing'],
        self::JSON.'::stringValue' => ['json.stringValue', 'json.stringEquals', 'json.stringComparisonValue'],
        self::JSON.'::booleanValue' => ['json.booleanValue'],
        self::JSON.'::numericValue' => ['json.numericValue'],
        self::JSON.'::isJsonNull' => ['json.isJsonNull'],
        self::JSON.'::keyMissing' => ['json.keyMissing'],
        self::JSON.'::textIsNull' => ['json.textIsNull'],
        self::JSON.'::textAsNumeric' => ['json.textAsNumeric'],
        self::JSON.'::stringEquals' => ['json.stringEquals'],
        self::JSON.'::stringComparisonValue' => ['json.stringComparisonValue'],
        self::JSON.'::textSortKey' => ['json.textSortKey.dotted'],
        self::JSON.'::numericOperand' => ['json.numericOperand'],
        self::JSON.'::textSortOperand' => ['json.textSortOperand'],
        self::JSON.'::calendarDate' => ['json.calendarDate'],
        self::ACL.'::unrestrictedRead' => ['acl.unrestrictedRead'],
        self::ACL.'::publicRead' => ['acl.publicRead'],
        self::ACL.'::principalIdGrant' => ['acl.principalIdGrant.app_users', 'acl.principalIdGrant.users'],
        self::ACL.'::roleGrant' => ['acl.roleGrant'],
        self::ACL.'::anyValue' => ['acl.principalIdGrant.app_users', 'acl.roleGrant'],
        self::ACL.'::aclColumn' => ['acl.aclColumn'],
        self::PG_ACL.'::aclColumn' => ['acl.aclColumn.pg'],
        self::SHAPE.'::topLevelIsList' => ['shape.topLevelIsList'],
        self::REGEX.'::matches' => ['regex.matches'],
        self::SEARCH.'::carriesHiddenFields' => ['search.carriesHiddenFields', 'search.appUser'],
        self::SEARCH.'::visibleTermMatch' => ['search.open.mysql', 'search.appUser', 'search.dashboardRole', 'search.dashboardNumericRole', 'search.publicKey'],
        self::SEARCH.'::fieldsMatch' => ['search.open.mysql', 'search.open.mariadb', 'search.appUser'],
        self::SEARCH.'::stringsMatch' => ['search.open.mysql', 'search.open.mariadb', 'search.appUser', 'search.dashboardRole', 'search.publicKey'],
        self::SEARCH.'::poisoned' => ['search.appUser', 'search.publicKey'],
        self::SEARCH.'::hiddenEntries' => ['search.appUser', 'search.dashboardRole', 'search.dashboardNumericRole', 'search.publicKey'],
        self::SEARCH.'::children' => ['search.appUser', 'search.dashboardRole'],
        self::SEARCH.'::merge' => ['search.appUser', 'search.dashboardRole'],
        self::SEARCH.'::element' => ['search.open.mariadb', 'search.appUser'],
        self::SEARCH.'::nameable' => ['search.appUser'],
        self::SEARCH.'::nameableInteger' => ['search.appUser'],
        self::SEARCH.'::collation' => ['search.open.mysql', 'search.open.mariadb'],
        self::SEARCH.'::engine' => ['search.open.mysql', 'search.open.mariadb', 'search.appUser', 'search.dashboardRole', 'search.publicKey'],
        self::PG_SEARCH.'::likePattern' => ['search.open.mysql', 'search.open.mariadb'],
        self::REFS.'::referencesId' => ['refs.referencesId'],
        self::REFS.'::referencesLiveRecordIn' => ['refs.referencesLiveRecordIn'],
        self::REFS.'::numericStringPattern' => ['refs.referencesId', 'refs.numericStringPattern'],
        self::REFS.'::numericStringTrimPattern' => ['refs.referencesId', 'refs.numericStringTrimPattern'],
        self::REFS.'::endOfInput' => ['refs.numericStringPattern', 'refs.numericStringTrimPattern'],
        self::REFS.'::memberPath' => ['refs.referencesId', 'refs.referencesLiveRecordIn'],
        self::REFS.'::names' => ['refs.referencesId', 'refs.referencesLiveRecordIn'],
        self::REFS.'::number' => ['refs.referencesId'],
        self::REFS.'::truncatedId' => ['refs.referencesId', 'refs.referencesLiveRecordIn'],
        self::REFS.'::compose' => ['refs.referencesId', 'refs.referencesLiveRecordIn'],
        self::LOCKS.'::lockForUpdateCount' => ['locks.lockForUpdateCount'],
    ];

    /** Methods of the mirrored classes that build no SQL, and why they are not copied. */
    public const NOT_MIRRORED = [
        self::ACL.'::idKey' => 'a PHP guard on the key name; it builds no SQL',
        self::REGEX.'::render' => 'PHP pattern rendering (PortableRegex); PRB-12 renders the portable subset itself and compares each engine with the PHP oracle',
        self::REGEX.'::raiseSuppressedFailure' => 'PHP warning handling after a $regex read (C2); the DB-5 feature test covers it, and PRB-13 pins the MariaDB warning it relies on',
        self::REGEX.'::failure' => 'builds the QueryException for raiseSuppressedFailure(); no SQL',
        self::SEARCH.'::__construct' => 'stores the engine closure read by collation()',
        self::LOCKS.'::tryApplicationLock' => 'a fixed GET_LOCK statement; PRB-26 pins GET_LOCK behaviour',
        self::LOCKS.'::releaseApplicationLock' => 'a fixed RELEASE_LOCK statement; PRB-26 pins it',
    ];

    /** LegacyRelationDeleteRules::NUMERIC_STRING_PATTERN (PGC-12: whitespace spelled out; ends with `$`). */
    public const NUMERIC_STRING_PATTERN = '^[ \t\n\r\x0B\f]*\+?([0-9]+(\.[0-9]*)?|\.[0-9]+)([eE][+-]?0*[0-9]{1,4})?[ \t\n\r\x0B\f]*$';

    /** LegacyRelationDeleteRules::NUMERIC_STRING_TRIM_PATTERN. */
    public const NUMERIC_STRING_TRIM_PATTERN = '^[ \t\n\r\x0B\f]+|[ \t\n\r\x0B\f]+$';

    /** MySqlFamilyJsonSql::SORT_KEY_BYTES. */
    public const SORT_KEY_BYTES = 1024;

    /** MySqlFamilySearchSql::MAP (protected; compared through reflection in PRB-00). */
    public const SEARCH_MAP = '$."field_access"."hidden_fields"';

    /** MySqlFamilySearchSql::COLLATIONS. */
    public const COLLATIONS = [
        'mysql' => 'utf8mb4_0900_as_ci',
        'mariadb' => 'utf8mb4_uca1400_as_ci',
    ];

    /** MySqlFamilyLockingSql::LOCK_CHUNK. */
    public const LOCK_CHUNK = 1000;

    // ---- MySqlFamilyJsonSql (DB-4, DB-4b, DB-4c) -----------------------------------------

    /** MySqlFamilyJsonSql::textPath(). */
    public static function textPath(string $field): string
    {
        $members = '';

        foreach (explode('.', $field) as $member) {
            if (preg_match('/^[a-zA-Z0-9_]+$/', $member) !== 1) {
                throw new \InvalidArgumentException("Invalid record field path [{$field}].");
            }

            $members .= ".\"{$member}\"";
        }

        return "json_extract(data, '\${$members}')";
    }

    /** MySqlFamilyJsonSql::jsonPath(). */
    public static function jsonPath(string $field): string
    {
        return self::textPath($field);
    }

    /** MySqlFamilyJsonSql::stringValue() (form B on the type name; the THEN text stays character text). */
    public static function stringValue(string $field): string
    {
        $json = self::textPath($field);

        return "(CASE WHEN CAST(JSON_TYPE({$json}) AS BINARY) = 'STRING' THEN JSON_UNQUOTE({$json}) END)";
    }

    /** MySqlFamilyJsonSql::booleanValue() (binary THEN: it meets `= ?`). */
    public static function booleanValue(string $field): string
    {
        $json = self::textPath($field);

        return "(CASE WHEN CAST(JSON_TYPE({$json}) AS BINARY) = 'BOOLEAN' THEN CAST(JSON_UNQUOTE({$json}) AS BINARY) END)";
    }

    /** MySqlFamilyJsonSql::numericValue(). */
    public static function numericValue(string $field): string
    {
        $json = self::textPath($field);

        return "(CASE WHEN CAST(JSON_TYPE({$json}) AS BINARY) IN ('INTEGER', 'UNSIGNED INTEGER', 'DOUBLE', 'DECIMAL') "
            ."THEN CAST(JSON_UNQUOTE({$json}) AS DECIMAL(65,30)) END)";
    }

    /** MySqlFamilyJsonSql::isJsonNull(). */
    public static function isJsonNull(string $field): string
    {
        return '(CAST(JSON_TYPE('.self::textPath($field).") AS BINARY) = 'NULL')";
    }

    /** MySqlFamilyJsonSql::keyMissing(). */
    public static function keyMissing(string $field): string
    {
        return '('.self::jsonPath($field).' IS NULL)';
    }

    /** MySqlFamilyJsonSql::textIsNull(). */
    public static function textIsNull(string $field): string
    {
        return '('.self::textPath($field).' IS NULL)';
    }

    /** MySqlFamilyJsonSql::textAsNumeric(). */
    public static function textAsNumeric(string $field): string
    {
        return self::textPath($field);
    }

    /** MySqlFamilyJsonSql::stringEquals() (DB-4b: binary, one binding). */
    public static function stringEquals(string $stringExpr, string $value): SqlFragment
    {
        return new SqlFragment(
            "({$stringExpr} IS NOT NULL AND CAST({$stringExpr} AS BINARY) = CAST(? AS BINARY))",
            [$value],
        );
    }

    /** MySqlFamilyJsonSql::stringComparisonValue(). */
    public static function stringComparisonValue(string $field): string
    {
        return 'CAST('.self::stringValue($field).' AS BINARY)';
    }

    /** MySqlFamilyJsonSql::textSortKey(). */
    public static function textSortKey(string $field): string
    {
        $json = self::textPath($field);
        $bytes = self::SORT_KEY_BYTES;

        return "LEFT(CAST((CASE CAST(JSON_TYPE({$json}) AS BINARY) WHEN 'STRING' THEN JSON_UNQUOTE({$json}) "
            ."WHEN 'BOOLEAN' THEN JSON_UNQUOTE({$json}) END) AS BINARY), {$bytes})";
    }

    /** MySqlFamilyJsonSql::numericOperand(). */
    public static function numericOperand(): string
    {
        return 'CAST(? AS DECIMAL(65,30))';
    }

    /** MySqlFamilyJsonSql::textSortOperand(). */
    public static function textSortOperand(): string
    {
        return 'LEFT(CAST(? AS BINARY), '.self::SORT_KEY_BYTES.')';
    }

    /** MySqlFamilyJsonSql::calendarDate(). */
    public static function calendarDate(string $column): string
    {
        return "DATE({$column})";
    }

    // ---- MySqlFamilyRecordAclSql (DB-6, DB-6c) --------------------------------------------

    /** MySqlFamilyRecordAclSql::unrestrictedRead(). */
    public static function unrestrictedRead(string $acl): SqlFragment
    {
        return new SqlFragment("(COALESCE(CAST(JSON_TYPE(JSON_EXTRACT({$acl}, '\$.\"read\"')) AS BINARY), 'NULL') = 'NULL')");
    }

    /** MySqlFamilyRecordAclSql::publicRead(). */
    public static function publicRead(string $acl): SqlFragment
    {
        $public = "JSON_EXTRACT({$acl}, '\$.\"read\".\"public\"')";

        return new SqlFragment("(CAST(JSON_TYPE({$public}) AS BINARY) = 'BOOLEAN' AND CAST(JSON_UNQUOTE({$public}) AS BINARY) = 'true')");
    }

    /** MySqlFamilyRecordAclSql::principalIdGrant() (idKey() check omitted: the probes pass known keys). */
    public static function principalIdGrant(string $acl, string $key, int $id): SqlFragment
    {
        return self::anyValue(
            $acl,
            $key,
            fn (string $value): string => "CAST(JSON_TYPE({$value}) AS BINARY) IN ('INTEGER', 'UNSIGNED INTEGER') AND CAST({$value} AS CHAR) = ?",
            [(string) $id],
        );
    }

    /** MySqlFamilyRecordAclSql::roleGrant(). */
    public static function roleGrant(string $acl, string $slug): SqlFragment
    {
        return self::anyValue(
            $acl,
            'roles',
            fn (string $value): string => "CAST(JSON_TYPE({$value}) AS BINARY) = 'STRING' AND CAST(JSON_UNQUOTE({$value}) AS BINARY) = CAST(? AS BINARY)",
            [$slug],
        );
    }

    /** MySqlFamilyRecordAclSql::anyValue(). */
    public static function anyValue(string $acl, string $key, callable $condition, array $bindings): SqlFragment
    {
        $entry = "JSON_EXTRACT({$acl}, '\$.\"read\".\"{$key}\"')";
        $values = "(CASE CAST(JSON_TYPE({$entry}) AS BINARY) WHEN 'ARRAY' THEN {$entry} WHEN 'OBJECT' THEN COALESCE(JSON_EXTRACT({$entry}, '\$.*'), JSON_ARRAY()) ELSE JSON_ARRAY() END)";
        $where = $condition("JSON_EXTRACT({$values}, CONCAT('\$[', acl_values.i - 1, ']'))");

        return new SqlFragment(
            "(EXISTS (SELECT 1 FROM JSON_TABLE({$values}, '\$[*]' COLUMNS (i FOR ORDINALITY)) AS acl_values WHERE {$where}))",
            $bindings,
        );
    }

    /** MySqlFamilyRecordAclSql::aclColumn() (FileService, 80678c3: the column passes through). */
    public static function aclColumn(string $column): string
    {
        return $column;
    }

    /**
     * PostgresRecordAclSql::aclColumn() (FileService, 80678c3): a column holding a NUL escape
     * reads as NULL instead of failing the jsonb cast. The backslash is built with chr(92),
     * never typed, so the escape cannot be decoded on its way to disk (QA2-CI-1).
     */
    public static function pgAclColumn(string $column): string
    {
        return "(CASE WHEN strpos(({$column})::text, '".chr(92)."u0000') > 0 THEN NULL ELSE ({$column})::jsonb END)";
    }

    // ---- MySqlFamilyRecordShapeSql (DB-21d) ------------------------------------------------

    /** MySqlFamilyRecordShapeSql::topLevelIsList(). */
    public static function topLevelIsList(string $data): string
    {
        return "CAST(JSON_TYPE({$data}) AS BINARY) = 'ARRAY'";
    }

    // ---- MySqlFamilyRegexSql (DB-5, DB-5b) -------------------------------------------------

    /** MySqlFamilyRegexSql::matches() (form T on the subject). */
    public static function regexMatches(string $expr): string
    {
        return "CONVERT({$expr} USING utf8mb4) COLLATE utf8mb4_bin REGEXP ?";
    }

    // ---- MySqlFamilySearchSql (DB-7, DB-7c), PostgresSearchSql::likePattern ----------------

    /** MySqlFamilySearchSql::carriesHiddenFields(). */
    public static function carriesHiddenFields(string $acl): SqlFragment
    {
        return new SqlFragment("(JSON_EXTRACT({$acl}, '".self::SEARCH_MAP."') IS NOT NULL)");
    }

    /**
     * MySqlFamilySearchSql::visibleTermMatch() (96c9163). $engine is 'mysql' or 'mariadb' (the
     * constructor's engine closure, read by engine() and collation()).
     */
    public static function visibleTermMatch(string $data, string $acl, string $term, ?HiddenFieldSubject $subject, string $engine): SqlFragment
    {
        $pattern = self::likePattern($term);
        $open = self::fieldsMatch($data, null, $engine);

        if ($subject === null) {
            return new SqlFragment($open, [$pattern, $pattern]);
        }

        [$typed, $untyped] = self::hiddenEntries($acl, $subject);

        $poisoned = self::poisoned($typed, $untyped);
        $redacted = self::fieldsMatch($data, self::merge([$typed, $untyped]), $engine);

        // Probe run 175 (A, item 1): on MariaDB a row whose data or ACL holds any backslash
        // fails closed for a subject with hidden fields.
        $escaped = $engine === 'mariadb'
            ? "LOCATE(X'5C', CAST({$data} AS BINARY)) = 0 AND LOCATE(X'5C', CAST({$acl} AS BINARY)) = 0 AND "
            : '';

        return new SqlFragment(
            '(CASE WHEN '.self::carriesHiddenFields($acl)->sql." THEN ({$escaped}NOT {$poisoned} AND {$redacted}) ELSE {$open} END)",
            [$pattern, $pattern, $pattern, $pattern],
        );
    }

    /** visibleTermMatch() for a caller from whom nothing is hidden ($subject === null). */
    public static function visibleTermMatchOpen(string $data, string $term, string $engine): SqlFragment
    {
        return self::visibleTermMatch($data, '', $term, null, $engine);
    }

    /** MySqlFamilySearchSql::fieldsMatch() (96c9163), with collation() inlined from $engine. */
    public static function fieldsMatch(string $data, ?string $names, string $engine): string
    {
        $ci = self::COLLATIONS[$engine === 'mariadb' ? 'mariadb' : 'mysql'];
        $keys = "COALESCE(JSON_KEYS({$data}), JSON_ARRAY())";
        $key = "JSON_UNQUOTE(JSON_EXTRACT({$keys}, CONCAT('\$[', search_keys.i - 1, ']')))";
        // Form T where the quoted key builds a path; $key itself stays bare, because it also
        // meets `LIKE ? COLLATE <ci>` below (contract 4.12 rule 2).
        $value = "JSON_EXTRACT({$data}, CONCAT('\$.', CONVERT(JSON_QUOTE({$key}) USING utf8mb4) COLLATE utf8mb4_bin))";
        $visible = '';

        if ($names !== null) {
            $name = self::element($names, 'hidden_names');
            $visible = "NOT EXISTS (SELECT 1 FROM JSON_TABLE({$names}, '\$[*]' COLUMNS (i FOR ORDINALITY)) AS hidden_names"
                .' WHERE '.self::nameable($name)
                ." AND (CAST(JSON_UNQUOTE({$name}) AS BINARY) = CAST({$key} AS BINARY)"
                ." OR SUBSTRING_INDEX(CAST(JSON_UNQUOTE({$name}) AS BINARY), '.', 1) = CAST({$key} AS BINARY))) AND ";
        }

        return "(EXISTS (SELECT 1 FROM JSON_TABLE({$keys}, '\$[*]' COLUMNS (i FOR ORDINALITY)) AS search_keys"
            ." WHERE {$visible}({$key} LIKE ? COLLATE {$ci} ESCAPE '!'"
            .' OR '.self::stringsMatch($value, $ci, $engine).')))';
    }

    /**
     * MySqlFamilySearchSql::stringsMatch() (96c9163): JSON_SEARCH on MySQL; on MariaDB every
     * value at any depth, JSON strings only, unquoted, LIKE under the collation. One binding.
     */
    public static function stringsMatch(string $value, string $ci, string $engine): string
    {
        if ($engine !== 'mariadb') {
            return "JSON_SEARCH({$value}, 'one', ? COLLATE {$ci}, '!') IS NOT NULL";
        }

        $all = "COALESCE(JSON_EXTRACT({$value}, '\$', '\$**.*', '\$**[*]'), JSON_ARRAY())";
        $element = self::element($all, 'search_values');

        return "EXISTS (SELECT 1 FROM JSON_TABLE({$all}, '\$[*]' COLUMNS (i FOR ORDINALITY)) AS search_values"
            ." WHERE CAST(JSON_TYPE({$element}) AS BINARY) = 'STRING'"
            ." AND JSON_UNQUOTE({$element}) LIKE ? COLLATE {$ci} ESCAPE '!')";
    }

    /** MySqlFamilySearchSql::poisoned(). */
    public static function poisoned(string $typed, string $untyped): string
    {
        $t = self::element($typed, 'hidden_typed');
        $u = self::element($untyped, 'hidden_untyped');

        return "(EXISTS (SELECT 1 FROM JSON_TABLE({$typed}, '\$[*]' COLUMNS (i FOR ORDINALITY)) AS hidden_typed"
            ." WHERE CAST(JSON_TYPE({$t}) AS BINARY) IN ('INTEGER', 'UNSIGNED INTEGER', 'DOUBLE', 'DECIMAL') AND NOT ".self::nameableInteger($t).')'
            ." OR EXISTS (SELECT 1 FROM JSON_TABLE({$untyped}, '\$[*]' COLUMNS (i FOR ORDINALITY)) AS hidden_untyped"
            .' WHERE NOT '.self::nameable($u).'))';
    }

    /**
     * MySqlFamilySearchSql::hiddenEntries(): [typed, untyped], each a JSON array.
     *
     * @return array{0: string, 1: string}
     */
    public static function hiddenEntries(string $acl, HiddenFieldSubject $subject): array
    {
        if ($subject->kind === HiddenFieldSubject::PUBLIC_KEY) {
            // Level 3 under the map, over objects (.*) and lists ([*]) at every level:
            // everyRestrictedFieldIn()'s three foreach loops.
            $paths = [];

            foreach (['.*', '[*]'] as $a) {
                foreach (['.*', '[*]'] as $b) {
                    foreach (['.*', '[*]'] as $c) {
                        $paths[] = "'".self::SEARCH_MAP.$a.$b.$c."'";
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
            $typed[] = self::children("JSON_EXTRACT({$acl}, '".self::SEARCH_MAP.".\"{$space}\".\"{$id}\"')");
            $typed[] = self::children("JSON_EXTRACT({$acl}, '".self::SEARCH_MAP.".\"{$space}\"[{$id}]')");
        }

        if ($subject->kind !== HiddenFieldSubject::DASHBOARD_USER || $subject->roleSlug === null) {
            return [self::merge($typed), 'JSON_ARRAY()'];
        }

        $slug = $subject->roleSlug;
        $quoted = 'JSON_QUOTE(CONVERT(X\''.bin2hex($slug).'\' USING utf8mb4))';
        $roles = [self::children("JSON_EXTRACT({$acl}, CONCAT('".self::SEARCH_MAP.".\"roles\".', CONVERT({$quoted} USING utf8mb4) COLLATE utf8mb4_bin))")];

        if (preg_match('/^[1-9][0-9]{0,8}$/', $slug) === 1) {
            $roles[] = self::children("JSON_EXTRACT({$acl}, '".self::SEARCH_MAP.".\"roles\"[{$slug}]')");
        }

        return [self::merge($typed), self::merge($roles)];
    }

    /** MySqlFamilySearchSql::children(). */
    public static function children(string $entry): string
    {
        return "(CASE CAST(JSON_TYPE({$entry}) AS BINARY) WHEN 'ARRAY' THEN {$entry} WHEN 'OBJECT' THEN COALESCE(JSON_EXTRACT({$entry}, '\$.*'), JSON_ARRAY()) ELSE JSON_ARRAY() END)";
    }

    /** MySqlFamilySearchSql::merge(). */
    public static function merge(array $arrays): string
    {
        return 'JSON_MERGE_PRESERVE(JSON_ARRAY(), '.implode(', ', $arrays).')';
    }

    /** MySqlFamilySearchSql::element(). */
    public static function element(string $array, string $alias): string
    {
        return "JSON_EXTRACT({$array}, CONCAT('\$[', {$alias}.i - 1, ']'))";
    }

    /** MySqlFamilySearchSql::nameable(). */
    public static function nameable(string $value): string
    {
        return "(CAST(JSON_TYPE({$value}) AS BINARY) = 'STRING' OR ".self::nameableInteger($value).')';
    }

    /** MySqlFamilySearchSql::nameableInteger(). */
    public static function nameableInteger(string $value): string
    {
        return "(CAST(JSON_TYPE({$value}) AS BINARY) IN ('INTEGER', 'UNSIGNED INTEGER') AND CHAR_LENGTH(REPLACE(CAST({$value} AS CHAR), '-', '')) <= 18)";
    }

    /** PostgresSearchSql::likePattern() (the escaping every engine shares). */
    public static function likePattern(string $term): string
    {
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term).'%';
    }

    // ---- MySqlFamilyRelationReferenceSql (DB-8, DB-8b, DB-8c) ------------------------------

    /** MySqlFamilyRelationReferenceSql::referencesId(). */
    public static function referencesId(string $data, string $field, int $id): SqlFragment
    {
        return self::names($data, $field, new SqlFragment('= ?', [$id]));
    }

    /** MySqlFamilyRelationReferenceSql::referencesLiveRecordIn(). */
    public static function referencesLiveRecordIn(string $data, string $field, int $appId, int $collectionId): SqlFragment
    {
        return self::names($data, $field, new SqlFragment(
            'IN (SELECT t.id FROM records AS t WHERE t.app_id = ? AND t.collection_id = ? AND t.deleted_at IS NULL)',
            [$appId, $collectionId],
        ));
    }

    /** MySqlFamilyRelationReferenceSql::numericStringPattern(): the pattern ended by `\z`. */
    public static function numericStringPattern(): string
    {
        return self::endOfInput(self::NUMERIC_STRING_PATTERN);
    }

    /** MySqlFamilyRelationReferenceSql::numericStringTrimPattern(). */
    public static function numericStringTrimPattern(): string
    {
        return self::endOfInput(self::NUMERIC_STRING_TRIM_PATTERN);
    }

    /** MySqlFamilyRelationReferenceSql::endOfInput(). */
    public static function endOfInput(string $pattern): string
    {
        return str_ends_with($pattern, '$') ? substr($pattern, 0, -1).'\z' : $pattern;
    }

    /** MySqlFamilyRelationReferenceSql::memberPath(). */
    public static function memberPath(string $field): string
    {
        return '$.'.json_encode($field, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /** MySqlFamilyRelationReferenceSql::names(). */
    public static function names(string $data, string $field, SqlFragment $test): SqlFragment
    {
        $v = new SqlFragment("JSON_EXTRACT({$data}, ?)", [self::memberPath($field)]);
        $element = self::compose("JSON_EXTRACT({v}, CONCAT('\$[', g.i - 1, ']'))", ['v' => $v]);
        $member = self::compose("JSON_EXTRACT({v}, CONCAT('\$.\"', h.i - 1, '\"'))", ['v' => $v]);
        $indexKeyed = self::compose(
            "(CAST(JSON_TYPE({v}) AS BINARY) = 'OBJECT' AND JSON_LENGTH({v}) = (SELECT COUNT(*) FROM JSON_TABLE("
            ."CASE WHEN CAST(JSON_TYPE({v}) AS BINARY) = 'OBJECT' THEN JSON_KEYS({v}) ELSE JSON_ARRAY() END, '\$[*]' COLUMNS (ki FOR ORDINALITY)) AS kk "
            ."WHERE JSON_CONTAINS_PATH({v}, 'one', CONCAT('\$.\"', kk.ki - 1, '\"'))))",
            ['v' => $v],
        );

        return self::compose(
            '({scalar} {test} '
            ."OR EXISTS (SELECT 1 FROM JSON_TABLE(CASE WHEN CAST(JSON_TYPE({v}) AS BINARY) = 'ARRAY' THEN {v} ELSE JSON_ARRAY() END, "
            ."'\$[*]' COLUMNS (i FOR ORDINALITY)) AS g WHERE {element} {test}) "
            .'OR ({indexKeyed} AND EXISTS (SELECT 1 FROM JSON_TABLE('
            ."CASE WHEN CAST(JSON_TYPE({v}) AS BINARY) = 'OBJECT' THEN JSON_KEYS({v}) ELSE JSON_ARRAY() END, "
            ."'\$[*]' COLUMNS (i FOR ORDINALITY)) AS h WHERE {member} {test})))",
            [
                'scalar' => self::number($v),
                'test' => $test,
                'v' => $v,
                'element' => self::number($element),
                'indexKeyed' => $indexKeyed,
                'member' => self::number($member),
            ],
        );
    }

    /** MySqlFamilyRelationReferenceSql::number() (d01f0ab: form B on the type names, form T on the REGEXP and REGEXP_REPLACE subjects). */
    public static function number(SqlFragment $e): SqlFragment
    {
        $text = self::compose('CONVERT(JSON_UNQUOTE({e}) USING utf8mb4) COLLATE utf8mb4_bin', ['e' => $e]);

        return self::compose(
            "CASE WHEN CAST(JSON_TYPE({e}) AS BINARY) IN ('INTEGER', 'UNSIGNED INTEGER', 'DOUBLE', 'DECIMAL') "
            .'THEN {numberId} '
            ."WHEN CAST(JSON_TYPE({e}) AS BINARY) = 'STRING' AND {text} REGEXP {pattern} "
            .'THEN {stringId} END',
            [
                'e' => $e,
                'numberId' => self::truncatedId($text),
                'text' => $text,
                'pattern' => new SqlFragment('?', [self::numericStringPattern()]),
                'stringId' => self::truncatedId(self::compose("REGEXP_REPLACE({text}, {trim}, '')", [
                    'text' => $text,
                    'trim' => new SqlFragment('?', [self::numericStringTrimPattern()]),
                ])),
            ],
        );
    }

    /** MySqlFamilyRelationReferenceSql::truncatedId() (d01f0ab): DOUBLE first when the text has an exponent. */
    public static function truncatedId(SqlFragment $text): SqlFragment
    {
        return self::compose(
            "CASE WHEN CAST({t} AS BINARY) LIKE '%e%' OR CAST({t} AS BINARY) LIKE '%E%' "
            .'THEN CAST(TRUNCATE(CAST({t} AS DOUBLE), 0) AS DECIMAL(65,30)) '
            .'ELSE TRUNCATE(CAST({t} AS DECIMAL(65,30)), 0) END',
            ['t' => $text],
        );
    }

    /** MySqlFamilyRelationReferenceSql::compose(). */
    public static function compose(string $template, array $parts): SqlFragment
    {
        $bindings = [];

        $sql = preg_replace_callback('/\{(\w+)\}/', function (array $slot) use ($parts, &$bindings): string {
            $part = $parts[$slot[1]];
            array_push($bindings, ...$part->bindings);

            return $part->sql;
        }, $template);

        return new SqlFragment((string) $sql, $bindings);
    }

    // ---- MySqlFamilyLockingSql (DB-8) ----------------------------------------------------

    /**
     * MySqlFamilyLockingSql::lockForUpdateCount(), on a query builder, with the chunk size a
     * parameter (LOCK_CHUNK in the source) so a probe can cross chunk boundaries with a few
     * rows. Returns the count and the statements issued, for the report. PRB-00 compares the
     * statements it issues with the real method's under Connection::pretend().
     *
     * @return array{count: int, statements: int}
     */
    public static function lockForUpdateCount(Builder $query, int $chunk = self::LOCK_CHUNK): array
    {
        $count = 0;
        $after = 0;
        $statements = 0;

        do {
            $ids = (clone $query)
                ->where('id', '>', $after)
                ->orderBy('id')
                ->limit($chunk)
                ->lockForUpdate()
                ->pluck('id');
            $statements++;

            $count += $ids->count();
            $after = (int) ($ids->last() ?? $after);
        } while ($ids->count() === $chunk);

        return ['count' => $count, 'statements' => $statements];
    }
}
