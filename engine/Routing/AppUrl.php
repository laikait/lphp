<?php

declare(strict_types=1);

namespace App\Engine\Routing;

/**
 * Absolute URLs to named routes, from the application's public address.
 *
 *     $appUrl->route('password.reset', ['token' => $token]);
 *     // https://shop.example/account/reset?token=…
 *
 * For a link that leaves the page it was made on: in an email, as an OAuth
 * redirect_uri. **The Host header is not used**, because it is whatever the
 * client sent: a password reset requested with "Host: evil.example" would
 * otherwise mail the victim a link to the attacker, token included.
 *
 * The address includes the application's subdirectory when it has one.
 */
final class AppUrl
{
    private ?string $url;

    /** @param (\Closure(): ?string)|null $fallback */
    public function __construct(
        ?string $url,
        private readonly Router $router,
        private readonly ?\Closure $fallback = null,
    ) {
        $this->url = self::normalize($url);
    }

    public function isConfigured(): bool
    {
        return $this->publicUrl() !== null;
    }

    /**
     * @param array<string, string|int|float> $parameters
     *
     * @throws RoutingException without a public URL, or for an unknown route
     */
    public function route(string $name, array $parameters = []): string
    {
        return $this->to($this->router->url($name, $parameters));
    }

    /**
     * An absolute URL for a path the router made (so starting with its base path).
     *
     * @throws RoutingException without a public URL
     */
    public function to(string $path): string
    {
        $url = $this->publicUrl();
        if ($url === null) {
            throw RoutingException::noAppUrl();
        }

        $base = $this->router->basePath();

        if ($base !== '' && \str_starts_with($path, $base) && \in_array(\substr($path, \strlen($base), 1), ['', '/', '?'], true)) {
            $path = \substr($path, \strlen($base));
        }

        return $url . ($path === '' || $path === '/' ? '/' : (\str_starts_with($path, '/') ? $path : '/' . $path));
    }

    private function publicUrl(): ?string
    {
        return $this->url ??= $this->fallback === null ? null : self::normalize(($this->fallback)());
    }

    private static function normalize(?string $url): ?string
    {
        $url = \rtrim(\trim($url ?? ''), '/');
        if ($url === '') {
            return null;
        }

        $parts = \parse_url($url);
        if ($parts === false || !isset($parts['host']) || !\in_array(\strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['query']) || isset($parts['fragment'])
            || \str_contains($url, '\\') || \preg_match('/[\x00-\x20\x7F]/', $url) === 1) {
            throw RoutingException::invalidAppUrl($url);
        }

        return $url;
    }
}
