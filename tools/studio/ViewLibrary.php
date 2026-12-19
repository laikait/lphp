<?php

declare(strict_types=1);

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

/** Studio's local view inventory. Preview reads verified layout data only. */
final class ViewLibrary
{
    public const PROJECT = '@templates';
    private array $views = [];
    private int $remaining = 100;
    private int $iterations = 200;

    public function consumeIteration(): void
    {
        if (--$this->iterations < 0) {
            throw new InvalidArgumentException('Use a smaller preview collection.');
        }
    }

    private int $bytes = 2000000;

    public function __construct(private string $root, private array $ids) {}

    public function palette(): string
    {
        $css=(new Changes($this->root,self::PROJECT))->read(DesignStyle::PALETTE);
        if (!$css || !DesignStyle::isPalette($css)) throw new RuntimeException('Publish the project palette before linking it.');
        return $css;
    }

    public static function name(string $name): string
    {
        if (!preg_match('~^[a-zA-Z0-9_][a-zA-Z0-9_-]{0,63}(?:/[a-zA-Z0-9_][a-zA-Z0-9_-]{0,63}){0,11}$~D', $name)
            || in_array('assets', explode('/', strtolower($name)), true)) {
            throw new InvalidArgumentException('Use a view path like admin/dark/home without extensions, assets or relative segments.');
        }
        return $name;
    }

    public function reference(string $module, string $name): string
    {
        return ($module === self::PROJECT ? '' : '@' . $this->ids[$module] . '/') . self::name($name);
    }

    private function directory(string $module): string
    {
        return $module === self::PROJECT ? "$this->root/templates" : "$this->root/modules/$module/Templates";
    }

    private function media(): array
    {
        $roots = ['/assets/core/' => "$this->root/public/assets", '/assets/template/' => "$this->root/templates/assets"];
        foreach ($this->ids as $path => $id) {
            $roots["/assets/module/$id/"] = "$this->root/modules/$path/assets";
        }
        foreach (glob("$this->root/templates/*/assets", GLOB_ONLYDIR) ?: [] as $dir) {
            $roots['/assets/template/' . basename(dirname($dir)) . '/'] = $dir;
        }
        $files = [];
        foreach ($roots as $url => $base) {
            if (!is_dir($base) || realpath($base) !== $base) {
                continue;
            }
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                $name = substr($file->getPathname(), strlen($base) + 1);
                if (!$file->isLink() && $file->isFile() && preg_match('~^[a-z0-9_/-][a-z0-9_./-]*\.(png|jpe?g|webp|gif|svg)$~iD', $name)) {
                    $files[$url . $name] = $file->getPathname();
                    if (count($files) >= 1000) {
                        break 2;
                    }
                }
            }
        }
        ksort($files);
        return $files;
    }

    public function thumbnail(string $url): string
    {
        $file = $this->media()[$url] ?? throw new InvalidArgumentException('Select a catalog image.');
        if (filesize($file) > 1024000 || !in_array($type = @getimagesize($file)['mime'] ?? '', ['image/png','image/jpeg','image/webp','image/gif'], true)) {
            throw new InvalidArgumentException('Preview supports raster files up to 1 MB.');
        }
        return "data:$type;base64," . base64_encode(file_get_contents($file));
    }

    public static function dependencies(array $design): array
    {
        $refs = [$design['extends'] ?? '', $design['header'] ?? '', $design['footer'] ?? ''];
        foreach ((array) ($design['blocks'] ?? []) as $b) {
            foreach ($b['slots'] ?? [] as $ref) $refs[] = $ref;
            if (isset($b['reference'])) {
                $refs[] = $b['reference'];
            }
            if (isset($b['children'])) {
                array_push($refs, ...self::dependencies(['blocks' => $b['children']]));
            }
        }
        return array_values(array_unique(array_filter($refs, static fn($r) => is_string($r) && $r !== '')));
    }

    public function catalog(): array
    {
        $items = $models = $screens = $sources = [];
        $parser = null;
        foreach ([self::PROJECT, ...array_keys($this->ids)] as $module) {
            $base = $this->directory($module);
            if ($module !== self::PROJECT) {
                $blueprint = dirname($base) . '/builder.json';
                if (realpath($blueprint) === $blueprint && is_file($blueprint) && filesize($blueprint) <= 512000) {
                    $config = json_decode(file_get_contents($blueprint), true, 32);
                    if (($config['format'] ?? null) === 2 && !empty($config['crud']) && empty($config['apiOnly'])) {
                        $screens[] = $module;
                        $labels = array_filter($config['fields'] ?? [], static fn($f) => ($f['list'] ?? true) && in_array($f['type'], ['string','integer','decimal'], true));
                        $sources[$module] = ['id' => $this->ids[$module], 'table' => $config['table'], 'soft' => !empty($config['soft']),
                                'methods' => $config['methods'] ?? ['get','post','put'],
                                'fields' => array_map(static fn(array $field) => array_intersect_key($field, array_flip(['name','widget','required','editable','writeRole'])), $config['fields']),
                                'split' => !empty($config['split']), 'columns' => array_column($config['fields'], 'type', 'name'), 'labels' => array_column($labels, 'name')];
                    }
                }
                foreach (glob(dirname($base) . '/Model/*.php') ?: [] as $file) {
                    if (realpath($file) !== $file || filesize($file) > 512000) {
                        continue;
                    }
                    try {
                        $nodes = ($parser ??= (new ParserFactory())->createForHostVersion())->parse(file_get_contents($file));
                        $class = (new NodeFinder())->findFirstInstanceOf($nodes ?? [], Node\Stmt\Class_::class);
                        if (!$class || $class->extends?->getLast() !== 'Model') {
                            continue;
                        }
                        $fields = [];
                        foreach ($class->getProperties() as $property) {
                            if (!$property->isStatic()) {
                                foreach ($property->props as $prop) {
                                    $fields[] = $prop->name->name;
                                }
                            }
                        }
                        foreach ($class->getMethod('__construct')?->params ?? [] as $param) {
                            if ($param->flags) {
                                $fields[] = $param->var->name;
                            }
                        }
                        $models[$module . '/' . $class->name] = $fields;
                    } catch (PhpParser\Error) {
                        continue;
                    }
                }
            }
            if (!is_dir($base) || realpath($base) !== $base) {
                continue;
            }
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS | FilesystemIterator::UNIX_PATHS));
            foreach ($iterator as $file) {
                $relative = substr($file->getPathname(), strlen($base) + 1);
                if ($file->isLink() || !$file->isFile() || !preg_match('~^(.+)\.(html\.twig|twig|php|phtml)$~D', $relative, $match)) {
                    continue;
                }
                try {
                    $ref = $this->reference($module, $match[1]);
                } catch (InvalidArgumentException) {
                    continue;
                }
                $meta = "$base/$match[1].studio.json";
                $design = realpath($meta) === $meta && is_file($meta) && filesize($meta) <= 512000
                    ? (json_decode(file_get_contents($meta), true, 32)['design'] ?? []) : [];
                $items[$ref] = ['path' => $design['previewPath'] ?? '', 'uses' => self::dependencies(is_array($design) ? $design : []), 'kind' => $design['kind'] ?? 'Page',
                    'regions' => array_column(array_filter((array) ($design['blocks'] ?? []), static fn($b) => ($b['type'] ?? '') === 'Block'), 'name'),'module' => $module,'name' => $match[1],'ref' => $ref,
                    'editable' => is_file("$base/$match[1].studio.json") && in_array($match[2], ['php', 'twig'], true)];
            }
        }
        ksort($items);
        return ['media' => array_keys($this->media()), 'workspace' => hash('sha256', $this->root), 'views' => array_values($items),'models' => $models, 'screens' => $screens, 'sources' => $sources];
    }

    /** Export only verified design metadata. External module references stay external. */
    public function bundle(string $root): array
    {
        $views = $required = [];
        $visit = function (string $ref) use (&$visit, &$views, &$required): void {
            if (isset($views[$ref]) || isset($required[$ref])) {
                return;
            }
            if (str_starts_with($ref, '@')) {
                $required[$ref] = true;
                return;
            }
            [, $design, $engine] = $this->resolve($ref);
            if (!$design || count($views) >= 40) {
                throw new InvalidArgumentException('Bundle up to 40 unmodified Studio project designs.');
            }
            $views[$ref] = compact('ref', 'design', 'engine');
            foreach (self::dependencies($design) as $child) {
                $visit($child);
            }
        };
        $visit(self::name($root));
        return ['format' => 'studio-views-1', 'root' => $root, 'views' => array_values($views), 'required' => array_keys($required)];
    }

    public function installBundle(Changes $changes, array $bundle): array
    {
        $views = $bundle['views'] ?? [];
        if (($bundle['format'] ?? '') !== 'studio-views-1' || !$views || count($views) > 40) {
            throw new InvalidArgumentException('Choose a Studio template package.');
        }
        $seen = $files = [];
        foreach ($views as $item) {
            $name = self::name($item['ref']);
            if (isset($seen[strtolower($name)])) {
                throw new InvalidArgumentException("Duplicate view $name.");
            }
            $seen[strtolower($name)] = true;
            $this->stagePartial($name, $item['design']);
        }
        if (!isset($this->views[$bundle['root']])) {
            throw new InvalidArgumentException('Package root is missing.');
        }
        foreach ($views as $item) {
            $files += ViewDesigner::plan($changes, [
                'module' => self::PROJECT, 'name' => $item['ref'], 'engine' => $item['engine'], 'design' => $item['design'],
            ], $this);
        }
        return $files;
    }

    public function overlay(array $drafts): void
    {
        if (count($drafts) > 40) {
            throw new InvalidArgumentException('Preview up to 40 linked drafts.');
        }
        foreach ($drafts as $draft) {
            $ref = $draft['ref'];
            [$path, $design, $engine, $revision] = $this->resolve($ref);
            if (isset($draft['revision']) && $draft['revision'] !== $revision) {
                throw new InvalidArgumentException("Reopen $ref before previewing its draft. The saved template changed.");
            }
            if ($design === null || !is_array($draft['design'])) {
                throw new InvalidArgumentException("Reopen the design for $ref.");
            }
            $this->views[$ref] = [$path, $draft['design'], $engine, $revision];
        }
    }

    public function stagePartial(string $name, array $design): void
    {
        $this->views[$name] = [self::PROJECT . '/' . self::name($name), $design];
    }

    private function resolve(string $ref): array
    {
        if (isset($this->views[$ref])) {
            return $this->views[$ref];
        }
        $paths = [];
        if (str_starts_with($ref, '@')) {
            [$id, $name] = explode('/', substr($ref, 1), 2) + [1 => ''];
            $owners = array_keys($this->ids, $id, true);
            if (count($owners) !== 1) {
                throw new InvalidArgumentException("Missing or ambiguous module for $ref.");
            }
            $paths[self::PROJECT] = self::name("$id/$name");
            $paths[$owners[0]] = 'Templates/' . self::name($name);
        } else {
            $paths[self::PROJECT] = self::name($ref);
        }
        foreach ($paths as $owner => $path) {
            $changes = new Changes($this->root, $owner);
            foreach (['html.twig','twig','php','phtml'] as $ext) {
                $source = $changes->read("$path.$ext");
                if ($source === null) {
                    continue;
                }
                $layout = in_array($ext, ['php','twig'], true) ? $changes->read("$path.studio.json") : null;
                $meta = json_decode($layout ?? '{}', true, 32);
                $design = ($meta['hash'] ?? '') === hash('sha256', $source) ? $meta['design'] : null;
                return $this->views[$ref] = ["$owner/$path", $design, $ext, hash('sha256', $layout ?? ''), hash('sha256', $source)];
            }
        }
        throw new InvalidArgumentException("View $ref is unavailable.");
    }

    /** Follow only links recorded in Studio metadata. Never execute templates during packaging. */
    public function releaseLinks(array $files): array
    {
        $links = [];
        $walk = function (array $design, array $parents) use (&$walk, &$links): void {
            foreach (self::dependencies($design) as $ref) {
                [$path, $nested, $extension, $revision, $sourceHash] = $this->resolve($ref);
                if (isset($parents[$path]) || count($parents) >= 12) {
                    throw new InvalidArgumentException("Circular or excessive template nesting at $ref.");
                }
                if ($ref === ($design['extends'] ?? '') && ($nested['kind'] ?? '') !== 'Layout') {
                    throw new InvalidArgumentException("Check the parent layout at $ref.");
                }
                if (isset($links[$ref])) {
                    continue;
                }
                if (count($links) >= 350) {
                    throw new InvalidArgumentException('Review up to 350 linked templates in one module.');
                }
                $links[$ref] = ["$path.$extension", $revision, $sourceHash];
                if ($nested !== null) {
                    $walk($nested, $parents + [$path => true]);
                }
            }
        };
        foreach ($files as $name => $content) {
            if (!str_starts_with($name, 'Templates/') || !str_ends_with($name, '.studio.json')) {
                continue;
            }
            $meta = json_decode($content, true, 32, JSON_THROW_ON_ERROR);
            $file = substr($name, 0, -strlen('.studio.json')) . '.' . ($meta['engine'] ?? 'php');
            if (!isset($files[$file]) || !is_array($meta['design'] ?? null)) {
                throw new InvalidArgumentException("Check the design and source for $name.");
            }
            $walk($meta['design'], []);
        }
        return $links;
    }

    public function includeView(string $ref, ?array $sample, array $stack, ?array $regions = null): string
    {
        [$path, $design] = $this->resolve($ref);
        if (in_array($path, $stack, true) || count($stack) >= 12 || --$this->remaining < 0) {
            throw new InvalidArgumentException("Circular or excessive template nesting at $ref.");
        }
        if ($regions !== null && ($design['kind'] ?? '') !== 'Layout') {
            throw new InvalidArgumentException("Choose a saved Studio layout. Check $ref for external edits.");
        }
        if ($design === null) {
            return '<div style="padding:12px;background:#edf2f9">Runtime view · ' . htmlspecialchars($ref) . '</div>';
        }
        if ($regions !== null) {
            $names = array_column(array_filter($design['blocks'], static fn($b) => $b['type'] === 'Block'), 'name');
            if ($missing = array_diff(array_keys($regions), $names)) {
                throw new InvalidArgumentException('Missing layout block: ' . implode(', ', $missing));
            }
        }
        $html = ViewDesigner::render($design, $sample, $this, [...$stack, $path], false, $regions ?? []);
        if (($this->bytes -= strlen($html)) < 0) {
            throw new InvalidArgumentException('Nested preview too large.');
        }
        return $html;
    }
}
