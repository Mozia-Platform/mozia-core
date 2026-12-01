<?php

namespace App\Services\Push\Support;

use RuntimeException;

/**
 * Minimal, dependency-free JWT signer for the two provider-token flows Push needs:
 *
 *  - RS256 — Google service-account assertion for the FCM HTTP v1 OAuth2 exchange.
 *  - ES256 — Apple APNs provider token (the `.p8` signing key).
 *
 * ES256 is the reason this helper exists: `openssl_sign` returns a DER-encoded ECDSA
 * signature, but JWS/ES256 requires the raw `R || S` concatenation (two 32-byte integers).
 * {@see self::derToRaw()} performs that conversion, which the stdlib does not.
 *
 * No private key material is ever logged or returned; callers hold the key, this returns a token.
 */
final class Jwt
{
    /**
     * Sign an RS256 JWT (used for the Google OAuth2 service-account assertion).
     *
     * @param  array<string, mixed>  $claims
     */
    public static function rs256(array $claims, string $privateKeyPem): string
    {
        return self::sign(['alg' => 'RS256', 'typ' => 'JWT'], $claims, $privateKeyPem, OPENSSL_ALGO_SHA256, false);
    }

    /**
     * Sign an ES256 JWT (used for the APNs provider token).
     *
     * @param  array<string, mixed>  $claims
     * @param  string  $keyId  APNs key id, carried in the JWT header `kid`.
     */
    public static function es256(array $claims, string $privateKeyPem, string $keyId): string
    {
        return self::sign(['alg' => 'ES256', 'kid' => $keyId, 'typ' => 'JWT'], $claims, $privateKeyPem, OPENSSL_ALGO_SHA256, true);
    }

    /**
     * @param  array<string, mixed>  $header
     * @param  array<string, mixed>  $claims
     */
    private static function sign(array $header, array $claims, string $privateKeyPem, int $algo, bool $ecdsa): string
    {
        $signingInput = self::b64(self::json($header)).'.'.self::b64(self::json($claims));

        $key = openssl_pkey_get_private($privateKeyPem);
        if ($key === false) {
            throw new RuntimeException('Invalid private key for JWT signing.');
        }

        $signature = '';
        $ok = openssl_sign($signingInput, $signature, $key, $algo);
        if (! $ok) {
            throw new RuntimeException('JWT signing failed.');
        }

        if ($ecdsa) {
            $signature = self::derToRaw($signature, 32);
        }

        return $signingInput.'.'.self::b64($signature);
    }

    /**
     * Convert an OpenSSL DER ECDSA signature to the raw fixed-width `R || S` form JWS requires.
     */
    private static function derToRaw(string $der, int $partLength): string
    {
        $offset = 0;
        if (($der[$offset++] ?? '') !== "\x30") {
            throw new RuntimeException('Malformed ECDSA signature (no SEQUENCE).');
        }
        // Skip the total length (short or long form).
        $seqLen = ord($der[$offset++]);
        if ($seqLen & 0x80) {
            $offset += ($seqLen & 0x7F);
        }
        $read = static function (string $der, int &$offset): string {
            if (($der[$offset++] ?? '') !== "\x02") {
                throw new RuntimeException('Malformed ECDSA signature (no INTEGER).');
            }
            $len = ord($der[$offset++]);
            $val = substr($der, $offset, $len);
            $offset += $len;

            return ltrim($val, "\x00"); // drop a leading zero sign byte
        };
        $r = $read($der, $offset);
        $s = $read($der, $offset);

        return str_pad($r, $partLength, "\x00", STR_PAD_LEFT).str_pad($s, $partLength, "\x00", STR_PAD_LEFT);
    }

    private static function b64(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    /**
     * @param  array<string, mixed>  $value
     */
    private static function json(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }
}
