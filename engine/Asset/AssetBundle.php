<?php

declare(strict_types=1);

namespace App\Engine\Asset;

/**
 * The stylesheets and scripts one page asked for, so it can load them as one.
 *
 * Templates register files with style() and script(); the layout prints
 * styles() and scripts() once. Every registered stylesheet becomes a single
 * request, and so does every classic script.
 *
 * **The URL carries the member list.** `/assets/bundle.css?f=core:css/a.css,...`
 * so the server needs no state: not a cache, not a session, not the request
 * that rendered the page. Each member is re-resolved by AssetServer through
 * the same resolver as any other asset, so nothing here can name a file the
 * asset layer would refuse.
 *
 * **ES modules are not bundled.** Concatenating files that import one another
 * breaks them, so a script registered as a module is printed as its own
 * `<script type="module">`, deduplicated and in order. Classic scripts are
 * joined.
 *
 * State lives for one request: Bootstrap calls clear() when one starts.
 */
final class AssetBundle
{
    public const CSS = 'css';

    public const JS = 'js';

    /** Most members one bundle URL may name; a URL is not an unbounded list. */
    public const MAX_MEMBERS = 64;

    /** @var array<string, array{kind: AssetKind, name: ?string, path: string}> */
    private array $styles = [];

    /** @var array<string, array{kind: AssetKind, name: ?string, path: string}> */
    private array $scripts = [];

    /** @var array<string, array{kind: AssetKind, name: ?string, path: string}> */
    private array $modules = [];

    public function __construct(private readonly AssetManager $assets) {}

    public function style(string $path, string $kind = 'template', ?string $name = null): void
    {
        $this->styles = $this->added($this->styles, $path, $kind, $name);
    }

    public function script(string $path, string $kind = 'template', ?string $name = null, bool $module = false): void
    {
        if ($module) {
            $this->modules = $this->added($this->modules, $path, $kind, $name);
        } else {
            $this->scripts = $this->added($this->scripts, $path, $kind, $name);
        }
    }

    /** The one `<link>` for every registered stylesheet, or '' when there are none. */
    public function styleTag(): string
    {
        if ($this->styles === []) {
            return '';
        }

        return '<link rel="stylesheet" href="' . $this->escape($this->url(self::CSS, $this->styles)) . '">' . "\n";
    }

    /** One `<script type="module">` per ES module, then the one bundled classic `<script>`. */
    public function scriptTags(): string
    {
        $html = '';

        foreach ($this->modules as $member) {
            $html .= '<script type="module" src="'
                . $this->escape($this->assets->url($member['kind'], $member['name'], $member['path']))
                . '"></script>' . "\n";
        }

        if ($this->scripts !== []) {
            $html .= '<script src="' . $this->escape($this->url(self::JS, $this->scripts)) . '"></script>' . "\n";
        }

        return $html;
    }

    /**
     * The member list of each non-empty bundle, as its URL carries it.
     *
     * For cache:warm, which renders a layout and builds what that registered.
     *
     * @return array<string, string> 'css' and/or 'js' => the f= value
     */
    public function lists(): array
    {
        $lists = [];

        foreach ([self::CSS => $this->styles, self::JS => $this->scripts] as $type => $members) {
            if ($members !== []) {
                $lists[$type] = \implode(',', \array_keys($members));
            }
        }

        return $lists;
    }

    public function clear(): void
    {
        $this->styles = $this->scripts = $this->modules = [];
    }

    /**
     * The member list a URL carries, as `kind:path` or `kind:name:path`.
     *
     * @return list<array{kind: AssetKind, name: ?string, path: string}>
     *
     * @throws AssetException when the list is malformed
     */
    public static function decode(string $list): array
    {
        $entries = \explode(',', $list);

        if ($list === '' || \count($entries) > self::MAX_MEMBERS) {
            throw AssetException::unacceptablePath('bundle', 'it names no files, or too many');
        }

        $members = [];

        foreach ($entries as $entry) {
            $parts = \explode(':', $entry);
            $kind = AssetKind::tryFrom($parts[0]);

            if ($kind === null || \count($parts) < 2 || \count($parts) > 3 || \end($parts) === '') {
                throw AssetException::unacceptablePath('bundle', 'an entry is malformed');
            }

            $members[] = [
                'kind' => $kind,
                'name' => \count($parts) === 3 ? $parts[1] : null,
                'path' => $parts[\count($parts) - 1],
            ];
        }

        return $members;
    }

    /** @param array{kind: AssetKind, name: ?string, path: string} $member */
    private static function encode(array $member): string
    {
        return $member['kind']->value . ($member['name'] === null ? '' : ':' . $member['name']) . ':' . $member['path'];
    }

    /**
     * @param array<string, array{kind: AssetKind, name: ?string, path: string}> $members
     *
     * @return array<string, array{kind: AssetKind, name: ?string, path: string}>
     */
    private function added(array $members, string $path, string $kind, ?string $name): array
    {
        $asset = AssetKind::tryFrom($kind)
            ?? throw AssetException::unacceptablePath($path, "'" . $kind . "' is not an asset namespace");

        if ($path === '' || \str_contains($path, ',') || \str_contains($path, ':') || \str_contains((string) $name, ',') || \str_contains((string) $name, ':')) {
            throw AssetException::unacceptablePath($path, 'a bundled path or name may not contain "," or ":"');
        }

        $member = ['kind' => $asset, 'name' => $name, 'path' => $path];
        $members[self::encode($member)] ??= $member;

        return $members;
    }

    /**
     * @param array<string, array{kind: AssetKind, name: ?string, path: string}> $members
     */
    private function url(string $type, array $members): string
    {
        $version = '';
        $versioned = true;

        foreach ($members as $member) {
            $url = $this->assets->url($member['kind'], $member['name'], $member['path']);
            $versioned = $versioned && \str_contains($url, '?v=');
            // Without the base URL: where the site is mounted says nothing about the bytes.
            $version .= \substr($url, \strlen(\rtrim($this->assets->baseUrl(), '/'))) . "\n";
        }

        $url = \rtrim($this->assets->baseUrl(), '/') . '/' . AssetManager::PREFIX . '/bundle.' . $type
            . '?f=' . \str_replace(['%3A', '%2C', '%2F'], [':', ',', '/'], \rawurlencode(\implode(',', \array_keys($members))));

        // Without per-file tokens the URL makes no promise about its bytes, and
        // the server must not call it immutable.
        return $versioned ? $url . '&v=' . \substr(\hash('xxh128', $version), 0, 16) : $url;
    }

    private function escape(string $value): string
    {
        return \htmlspecialchars($value, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
    }
}
