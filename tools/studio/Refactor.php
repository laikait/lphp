<?php

declare(strict_types=1);

use App\Engine\Module\ModuleActivation;
use App\Engine\Module\ModuleDefinition;
use App\Engine\Module\ModuleDiscovery;
use App\Engine\Module\ModuleIdentity;
use App\Engine\Module\ModulePath;
use PhpParser\Node;
use PhpParser\ParserFactory;

final class Refactor
{
    private array $before = [];
    private array $files = [];
    private array $hashes = [];
    private array $warnings = [];
    private int $bytes = 0;

    public function __construct(private string $root, private array $ids) {}

    public function run(array $request): array
    {
        $from = $request['module'];
        $to = $request['destination'];
        $old = $this->ids[$from] ?? throw new RuntimeException('Select a local module.');
        $new = $request['newId'];
        if (!ModulePath::valid($to) || in_array($old, [ModuleDefinition::SHARED, ...ModuleDiscovery::CORE], true)
            || basename($to) === ModuleDefinition::SHARED || str_starts_with("$to/", "$from/") && $to !== $from) {
            throw new RuntimeException('Choose an application module and a valid destination outside it.');
        }
        $source = "modules/$from";
        $target = "modules/$to";
        if ($from !== $to) {
            $dir = "$this->root/modules";
            foreach (explode('/', $to) as $segment) {
                $next = "$dir/$segment";
                if (is_link($next) || is_file($next) || is_file("$next/module.php")
                    || (is_dir($dir) && !is_dir($next) && in_array(strtolower($segment), array_map('strtolower', scandir($dir)), true))) {
                    throw new RuntimeException('Destination conflicts with another module, directory or link.');
                }
                $dir = $next;
            }
            if (file_exists($dir)) {
                throw new RuntimeException('Destination directory already exists.');
            }
        }
        $prior = ModuleDiscovery::identity("$this->root/$source");
        $aliases = array_values(array_diff(array_unique([...($prior?->aliases ?? []), $old]), [$new]));
        $identity = ModuleIdentity::from(['uuid' => $prior?->uuid ?? $request['uuid'] ?? ModuleIdentity::uuid(), 'id' => $new, 'aliases' => $aliases]);
        $occupied = array_map('strtolower', [$new, ...$aliases]);
        foreach ($this->ids as $path => $id) {
            if ($path === $from) {
                continue;
            }
            $other = ModuleDiscovery::identity("$this->root/modules/$path");
            if ($other?->uuid === $identity->uuid || array_intersect($occupied, array_map('strtolower', [$id, ...($other?->aliases ?? [])]))) {
                throw new RuntimeException("ID, alias or UUID conflict with $path.");
            }
        }
        if ($prior && $old === $new && $from === $to) {
            throw new RuntimeException('Choose a different ID or destination.');
        }
        if (count(array_keys($this->ids, $old, true)) > 1) {
            throw new RuntimeException('Resolve the duplicate ID in Module details before renaming.');
        }
        $this->scan($from, $to, $old, $new);
        $this->change("$source/" . ModuleIdentity::FILE, $identity->json());
        if (is_file("$this->root/$source/" . ModulePath::QUALIFIED)) {
            $this->change("$source/" . ModulePath::QUALIFIED, null);
        }
        $this->blueprints($from, $to, $old, $new);
        $this->config($from, $to, $old, $new);
        $runtime = new Development($this->root);
        $args = ['old' => $old, 'new' => $new, 'owners' => array_values(array_unique([$old, ...($prior?->aliases ?? [])])), 'uuid' => $identity->uuid];
        $state = $runtime->run(['action' => 'previewRename', 'path' => $from] + $args, []);
        $plan = compact('source', 'target', 'state', 'args');
        ksort($this->hashes);
        ksort($this->files);
        $digest = hash('sha256', serialize([$plan, $this->hashes, $this->files]));
        if (!isset($request['apply'])) {
            return $plan + ['uuid' => $identity->uuid, 'apply' => $digest, 'files' => $this->files, 'before' => $this->before,
                'warnings' => array_keys($this->warnings)];
        }
        if (!hash_equals($digest, $request['apply']) || ($request['confirm'] ?? '') !== $new) {
            throw new RuntimeException('Preview changed or ID confirmation missing. Review again.');
        }
        return $this->apply($plan, static fn() => $runtime->run(['action' => 'verifyRename', 'path' => $to, 'expected' => $state] + $args, []));
    }

    private function read(string $path): ?string
    {
        $file = "$this->root/$path";
        for ($part = $file; $part !== $this->root; $part = dirname($part)) {
            if (is_link($part) || $part === dirname($part)) {
                throw new RuntimeException("Cannot follow a link at $path.");
            }
        }
        if (!file_exists($file)) {
            $this->hashes[$path] = null;
            return null;
        }
        if (!is_file($file) || filesize($file) > 4000000 || ($body = file_get_contents($file)) === false) {
            throw new RuntimeException("Cannot inspect $path (4 MB per source).");
        }
        $this->hashes[$path] = hash('sha256', $body);
        return $body;
    }

    private function change(string $path, ?string $next): void
    {
        $original = $this->read($path);
        if ($original === $next) {
            return;
        }
        $this->bytes += strlen($original ?? '') + strlen($next ?? '');
        if ($this->bytes > 12000000 || count($this->files) >= 500) {
            throw new RuntimeException('The refactor exceeds 500 files or 12 MB of changes.');
        }
        if ($next !== null && str_ends_with($path, '.php')) {
            (new ParserFactory())->createForHostVersion()->parse($next);
        }
        $this->before[$path] = $original;
        $this->files[$path] = $next;
    }

    private function scan(string $from, string $to, string $old, string $new): void
    {
        $ns = 'App\\Modules\\' . str_replace('/', '\\', $from);
        $nextNs = 'App\\Modules\\' . str_replace('/', '\\', $to);
        foreach (['modules','config','app','routes','tests','resources','src','templates'] as $root) {
            $folder = "$this->root/$root";
            if (!is_dir($folder) || is_link($folder)) {
                continue;
            }
            $tree = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS | FilesystemIterator::UNIX_PATHS), RecursiveIteratorIterator::SELF_FIRST);
            foreach ($tree as $file) {
                $path = substr($file->getPathname(), strlen($this->root) + 1);
                if ($file->isLink()) {
                    if (str_starts_with($path, "modules/$from/")) {
                        throw new RuntimeException("Remove the linked entry $path before moving.");
                    }
                    continue;
                }
                if (!$file->isFile() || !preg_match('/\.(php|twig|html|js|css)$/iD', $path)) {
                    continue;
                }
                $managed = preg_match('/\.(php|twig)$/D', $path) && is_file(substr($file->getPathname(), 0, -strlen($file->getExtension())) . 'studio.json');
                if ($root === 'templates' && !$managed) {
                    continue;
                }
                $body = $this->read($path);
                $next = $body;
                if ($ns !== $nextNs) {
                    foreach (['\\','\\\\'] as $separator) {
                        $sourceNs = str_replace('\\', $separator, $ns);
                        $destNs = str_replace('\\', $separator, $nextNs);
                        $next = preg_replace_callback('~(?<![a-zA-Z0-9_])' . preg_quote($sourceNs, '~') . '(?![a-zA-Z0-9_])~', static fn() => $destNs, $next);
                    }
                    $next = preg_replace_callback('~(?<![a-zA-Z0-9_])modules/' . preg_quote($from, '~') . '(?=/|[\'"])~', static fn() => "modules/$to", $next);
                }
                if ($old !== $new) {
                    $next = str_replace(["@$old/", "/assets/module/$old/"], ["@$new/", "/assets/module/$new/"], $next);
                    $next = preg_replace_callback(
                        '~(\b(?:requires|optionally|module|config|moduleEnabled|isEnabled|isDisabled|definition|context)\s*\(\s*[\'"])' . $old . '(?=[\'".])~',
                        static fn($m) => $m[1] . $new,
                        $next,
                    );
                    if (str_starts_with($path, "modules/$from/Tests/")) {
                        $next = str_replace(["->has('$old')", '->has("' . $old . '")'], ["->has('$new')", '->has("' . $new . '")'], $next);
                    }
                    if (preg_match('~(?<![A-Za-z0-9_])' . $old . '(?![A-Za-z0-9_])~', $next)) {
                        $this->warnings[$path] = true;
                    }
                }
                if ($managed) {
                    $this->syncDesign($path, $body, $next, $from, $to, $old, $new);
                }
                if ($body !== $next) {
                    if ($file->getFilename() === 'module.php') {
                        $next = Source::refreshRegistrations($body, $next);
                    }
                    $this->change($path, $next);
                }
            }
        }
    }

    private function syncDesign(string $path, string $body, string $next, string $from, string $to, string $old, string $new): void
    {
        $layout = substr($path, 0, strrpos($path, '.')) . '.studio.json';
        $raw = $this->read($layout);
        if ($raw === null) {
            return;
        }
        $meta = json_decode($raw, true, 32);
        if (($meta['hash'] ?? null) !== hash('sha256', $body) || !is_array($meta['design'] ?? null)) {
            return;
        }
        $before = $meta;
        $meta['hash'] = hash('sha256', $next);
        foreach (['extends', 'header', 'footer'] as $key) {
            $ref = $meta['design'][$key] ?? '';
            if (str_starts_with($ref, "@$old/")) {
                $meta['design'][$key] = "@$new/" . substr($ref, strlen($old) + 2);
            }
        }
        $update = static function (array &$blocks) use (&$update, $old, $new): void {
            foreach ($blocks as &$block) {
                $ref = $block['reference'] ?? '';
                if (str_starts_with($ref, "@$old/")) {
                    $block['reference'] = "@$new/" . substr($ref, strlen($old) + 2);
                }
                foreach ($block['slots'] ?? [] as $key=>$slot) {
                    if (str_starts_with($slot, "@$old/")) $block['slots'][$key] = "@$new/" . substr($slot, strlen($old)+2);
                }
                if (isset($block['children'])) {
                    $update($block['children']);
                }
                if (str_starts_with($block['url'] ?? '', "/assets/module/$old/")) {
                    $block['url'] = str_replace("/assets/module/$old/", "/assets/module/$new/", $block['url']);
                }
            }
        };
        if (isset($meta['design']['blocks'])) {
            $update($meta['design']['blocks']);
        }
        if (($meta['design']['sourceModule'] ?? null) === $from) {
            $meta['design']['sourceModule'] = $to;
        }
        $model = $meta['design']['model'] ?? '';
        if (str_starts_with($model, "$from/")) {
            $meta['design']['model'] = $to . substr($model, strlen($from));
        }
        if ($before !== $meta) {
            $this->change($layout, json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
        }
    }

    private function blueprints(string $from, string $to, string $old, string $new): void
    {
        foreach ($this->ids as $module => $id) {
            $path = "modules/$module/builder.json";
            $raw = $this->read($path);
            if ($raw === null) {
                continue;
            }
            $data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
            if (($data['format'] ?? null) !== 2) {
                continue;
            }
            $original = $data;
            if ($module === $from) {
                $data['module'] = $to;
                $data['moduleId'] = $new;
                $data['modelClass'] ??= $old;
            }
            foreach ($data['fields'] ?? [] as $i => $field) {
                if (($field['relation']['id'] ?? '') === $old) {
                    $data['fields'][$i]['relation']['id'] = $new;
                }
            }
            if (($data['pivotLink']['id'] ?? '') === $old) {
                $data['pivotLink']['id'] = $new;
            }
            foreach ($data['screen']['pages'] ?? [] as $key => $page) {
                if (str_starts_with($page['view'] ?? '', "@$old/")) {
                    $data['screen']['pages'][$key]['view'] = "@$new/" . substr($page['view'], strlen($old) + 2);
                }
            }
            foreach (['view', 'pageLayout'] as $key) {
                if (str_starts_with($data['screen'][$key] ?? '', "@$old/")) {
                    $data['screen'][$key] = "@$new/" . substr($data['screen'][$key], strlen($old) + 2);
                }
            }
            if (isset($data['requires'])) {
                $data['requires'] = preg_replace('/^' . $old . '(?=\s|$)/m', $new, $data['requires']);
            }
            foreach ($data['generated'] ?? [] as $relative => $hash) {
                $key = "modules/$module/$relative";
                if (isset($this->files[$key]) && hash('sha256', $this->before[$key]) === $hash) {
                    $data['generated'][$relative] = hash('sha256', $this->files[$key]);
                }
            }
            if ($data !== $original) {
                $this->change($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
            }
        }
    }

    private function config(string $from, string $to, string $old, string $new): void
    {
        if ($old !== $new) {
            $config = "config/$old.php";
            if ($this->read("config/$new.php") !== null) {
                throw new RuntimeException("Configuration for $new already exists.");
            }
            if (($body = $this->read($config)) !== null) {
                $this->change("config/$new.php", $this->files[$config] ?? $body);
                $this->change($config, null);
            }
            $switches = ModuleActivation::FILE;
            if (($body = $this->read($switches)) !== null) {
                $values = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
                if (array_key_exists($new, $values)) {
                    throw new RuntimeException("Activation setting for $new already exists.");
                }
                if (array_key_exists($old, $values)) {
                    $values[$new] = $values[$old];
                    unset($values[$old]);
                    $this->change($switches, json_encode($values, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
                }
            }
        }
        $file = 'config/modules.php';
        $body = $this->files[$file] ?? $this->read($file);
        $parent = dirname("modules/$to");
        $moving = dirname($from) !== dirname($to);
        if ($body === null) {
            if ($moving && $parent !== 'modules') {
                $this->change($file, "<?php\n\nreturn ['paths' => ['modules', 'modules/$to']];\n");
            }
            return;
        }
        $edits = [];
        $covered = !$moving;
        $array = null;
        foreach ((new ParserFactory())->createForHostVersion()->parse($body) ?? [] as $statement) {
            if (!$statement instanceof Node\Stmt\Return_ || !$statement->expr instanceof Node\Expr\Array_) {
                continue;
            }
            $array = $statement->expr;
            foreach ($array->items as $item) {
                $key = $item?->key;
                if (!$key instanceof Node\Scalar\String_ || !$item->value instanceof Node\Expr\Array_) {
                    continue;
                }
                foreach ($item->value->items as $entry) {
                    $literal = $entry?->value;
                    if (!$literal instanceof Node\Scalar\String_) {
                        continue;
                    }
                    if ($key->value === 'disabled' && $literal->value === $old) {
                        $edits[] = [$literal->getStartFilePos(), $literal->getEndFilePos() - $literal->getStartFilePos() + 1, var_export($new, true)];
                    }
                    if ($key->value === 'paths' && in_array(rtrim($literal->value, '/'), ['modules/**', $parent, "modules/$to"], true)) {
                        $covered = true;
                    }
                }
                if ($key->value === 'paths') {
                    $paths = $item->value;
                }
            }
        }
        if (!$covered) {
            if (!$array) {
                throw new RuntimeException('Add the destination parent to modules.paths before moving a module with dynamic configuration.');
            }
            $list = $paths ?? $array;
            $insert = isset($paths) ? "'modules/$to'" : "'paths' => ['modules', 'modules/$to']";
            $pos = $list->getStartFilePos() + (substr($body, $list->getStartFilePos(), 1) === '[' ? 1 : 6);
            $edits[] = [$pos, 0, $insert . ', '];
        }
        rsort($edits);
        foreach ($edits as [$pos,$length,$text]) {
            $body = substr_replace($body, $text, $pos, $length);
        }
        $this->change($file, $body);
    }

    private function directory(string $path, array &$created): void
    {
        if ($path === $this->root) {
            return;
        }
        if (dirname($path) === $path) {
            throw new RuntimeException('Expected a directory inside the project.');
        }
        $this->directory(dirname($path), $created);
        if (is_link($path)) {
            throw new RuntimeException("Linked folder $path.");
        }
        if (!is_dir($path)) {
            if (!mkdir($path, 0700)) {
                throw new RuntimeException("Cannot create $path.");
            }
            $created[] = $path;
        }
    }

    private function write(string $file, ?string $body, int $mode): void
    {
        if ($body === null) {
            if (file_exists($file) && !unlink($file)) {
                throw new RuntimeException("Cannot remove $file.");
            }
            return;
        }
        $tmp = $file . '.' . bin2hex(random_bytes(8)) . '.tmp';
        try {
            if (file_put_contents($tmp, $body) !== strlen($body) || !chmod($tmp, $mode) || !rename($tmp, $file)) {
                throw new RuntimeException("Cannot write $file.");
            }
        } finally {
            if (file_exists($tmp)) {
                unlink($tmp);
            }
        }
    }

    private function apply(array $plan, Closure $verify): array
    {
        $source = "$this->root/" . $plan['source'];
        $target = "$this->root/" . $plan['target'];
        $relative = 'system/Backups/studio/rename-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(5));
        $backup = "$this->root/$relative";
        $created = [];
        $this->directory($backup, $created);
        $created = $written = $cache = $modes = [];
        $moved = false;
        $lock = fopen(dirname($backup) . '/rename.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Another module rename is in progress.');
        }
        $this->write("$backup/restore.json", json_encode($plan + ['before' => $this->before], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), 0600);
        try {
            foreach ($this->hashes as $path => $expected) {
                $this->read($path);
                if ($this->hashes[$path] !== $expected) {
                    throw new RuntimeException("Source changed during preview: $path.");
                }
            }
            foreach (['config.php','modules.php','templates'] as $entry) {
                $path = "$this->root/system/Cache/$entry";
                if (!file_exists($path)) {
                    continue;
                }
                if (realpath($path) !== $path || !rename($path, "$backup/$entry")) {
                    throw new RuntimeException("Cannot invalidate $entry.");
                }
                $cache[$entry] = $path;
            }
            foreach ($this->files as $path => $body) {
                $file = "$this->root/$path";
                $this->directory(dirname($file), $created);
                $modes[$path] = is_file($file) ? fileperms($file) & 0777 : 0640;
                $this->write($file, $body, $modes[$path]);
                $written[] = $path;
            }
            if ($source !== $target) {
                $this->directory(dirname($target), $created);
                if (file_exists($target) || is_link($target) || !rename($source, $target)) {
                    throw new RuntimeException('Cannot move the module directory.');
                }
                $moved = true;
            }
            $verify();
        } catch (Throwable $error) {
            try {
                if ($moved && !rename($target, $source)) {
                    throw new RuntimeException('Cannot restore the original folder.');
                }
                foreach (array_reverse($written) as $path) {
                    $this->write("$this->root/$path", $this->before[$path], $modes[$path]);
                }
                foreach ($cache as $entry => $path) {
                    if (is_dir($path)) {
                        rename($path, "$backup/failed-$entry");
                    }
                    if (!rename("$backup/$entry", $path)) {
                        throw new RuntimeException("Cannot restore cache $entry.");
                    }
                }
                foreach (array_reverse($created) as $dir) {
                    @rmdir($dir);
                }
            } catch (Throwable $restore) {
                throw new RuntimeException("Recovery incomplete. See $relative. " . $restore->getMessage(), 0, $error);
            }
            throw new RuntimeException('Rename rolled back. ' . $error->getMessage(), 0, $error);
        }
        return ['backup' => $relative, 'id' => $plan['args']['new'], 'uuid' => $plan['args']['uuid']];
    }
}
