<?php

namespace Tests\Compatibility;

use Throwable;

/**
 * Records application-level parity outcomes per engine.
 *
 * Separate from InstallReport because the two answer different questions and must not be
 * conflated in the matrix: one says whether Mozia installs, the other whether it behaves.
 * An engine can pass the first and fail the second, and reporting them together would
 * let a green install read as compatibility.
 */
final class ParityReport
{
    /** @var array<string, array<string, mixed>> */
    private static array $records = [];

    public static function note(string $group, string $key, mixed $value): mixed
    {
        return self::$records[$group][$key] = $value;
    }

    /**
     * Record the outcome of something that may fail on some engines. A throw is itself a
     * parity finding -- PostgreSQL aborts a whole query on one malformed numeric value --
     * so it is captured rather than allowed to end the run.
     */
    public static function attempt(string $group, string $key, callable $probe): mixed
    {
        try {
            $value = $probe();
            self::note($group, $key, $value);

            return $value;
        } catch (Throwable $e) {
            $sqlstate = null;
            $cursor = $e;
            while ($cursor !== null) {
                if ($cursor instanceof \PDOException) {
                    $sqlstate = $cursor->errorInfo[0] ?? null;
                    break;
                }
                $cursor = $cursor->getPrevious();
            }

            self::note($group, $key, [
                'error' => true,
                'sqlstate' => $sqlstate,
                'class' => $e::class,
                'message' => trim(explode("\n", $e->getMessage())[0]),
            ]);

            return null;
        }
    }

    public static function write(): string
    {
        $dir = getenv('DB_COMPAT_REPORT_DIR') ?: sys_get_temp_dir();
        if (! is_dir($dir)) {
            mkdir($dir, 0o755, true);
        }

        // The filename has to identify the GROUP as well as the engine.
        //
        // Security and contract run as separate Pest processes against the same engine,
        // and with a dialect-only name the second overwrote the first: the surviving
        // report held nulls for every value the other group had recorded, so C3 and C3b
        // were unreadable in machine-readable output even though the run itself was
        // sound. A job identifier is appended where CI provides one, so two engines that
        // report the same dialect -- MariaDB 10.11 and 11.4 -- cannot collide either.
        $dialect = getenv('DB_EXPECT_DIALECT') ?: 'unknown';
        $group = getenv('DB_COMPAT_GROUP') ?: 'all';
        $job = getenv('DB_COMPAT_JOB_ID');

        $slug = $dialect.'-'.$group.(is_string($job) && $job !== '' ? '-'.$job : '');
        $path = rtrim($dir, '/')."/app-parity-{$slug}.json";

        file_put_contents($path, json_encode([
            'suite' => 'application-parity',
            'group' => $group,
            'dialect' => $dialect,
            'generated_at' => gmdate('c'),
            'results' => self::$records,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        return $path;
    }
}
