<?php

/*
 * Self-contained fixtures for the gated TLS/timeout end-to-end tests (§5/§6): generate a disposable
 * test CA and leaf certificates (valid SAN, wrong SAN, untrusted self-signed) with openssl, start
 * and stop the local HTTPS receiver, and pin a test hostname to loopback WITHOUT touching real DNS.
 *
 * Nothing here is loaded unless the TLS tests run (they require() this file), and every artifact is
 * written under a per-run temp directory that the test tears down.
 */

use App\Services\Webhooks\Transport\DnsResolver;

/** A DnsResolver that maps the test hostname to 127.0.0.1 so the SSRF transport pins there. */
final class LoopbackDnsResolver implements DnsResolver
{
    /** @param array<string,array<int,string>> $map host => ips */
    public function __construct(private array $map = []) {}

    public function resolve(string $host): array
    {
        $literal = trim($host, '[]');
        if (filter_var($literal, FILTER_VALIDATE_IP) !== false) {
            return [$literal];
        }

        return $this->map[$host] ?? [];
    }
}

/**
 * Generate a disposable CA + leaf certs into $dir. Returns the paths. Each leaf PEM is the leaf
 * certificate followed by its private key (the form the receiver's local_cert wants). Signed with
 * SHA-256 (modern OpenSSL rejects SHA-1 in the chain).
 *
 * @return array{ca:string,valid:string,mismatch:string,selfsigned:string}
 */
function tlsGenerateCerts(string $dir, string $host): array
{
    @mkdir($dir, 0700, true);

    $reqCnf = function (string $san): string {
        $f = tempnam(sys_get_temp_dir(), 'req');
        file_put_contents($f, "[req]\ndistinguished_name=dn\nreq_extensions=v3_req\n[dn]\n[v3_req]\nsubjectAltName=$san\n");

        return $f;
    };
    $caCnf = function (): string {
        $f = tempnam(sys_get_temp_dir(), 'ca');
        file_put_contents($f, "[req]\ndistinguished_name=dn\nx509_extensions=v3_ca\n[dn]\n[v3_ca]\nbasicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign\n");

        return $f;
    };

    // Certificate authority.
    $caKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    $caCsr = openssl_csr_new(['commonName' => 'Mozia Test CA'], $caKey, ['config' => $caCnf()]);
    $caCert = openssl_csr_sign($caCsr, null, $caKey, 2, ['config' => $caCnf(), 'x509_extensions' => 'v3_ca', 'digest_alg' => 'sha256'], random_int(1, PHP_INT_MAX));
    openssl_x509_export($caCert, $caPem);
    file_put_contents("$dir/ca.pem", $caPem);

    $signLeaf = function (string $name, string $cn, string $san, $signer, $signerKey) use ($dir, $reqCnf): void {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $cfg = $reqCnf($san);
        $csr = openssl_csr_new(['commonName' => $cn], $key, ['config' => $cfg, 'req_extensions' => 'v3_req']);
        // A null signer means self-signed: the leaf signs itself with its own key.
        $cert = openssl_csr_sign($csr, $signer, $signer === null ? $key : $signerKey, 2, ['config' => $cfg, 'x509_extensions' => 'v3_req', 'digest_alg' => 'sha256'], random_int(1, PHP_INT_MAX));
        openssl_x509_export($cert, $certPem);
        openssl_pkey_export($key, $keyPem);
        file_put_contents("$dir/$name.pem", $certPem.$keyPem);
    };

    // Valid: SAN = host, signed by the CA.
    $signLeaf('valid', $host, "DNS:$host", $caCert, $caKey);
    // Hostname mismatch: SAN = other host, signed by the CA.
    $signLeaf('mismatch', 'wrong.invalid', 'DNS:wrong.invalid', $caCert, $caKey);
    // Untrusted: self-signed leaf for host (NOT chained to the CA).
    $signLeaf('selfsigned', $host, "DNS:$host", null, null);

    return [
        'ca' => "$dir/ca.pem",
        'valid' => "$dir/valid.pem",
        'mismatch' => "$dir/mismatch.pem",
        'selfsigned' => "$dir/selfsigned.pem",
    ];
}

/**
 * Start the HTTPS receiver with the given cert and mode. Returns [proc, pipes]. Blocks until the
 * TCP listener is up (or fails the test).
 *
 * @return array{0:resource,1:array}
 */
function tlsStartReceiver(int $port, string $certPem, string $mode = 'ok', int $sleep = 3, string $log = ''): array
{
    $receiver = __DIR__.'/tls-receiver.php';
    $env = array_merge(getenv() ?: [], [
        'TLS_PORT' => (string) $port,
        'TLS_CERT' => $certPem,
        'TLS_MODE' => $mode,
        'TLS_SLEEP' => (string) $sleep,
        'TLS_LOG' => $log,
    ]);
    $proc = proc_open(
        ['php', $receiver],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        $env
    );

    $up = false;
    for ($i = 0; $i < 100; $i++) {
        $c = @fsockopen('127.0.0.1', $port, $e, $s, 0.1);
        if ($c) {
            fclose($c);
            $up = true;
            break;
        }
        usleep(50_000);
    }
    expect($up)->toBeTrue('TLS receiver did not start on port '.$port);

    return [$proc, $pipes];
}

function tlsStopReceiver(array $handle): void
{
    [$proc, $pipes] = $handle + [null, []];
    if (is_resource($proc)) {
        proc_terminate($proc);
        foreach ($pipes as $p) {
            if (is_resource($p)) {
                @fclose($p);
            }
        }
        proc_close($proc);
    }
}
