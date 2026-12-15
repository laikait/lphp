<?php

declare(strict_types=1);

namespace App\Engine\Presentation;

final class TableAction
{
    /** @param \Closure(array<string,mixed>):bool|null $allows */
    public function __construct(
        public readonly string $label,
        public readonly string|NamedTarget $url,
        public readonly string $method,
        private readonly ?\Closure $allows,
        public readonly ?string $icon,
        public readonly ?string $confirm = null,
    ) {}

    /** @param array<string,mixed> $row */
    public function allowed(array $row): bool
    {
        return $this->allows === null || ($this->allows)($row);
    }

    /** @param array<string,mixed>|null $row */
    public function target(?array $row = null): string
    {
        if ($this->url instanceof NamedTarget) {
            return $this->url->url($row);
        }
        if ($row === null) {
            return $this->url;
        }
        return (string) \preg_replace_callback(
            '/\{([a-zA-Z_][a-zA-Z0-9_]*)\}/',
            static fn(array $match): string => \rawurlencode(NamedTarget::column($row, $match[1])),
            $this->url,
        );
    }
}
