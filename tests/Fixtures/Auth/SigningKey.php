<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Auth;

final class SigningKey
{
    /**
     * Generate an ephemeral signing key and return its PEM and public parameters.
     *
     * @param array<string, int|string> $options
     * @return array{string, array<string, mixed>}
     */
    public static function generate(array $options): array
    {
        $config = ['config' => __DIR__ . '/openssl.cnf'];
        $key = \openssl_pkey_new($config + $options);

        if ($key === false) {
            throw new \RuntimeException('OpenSSL could not generate a test signing key.');
        }

        $details = \openssl_pkey_get_details($key);

        if ($details === false || !\openssl_pkey_export($key, $pem, options: $config)) {
            throw new \RuntimeException('OpenSSL could not export the test signing key.');
        }

        return [$pem, $details];
    }
}
