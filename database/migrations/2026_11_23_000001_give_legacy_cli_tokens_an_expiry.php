<?php

use App\Support\Security\CliTokens;
use Illuminate\Database\Migrations\Migration;

/**
 * CLOSURE-03 -- the transition for mozia-cli tokens issued before they expired.
 *
 * Until this release `POST /api/cli/token` minted tokens without `expires_at`, valid until
 * the same user logged in with the CLI again. New tokens now expire after
 * MOZIA_CLI_TOKEN_TTL_DAYS (default 30), and Sanctum refuses any CLI token without an
 * expiry. This gives each older CLI token the expiry a new login would get, counted from
 * the upgrade: nobody is logged out on upgrade day, and no token lives forever. Other
 * Sanctum tokens are not touched.
 *
 * To end older CLI sessions sooner (for example, any minted before 2FA was enforced on CLI
 * login): `php artisan mozia:cli-tokens:expire --days=0`.
 *
 * An invalid MOZIA_CLI_TOKEN_TTL_DAYS stops the migration with the setting's name, as it
 * stops CLI login, rather than guessing a lifetime.
 *
 * Not reversible in a meaningful way: down() leaves the expiries in place.
 */
return new class extends Migration
{
    public function up(): void
    {
        CliTokens::capExpiry(CliTokens::ttlDays());
    }

    public function down(): void
    {
        //
    }
};
