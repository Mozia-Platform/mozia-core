<?php

namespace Tests\Feature\LifecycleHooks\Support;

use App\Services\Webhooks\Transport\WebhookTransport;
use App\Services\Webhooks\Transport\WebhookTransportResponse;

/**
 * A fully programmable WebhookTransport test double for lifecycle hook tests. Queue responses (by
 * url or in order); every call is recorded with its url, body and headers so a test can assert on
 * the exact signed request. No network is touched.
 */
final class ProgrammableTransport implements WebhookTransport
{
    /** @var list<array{url:string,body:string,headers:array<string,string>,method:string}> */
    public array $calls = [];

    /** @var array<string,WebhookTransportResponse> keyed by url */
    private array $byUrl = [];

    /** @var list<WebhookTransportResponse> */
    private array $queue = [];

    private ?WebhookTransportResponse $default = null;

    public function respondJson(int $status, array $json, ?string $url = null): self
    {
        $resp = WebhookTransportResponse::http($status, json_encode($json, JSON_UNESCAPED_SLASHES));
        $url !== null ? $this->byUrl[$url] = $resp : $this->queue[] = $resp;

        return $this;
    }

    public function respondRaw(WebhookTransportResponse $resp, ?string $url = null): self
    {
        $url !== null ? $this->byUrl[$url] = $resp : $this->queue[] = $resp;

        return $this;
    }

    public function failWith(string $reason, ?string $url = null): self
    {
        return $this->respondRaw(WebhookTransportResponse::failure($reason), $url);
    }

    public function defaultResponse(WebhookTransportResponse $resp): self
    {
        $this->default = $resp;

        return $this;
    }

    private function next(string $url): WebhookTransportResponse
    {
        if (isset($this->byUrl[$url])) {
            return $this->byUrl[$url];
        }
        if ($this->queue !== []) {
            return array_shift($this->queue);
        }

        return $this->default ?? WebhookTransportResponse::http(200, '{"decision":"allow"}');
    }

    public function send(string $url, string $rawBody, array $headers, int $connectTimeout, int $timeout, int $maxResponseBytes): WebhookTransportResponse
    {
        $this->calls[] = ['url' => $url, 'body' => $rawBody, 'headers' => $headers, 'method' => 'send'];

        return $this->next($url);
    }

    public function exchange(string $url, string $rawBody, array $headers, int $connectTimeout, int $timeout, int $maxResponseBytes): WebhookTransportResponse
    {
        $this->calls[] = ['url' => $url, 'body' => $rawBody, 'headers' => $headers, 'method' => 'exchange'];

        return $this->next($url);
    }

    public function assertDestinationAllowed(string $url): void {}
}
