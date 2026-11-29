<?php

namespace Tests\Compatibility;

use Illuminate\Database\QueryException;
use PDOException;
use Throwable;

/**
 * Raw observations of the Stage 2 engine probes (DB-15), one JSON file per run.
 *
 * A probe asserts the behaviour the SQL dialect contract assumes. The assertion says
 * whether the assumption holds; this report says what the engine actually did, so a
 * failed probe can be designed around without rerunning the job. Every probe records
 * before it asserts, and records the whole observation rather than the first
 * mismatch, so one failing case never hides the others.
 *
 * Kept apart from InstallReport and ParityReport: those describe what Mozia does on an
 * engine; this describes the engine alone.
 */
final class ProbeReport
{
    /** @var array<string, array<string, mixed>> probe => engine => observations */
    private static array $probes = [];

    /** @var array<string, array<string, mixed>> engine => server facts */
    private static array $engines = [];

    public static function observe(string $probe, string $engine, string $key, mixed $value): mixed
    {
        self::$probes[$probe][$engine][$key] = self::portable($value);

        return $value;
    }

    public static function engine(string $engine, array $facts): void
    {
        self::$engines[$engine] = array_merge(self::$engines[$engine] ?? [], self::portable($facts));
    }

    /**
     * Run $query and return either ['ok' => value] or the driver's error. Some probes
     * pin that a statement fails, and with which code, so a throw is an observation.
     *
     * @return array{ok?: mixed, error?: int|string|null, sqlstate?: string|null, driver_message?: string|null, message?: string}
     */
    public static function attempt(callable $query): array
    {
        try {
            return ['ok' => $query()];
        } catch (Throwable $e) {
            return self::error($e);
        }
    }

    /**
     * @return array{error: int|string|null, sqlstate: string|null, driver_message: string|null, message: string}
     */
    public static function error(Throwable $e): array
    {
        $info = null;

        for ($cursor = $e; $cursor !== null; $cursor = $cursor->getPrevious()) {
            if ($cursor instanceof QueryException || $cursor instanceof PDOException) {
                $info = $cursor->errorInfo ?? null;

                if (is_array($info)) {
                    break;
                }
            }
        }

        return [
            'error' => is_array($info) ? ($info[1] ?? null) : null,
            'sqlstate' => is_array($info) ? ($info[0] ?? null) : null,
            // The server's own text, without Laravel's SQL suffix: what QueryErrorClassifier reads.
            'driver_message' => is_array($info) ? ($info[2] ?? null) : null,
            'message' => trim(explode("\n", $e->getMessage())[0]),
        ];
    }

    public static function write(): string
    {
        $dir = getenv('PROBE_REPORT_DIR') ?: base_path('storage/probes');

        if (! is_dir($dir)) {
            mkdir($dir, 0o755, true);
        }

        $path = rtrim($dir, '/').'/probe-report.json';

        ksort(self::$probes, SORT_NATURAL);

        // Every file's afterAll writes the whole report: one process runs every probe file,
        // so the last write holds everything, and an aborted run still leaves what it saw.
        file_put_contents($path, json_encode([
            'suite' => 'stage2-engine-probes',
            'generated_at' => gmdate('c'),
            'php' => PHP_VERSION,
            'engines' => self::$engines,
            'probes' => self::$probes,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION)."\n");

        return $path;
    }

    /**
     * Keep values JSON-safe and unambiguous: binary strings become hex, and a float stays
     * a float in the file (JSON_PRESERVE_ZERO_FRACTION) so 5 and 5.0 remain distinguishable.
     */
    private static function portable(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::portable(...), $value);
        }

        if (is_string($value) && ! mb_check_encoding($value, 'UTF-8')) {
            return ['hex' => bin2hex($value)];
        }

        if (is_float($value) && (is_nan($value) || is_infinite($value))) {
            return ['float' => (string) $value];
        }

        if (is_object($value)) {
            return ['object' => $value::class];
        }

        return $value;
    }
}
