<?php

namespace App\Support\Backup\Tools;

use App\Support\Database\Dialect\Engine;

/**
 * MariaDB 10.11 and 11.4: mariadb-dump and mariadb, of the server's series or newer. The
 * official image ships them (11.4 or newer); MOZIA_MARIADB_BIN_DIR points elsewhere.
 */
class MariaDbDumpTool extends MySqlFamilyDumpTool
{
    public function engine(): Engine
    {
        return Engine::MariaDb;
    }

    protected function dumpBinary(): string
    {
        return 'mariadb-dump';
    }

    protected function clientBinary(): string
    {
        return 'mariadb';
    }

    protected function binDir(): string
    {
        return (string) config('mozia.backup.mariadb_bin_dir');
    }

    protected function binDirVariable(): string
    {
        return 'MOZIA_MARIADB_BIN_DIR';
    }

    /**
     * "mariadb-dump from 11.4.4-MariaDB, client 10.19 for Linux (x86_64)", or on 10.11
     * "mariadb-dump  Ver 10.19 Distrib 10.11.9-MariaDB, for debian-linux-gnu (x86_64)".
     */
    public function clientVersion(string $versionOutput): ?string
    {
        return preg_match('/(\d+\.\d+\.\d+)-MariaDB/', $versionOutput, $m) === 1 ? $m[1] : null;
    }

    /**
     * "-- MariaDB dump 10.19-11.4.4-MariaDB, for Linux (x86_64)", after the sandbox-mode line
     * 11.4 clients write first; older clients wrote "-- MySQL dump 10.19  Distrib
     * 10.11.6-MariaDB, ...".
     */
    public function isDumpHeader(string $head): bool
    {
        return preg_match('/^-- MariaDB dump /m', $head) === 1
            || preg_match('/^-- MySQL dump .*MariaDB/m', $head) === 1;
    }

    public function headerClientVersion(string $head): ?string
    {
        return $this->isDumpHeader($head) ? $this->clientVersion($head) : null;
    }

    protected function engineDumpOptions(): array
    {
        return [];
    }

    /**
     * --binary-mode turns off every client command except \C and DELIMITER for piped input;
     * --sandbox disallows the commands that reach the file system, \! included (MariaDB
     * 10.11.8 / 11.4.2 and later; MariaDB has no --system-command). MariaDB manual,
     * "mariadb Command-Line Client".
     */
    public const RESTORE_SAFETY = ['--binary-mode', '--sandbox'];

    public function restoreSafetyOptions(): array
    {
        return self::RESTORE_SAFETY;
    }

    protected function restoreSafetyMinimum(): string
    {
        return 'MariaDB client 10.11.8 or 11.4.2';
    }

    /**
     * MariaDB 11.4 clients require TLS and verify the certificate by default, which fails
     * against a 10.11 server without TLS or a self-signed MySQL-style certificate.
     */
    protected function withoutCaOptions(): array
    {
        return ['skip-ssl'];
    }

    protected function installAdvice(): string
    {
        return 'MariaDB backups need the MariaDB client tools (mariadb-dump and mariadb) of the server\'s series or newer. Install them and set MOZIA_MARIADB_BIN_DIR to their directory, or put them on PATH.';
    }
}
