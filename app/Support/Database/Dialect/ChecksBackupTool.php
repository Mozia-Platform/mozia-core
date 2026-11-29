<?php

namespace App\Support\Database\Dialect;

use App\Support\Backup\Tools\BackupToolUnavailable;
use App\Support\Backup\Tools\DumpTools;
use Illuminate\Database\Connection;
use Throwable;

/**
 * The deployment-check line for the backup client (contract section 5, `backup_tool`;
 * Stage 2 DB-12): which dump tool mozia:backup would use against this server, or why it
 * would refuse. A warning, never a failure: backups do not decide whether requests are
 * served, but an operator should learn of a missing client before the first backup.
 */
trait ChecksBackupTool
{
    protected function backupToolCheck(Connection $connection, Engine $engine): RequirementCheck
    {
        try {
            $client = app(DumpTools::class)->for($engine, $connection)->describe();
        } catch (BackupToolUnavailable $e) {
            // Core's own refusal text: what is missing and what to install, nothing else.
            return new RequirementCheck('backup_tool', RequirementCheck::WARN, 'mozia:backup and mozia:restore would refuse here: '.$e->getMessage());
        } catch (Throwable $e) {
            // A driver or process message can name hosts and users: the class only.
            return new RequirementCheck('backup_tool', RequirementCheck::WARN, 'mozia:backup and mozia:restore would refuse here ('.get_class($e).'); run mozia:backup for the details.');
        }

        return new RequirementCheck('backup_tool', RequirementCheck::OK, "mozia:backup uses {$client}.");
    }
}
