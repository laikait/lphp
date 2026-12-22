<?php

declare(strict_types=1);

namespace App\Engine\Http\Client;

/**
 * One outgoing request, as a transport sends it: absolute URL, headers, body.
 *
 * Immutable. The http.client.request filter receives one and may return a
 * changed copy -- a header added, a URL rewritten -- which is what goes out.
 *
 * $address, when set, is the IP the transport must connect to instead of
 * looking the host up again: Client::publicOnly() checked that address, and a
 * second lookup is where DNS rebinding hands back a private one. A new URL
 * drops it, because a new host has not been checked.
 *
 * $tls, when set, is the client certificate and CA bundle the transport uses
 * for this request. Client keeps it across a same-origin redirect and drops it
 * on a redirect to another origin, with the headers it drops there.
 */
final class ClientRequest
{
    /**
     * @param array<string, string> $headers by their canonical name
     */
    public function __construct(
        public readonly string $method,
        public readonly string $url,
        public readonly array $headers = [],
        public readonly string $body = '',
        public readonly float $timeout = 30.0,
        public readonly ?string $address = null,
        public readonly ?TlsOptions $tls = null,
    ) {}

    public function header(string $name): ?string
    {
        foreach ($this->headers as $key => $value) {
            if (\strcasecmp($key, $name) === 0) {
                return $value;
            }
        }

        return null;
    }

    public function withHeader(string $name, string $value): self
    {
        $headers = \array_filter($this->headers, static fn(string $key): bool => \strcasecmp($key, $name) !== 0, \ARRAY_FILTER_USE_KEY);
        $headers[$name] = $value;

        return new self($this->method, $this->url, $headers, $this->body, $this->timeout, $this->address, $this->tls);
    }

    public function withUrl(string $url): self
    {
        return new self($this->method, $url, $this->headers, $this->body, $this->timeout, null, $this->tls);
    }

    /** The same request, connecting to $address -- already checked -- rather than resolving its host. */
    public function withAddress(?string $address): self
    {
        return new self($this->method, $this->url, $this->headers, $this->body, $this->timeout, $address, $this->tls);
    }

    /** The same request as a GET with no body -- what a 301, 302 or 303 turns a POST into. */
    public function asGet(): self
    {
        $headers = \array_filter(
            $this->headers,
            static fn(string $key): bool => !\in_array(\strtolower($key), ['content-type', 'content-length'], true),
            \ARRAY_FILTER_USE_KEY,
        );

        return new self('GET', $this->url, $headers, '', $this->timeout, $this->address, $this->tls);
    }

    /** The same request with other TLS settings; null for PHP's defaults. */
    public function withTls(?TlsOptions $tls): self
    {
        return new self($this->method, $this->url, $this->headers, $this->body, $this->timeout, $this->address, $tls);
    }

    public function host(): string
    {
        $host = \parse_url($this->url, \PHP_URL_HOST);

        return \is_string($host) ? $host : '';
    }

    /** The port the URL names, or its scheme's default. */
    public function port(): int
    {
        $port = \parse_url($this->url, \PHP_URL_PORT);

        if (\is_int($port)) {
            return $port;
        }

        return \strtolower((string) \parse_url($this->url, \PHP_URL_SCHEME)) === 'https' ? 443 : 80;
    }
}
