<?php

namespace App\Support\Backup\Tools;

use App\Support\Database\Dialect\Engine;
use Closure;

/**
 * The engine's client tools for mozia:backup, mozia:backup-verify and mozia:restore (Stage 2
 * DB-12, inventory O3-O5). One implementation per engine, chosen by DumpTools; each runs
 * against the connection it was made for, with credentials passed outside the command line.
 */
interface DatabaseDumpTool
{
    public function engine(): Engine;

    /** The dump client, as the manifest and deployment-check name it: pg_dump, mysqldump, mariadb-dump. */
    public function name(): string;

    /**
     * Throws BackupToolUnavailable, saying what to install or configure, when this machine
     * has no client that can dump and restore the connected server.
     */
    public function ensureUsable(): void;

    /**
     * The client this machine would use, with its version, for deployment-check; throws
     * BackupToolUnavailable (or a RuntimeException) when there is none it could use.
     */
    public function describe(): string;

    /**
     * Whether a backup can run outside maintenance mode with its file list read from the same
     * snapshot as the dump.
     */
    public function supportsOnline(): bool;

    /**
     * Dump the database to $file. $read runs inside the snapshot the dump is taken from or,
     * where the engine cannot share one, in its own consistent snapshot just before the dump.
     *
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T
     */
    public function capture(string $file, Closure $read): mixed;

    public function serverVersion(): string;

    /**
     * The manifest's `database` section.
     *
     * @return array<string, string>
     */
    public function manifest(string $serverVersion): array;

    /** The number of entries in a dump, or a RuntimeException when it cannot be read. */
    public function verifyArchive(string $file): int;

    /**
     * Tables already in the target database, and where they were counted.
     *
     * @return array{0: int, 1: string}
     */
    public function targetTables(): array;

    /**
     * Refuse, before anything is written, a restore this target cannot take.
     *
     * @param  array<string, mixed>  $manifest
     */
    public function ensureRestorable(array $manifest): void;

    public function restore(string $file): void;

    /**
     * After a restore (here or with the official client outside), throw unless the database
     * holds what the backup recorded. A no-op where the restore is one transaction of a dump
     * that cannot be partial (PostgreSQL), or where the backup recorded no counts.
     *
     * @param  array<string, mixed>  $manifest
     */
    public function verifyRestored(array $manifest): void;

    /** True when a failed restore leaves the target as it was (one transaction). */
    public function restoresAtomically(): bool;
}
