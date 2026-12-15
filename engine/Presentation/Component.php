<?php

declare(strict_types=1);

namespace App\Engine\Presentation;

use App\Engine\Http\Request;
use App\Engine\Icons\IconFactory;
use App\Engine\Routing\Router;
use App\Engine\Security\Csrf;
use App\Engine\Template\TemplateManager;

/** Shared presentation options for a single form or data table. */
abstract class Component
{
    protected bool $async = false;
    protected ?IconFactory $icons = null;
    protected ?string $view = null;
    protected string $theme = 'native';
    private ?\Closure $translator = null;

    /** @var array<string,string> */
    private array $styles = [];

    protected readonly ?Router $router;

    protected function __construct(
        protected readonly ?Request $request,
        protected readonly ?Csrf $csrf,
        protected readonly ?TemplateManager $templates,
        ?Router $router = null,
    ) {
        // A builder may be given a request outside the active HTTP dispatch.
        if ($router !== null && $request !== null && $request->basePath() !== $router->basePath()) {
            $router = clone $router;
            $router->setBasePath($request->basePath());
        }
        $this->router = $router;
    }

    public function ajax(bool $enabled = true): static
    {
        $this->async = $enabled;

        return $this;
    }

    public function template(string $name): static
    {
        $this->view = $name;

        return $this;
    }

    public function icons(IconFactory $icons): static
    {
        $this->icons = $icons;

        return $this;
    }

    /** @param \Closure(string):string|null $translator */
    public function translate(?\Closure $translator = null): static
    {
        $this->translator = $translator ?? $this->manager()->translate(...);

        return $this;
    }

    public function theme(string $name): static
    {
        $this->styles = match ($name) {
            'native' => [],
            'bootstrap' => [
                'input' => 'form-control', 'select' => 'form-select', 'check' => 'form-check-input',
                'label' => 'form-label', 'button' => 'btn btn-primary', 'error' => 'text-danger',
                'table' => 'table table-hover', 'badge' => 'badge text-bg-secondary', 'link' => 'link-primary',
            ],
            'tailwind' => [
                'input' => 'block w-full rounded border px-3 py-2', 'select' => 'block w-full rounded border px-3 py-2',
                'check' => 'rounded border', 'label' => 'text-sm font-medium', 'button' => 'rounded bg-blue-700 px-4 py-2 text-white',
                'error' => 'text-red-700', 'table' => 'w-full text-left text-sm', 'badge' => 'rounded bg-slate-100 px-2 py-1',
                'link' => 'text-blue-700 underline',
            ],
            default => throw new \InvalidArgumentException('Unknown component theme.'),
        };
        $this->theme = $name;

        return $this;
    }

    /** @param array<string,string> $styles */
    public function classes(array $styles): static
    {
        $this->styles = $styles + $this->styles;

        return $this;
    }

    protected function style(string $part, string $extra = ''): string
    {
        $classes = \trim(($this->styles[$part] ?? '') . ' ' . $extra);

        return ' class="laika-' . $part . ($classes === '' ? '' : ' ' . self::e($classes)) . '"';
    }

    protected function caption(string $value): string
    {
        return self::e($this->translated($value));
    }

    protected function translated(string $value): string
    {
        return $this->translator === null ? $value : ($this->translator)($value);
    }

    protected function hasTranslator(): bool
    {
        return $this->translator !== null;
    }

    protected function icon(?string $name): string
    {
        if ($name === null) {
            return '';
        }
        $icons = $this->icons ?? throw new \LogicException('Pass the enabled Icons factory to icons().');

        return $icons->render($name, ['size' => 16]) . ' ';
    }

    protected function token(): string
    {
        if (!$this->request || !$this->csrf) {
            throw new \LogicException('A POST form requires a request and CSRF service.');
        }

        return '<input type="hidden" name="' . Csrf::FIELD . '" value="' . self::e($this->csrf->token($this->request)) . '">';
    }

    protected function manager(): TemplateManager
    {
        return $this->templates ?? throw new \LogicException('Inject the builder to use templates.');
    }

    protected static function e(string $value): string
    {
        return \htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** @param array<string,string|int|float> $parameters */
    protected function target(string $path, array $parameters): string|NamedTarget
    {
        if (\str_starts_with($path, '/')) {
            if ($parameters !== []) {
                throw new \InvalidArgumentException('Route parameters require a named route.');
            }
            return self::local($path);
        }
        if (!\preg_match('/^[a-zA-Z0-9_.:-]+$/D', $path)) {
            throw new \InvalidArgumentException('Use a named route or local path.');
        }
        $router = $this->router ?? throw new \LogicException('Named routes require a router.');
        return new NamedTarget($router, $path, $parameters);
    }

    /** @param array<string,string|int|float> $parameters */
    protected function destination(string $path, array $parameters = []): string
    {
        $target = $this->target($path, $parameters);
        return \is_string($target) ? $target : self::local($target->url());
    }

    protected static function local(string $url): string
    {
        if (!\preg_match('~^/(?!/)[^\x00-\x20\\\\]*$~D', $url)) {
            throw new \InvalidArgumentException('Use a local URL starting with a single slash.');
        }

        return $url;
    }

    protected function path(): string
    {
        return self::local(\explode('?', $this->request?->uri() ?? '/', 2)[0]);
    }

    protected static function identifier(string $value): string
    {
        if (!\preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $value)) {
            throw new \InvalidArgumentException('Expected a simple identifier.');
        }

        return $value;
    }
}
