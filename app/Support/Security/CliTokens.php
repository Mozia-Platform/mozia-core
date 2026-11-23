<?php

namespace App\Support\Security;

use App\Models\User;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Laravel\Sanctum\NewAccessToken;

/**
 * The lifecycle of the Sanctum tokens that mozia-cli logs in with.
 *
 * A CLI token carries its Dashboard user's full API power, so unlike other Sanctum
 * tokens it always has an expiry (`expires_at`), a user holds at most one, and it dies
 * when the user's password changes. The global `sanctum.expiration` stays null: other
 * token types keep the lifetime they were created with.
 */
final class CliTokens
{
    public const NAME = 'mozia-cli';

    /**
     * Days a new CLI token lives, from `mozia.cli_token_ttl_days`.
     *
     * @throws InvalidArgumentException when the setting is not a whole number of days >= 1
     */
    public static function ttlDays(): int
    {
        $value = config('mozia.cli_token_ttl_days');

        if (filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            throw new InvalidArgumentException('mozia.cli_token_ttl_days (MOZIA_CLI_TOKEN_TTL_DAYS) must be a whole number of days, at least 1.');
        }

        return (int) $value;
    }

    /**
     * Replace the user's CLI tokens with a new one that expires after the configured TTL.
     *
     * Call inside the caller's transaction so a failure leaves the earlier token in place.
     */
    public static function issue(User $user, int $ttlDays): NewAccessToken
    {
        self::revokeAll($user);

        return $user->createToken(self::NAME, ['*'], Carbon::now()->addDays($ttlDays));
    }

    /**
     * Delete every CLI token of the user (password change or reset). Other tokens stay.
     */
    public static function revokeAll(User $user): int
    {
        return $user->tokens()->where('name', self::NAME)->delete();
    }
}
