<?php

namespace App\Support\Database\Dialect;

/**
 * Whom search hides fields from, as Record::getHiddenFieldsForPrincipal() decides it.
 *
 * Master keys, secret keys and super admins have no subject: nothing is hidden from them.
 */
final class HiddenFieldSubject
{
    public const PUBLIC_KEY = 'public_key';

    public const APP_USER = 'app_user';

    public const DASHBOARD_USER = 'dashboard_user';

    protected function __construct(
        public readonly string $kind,
        public readonly ?int $id = null,
        public readonly ?string $roleSlug = null,
    ) {}

    public static function publicKey(): self
    {
        return new self(self::PUBLIC_KEY);
    }

    public static function appUser(int $appUserId): self
    {
        return new self(self::APP_USER, $appUserId);
    }

    public static function dashboardUser(int $userId, ?string $roleSlug): self
    {
        return new self(self::DASHBOARD_USER, $userId, $roleSlug ?: null);
    }
}
