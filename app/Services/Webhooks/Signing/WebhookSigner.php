<?php

namespace App\Services\Webhooks\Signing;

/**
 * HMAC-SHA256 webhook signing. The signed material binds the exact raw request body to the
 * delivery timestamp: message = "{timestamp}.{rawBody}". The signature is sent as
 * `Mozia-Webhook-Signature: v1=<hex>`; the timestamp as `Mozia-Webhook-Timestamp`. Receivers
 * recompute over "{Mozia-Webhook-Timestamp}.{raw request body}", compare with hash_equals, and
 * reject a timestamp outside the replay window.
 *
 * The secret is a 64-character hex string (32 random bytes); HMAC is computed over the raw
 * decoded bytes. This is a stable, documented contract — do not change the construction without
 * bumping the "v1" scheme tag.
 */
final class WebhookSigner
{
    public const SCHEME = 'v1';
    public const HEADER_SIGNATURE = 'Mozia-Webhook-Signature';
    public const HEADER_TIMESTAMP = 'Mozia-Webhook-Timestamp';
    public const HEADER_ID = 'Mozia-Webhook-Id';
    public const HEADER_EVENT_ID = 'Mozia-Webhook-Event-Id';

    /** @return string a fresh 64-char hex signing secret (32 random bytes). */
    public function generateSecret(): string
    {
        return bin2hex(random_bytes(32));
    }

    /** The value for the Mozia-Webhook-Signature header: "v1=<hex hmac>". */
    public function sign(string $secretHex, int $timestamp, string $rawBody): string
    {
        return self::SCHEME . '=' . $this->digest($secretHex, $timestamp, $rawBody);
    }

    /** Constant-time verification (as a documented receiver would do). */
    public function verify(string $secretHex, int $timestamp, string $rawBody, string $signatureHeader): bool
    {
        $expected = $this->sign($secretHex, $timestamp, $rawBody);

        return hash_equals($expected, $signatureHeader);
    }

    private function digest(string $secretHex, int $timestamp, string $rawBody): string
    {
        $key = ctype_xdigit($secretHex) && strlen($secretHex) % 2 === 0
            ? (hex2bin($secretHex) ?: $secretHex)
            : $secretHex;

        return hash_hmac('sha256', $timestamp . '.' . $rawBody, $key);
    }
}
