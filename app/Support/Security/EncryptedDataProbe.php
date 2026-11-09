<?php

namespace App\Support\Security;

use App\Casts\EncryptedPluginConfig;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * REL-08: can this APP_KEY read the data stored with it?
 *
 * Mozia encrypts with the application key in two places that outlive a request: plugin
 * secret configuration (EncryptedPluginConfig) and Fortify two-factor secrets and recovery
 * codes. Restoring a database under a different key leaves both unreadable, and nothing
 * fails until a user hits them. This decrypts a sample of each and reports counts -- never
 * a value -- so a restore, and `mozia:deployment-check`, can say so up front.
 */
class EncryptedDataProbe
{
    /**
     * @return array{checked: int, failed: int}
     */
    public function probe(int $sample = 50): array
    {
        $checked = 0;
        $failed = 0;

        $plugins = DB::table('app_plugins')->whereNotNull('config')->orderBy('id')->limit($sample)->pluck('config');

        foreach ($plugins as $config) {
            $decoded = EncryptedPluginConfig::decodeDatabaseValue($config);

            if (! isset($decoded[EncryptedPluginConfig::ENVELOPE_KEY])) {
                continue;
            }

            $checked++;
            $failed += $this->fails(fn () => Crypt::decryptString((string) $decoded[EncryptedPluginConfig::ENVELOPE_KEY]));
        }

        $secrets = DB::table('users')->whereNotNull('two_factor_secret')->orderBy('id')->limit($sample)->pluck('two_factor_secret');

        foreach ($secrets as $secret) {
            $checked++;
            $failed += $this->fails(fn () => decrypt((string) $secret));
        }

        return ['checked' => $checked, 'failed' => $failed];
    }

    private function fails(callable $decrypt): int
    {
        try {
            $decrypt();

            return 0;
        } catch (DecryptException) {
            return 1;
        }
    }
}
