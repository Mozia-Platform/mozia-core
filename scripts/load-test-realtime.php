#!/usr/bin/env php
<?php

require_once __DIR__.'/../vendor/autoload.php';

use App\Support\LoadTesting\RealtimeLoadTestStats;

$options = getopt('', ['connections:', 'subscriptions:', 'writes-per-second:', 'duration:', 'base-url:', 'collection-id:', 'collection-name:']);
$numConnections = max(1, (int) ($options['connections'] ?? 1000));
$numSubscriptions = max(1, (int) ($options['subscriptions'] ?? 10000));
$writesPerSecond = max(1, (int) ($options['writes-per-second'] ?? 100));
$durationSeconds = max(1, (int) ($options['duration'] ?? 1));
$numWrites = $writesPerSecond * $durationSeconds;
$baseUrl = rtrim($options['base-url'] ?? $_ENV['MOZIA_BASE_URL'] ?? getenv('MOZIA_BASE_URL') ?: 'http://localhost', '/');
$collectionId = $options['collection-id'] ?? $_ENV['MOZIA_COLLECTION_ID'] ?? getenv('MOZIA_COLLECTION_ID') ?: null;
$collectionName = $options['collection-name'] ?? $_ENV['MOZIA_COLLECTION_NAME'] ?? getenv('MOZIA_COLLECTION_NAME') ?: null;

$appId = $_ENV['MOZIA_APP_ID'] ?? getenv('MOZIA_APP_ID') ?: null;
$apiKey = $_ENV['MOZIA_API_KEY'] ?? getenv('MOZIA_API_KEY') ?: null;

if (! $appId || ! $apiKey) {
    echo "Set MOZIA_APP_ID and MOZIA_API_KEY environment variables.\n";
    exit(1);
}

if (! $collectionId || ! $collectionName) {
    echo "Set MOZIA_COLLECTION_ID and MOZIA_COLLECTION_NAME environment variables.\n";
    exit(1);
}

$baseUrl = normalizeBaseUrl($baseUrl);

$apiUrl = "{$baseUrl}/api/apps/{$appId}";
$baseHeaders = [
    'X-Mozia-Api-Key' => $apiKey,
    'Content-Type' => 'application/json',
    'Accept' => 'application/json',
];

/**
 * @param  array<string, string>  $headers
 * @param  array<string, mixed>  $body
 * @return array{code: int, body: string|false, ms: float}
 */
function httpPost(string $url, array $headers, array $body = []): array
{
    $handle = curl_init($url);
    curl_setopt_array($handle, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => array_map(
            static fn ($key, $value): string => "{$key}: {$value}",
            array_keys($headers),
            $headers,
        ),
        CURLOPT_POSTFIELDS => json_encode($body),
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_NOSIGNAL => true,
        CURLOPT_TIMEOUT => 30,
    ]);

    $startedAt = microtime(true);
    $response = curl_exec($handle);
    $elapsed = (microtime(true) - $startedAt) * 1000;
    $code = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
    curl_close($handle);

    return ['code' => $code, 'body' => $response, 'ms' => $elapsed];
}

/**
 * @param  array<int, array{url: string, headers: array<string, string>, body: array<string, mixed>}>  $requests
 * @return array<int, array{code: int, body: string|false, ms: float}>
 */
function httpPostConcurrent(array $requests): array
{
    if ($requests === []) {
        return [];
    }

    $multiHandle = curl_multi_init();
    $handles = [];

    foreach ($requests as $index => $request) {
        $handle = curl_init($request['url']);
        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => array_map(
                static fn ($key, $value): string => "{$key}: {$value}",
                array_keys($request['headers']),
                $request['headers'],
            ),
            CURLOPT_POSTFIELDS => json_encode($request['body']),
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_TIMEOUT => 30,
        ]);

        $handles[$index] = [
            'handle' => $handle,
            'started_at' => microtime(true),
        ];

        curl_multi_add_handle($multiHandle, $handle);
    }

    do {
        $status = curl_multi_exec($multiHandle, $active);

        if ($active) {
            curl_multi_select($multiHandle, 1.0);
        }
    } while ($active && $status === CURLM_OK);

    $results = [];

    foreach ($handles as $index => $metadata) {
        $handle = $metadata['handle'];
        $results[$index] = [
            'code' => (int) curl_getinfo($handle, CURLINFO_HTTP_CODE),
            'body' => curl_multi_getcontent($handle),
            'ms' => (microtime(true) - $metadata['started_at']) * 1000,
        ];

        curl_multi_remove_handle($multiHandle, $handle);
        curl_close($handle);
    }

    curl_multi_close($multiHandle);
    ksort($results);

    return array_values($results);
}

/**
 * @param  array<int, array{code: int, body: string}>  $samples
 */
function errorSummary(array $samples): string
{
    if ($samples === []) {
        return 'none';
    }

    return implode(' | ', array_map(
        static fn (array $sample): string => "HTTP {$sample['code']}: {$sample['body']}",
        $samples,
    ));
}

echo "=== Mozia Phase 2 Load Test ===\n";
echo "Connections: {$numConnections}, Subscriptions: {$numSubscriptions}, Writes: {$numWrites}\n";
echo "Base URL: {$baseUrl}\n\n";

$memStart = memory_get_peak_usage(true) / 1024 / 1024;

echo "1. Creating {$numSubscriptions} subscriptions across {$numConnections} connections...\n";
$subTimes = [];
$subscribed = 0;
$subscriptionFailures = 0;
$subscriptionFailureSamples = [];
$connectionIds = [];

foreach (array_chunk(range(0, $numSubscriptions - 1), 25) as $batch) {
    $requests = [];

    foreach ($batch as $index) {
        $connectionId = 'load_conn_'.($index % $numConnections);
        $connectionIds[$connectionId] = true;

        $headers = $baseHeaders;
        $headers['X-Connection-Id'] = $connectionId;

        $requests[] = [
            'url' => "{$apiUrl}/realtime/subscribe",
            'headers' => $headers,
            'body' => [
                'collection' => $collectionName,
                'where' => ['batch' => ($index % 10)],
            ],
        ];
    }

    foreach (httpPostConcurrent($requests) as $response) {
        $subTimes[] = $response['ms'];
        if ($response['code'] === 201) {
            $subscribed++;
        } else {
            $subscriptionFailures++;
            if (count($subscriptionFailureSamples) < 5) {
                $subscriptionFailureSamples[] = [
                    'code' => $response['code'],
                    'body' => trim((string) $response['body']),
                ];
            }
        }
    }
}

$subAvg = RealtimeLoadTestStats::average($subTimes);
$subP95 = RealtimeLoadTestStats::percentile($subTimes, 95);
echo '   Subscribe avg: '.round($subAvg, 2).' ms, p95: '.round($subP95, 2)." ms\n";
echo "   Success: {$subscribed}/{$numSubscriptions}\n";
echo "   Failures: {$subscriptionFailures}\n";
if ($subscriptionFailures > 0) {
    echo '   Failure samples: '.errorSummary($subscriptionFailureSamples)."\n";
}
echo "\n";

echo "2. Creating {$numWrites} records ({$writesPerSecond}/sec target, triggers queued broadcast)...\n";
$writeTimes = [];
$writeSuccesses = 0;
$writeFailures = 0;
$writeFailureSamples = [];

for ($second = 0; $second < $durationSeconds; $second++) {
    $batchStartedAt = microtime(true);
    $requests = [];

    for ($offset = 0; $offset < $writesPerSecond; $offset++) {
        $writeIndex = ($second * $writesPerSecond) + $offset;
        if ($writeIndex >= $numWrites) {
            break;
        }

        $requests[] = [
            'url' => "{$apiUrl}/collections/{$collectionId}/records",
            'headers' => $baseHeaders,
            'body' => [
                'data' => [
                    'batch' => $writeIndex % 10,
                    'idx' => $writeIndex,
                    'ts' => time(),
                ],
            ],
        ];
    }

    foreach (httpPostConcurrent($requests) as $response) {
        $writeTimes[] = $response['ms'];
        if ($response['code'] === 201) {
            $writeSuccesses++;
        } else {
            $writeFailures++;
            if (count($writeFailureSamples) < 5) {
                $writeFailureSamples[] = [
                    'code' => $response['code'],
                    'body' => trim((string) $response['body']),
                ];
            }
        }
    }

    $elapsed = microtime(true) - $batchStartedAt;
    if ($elapsed < 1.0 && $second < $durationSeconds - 1) {
        usleep((int) round((1.0 - $elapsed) * 1_000_000));
    }
}

$writeAvg = RealtimeLoadTestStats::average($writeTimes);
$writeP95 = RealtimeLoadTestStats::percentile($writeTimes, 95);
echo '   Write avg: '.round($writeAvg, 2).' ms, p95: '.round($writeP95, 2)." ms\n";
echo "   Success: {$writeSuccesses}/{$numWrites}\n";
echo "   Failures: {$writeFailures}\n";
if ($writeFailures > 0) {
    echo '   Failure samples: '.errorSummary($writeFailureSamples)."\n";
}
echo "   Target: API response < 200ms\n\n";

echo "3. Disconnecting connections to measure cleanup...\n";
$disconnectTimes = [];
$disconnectFailures = 0;

foreach (array_chunk(array_keys($connectionIds), 25) as $connectionBatch) {
    $requests = [];

    foreach ($connectionBatch as $connectionId) {
        $headers = $baseHeaders;
        $headers['X-Connection-Id'] = $connectionId;

        $requests[] = [
            'url' => "{$apiUrl}/realtime/disconnect",
            'headers' => $headers,
            'body' => [],
        ];
    }

    foreach (httpPostConcurrent($requests) as $response) {
        $disconnectTimes[] = $response['ms'];
        if ($response['code'] !== 200) {
            $disconnectFailures++;
        }
    }
}

$disconnectAvg = RealtimeLoadTestStats::average($disconnectTimes);
$disconnectP95 = RealtimeLoadTestStats::percentile($disconnectTimes, 95);
echo '   Disconnect avg: '.round($disconnectAvg, 2).' ms, p95: '.round($disconnectP95, 2)." ms\n";
echo "   Disconnect failures: {$disconnectFailures}\n\n";

$memEnd = memory_get_peak_usage(true) / 1024 / 1024;
echo '4. Memory: '.round($memEnd - $memStart, 2)." MB peak delta\n";

$redisStats = redisStats();
if ($redisStats !== null) {
    echo "5. Redis metrics\n";
    echo '   Used memory: '.($redisStats['used_memory_human'] ?? 'n/a')."\n";
    echo '   Queue default backlog: '.($redisStats['queues']['default'] ?? 'n/a')."\n";
    echo '   Queue realtime backlog: '.($redisStats['queues']['realtime'] ?? 'n/a')."\n";
}

echo "\nDone.\n";

if ($subscriptionFailures > 0 || $writeFailures > 0 || $disconnectFailures > 0) {
    exit(1);
}

function redisStats(): ?array
{
    if (! class_exists(\Redis::class)) {
        return null;
    }

    $redisUrl = $_ENV['REDIS_URL'] ?? getenv('REDIS_URL') ?: null;
    if (! is_string($redisUrl) || $redisUrl === '') {
        return null;
    }

    $parts = parse_url($redisUrl);
    if ($parts === false || ! isset($parts['host'])) {
        return null;
    }

    $redis = new Redis;
    $host = $parts['host'];
    $port = (int) ($parts['port'] ?? 6379);
    $timeout = 2.0;

    try {
        $redis->connect($host, $port, $timeout);
        if (isset($parts['pass']) && $parts['pass'] !== '') {
            $redis->auth($parts['pass']);
        }
        if (isset($parts['path']) && $parts['path'] !== '' && $parts['path'] !== '/') {
            $redis->select((int) ltrim($parts['path'], '/'));
        }

        $info = $redis->info('memory');

        return [
            'used_memory_human' => $info['used_memory_human'] ?? null,
            'queues' => [
                'default' => $redis->lLen('queues:default'),
                'realtime' => $redis->lLen('queues:realtime'),
            ],
        ];
    } catch (Throwable) {
        return null;
    } finally {
        try {
            $redis->close();
        } catch (Throwable) {
        }
    }
}

function normalizeBaseUrl(string $baseUrl): string
{
    $parts = parse_url($baseUrl);

    if ($parts === false || ($parts['host'] ?? null) !== 'localhost') {
        return $baseUrl;
    }

    $scheme = $parts['scheme'] ?? 'http';
    $port = isset($parts['port']) ? ':'.$parts['port'] : '';
    $path = $parts['path'] ?? '';

    return "{$scheme}://127.0.0.1{$port}{$path}";
}
