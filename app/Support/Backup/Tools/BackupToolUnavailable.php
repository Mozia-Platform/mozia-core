<?php

namespace App\Support\Backup\Tools;

use RuntimeException;

/**
 * No client tool here can dump or restore the connected server. The message says what to
 * install or configure; nothing has been written when it is thrown.
 */
class BackupToolUnavailable extends RuntimeException {}
