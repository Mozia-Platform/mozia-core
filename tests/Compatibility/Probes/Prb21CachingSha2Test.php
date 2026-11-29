<?php

use Tests\Compatibility\ProbeReport;
use Tests\Compatibility\ProbeTargets;
use Tests\TestCase;

/**
 * PRB-21 -- PDO from cimg/php authenticates to mysql:8.4 with caching_sha2_password over plain TCP (DB-16a).
 *
 * MySQL 8.4's default plugin needs either TLS or an RSA key exchange for the first
 * ("full") authentication of an account; later connections use the server's cache
 * ("fast" path). The CI jobs connect over plain TCP with no TLS options, as an operator's
 * default Laravel config does. The probe empties the cache (FLUSH PRIVILEGES, as root),
 * then connects as the CI account twice -- full path, then fast path -- and records
 * whether the session ended up on TLS.
 */
uses(TestCase::class)->group('probes');

afterEach(fn () => ProbeTargets::cleanup());
afterAll(fn () => ProbeReport::write());

it('PRB-21 the CI account authenticates on the full and the cached path', function (string $engine): void {
    $db = ProbeTargets::connect($engine);
    $root = ProbeTargets::rootPassword();

    if ($root === null) {
        $this->markTestSkipped('PROBE_ROOT_PASSWORD is not set; the cache cannot be emptied.');
    }

    $config = $db->getConfig();
    $dsn = "mysql:host={$config['host']};port={$config['port']};dbname={$config['database']}";

    // root's own first connection is a full authentication too, so it is captured, not assumed.
    $admin = ProbeReport::attempt(function () use ($dsn, $root, $config) {
        $pdo = new PDO($dsn, 'root', $root, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $plugin = $pdo->query('SELECT plugin FROM mysql.user WHERE user = '.$pdo->quote($config['username']))->fetchColumn();
        $pdo->exec('FLUSH PRIVILEGES');

        return $plugin;
    });

    if (! isset($admin['ok'])) {
        ProbeReport::observe('PRB-21', $engine, 'root_connection', $admin);
        $this->fail('root could not connect over plain TCP: '.json_encode($admin));
    }

    $plugin = $admin['ok'];

    $connect = function () use ($dsn, $config): array {
        try {
            $pdo = new PDO($dsn, $config['username'], $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $cipher = $pdo->query("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->fetch(PDO::FETCH_NUM)[1] ?? null;

            return ['ok' => true, 'ssl_cipher' => $cipher];
        } catch (PDOException $e) {
            return ProbeReport::error($e);
        }
    };

    $observed = [
        'plugin' => $plugin,
        'full_authentication' => $connect(),
        'cached_authentication' => $connect(),
        'pdo_mysql_client' => ProbeReport::attempt(fn () => (new PDO($dsn, $config['username'], $config['password']))->getAttribute(PDO::ATTR_CLIENT_VERSION)),
    ];

    ProbeReport::observe('PRB-21', $engine, 'authentication', $observed);

    expect($observed['plugin'])->toBe('caching_sha2_password')
        ->and($observed['full_authentication']['ok'] ?? $observed['full_authentication'])->toBeTrue()
        ->and($observed['cached_authentication']['ok'] ?? $observed['cached_authentication'])->toBeTrue();
})->with(['mysql'])->group('PRB-21');
