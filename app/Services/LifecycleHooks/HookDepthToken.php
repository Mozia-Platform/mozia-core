<?php

namespace App\Services\LifecycleHooks;

/**
 * Server-signed recursion-depth token (Core 1.5.0). The lifecycle recursion bound must not trust a
 * plaintext, client-settable integer: a client could inflate it (self-DoS) and nothing stops a
 * caller forging an arbitrary value. Instead Core issues a signed token on every OUTBOUND hook
 * request encoding the depth and a short expiry, HMAC'd with a key derived from APP_KEY. A hook that
 * drives a further write echoes the Mozia-Hook-Depth token it received; Core VERIFIES the signature
 * and only then trusts the depth, so the value cannot be forged or lowered.
 *
 * Documented limit (see docs/lifecycle-hooks/security): a hook endpoint that makes a genuinely
 * INDEPENDENT request without echoing the token is indistinguishable from a fresh external client, so
 * it resets to depth 0. Recursion through independent external requests therefore cannot be detected
 * from the request alone; the signed token makes the bound tamper-evident for cooperative propagation
 * and defeats client forgery/inflation, and the chain-length and per-write hook caps bound the rest.
 */
final class HookDepthToken
{
    /** Seconds a depth token stays valid — long enough for a hook round-trip, short enough to bound replay. */
    private const TTL = 600;

    public static function issue(int $depth, ?int $now = null): string
    {
        $depth = max(0, $depth);
        $exp = ($now ?? time()) + self::TTL;
        $payload = $depth.'.'.$exp;

        return $payload.'.'.hash_hmac('sha256', $payload, self::key());
    }

    /** Returns the trusted depth, or null when the token is absent/malformed/forged/expired. */
    public static function verify(?string $token, ?int $now = null): ?int
    {
        if ($token === null || $token === '') {
            return null;
        }
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return null;
        }
        [$depthStr, $expStr, $mac] = $parts;
        if (! ctype_digit($depthStr) || ! ctype_digit($expStr)) {
            return null;
        }
        $expected = hash_hmac('sha256', $depthStr.'.'.$expStr, self::key());
        if (! hash_equals($expected, (string) $mac)) {
            return null; // forged or tampered
        }
        if ((int) $expStr < ($now ?? time())) {
            return null; // expired
        }

        return (int) $depthStr;
    }

    private static function key(): string
    {
        $appKey = (string) config('app.key');
        // Normalise Laravel's "base64:" app key, then domain-separate so this HMAC key is never the
        // same bytes used for app-level encryption.
        if (str_starts_with($appKey, 'base64:')) {
            $appKey = (string) base64_decode(substr($appKey, 7), true);
        }

        return hash_hmac('sha256', 'mozia.lifecycle_hooks.depth.v1', $appKey !== '' ? $appKey : 'mozia-insecure-fallback-key');
    }
}
