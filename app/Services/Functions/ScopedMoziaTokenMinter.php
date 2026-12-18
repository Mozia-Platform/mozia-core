<?php

namespace App\Services\Functions;

use App\Models\FunctionInvocation;
use App\Models\MoziaFunction;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Support\Str;

/**
 * Mints and verifies a short-lived, explicitly-scoped Mozia access token (Core 1.6.0 contract §7).
 * The token is bound to one app + function + invocation, carries a bounded capability set, and expires
 * after `functions.mozia_token_ttl` seconds. It is an HMAC-signed, self-contained bearer token — NOT
 * the master key and NOT database credentials. The signing key is derived from APP_KEY, so it never
 * needs a store or a revocation list; expiry alone bounds it.
 *
 * Format:  mzfn_<base64url(payloadJson)>.<base64url(hmacSha256)>
 */
final class ScopedMoziaTokenMinter
{
    public const PREFIX = 'mzfn_';

    public function __construct(private readonly Config $config) {}

    public function mint(MoziaFunction $function, FunctionInvocation $invocation): string
    {
        $ttl = (int) $this->config->get('mozia.functions.mozia_token_ttl', 120);
        $now = time();

        $payload = [
            'v' => 1,
            'app_id' => (int) $function->app_id,
            'fn_id' => (int) $function->id,
            'inv_id' => (int) $invocation->id,
            'cid' => (string) $invocation->correlation_id,
            // Capabilities the function may exercise against Core. Deliberately narrow: record read/write
            // within the owning app only. Never management or cross-app.
            'caps' => ['records.read', 'records.write'],
            'depth' => (int) $invocation->depth,
            'jti' => (string) Str::uuid(),
            'iat' => $now,
            'exp' => $now + max(5, $ttl),
        ];

        $body = $this->b64(json_encode($payload, JSON_UNESCAPED_SLASHES));
        $sig = $this->b64($this->sign($body));

        return self::PREFIX.$body.'.'.$sig;
    }

    /**
     * Verify a token and return its payload, or null if invalid/expired/forged.
     *
     * @return array<string, mixed>|null
     */
    public function verify(string $token): ?array
    {
        if (! str_starts_with($token, self::PREFIX)) {
            return null;
        }
        $raw = substr($token, strlen(self::PREFIX));
        $dot = strrpos($raw, '.');
        if ($dot === false) {
            return null;
        }
        $body = substr($raw, 0, $dot);
        $sig = substr($raw, $dot + 1);

        $expected = $this->b64($this->sign($body));
        if (! hash_equals($expected, $sig)) {
            return null;
        }

        $payload = json_decode($this->unb64($body), true);
        if (! is_array($payload) || ($payload['exp'] ?? 0) < time()) {
            return null;
        }

        return $payload;
    }

    private function sign(string $body): string
    {
        return hash_hmac('sha256', 'mozia-functions-scoped-token:v1:'.$body, $this->key(), true);
    }

    private function key(): string
    {
        $appKey = (string) $this->config->get('app.key', '');
        if (str_starts_with($appKey, 'base64:')) {
            $appKey = base64_decode(substr($appKey, 7)) ?: $appKey;
        }

        return hash('sha256', 'functions-scoped-token|'.$appKey, true);
    }

    private function b64(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    private function unb64(string $s): string
    {
        return base64_decode(strtr($s, '-_', '+/')) ?: '';
    }
}
