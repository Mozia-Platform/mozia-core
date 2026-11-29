<?php

/**
 * No driver-name checks in feature code (Stage 2 definition of done 2; contract rule 1; DB-17).
 *
 *   php scripts/ci/check-driver-names.php [--strict]
 *
 * Feature code asks the dialect (`app(DialectResolver::class)->for($connection)`) what the
 * engine is or can do. The only places allowed to look at the driver are the dialect
 * itself (app/Support/Database/Dialect/) and migrations (database/, not scanned).
 *
 * PENDING lists the checks that exist today and the Stage 2 task that removes each. A
 * file on that list is reported, not failed, until its task lands; the task removes its
 * entry in the same commit. With --strict (release-candidate qualification) a pending
 * entry that still matches fails too, so 1.2.0 cannot ship with one. An entry whose file
 * no longer matches is reported as stale, to be deleted.
 *
 * Exit 1 on a match outside the dialect that is not pending or RECORDED (with --strict, on
 * any match that is not RECORDED).
 */
const SCANNED = ['app', 'Modules', 'plugins', 'routes', 'bootstrap'];

const EXEMPT_PREFIXES = ['app/Support/Database/Dialect/'];

/** Ways of asking which engine is connected. */
const PATTERNS = [
    'getDriverName()' => '/->getDriverName\s*\(|::getDriverName\s*\(/',
    "getConfig('driver')" => '/getConfig\(\s*[\'"]driver[\'"]\s*\)/',
    'connection class check' => '/instanceof\s+\\\\?(?:Illuminate\\\\Database\\\\)?(?:Postgres|MySql|MariaDb|SQLite|SqlServer)Connection\b/',
    'database.connections.*.driver' => '/[\'"]database\.connections\.[^\'"]*\.driver[\'"]/',
];

/** file => owning task. Remove the line in the commit that removes the check. */
const PENDING = [
    'app/Support/Query/RecordReadScope.php' => 'DB-6 record read ACL',
    'app/Support/Security/FieldVisibility.php' => 'DB-7 search (carriesHiddenFields)',
    'plugins/search/SearchService.php' => 'DB-7 search',
    'app/Support/Schema/LegacyRelationDeleteRules.php' => 'DB-8 relation references',
    'app/Console/Commands/DeploymentCheckCommand.php' => 'DB-3 engine requirements',
    'app/Console/Commands/RecordsOrphansCommand.php' => 'DB-10 orphans on all engines',
    'app/Console/Commands/BackupCommand.php' => 'DB-12 backup per engine',
    'app/Console/Commands/RestoreCommand.php' => 'DB-12 restore per engine',
    'Modules/Analytics/app/Services/AnalyticsService.php' => 'DB-4 (JsonSql::calendarDate, a871c8d)',
    'app/Console/Commands/BootstrapAdmin.php' => 'DB-8 (LockingSql application lock, 6db7997)',
];

/**
 * Lines that only RECORD the configured driver as data (a manifest, a log line) and decide
 * nothing. Exact file and trimmed line, so a new check in the same file still fails;
 * allowed with --strict too.
 */
const RECORDED = [
    ['app/Support/Backup/Tools/MySqlFamilyDumpTool.php', "'driver' => \$this->connection->getDriverName(),"],
];

$strict = in_array('--strict', array_slice($argv, 1), true);
$root = dirname(__DIR__, 2);

$matches = [];

foreach (SCANNED as $dir) {
    if (! is_dir("{$root}/{$dir}")) {
        continue;
    }

    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/{$dir}", FilesystemIterator::SKIP_DOTS));

    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $relative = substr($file->getPathname(), strlen($root) + 1);

        foreach (EXEMPT_PREFIXES as $prefix) {
            if (str_starts_with($relative, $prefix)) {
                continue 2;
            }
        }

        foreach (file($file->getPathname()) ?: [] as $index => $line) {
            if (in_array([$relative, trim($line)], RECORDED, true)) {
                continue;
            }

            foreach (PATTERNS as $label => $pattern) {
                if (preg_match($pattern, $line) === 1) {
                    $matches[$relative][] = sprintf('%d: %s  [%s]', $index + 1, trim($line), $label);
                }
            }
        }
    }
}

ksort($matches);
$failed = false;

foreach ($matches as $file => $lines) {
    $pending = PENDING[$file] ?? null;
    $fails = $pending === null || $strict;
    $failed = $failed || $fails;

    printf("%s %s%s\n", $fails ? 'FAIL' : 'pending', $file, $pending === null ? '' : " ({$pending})");

    foreach ($lines as $line) {
        echo "    {$line}\n";
    }
}

foreach (array_diff_key(PENDING, $matches) as $file => $task) {
    echo "stale   {$file} ({$task}): no driver-name check left; remove it from PENDING\n";
}

printf(
    "check-driver-names%s: %d file(s) with driver-name checks outside the dialect, %d pending\n",
    $strict ? ' --strict' : '',
    count($matches),
    count(array_intersect_key($matches, PENDING)),
);

exit($failed ? 1 : 0);
