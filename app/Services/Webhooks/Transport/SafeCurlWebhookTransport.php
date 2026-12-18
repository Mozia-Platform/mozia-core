<?php

namespace App\Services\Webhooks\Transport;

/**
 * SSRF-safe webhook transport. The security property it guarantees: an outbound request can only
 * ever establish a TCP/TLS connection to an IP address that passed {@see IpAddressPolicy}, while
 * still presenting the real hostname for the Host header, TLS SNI and certificate verification.
 *
 * How the validate-then-connect gap (TOCTOU / DNS rebinding) is closed:
 *  1. Parse the URL and enforce the scheme/port allowlist, a present host, and NO embedded
 *     user:pass@ credentials.
 *  2. Resolve the host to the COMPLETE set of A + AAAA addresses via the injected {@see DnsResolver}.
 *     An empty set is a rejection.
 *  3. Validate EVERY resolved address. If ANY is blocked the whole destination is rejected — this
 *     is what defeats a host that returns a mix of public and private records, and a rebinding host
 *     that would resolve differently on a second lookup.
 *  4. Hand cURL the validated addresses via CURLOPT_RESOLVE, which PRE-SEEDS curl's name cache for
 *     "{host}:{port}". curl therefore performs NO resolution of its own: it connects only to an
 *     address we already validated. There is no second, unvalidated DNS lookup to race.
 *  5. Redirects are disabled (a 3xx is returned verbatim, never followed to an unvalidated Location),
 *     the ambient HTTP(S)_PROXY is ignored, TLS verification is mandatory, and the response body is
 *     capped by a write callback.
 */
final class SafeCurlWebhookTransport implements WebhookTransport
{
    public function __construct(
        private readonly DnsResolver $resolver,
        private readonly IpAddressPolicy $policy,
        /** @var array<int,string> */
        private readonly array $allowedSchemes = ['https'],
        /** @var array<int,int> */
        private readonly array $allowedPorts = [443],
        /**
         * Optional PEM CA bundle path fed to CURLOPT_CAINFO. null (the production default) means
         * curl uses the system trust store exactly as before. This NEVER disables verification: it
         * only narrows the set of trusted roots, and exists so a test harness can trust a disposable
         * local CA without weakening production. VERIFYPEER/VERIFYHOST stay on regardless.
         */
        private readonly ?string $caBundle = null,
    ) {}

    public static function fromConfig(DnsResolver $resolver, IpAddressPolicy $policy): self
    {
        $caBundle = config('mozia.webhooks.ca_bundle');
        $caBundle = is_string($caBundle) && $caBundle !== '' ? $caBundle : null;

        return new self(
            $resolver,
            $policy,
            array_values((array) config('mozia.webhooks.allowed_schemes', ['https'])),
            array_map('intval', (array) config('mozia.webhooks.allowed_ports', [443])),
            $caBundle,
        );
    }

    /**
     * SSRF-validated, signed, bounded outbound POST. The response body is hex-REDACTED (webhook
     * delivery history never needs the body verbatim).
     */
    public function send(
        string $url,
        string $rawBody,
        array $headers,
        int $connectTimeout,
        int $timeout,
        int $maxResponseBytes,
    ): WebhookTransportResponse {
        $response = $this->execute($url, $rawBody, $headers, $connectTimeout, $timeout, $maxResponseBytes);

        // Preserve the exact prior behaviour: the returned bodySnippet is hex-redacted.
        if ($response->statusCode === null) {
            return $response;
        }

        return WebhookTransportResponse::http(
            $response->statusCode,
            $this->redactHex($response->bodySnippet),
            $response->retryAfterSeconds,
        );
    }

    /**
     * Same SSRF-validated, bounded request as send(), but returns the response body control-stripped
     * and size-bounded WITHOUT hex-redaction, so a synchronous `before` lifecycle hook can parse its
     * JSON decision/transform intact. The caller redacts before storing any history summary. Shares
     * one SSRF/transport path — it adds no second destination-validation surface.
     */
    public function exchange(
        string $url,
        string $rawBody,
        array $headers,
        int $connectTimeout,
        int $timeout,
        int $maxResponseBytes,
    ): WebhookTransportResponse {
        return $this->execute($url, $rawBody, $headers, $connectTimeout, $timeout, $maxResponseBytes);
    }

    private function execute(
        string $url,
        string $rawBody,
        array $headers,
        int $connectTimeout,
        int $timeout,
        int $maxResponseBytes,
    ): WebhookTransportResponse {
        try {
            [$host, $port, $validatedIps] = $this->validateDestination($url);
        } catch (WebhookDestinationException $e) {
            return WebhookTransportResponse::failure($e->reasonCode);
        }

        if (! function_exists('curl_init')) {
            return WebhookTransportResponse::failure('transport_unavailable');
        }

        $maxResponseBytes = max(0, $maxResponseBytes);
        $body = '';
        $retryAfter = null;

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $rawBody,
            CURLOPT_HTTPHEADER => $this->formatHeaders($headers),
            // Pin resolution to the validated address set so curl never resolves the host itself.
            CURLOPT_RESOLVE => [$host.':'.$port.':'.implode(',', $validatedIps)],
            CURLOPT_FOLLOWLOCATION => false,      // a 3xx is returned as-is, never followed
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROXY => '',                   // ignore ambient HTTP(S)_PROXY
            CURLOPT_CONNECTTIMEOUT => max(1, $connectTimeout),
            CURLOPT_TIMEOUT => max(1, $timeout),
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_HEADER => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_REDIR_PROTOCOLS => 0,         // no protocols permitted on a redirect
            CURLOPT_WRITEFUNCTION => function ($ch, string $chunk) use (&$body, $maxResponseBytes): int {
                $len = strlen($chunk);
                if (strlen($body) < $maxResponseBytes) {
                    $body .= substr($chunk, 0, $maxResponseBytes - strlen($body));
                }

                // Keep reading (so curl finishes cleanly) but never retain beyond the cap.
                return $len;
            },
            CURLOPT_HEADERFUNCTION => function ($ch, string $header) use (&$retryAfter): int {
                $parsed = $this->parseRetryAfter($header);
                if ($parsed !== null) {
                    $retryAfter = $parsed;
                }

                return strlen($header);
            },
        ]);

        // Narrow the trusted-root set to a test-scoped CA bundle when one is configured. This never
        // relaxes verification (VERIFYPEER/VERIFYHOST above remain on); with no bundle set, curl's
        // system trust store is used exactly as in production.
        if ($this->caBundle !== null) {
            curl_setopt($ch, CURLOPT_CAINFO, $this->caBundle);
        }

        $ok = curl_exec($ch);
        $errno = curl_errno($ch);
        $statusCode = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($ok === false || $errno !== 0 || $statusCode === 0) {
            return WebhookTransportResponse::failure($this->curlErrorReason($errno));
        }

        return WebhookTransportResponse::http(
            $statusCode,
            $this->clean($body, $maxResponseBytes),
            $retryAfter,
        );
    }

    public function assertDestinationAllowed(string $url): void
    {
        $this->validateDestination($url);
    }

    /**
     * Parse + resolve + deny, with no connection. Returns [host, port, validatedIps].
     *
     * @return array{0:string,1:int,2:array<int,string>}
     *
     * @throws WebhookDestinationException
     */
    private function validateDestination(string $url): array
    {
        $parts = parse_url($url);
        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            throw new WebhookDestinationException('malformed_url');
        }

        $scheme = strtolower($parts['scheme']);
        if (! in_array($scheme, array_map('strtolower', $this->allowedSchemes), true)) {
            throw new WebhookDestinationException('scheme_not_allowed');
        }

        // Reject embedded credentials (http://user:pass@host) outright — a classic SSRF/leak vector.
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new WebhookDestinationException('embedded_credentials');
        }

        $host = $parts['host'];
        if ($host === '') {
            throw new WebhookDestinationException('missing_host');
        }

        $port = $parts['port'] ?? $this->defaultPort($scheme);
        if ($port === null || ! in_array((int) $port, $this->allowedPorts, true)) {
            throw new WebhookDestinationException('port_not_allowed');
        }
        $port = (int) $port;

        $addresses = $this->resolver->resolve($host);
        if ($addresses === []) {
            throw new WebhookDestinationException('dns_resolution_failed');
        }

        // Fail closed: a single blocked address rejects the whole destination. This defeats mixed
        // public/private record sets and rebinding hosts.
        $validated = [];
        foreach ($addresses as $ip) {
            if ($this->policy->isBlocked($ip)) {
                throw new WebhookDestinationException('blocked_private_ip');
            }
            $validated[] = $this->formatResolveAddress($ip);
        }

        return [$host, $port, array_values(array_unique($validated))];
    }

    private function defaultPort(string $scheme): ?int
    {
        return match ($scheme) {
            'https' => 443,
            'http' => 80,
            default => null,
        };
    }

    /** IPv6 addresses must be bracketed in a CURLOPT_RESOLVE address entry. */
    private function formatResolveAddress(string $ip): string
    {
        return str_contains($ip, ':') ? '['.trim($ip, '[]').']' : $ip;
    }

    /**
     * @param  array<string,string>  $headers
     * @return array<int,string>
     */
    private function formatHeaders(array $headers): array
    {
        $out = [];
        foreach ($headers as $name => $value) {
            $out[] = $name.': '.$value;
        }

        return $out;
    }

    private function parseRetryAfter(string $headerLine): ?int
    {
        if (! str_contains($headerLine, ':')) {
            return null;
        }
        [$name, $value] = explode(':', $headerLine, 2);
        if (strtolower(trim($name)) !== 'retry-after') {
            return null;
        }
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (ctype_digit($value)) {
            return (int) $value;
        }
        $ts = strtotime($value);
        if ($ts === false) {
            return null;
        }
        $delta = $ts - time();

        return $delta > 0 ? $delta : 0;
    }

    private function curlErrorReason(int $errno): string
    {
        return match ($errno) {
            CURLE_OPERATION_TIMEDOUT => 'timeout',
            CURLE_COULDNT_CONNECT => 'connect_failed',
            CURLE_COULDNT_RESOLVE_HOST => 'dns_resolution_failed',
            CURLE_SSL_CONNECT_ERROR, CURLE_SSL_CERTPROBLEM, CURLE_SSL_CACERT, CURLE_PEER_FAILED_VERIFICATION => 'tls_error',
            default => 'connection_error',
        };
    }

    /**
     * Bound + redact a response snippet. Caps to the byte budget, strips non-printable bytes, and
     * scrubs anything shaped like our signing material (a `v1=<hex>` signature or a 64-char hex
     * secret) so a reflecting endpoint can never land one in stored history.
     */
    /** Bound to maxBytes and strip control characters (except tab). No hex redaction. */
    private function clean(string $body, int $maxBytes): string
    {
        $snippet = substr($body, 0, $maxBytes);

        return preg_replace('/[^\P{C}\t]+/u', '', $snippet) ?? $snippet;
    }

    /** Redact signature/secret-shaped hex from an already-cleaned snippet (for stored summaries). */
    private function redactHex(string $snippet): string
    {
        $snippet = preg_replace('/v1=[a-f0-9]{16,}/i', 'v1=[redacted]', $snippet) ?? $snippet;

        return preg_replace('/\b[a-f0-9]{64}\b/i', '[redacted]', $snippet) ?? $snippet;
    }
}
