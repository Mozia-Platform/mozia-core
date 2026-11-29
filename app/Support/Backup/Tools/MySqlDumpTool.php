<?php

namespace App\Support\Backup\Tools;

use App\Support\Database\Dialect\Engine;

/**
 * MySQL 8.4: Oracle's mysqldump and mysql, 8.4 or newer. MariaDB's tools are not a supported
 * client for MySQL 8.4 (Stage 2 ruling Q7), and the official image ships no MySQL client, so
 * the tools come from MOZIA_MYSQL_BIN_DIR or PATH on the machine that runs the backup.
 */
class MySqlDumpTool extends MySqlFamilyDumpTool
{
    public function engine(): Engine
    {
        return Engine::MySql;
    }

    protected function dumpBinary(): string
    {
        return 'mysqldump';
    }

    protected function clientBinary(): string
    {
        return 'mysql';
    }

    protected function binDir(): string
    {
        return (string) config('mozia.backup.mysql_bin_dir');
    }

    protected function binDirVariable(): string
    {
        return 'MOZIA_MYSQL_BIN_DIR';
    }

    /** "mysqldump  Ver 8.4.3 for Linux on x86_64 (MySQL Community Server - GPL)" */
    public function clientVersion(string $versionOutput): ?string
    {
        if (stripos($versionOutput, 'mariadb') !== false) {
            return null;
        }

        return preg_match('/\bVer (\d+\.\d+\.\d+)/', $versionOutput, $m) === 1 ? $m[1] : null;
    }

    /** "-- MySQL dump 10.13  Distrib 8.4.3, for Linux (x86_64)" */
    public function isDumpHeader(string $head): bool
    {
        return preg_match('/^-- MySQL dump .*$/m', $head, $m) === 1 && stripos($m[0], 'mariadb') === false;
    }

    /** "-- MySQL dump 10.13  Distrib 8.4.3, for Linux (x86_64)" */
    public function headerClientVersion(string $head): ?string
    {
        return $this->isDumpHeader($head) && preg_match('/^-- MySQL dump .*\bDistrib (\d+\.\d+\.\d+)/m', $head, $m) === 1 ? $m[1] : null;
    }

    /**
     * GTID metadata would make the restore try to set gtid_purged on the target, which fails
     * on a server that has executed any transaction.
     */
    protected function engineDumpOptions(): array
    {
        return ['--set-gtid-purged=OFF'];
    }

    /**
     * --binary-mode turns off every mysql client command except charset and delimiter for piped
     * input; --system-command=OFF rejects \! as well (added in MySQL 8.4.3). MySQL 8.4 manual,
     * "mysql Client Options"; 8.4.3 release notes.
     */
    public const RESTORE_SAFETY = ['--binary-mode', '--system-command=OFF'];

    public function restoreSafetyOptions(): array
    {
        return self::RESTORE_SAFETY;
    }

    protected function restoreSafetyMinimum(): string
    {
        return 'MySQL client 8.4.3';
    }

    /** Oracle's client prefers TLS and does not verify by default, which never fails. */
    protected function withoutCaOptions(): array
    {
        return [];
    }

    protected function installAdvice(): string
    {
        return "MySQL backups need Oracle's MySQL client tools (mysqldump and mysql), 8.4 or newer; MariaDB's tools are not a supported client for MySQL. Install them and set MOZIA_MYSQL_BIN_DIR to their directory, or put them on PATH. The official Docker image does not include them: run the backup on a host that has them, or make the dump with the official client in a sidecar and pass it with --database-dump (BACKUP_RESTORE.md).";
    }
}
