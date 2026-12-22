<?php

declare(strict_types=1);

namespace App\Engine\Http\Client;

/**
 * The TLS settings one outgoing request carries beyond PHP's defaults: a
 * client certificate to present, for a service that asks for one (mutual TLS),
 * and the certificate authorities to trust instead of the system's.
 *
 *     $http->withClientCertificate('/etc/lphp/tls/client.pem', '/etc/lphp/tls/client.key')
 *          ->withCaBundle('/etc/lphp/tls/partner-ca.pem')
 *          ->post('https://partner.example/api/orders', $order);
 *
 * Paths, never PEM text: both transports read the files themselves, and a key
 * that never enters a PHP string cannot end up in a log line or a stack trace.
 * The passphrase is the one secret held here, so it is kept out of var_dump()
 * and print_r(), and is #[\SensitiveParameter] wherever it is passed.
 *
 * Peer verification is never switched off. There is no option for it, because
 * the only use of one is a man-in-the-middle nobody noticed; a private CA goes
 * in a CA bundle instead.
 */
final class TlsOptions
{
    /** @var non-empty-string|null */
    public readonly ?string $certificate;

    /** @var non-empty-string|null */
    public readonly ?string $key;

    /** @var non-empty-string|null */
    public readonly ?string $caBundle;

    /** @var non-empty-string|null */
    private readonly ?string $passphrase;

    /**
     * An empty string is refused rather than read as "not set": it is what an
     * environment variable that was never filled in gives, and quietly sending
     * no certificate would turn that into a handshake failure somewhere else.
     *
     * @throws \InvalidArgumentException
     */
    public function __construct(
        ?string $certificate = null,
        ?string $key = null,
        #[\SensitiveParameter]
        ?string $passphrase = null,
        ?string $caBundle = null,
    ) {
        $this->certificate = self::path($certificate, 'client certificate');
        $this->key = self::path($key, 'client key');
        $this->caBundle = self::path($caBundle, 'CA bundle');
        $this->passphrase = $passphrase === '' || $passphrase === null ? null : $passphrase;
    }

    /** @return non-empty-string|null */
    public function passphrase(): ?string
    {
        return $this->passphrase;
    }

    /** A client certificate, and its key when the key is in a file of its own. */
    public function withCertificate(string $certificate, ?string $key = null, #[\SensitiveParameter] ?string $passphrase = null): self
    {
        return new self($certificate, $key, $passphrase, $this->caBundle);
    }

    public function withCaBundle(string $path): self
    {
        return new self($this->certificate, $this->key, $this->passphrase, $path);
    }

    /**
     * Refuse before connecting when a file is missing: the TLS library's own
     * error for it is a handshake failure that names neither the file nor the
     * setting.
     *
     * @throws HttpClientException
     */
    public function assertReadable(ClientRequest $request): void
    {
        foreach (['client certificate' => $this->certificate, 'client key' => $this->key, 'CA bundle' => $this->caBundle] as $what => $path) {
            if ($path !== null && (!\is_file($path) || !\is_readable($path))) {
                throw HttpClientException::tls($request->method, $request->url, \sprintf('the %s %s is not a readable file', $what, $path));
            }
        }

        if ($this->key !== null && $this->certificate === null) {
            throw HttpClientException::tls($request->method, $request->url, 'a client key was given without its certificate');
        }
    }

    /** @return non-empty-string|null */
    private static function path(?string $path, string $what): ?string
    {
        if ($path === null) {
            return null;
        }

        if (\trim($path) === '') {
            throw new \InvalidArgumentException(\sprintf('The %s path is empty.', $what));
        }

        return $path;
    }

    /** @return array<string, string|null> */
    public function __debugInfo(): array
    {
        return [
            'certificate' => $this->certificate,
            'key' => $this->key,
            'passphrase' => $this->passphrase === null ? null : '[hidden]',
            'caBundle' => $this->caBundle,
        ];
    }
}
