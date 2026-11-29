<?php

namespace Tests\Compatibility;

use App\Support\Database\Dialect\HiddenFieldSubject;
use App\Support\Database\Dialect\SqlFragment;
use Illuminate\Database\Query\Builder;

/**
 * The MySQL-family SQL the engine probes run, copied verbatim from the code (DB-15).
 *
 * A probe must test the SQL Core actually sends, not a paraphrase of it. These methods are
 * copies of the dialect methods at integration/stage2-01 `341cf52` (DB-8 as of `ddb601b`,
 * the rest unchanged since `f818e34`; nothing mirrored changed after `280cacc`), one per
 * source method, with only `$this`/`self` calls redirected to this class. Each docblock
 * names its source.
 *
 * The probe branch predates those classes, so the copy is what runs there. Where the real
 * class is present (the integration branch), Prb00MirrorTest compares each source method
 * with the copy (MIRRORED holds the token hash of every source method at 280cacc) and the
 * SQL the real classes build with the SQL built here. A difference fails that probe: the
 * code changed and this file must be re-copied.
 */
final class ProbeSql
{
    public const SOURCE = '341cf52';

    /**
     * Source class => method => sha1 of its tokens at 341cf52, whitespace and comments
     * excluded (methodHash()). Constants are compared by value in Prb00MirrorTest.
     */
    public const MIRRORED = [
        'App\Support\Database\Dialect\MySql\MySqlFamilyJsonSql' => [
            'textPath' => 'd9fc2ff60b7592dcc3dcd0dd62f5ac88e0e5c1dc',
            'stringValue' => '51c9789782e93a2deb0185ab58f7e462b27974bf',
            'numericValue' => 'feeb71351d4576677ebccd4ae4b4c80779a58b9b',
            'stringEquals' => '0b7f85a05ef9f83ff658e9d1f5974a4eaf887d3e',
            'stringComparisonValue' => 'b3ab34fe0449ed3b1b2bdee1a504cbedef46a88e',
            'textSortKey' => 'd8da436f1a046dff1664cdd9348e6f8e8d442de7',
            'numericOperand' => '7195965003180e60ea47b4e4e8f4663628920596',
            'textSortOperand' => '02d32cab230bfb5497ca4b48b70c1b401fadd700',
        ],
        'App\Support\Database\Dialect\MySql\MySqlFamilyRecordAclSql' => [
            'principalIdGrant' => '3dc2c35a58c0ed81bdbae210600fc5f845e1dafb',
            'roleGrant' => 'b0b6e60f4616c3ca6342d3a82d9c5db844cc479e',
            'anyValue' => '7cbaab154bfe79e0d2ce2968d9908a014841ac63',
        ],
        'App\Support\Database\Dialect\MySql\MySqlFamilySearchSql' => [
            'visibleTermMatch' => '9f05274a9c3efc2206d0635d6670407c016be137',
            'fieldsMatch' => 'd03c615021ada1bc444881ac17f74f8f3231671e',
            'hiddenEntries' => '101f95705cf70b102622e6948dd3a8752fd9f66c',
            'poisoned' => '5884430dceb226eeae9cff07b6f7f3b7a00c94e1',
            'carriesHiddenFields' => '3ef7139840c6107b95a9491fb39dc853255f97d7',
            'children' => 'cdf2baa0aab241f6b51f070a0c2c16d72dda9b4d',
            'merge' => '2f669de03ceb52372107c54b5302217cd76dae3e',
            'element' => '71aca539a4796518e76ab7157c6a01b2c746295f',
            'nameable' => '8c20e6504ab0164b74677ba514d5da1c3baac77b',
            'nameableInteger' => '55c23e12f9d7d098a55e75e087e452c57bdb01df',
            'collation' => '92403614a0bca7c77fe11f0e5902ec3916ec3d1f',
        ],
        'App\Support\Database\Dialect\Postgres\PostgresSearchSql' => [
            'likePattern' => '9a47c57041c88ce26125b54cc797da6c61b3a680',
        ],
        'App\Support\Database\Dialect\MySql\MySqlFamilyRelationReferenceSql' => [
            'referencesId' => 'b6f689626a89bf44b8cc03eaed53d8cf913b73e9',
            'referencesLiveRecordIn' => '0adf1893c749201981bb5281911a67358af9da1e',
            'numericStringPattern' => '76df2a615515cdd4f9ba459cc3bf4769b7cd155e',
            'numericStringTrimPattern' => '5e2d258bf8babc34f5dd42ab144d741f52cf5805',
            'endOfInput' => '2da5a1cdff74da0d8083b7fb838e6c77b4196e62',
            'memberPath' => 'c7219edded290abc0a123e67d2fff50ce6dbd97d',
            'names' => '151f5073e7504d3a74a2da55d6f8dbe514d8b5c2',
            'number' => 'cefbbe83f5c41a3da5351f813e2eaa841fa3d597',
            'compose' => '31000be70a491a529e4a08561c0930275d4d145f',
        ],
        'App\Support\Database\Dialect\MySql\MySqlFamilyLockingSql' => [
            'lockForUpdateCount' => '05ea68ab6d3ab99ce9b99aac5e2b6fa75e3d9396',
        ],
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

    // ---- MySqlFamilyJsonSql (DB-4, DB-4b) ------------------------------------------------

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

    /** MySqlFamilyJsonSql::stringValue(). */
    public static function stringValue(string $field): string
    {
        $json = self::textPath($field);

        return "(CASE WHEN JSON_TYPE({$json}) = 'STRING' THEN JSON_UNQUOTE({$json}) END)";
    }

    /** MySqlFamilyJsonSql::numericValue(). */
    public static function numericValue(string $field): string
    {
        $json = self::textPath($field);

        return "(CASE WHEN JSON_TYPE({$json}) IN ('INTEGER', 'UNSIGNED INTEGER', 'DOUBLE', 'DECIMAL') "
            ."THEN CAST(JSON_UNQUOTE({$json}) AS DECIMAL(65,30)) END)";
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

        return "LEFT(CAST((CASE JSON_TYPE({$json}) WHEN 'STRING' THEN JSON_UNQUOTE({$json}) "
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

    // ---- MySqlFamilyRecordAclSql (DB-6) --------------------------------------------------

    /** MySqlFamilyRecordAclSql::principalIdGrant() (idKey() check omitted: the probes pass known keys). */
    public static function principalIdGrant(string $acl, string $key, int $id): SqlFragment
    {
        return self::anyValue(
            $acl,
            $key,
            fn (string $value): string => "JSON_TYPE({$value}) IN ('INTEGER', 'UNSIGNED INTEGER') AND CAST({$value} AS CHAR) = ?",
            [(string) $id],
        );
    }

    /** MySqlFamilyRecordAclSql::roleGrant(). */
    public static function roleGrant(string $acl, string $slug): SqlFragment
    {
        return self::anyValue(
            $acl,
            'roles',
            fn (string $value): string => "JSON_TYPE({$value}) = 'STRING' AND CAST(JSON_UNQUOTE({$value}) AS BINARY) = CAST(? AS BINARY)",
            [$slug],
        );
    }

    /** MySqlFamilyRecordAclSql::anyValue(). */
    public static function anyValue(string $acl, string $key, callable $condition, array $bindings): SqlFragment
    {
        $entry = "JSON_EXTRACT({$acl}, '\$.\"read\".\"{$key}\"')";
        $values = "(CASE JSON_TYPE({$entry}) WHEN 'ARRAY' THEN {$entry} WHEN 'OBJECT' THEN COALESCE(JSON_EXTRACT({$entry}, '\$.*'), '[]') ELSE '[]' END)";
        $where = $condition("JSON_EXTRACT({$values}, CONCAT('\$[', acl_values.i - 1, ']'))");

        return new SqlFragment(
            "(EXISTS (SELECT 1 FROM JSON_TABLE({$values}, '\$[*]' COLUMNS (i FOR ORDINALITY)) AS acl_values WHERE {$where}))",
            $bindings,
        );
    }

    // ---- MySqlFamilySearchSql (DB-7), PostgresSearchSql::likePattern ---------------------

    /** MySqlFamilySearchSql::carriesHiddenFields(). */
    public static function carriesHiddenFields(string $acl): SqlFragment
    {
        return new SqlFragment("(JSON_EXTRACT({$acl}, '".self::SEARCH_MAP."') IS NOT NULL)");
    }

    /**
     * MySqlFamilySearchSql::visibleTermMatch(). $engine is 'mysql' or 'mariadb' (the
     * constructor's engine closure, read by collation()).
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

        return new SqlFragment(
            '(CASE WHEN '.self::carriesHiddenFields($acl)->sql." THEN (NOT {$poisoned} AND {$redacted}) ELSE {$open} END)",
            [$pattern, $pattern, $pattern, $pattern],
        );
    }

    /** visibleTermMatch() for a caller from whom nothing is hidden ($subject === null). */
    public static function visibleTermMatchOpen(string $data, string $term, string $engine): SqlFragment
    {
        return self::visibleTermMatch($data, '', $term, null, $engine);
    }

    /** MySqlFamilySearchSql::poisoned(). */
    public static function poisoned(string $typed, string $untyped): string
    {
        $t = self::element($typed, 'hidden_typed');
        $u = self::element($untyped, 'hidden_untyped');

        return "(EXISTS (SELECT 1 FROM JSON_TABLE({$typed}, '\$[*]' COLUMNS (i FOR ORDINALITY)) AS hidden_typed"
            ." WHERE JSON_TYPE({$t}) IN ('INTEGER', 'UNSIGNED INTEGER', 'DOUBLE', 'DECIMAL') AND NOT ".self::nameableInteger($t).')'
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

            return ["COALESCE(JSON_EXTRACT({$acl}, ".implode(', ', $paths)."), '[]')", "'[]'"];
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
            return [self::merge($typed), "'[]'"];
        }

        $slug = $subject->roleSlug;
        $quoted = 'JSON_QUOTE(CONVERT(X\''.bin2hex($slug).'\' USING utf8mb4))';
        $roles = [self::children("JSON_EXTRACT({$acl}, CONCAT('".self::SEARCH_MAP.".\"roles\".', {$quoted}))")];

        if (preg_match('/^[1-9][0-9]{0,8}$/', $slug) === 1) {
            $roles[] = self::children("JSON_EXTRACT({$acl}, '".self::SEARCH_MAP.".\"roles\"[{$slug}]')");
        }

        return [self::merge($typed), self::merge($roles)];
    }

    /** MySqlFamilySearchSql::fieldsMatch(), with collation() inlined from $engine. */
    public static function fieldsMatch(string $data, ?string $names, string $engine): string
    {
        $ci = self::COLLATIONS[$engine === 'mariadb' ? 'mariadb' : 'mysql'];
        $keys = "COALESCE(JSON_KEYS({$data}), '[]')";
        $key = "JSON_UNQUOTE(JSON_EXTRACT({$keys}, CONCAT('\$[', search_keys.i - 1, ']')))";
        $value = "JSON_EXTRACT({$data}, CONCAT('\$.', JSON_QUOTE({$key})))";
        $visible = '';

        if ($names !== null) {
            $name = self::element($names, 'hidden_names');
            $visible = "NOT EXISTS (SELECT 1 FROM JSON_TABLE({$names}, '\$[*]' COLUMNS (i FOR ORDINALITY)) AS hidden_names"
                .' WHERE '.self::nameable($name)
                ." AND (CAST(JSON_UNQUOTE({$name}) AS BINARY) = CAST({$key} AS BINARY)"
                ." OR CAST(SUBSTRING_INDEX(JSON_UNQUOTE({$name}), '.', 1) AS BINARY) = CAST({$key} AS BINARY))) AND ";
        }

        return "(EXISTS (SELECT 1 FROM JSON_TABLE({$keys}, '\$[*]' COLUMNS (i FOR ORDINALITY)) AS search_keys"
            ." WHERE {$visible}({$key} LIKE ? COLLATE {$ci} ESCAPE '!'"
            ." OR JSON_SEARCH({$value}, 'one', ? COLLATE {$ci}, '!') IS NOT NULL)))";
    }

    /** MySqlFamilySearchSql::children(). */
    public static function children(string $entry): string
    {
        return "(CASE JSON_TYPE({$entry}) WHEN 'ARRAY' THEN {$entry} WHEN 'OBJECT' THEN COALESCE(JSON_EXTRACT({$entry}, '\$.*'), '[]') ELSE '[]' END)";
    }

    /** MySqlFamilySearchSql::merge(). */
    public static function merge(array $arrays): string
    {
        return "JSON_MERGE_PRESERVE('[]', ".implode(', ', $arrays).')';
    }

    /** MySqlFamilySearchSql::element(). */
    public static function element(string $array, string $alias): string
    {
        return "JSON_EXTRACT({$array}, CONCAT('\$[', {$alias}.i - 1, ']'))";
    }

    /** MySqlFamilySearchSql::nameable(). */
    public static function nameable(string $value): string
    {
        return "(JSON_TYPE({$value}) = 'STRING' OR ".self::nameableInteger($value).')';
    }

    /** MySqlFamilySearchSql::nameableInteger(). */
    public static function nameableInteger(string $value): string
    {
        return "(JSON_TYPE({$value}) IN ('INTEGER', 'UNSIGNED INTEGER') AND CHAR_LENGTH(REPLACE(CAST({$value} AS CHAR), '-', '')) <= 18)";
    }

    /** PostgresSearchSql::likePattern() (the escaping every engine shares). */
    public static function likePattern(string $term): string
    {
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term).'%';
    }

    // ---- MySqlFamilyRelationReferenceSql (DB-8b, ddb601b) --------------------------------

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

    /** MySqlFamilyRelationReferenceSql::numericStringPattern(): the pattern ended by `\z` (ICU's `$` also matches before U+0085, U+2028, U+2029). */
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
            "(JSON_TYPE({v}) = 'OBJECT' AND JSON_LENGTH({v}) = (SELECT COUNT(*) FROM JSON_TABLE("
            ."CASE WHEN JSON_TYPE({v}) = 'OBJECT' THEN JSON_KEYS({v}) ELSE '[]' END, '\$[*]' COLUMNS (ki FOR ORDINALITY)) AS kk "
            ."WHERE JSON_CONTAINS_PATH({v}, 'one', CONCAT('\$.\"', kk.ki - 1, '\"'))))",
            ['v' => $v],
        );

        return self::compose(
            '({scalar} {test} '
            ."OR EXISTS (SELECT 1 FROM JSON_TABLE(CASE WHEN JSON_TYPE({v}) = 'ARRAY' THEN {v} ELSE '[]' END, "
            ."'\$[*]' COLUMNS (i FOR ORDINALITY)) AS g WHERE {element} {test}) "
            .'OR ({indexKeyed} AND EXISTS (SELECT 1 FROM JSON_TABLE('
            ."CASE WHEN JSON_TYPE({v}) = 'OBJECT' THEN JSON_KEYS({v}) ELSE '[]' END, "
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

    /** MySqlFamilyRelationReferenceSql::number(). */
    public static function number(SqlFragment $e): SqlFragment
    {
        return self::compose(
            "CASE WHEN JSON_TYPE({e}) IN ('INTEGER', 'UNSIGNED INTEGER', 'DOUBLE', 'DECIMAL') "
            .'THEN TRUNCATE(CAST(JSON_UNQUOTE({e}) AS DECIMAL(65,30)), 0) '
            ."WHEN JSON_TYPE({e}) = 'STRING' AND JSON_UNQUOTE({e}) REGEXP {pattern} "
            ."THEN TRUNCATE(CAST(REGEXP_REPLACE(JSON_UNQUOTE({e}), {trim}, '') AS DECIMAL(65,30)), 0) END",
            [
                'e' => $e,
                'pattern' => new SqlFragment('?', [self::numericStringPattern()]),
                'trim' => new SqlFragment('?', [self::numericStringTrimPattern()]),
            ],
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
     * rows. Returns the count and the statements issued, for the report.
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

    // ---- drift detection -----------------------------------------------------------------

    /**
     * sha1 of a method's tokens in $source (PHP code), from `function` to its closing brace,
     * whitespace and comments excluded, so reformatting does not count as a change.
     */
    public static function methodHash(string $source, string $method): ?string
    {
        $tokens = token_get_all($source);
        $count = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            if (! is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) {
                continue;
            }

            $j = $i + 1;
            while ($j < $count && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                $j++;
            }

            if (! is_array($tokens[$j]) || $tokens[$j][1] !== $method) {
                continue;
            }

            $text = '';
            $depth = 0;
            $opened = false;

            for ($k = $i; $k < $count; $k++) {
                $token = $tokens[$k];

                if (is_array($token)) {
                    if (in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                        continue;
                    }

                    $text .= $token[1];

                    if (in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) {
                        $depth++;
                    }

                    continue;
                }

                $text .= $token;

                if ($token === '{') {
                    $depth++;
                    $opened = true;
                } elseif ($token === '}') {
                    $depth--;

                    if ($opened && $depth === 0) {
                        return sha1($text);
                    }
                }
            }

            return null;
        }

        return null;
    }
}
