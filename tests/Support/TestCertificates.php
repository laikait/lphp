<?php

declare(strict_types=1);

namespace App\Tests\Support;

/**
 * A throwaway public-key infrastructure for mutual-TLS tests, made with PHP's
 * openssl functions in a temporary directory: two CAs, a server certificate for
 * 127.0.0.1, and client certificates signed by each CA.
 *
 *     ca.pem, ca.key            the CA the test server trusts
 *     other-ca.pem              a CA it does not
 *     server.pem, server.key    127.0.0.1 and localhost, signed by ca
 *     client.pem, client.key    CN=billing.partner.example, signed by ca
 *     client-encrypted.key      the same key, under the passphrase "s3cret"
 *     client-combined.pem       client.pem followed by client.key
 *     stranger.pem, .key        CN=stranger.example, signed by other-ca
 *
 * Elliptic-curve keys, so making all of them takes milliseconds.
 */
final class TestCertificates
{
    public const PASSPHRASE = 's3cret';

    public const CLIENT_CN = 'billing.partner.example';

    private function __construct(public readonly string $dir) {}

    public static function available(): bool
    {
        return \function_exists('openssl_csr_new');
    }

    public static function create(): self
    {
        $dir = \sys_get_temp_dir() . '/lphp-mtls-' . \bin2hex(\random_bytes(6));
        \mkdir($dir, 0o700);
        $self = new self($dir);
        $config = $dir . '/openssl.cnf';
        \file_put_contents($config, <<<'CNF'
            [req]
            distinguished_name = dn
            [dn]
            [v3_ca]
            basicConstraints = critical, CA:true
            keyUsage = critical, keyCertSign, cRLSign
            subjectKeyIdentifier = hash
            [v3_server]
            basicConstraints = CA:false
            keyUsage = critical, digitalSignature
            extendedKeyUsage = serverAuth
            subjectAltName = IP:127.0.0.1, DNS:localhost
            [v3_client]
            basicConstraints = CA:false
            keyUsage = critical, digitalSignature
            extendedKeyUsage = clientAuth
            CNF);

        [$ca, $caKey] = $self->issue('ca', ['CN' => 'LPHP Test CA', 'O' => 'LPHP Tests'], 'v3_ca', null, null, $config);
        [$otherCa, $otherKey] = $self->issue('other-ca', ['CN' => 'Somebody Else CA'], 'v3_ca', null, null, $config);
        $self->issue('server', ['CN' => '127.0.0.1'], 'v3_server', $ca, $caKey, $config);
        [, $clientKey] = $self->issue('client', ['C' => 'GB', 'O' => 'Partner, Ltd', 'CN' => self::CLIENT_CN], 'v3_client', $ca, $caKey, $config);
        $self->issue('stranger', ['CN' => 'stranger.example'], 'v3_client', $otherCa, $otherKey, $config);

        $key = \openssl_pkey_get_private($clientKey);
        \assert($key !== false);
        \openssl_pkey_export($key, $encrypted, self::PASSPHRASE, ['config' => $config, 'encrypt_key_cipher' => \OPENSSL_CIPHER_AES_256_CBC]);
        \file_put_contents($dir . '/client-encrypted.key', $encrypted);
        \file_put_contents($dir . '/client-combined.pem', \file_get_contents($dir . '/client.pem') . $clientKey);

        return $self;
    }

    public function path(string $name): string
    {
        return $this->dir . '/' . $name;
    }

    public function pem(string $name): string
    {
        return (string) \file_get_contents($this->path($name . '.pem'));
    }

    public function fingerprint(string $name): string
    {
        return (string) \openssl_x509_fingerprint($this->pem($name), 'sha256');
    }

    public function remove(): void
    {
        TestCase::removeDirectory($this->dir);
    }

    /**
     * @param array<string, string> $subject
     *
     * @return array{string, string} the certificate and key, as PEM; also written to $name.pem and $name.key
     */
    private function issue(string $name, array $subject, string $extensions, ?string $caCert, ?string $caKey, string $config): array
    {
        $options = ['config' => $config, 'digest_alg' => 'sha256', 'private_key_type' => \OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'];
        $key = \openssl_pkey_new(['private_key_type' => \OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        \assert($key !== false);
        $csr = \openssl_csr_new($subject, $key, $options);
        \assert($csr !== false && $csr !== true);
        $signer = $caKey === null ? $key : \openssl_pkey_get_private($caKey);
        \assert($signer !== false);
        $certificate = \openssl_csr_sign($csr, $caCert, $signer, 2, [...$options, 'x509_extensions' => $extensions], \random_int(1, \PHP_INT_MAX));
        \assert($certificate !== false);

        \openssl_x509_export($certificate, $certificatePem);
        \openssl_pkey_export($key, $keyPem, null, ['config' => $config]);
        \file_put_contents($this->path($name . '.pem'), $certificatePem);
        \file_put_contents($this->path($name . '.key'), $keyPem);

        return [$certificatePem, $keyPem];
    }
}
