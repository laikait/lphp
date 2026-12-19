<?php

declare(strict_types=1);

use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PhpParser\ParserFactory;

require_once __DIR__ . '/LocalSettings.php';
require_once __DIR__ . '/ConfigTools.php';
require_once __DIR__ . '/ConfigProject.php';

/** Source-only editor. Never load a configuration file into the Studio process. */
final class ConfigManager
{
    use ConfigTools, ConfigProject;

    private const FILE = '/^(?:[A-Za-z0-9_-]{1,48}\/){0,6}[a-zA-Z0-9_][a-zA-Z0-9_.-]{0,90}\.php$/D';
    private static function sensitiveString(string $value): bool
    {
        return (strlen($value) > 4096 || preg_match('~://[^/\s]+@|BEGIN .*PRIVATE KEY|^(?:mysql|pgsql|sqlsrv):~i', $value));
    }

    private const PRIVATE_KEY = '/pass(word|wd|phrase)?|secret|token|credential|private|salt|signature|key|dsn|username|auth|cookie|bearer|url|uri|webhook|certificate|pem/i';
    private array $rows = [];
    private array $targets = [];

    private function parse(string $source): Expr\Array_
    {
        if (!class_exists(ParserFactory::class)) {
            throw new RuntimeException('Install Composer development dependencies for config editing.');
        }
        try {
            $statements = (new ParserFactory())->createForNewestSupportedVersion()->parse($source);
            token_get_all($source, TOKEN_PARSE);
        } catch (Throwable) {
            throw new RuntimeException('The configuration source could not be parsed.');
        }
        $arrays = self::editableArrays($statements);
        $this->branches = array_keys($arrays);
        return $arrays[$this->branch ?: $this->branches[0]] ?? throw new RuntimeException('Reload the configuration branch.');
    }

    private static function literal(Expr $node): array
    {
        if ($node instanceof Scalar\String_ && mb_check_encoding($node->value, 'UTF-8')) {
            return ['string', $node->value];
        }
        if ($node instanceof Scalar\Int_ || $node instanceof Scalar\Float_) {
            if (is_finite($node->value)) {
                return [is_int($node->value) ? 'integer' : 'float', (string) $node->value];
            }
        }
        if ($node instanceof Expr\UnaryMinus) {
            [$type,$value] = self::literal($node->expr);
            if (in_array($type, ['integer','float'], true)) {
                return [$type, (string) (-$value)];
            }
        }
        if ($node instanceof Expr\ConstFetch) {
            $name = strtolower($node->name->toString());
            if (in_array($name, ['true','false'], true)) {
                return ['boolean',$name];
            }
            if ($name === 'null') {
                return ['null','null'];
            }
        }
        return ['expression',null];
    }

    private function scan(Expr\Array_ $array, array $path = []): void
    {
        if (count($array->items) > 2500 || count($path) > 16 || count($this->rows) > 2500) {
            throw new RuntimeException('Configuration is too large.');
        }
        $keys = [];
        foreach ($array->items as $item) {
            if (!$item || $item->unpack || $item->byRef) {
                return;
            }
            if ($item->key === null) {
                $keys[] = $item;
                continue;
            }
            if (!$item->key instanceof Scalar\String_ && !$item->key instanceof Scalar\Int_) {
                return;
            }
            $key = $item->key->value;
            if (isset($keys[$key])) {
                return;
            }
            $keys[$key] = $item;
        }
        $this->targets[json_encode($path, JSON_THROW_ON_ERROR)] = [$array,$keys];
        $list = array_is_list($keys) && !array_filter($keys, static fn($item) => $item->key !== null);
        $this->rows[] = ['path' => $path,'type' => 'array','value' => count($keys),'list' => $list];
        foreach ($keys as $key => $item) {
            $next = [...$path,(string) $key];
            $node = $item->value;
            $id = json_encode($next, JSON_THROW_ON_ERROR);
            $this->items[$id] = $item;
            $binding = self::binding($node);
            $meta = $binding ? ['binding'=>$binding] : [];
            if (preg_match(self::PRIVATE_KEY, (string) $key)) {
                $this->hidden[$id] = 'protected';
                $this->rows[] = ['path' => $next,'type' => 'protected','value' => null] + $meta;
                continue;
            }
            if ($node instanceof Expr\Array_) {
                $before = count($this->rows);
                $this->scan($node, $next);
                if ($before !== count($this->rows)) {
                    continue;
                }
            }
            [$type,$value] = self::literal($node);
            if ($type === 'string' && self::sensitiveString($value)) {
                $type = 'protected';
                $value = null;
            }
            if ($value === null) $this->hidden[$id] = $type;
            $this->rows[] = ['path' => $next,'type' => $type,'value' => $value, 'listItem' => $list] + $meta;
            if ($value !== null) {
                $this->targets[json_encode($next, JSON_THROW_ON_ERROR)] = [$node,$item];
            }
        }
    }

    private static function encode(string $type, string $value): string
    {
        return match (true) {
            $type === 'string' && strlen($value) <= 4096 && !str_contains($value, "\0") => var_export($value, true),
            $type === 'integer' && filter_var($value, FILTER_VALIDATE_INT) !== false => (string) (int) $value,
            $type === 'float' && is_numeric($value) && is_finite((float) $value) => var_export((float) $value, true),
            $type === 'boolean' && in_array($value, ['true','false'], true) => $value,
            $type === 'null' => 'null',
            $type === 'array' => '[]',
            default => throw new InvalidArgumentException('Enter a valid value of the selected type.'),
        };
    }

    private function edit(string $source, array $input, ?string $insert = null): string
    {
        $path = $input['path'];
        $id = json_encode($path, JSON_THROW_ON_ERROR);
        $operation = $input['operation'];
        $entry = $this->items[$id] ?? null;
        if (in_array($operation, ['replaceProtected','bind'], true)) {
            $key = end($path);
            if (!$path || ($operation === 'replaceProtected' && ($this->hidden[$id] ?? '') !== 'protected' && !preg_match(self::PRIVATE_KEY, $key))) {
                throw new RuntimeException('Choose a protected setting or an environment binding.');
            }
            $replacement = $operation === 'bind' ? self::encodeBinding($input) : self::encode('string', $input['value']);
            if ($entry && ($input['createOnly'] ?? false)) {
                throw new RuntimeException('This setting already exists. Choose Replace to update it.');
            }
            if ($operation === 'replaceProtected' && !preg_match(self::PRIVATE_KEY, $key) && !self::sensitiveString($input['value'])) {
                throw new RuntimeException('This replacement would be visible. Bind an environment variable instead.');
            }
            if (!$entry) {
                return $this->edit($source, ['operation'=>'add','path'=>array_slice($path,0,-1),'key'=>$key], $replacement);
            }
            $node = $entry->value;
            if ($node instanceof Expr\Array_) throw new RuntimeException('Choose a scalar setting.');
            return substr_replace($source, $replacement, $node->getStartFilePos(), strlen(self::slice($source,$node)));
        }
        if ($operation === 'expression' && $entry && ($this->hidden[$id] ?? '') === 'expression') {
            $expression = trim($input['value']);
            $test = '<?php return [' . $expression . '];';
            $parsed = (new self())->parse($test);
            if (count($parsed->items) !== 1 || !$parsed->items[0] || self::slice($test,$parsed->items[0]->value) !== $expression) {
                throw new RuntimeException('Enter one PHP expression.');
            }
            return substr_replace($source, $expression, $entry->value->getStartFilePos(), strlen(self::slice($source,$entry->value)));
        }
        if ($entry && in_array($operation, ['up','down'], true)) {
            return $this->moveItem($source,$path,$operation);
        }
        $target = $this->targets[$id] ?? null;
        if (!$target) throw new RuntimeException('Choose an editable setting.');
        [$node,$item] = $target;
        $start = $node->getStartFilePos();
        $end = $node->getEndFilePos() + 1;
        if (in_array($operation, ['append','add'], true) && $node instanceof Expr\Array_) {
            $append = $operation === 'append';
            $key = $input['key'] ?? '';
            if ($append && (!array_is_list($item) || array_filter($item, static fn($entry) => $entry->key !== null))) {
                throw new InvalidArgumentException('Only append to a sequential list.');
            }
            if (!$append && (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_.-]{0,99}$/D', $key) || isset($item[$key]) || ($insert === null && preg_match(self::PRIVATE_KEY, $key)))) {
                throw new InvalidArgumentException('Choose a new non-sensitive setting name.');
            }
            $value = $insert ?? self::encode($input['type'], $input['value']);
            $line = str_repeat('    ', count($path) + 1) . ($append ? '' : var_export($key, true) . ' => ') . $value . ',';
            $offset = $end - 1;
            $last = end($item);
            $prefix = substr($source, 0, $offset);
            if ($last) {
                $at = $last->getEndFilePos() + 1;
                $trailing = token_get_all('<?php ' . substr($source, $at, $offset - $at));
                if (!in_array(',', $trailing, true)) {
                    $prefix = substr_replace($prefix, ',', $at, 0);
                }
            }
            $eol = str_contains($source, "\r\n") ? "\r\n" : "\n";
            return rtrim($prefix) . $eol . $line . $eol . str_repeat('    ', count($path)) . substr($source, $offset);
        }
        if ($node instanceof Expr\Array_) {
            if (!$entry || !in_array($operation, ['duplicate','rename','remove'], true)) {
                throw new RuntimeException('Select a literal value.');
            }
            $item = $entry;
        }
        if (in_array($operation, ['rename','duplicate'], true)) {
            $parent = array_slice($path, 0, -1);
            $key = $input['key'];
            if (!$item->key instanceof Scalar\String_ || is_numeric($item->key->value)
                || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_.-]{0,99}$/D', $key) || preg_match(self::PRIVATE_KEY, $key)
                || isset($this->targets[json_encode($parent, JSON_THROW_ON_ERROR)][1][$key])) {
                throw new RuntimeException('Choose an unused non-sensitive setting name.');
            }
            if ($operation === 'duplicate') {
                return $this->edit($source, ['operation'=>'add','path'=>$parent,'key'=>$key], self::slice($source,$node));
            }
            return substr_replace($source, var_export($key, true), $item->key->getStartFilePos(), $item->key->getEndFilePos() + 1 - $item->key->getStartFilePos());
        }
        if ($operation === 'remove') {
            $parent = $this->targets[json_encode(array_slice($path, 0, -1), JSON_THROW_ON_ERROR)][1];
            $implicit = $item->key === null && array_is_list($parent) && !array_filter($parent, static fn($entry) => $entry->key !== null);
            if (!$implicit && (!$item->key instanceof Scalar\String_ || is_numeric($item->key->value))) {
                throw new RuntimeException('Only named settings can be removed.');
            }
            $start = $item->getStartFilePos();
            if (preg_match('/^\s*,/', substr($source, $end), $match)) {
                $end += strlen($match[0]);
            }
            $value = '';
        } elseif ($operation === 'set') {
            $value = self::encode($input['type'], $input['value']);
        } else {
            throw new RuntimeException('Choose a supported config change.');
        }
        return substr_replace($source, $value, $start, $end - $start);
    }

    private function inspect(string $source): array
    {
        $this->items = $this->hidden = $this->rows = $this->targets = [];
        $this->scan($this->parse($source));
        if (!$this->rows) {
            throw new RuntimeException('Dynamic keys, duplicates and unpacked arrays need source editing.');
        }
        $map = [];
        foreach ($this->rows as $row) {
            $map[json_encode($row['path'], JSON_THROW_ON_ERROR)] = $row;
        }
        return $map;
    }

    private static function errors(array $map, ?string $schema): array
    {
        if ($schema === null) {
            return [];
        }
        $rules = json_decode($schema, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($rules)) {
            throw new RuntimeException('Expected a settings schema.');
        }
        $errors = [];
        foreach ($rules as $name => $rule) {
            $row = $map[json_encode(explode('.', (string) $name), JSON_THROW_ON_ERROR)] ?? null;
            if (!is_array($rule) || !in_array($rule['type'] ?? '', ['integer','string','boolean','array','null','float'], true)
                || (isset($rule['choices']) && (!is_array($rule['choices']) || !array_is_list($rule['choices'])))) {
                throw new RuntimeException("Invalid schema for $name.");
            }
            if (!$row) {
                if ($rule['required'] ?? true) {
                    $errors[] = "$name is missing";
                }
                continue;
            }
            $actual = $row['binding']['type'] ?? $row['type'];
            if ($actual !== $rule['type']) {
                $errors[] = "$name needs type " . $rule['type'];
            } elseif (isset($row['binding'])) {
                continue;
            } elseif (in_array($row['type'], ['integer','float'], true) && ($row['value'] < ($rule['min'] ?? -INF) || $row['value'] > ($rule['max'] ?? INF))) {
                $errors[] = "$name is out of range";
            } elseif (isset($rule['choices']) && !in_array($row['value'], $rule['choices'], true)) {
                $errors[] = "$name needs a listed choice";
            }
        }
        return $errors;
    }

    public static function files(string $dir): array
    {
        $files = [];
        if (!LocalSettings::directory($dir)) {
            return [];
        }
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        $iterator->setMaxDepth(6);
        foreach ($iterator as $entry) {
            $file = substr($entry->getPathname(), strlen($dir) + 1);
            if (!$entry->isLink() && $entry->isFile() && preg_match(self::FILE, $file)) {
                $files[] = $file;
            }
        }
        sort($files);
        return $files;
    }

    private ?array $prepared = null;

    private function changeSet(string $root, array $input): array
    {
        $rollback = $input['operation'] === 'rollback';
        $plans = $rollback ? SettingsHistory::rollbackPlans($root, $input['id']) : ($input['plans'] ?? []);
        if (!is_array($plans) || !array_is_list($plans) || !$plans || count($plans) > 25) {
            throw new RuntimeException('Review between one and 25 files.');
        }
        $writes = $diff = $hashes = $warnings = [];
        foreach ($plans as $plan) {
            $file = $plan['file'] ?? '';
            if (!is_string($file) || isset($writes[$file])) throw new RuntimeException('Review each file once.');
            if (!$rollback) {
                $steps = $plan['steps'] ?? [];
                if (!is_array($steps) || !array_is_list($steps) || !$steps) throw new RuntimeException('Choose queued edits.');
                foreach ($steps as $step) {
                    if (($step['operation'] ?? '') !== 'set') throw new RuntimeException('Queue literal edits only.');
                }
                $plan = ['operation'=>'batch','file'=>$file,'revision'=>$plan['revision'] ?? '',
                    'branch'=>$plan['branch'] ?? '', 'steps'=>$steps];
            }
            $manager = new self();
            $review = $manager->handle($root,$plan);
            $writes[$file] = $manager->prepared;
            $hashes[$file] = $review['apply'];
            foreach ($review['diff'] as $row) $diff[] = ['file'=>$file]+$row;
            foreach ($review['warnings'] as $warning) $warnings[] = $file.' · '.$warning;
        }
        $apply = hash('sha256',serialize([$input['operation'],$input['id'] ?? null,$hashes]));
        if (!isset($input['apply'])) return compact('apply','diff','warnings');
        if (!hash_equals($apply,$input['apply'])) throw new RuntimeException('Review the current files again.');
        return ['saved'=>array_key_first($writes)] + SettingsHistory::commit($root,array_values($writes),$input['operation']);
    }

    public function handle(string $root, array $input): array
    {
        $dir = "$root/config";
        $files = self::files($dir);
        $this->branch = $input['branch'] ?? '';
        $operation = $input['operation'] ?? '';
        if ($operation === 'timeline') return SettingsHistory::timeline($root, max(0,(int)($input['offset'] ?? 0)));
        if (in_array($operation, ['changeSet','rollback'],true)) return $this->changeSet($root,$input);
        if (in_array($operation, ['health','profiles','switchProfile','snapshot','catalog','bundle','snapshotRows','probe'], true)) {
            return $this->projectAction($root, $files, $operation, $input);
        }
        $cache = "$root/system/Cache/config.php";
        $cached = is_file($cache) && realpath($cache) === $cache;
        if (($input['operation'] ?? '') === 'clearCache') {
            if (!$cached || !unlink($cache)) {
                throw new RuntimeException('No local configuration cache to clear.');
            }
            return ['cached' => false];
        }
        if (!isset($input['file'])) {
            $cacheTime = $cached ? filemtime($cache) : null;
            $stale = false;
            if ($cached) {
                foreach (array_merge(["$root/.env"], array_map(fn($file) => "$dir/$file", $files)) as $path) {
                    if (is_file($path) && realpath($path) === $path && filemtime($path) > $cacheTime) {
                        $stale = true;
                        break;
                    }
                }
            }
            return compact('files', 'cached', 'cacheTime', 'stale') + ['drivers'=>PDO::getAvailableDrivers()];
        }
        $file = $input['file'];
        $op = $input['operation'] ?? null;
        $create = in_array($op, ['create','createBatch','createImport','recover'], true);
        if (!preg_match(self::FILE, $file) || (!$create && !in_array($file, $files, true))) {
            throw new RuntimeException('Choose a local config file.');
        }
        $path = "$dir/$file";
        $folders = explode('/', $file);
        array_pop($folders);
        $folder = $dir;
        foreach ($folders as $part) {
            LocalSettings::directory($folder .= '/' . $part);
        }
        $source = LocalSettings::read($path);
        if ($create !== ($source === null)) {
            throw new RuntimeException('Configuration changed. Reload before editing.');
        }
        $revision = hash('sha256', $source ?? '');
        $before = $this->inspect($source ?? "<?php return [];");
        $schema = LocalSettings::read(substr($path, 0, -4) . '.schema.json');
        $suffix = str_contains($file, '/') ? hash('sha256', $file) . '-' . basename($file) : $file;
        $backup = "$root/system/Backups/studio-config";
        $history = [];
        if (LocalSettings::directory($backup)) {
            foreach (glob("$backup/*-$suffix.bak") ?: [] as $old) {
                if (realpath($old) === $old && preg_match('/^\d{8}-\d{6}(?:-\d{6})?-[a-f0-9]{16}-' . preg_quote($suffix, '/') . '\.bak$/D', basename($old))) {
                    $history[] = basename($old);
                }
            }
            rsort($history);
        }
        if ($op === 'usages') return self::references($root,$file,$input['path'] ?? []);
        if (!$op) {
            return ['branches'=>$this->branches,'selectedBranch'=>$this->branch,'rules'=>$schema === null ? [] : json_decode($schema,true,16,JSON_THROW_ON_ERROR),'rows' => $this->rows,'revision' => $revision,'history' => $history,'schema' => $schema !== null,'errors' => self::errors($before, $schema)];
        }
        if (!$create && ($input['revision'] ?? '') !== $revision) {
            throw new RuntimeException('Configuration changed. Reload before editing.');
        }
        if ($op === 'source') return ['source'=>$this->sourceEditor($source,null)];
        if ($op === 'schema' || $op === 'saveSchema') {
            if ($op === 'saveSchema') {
                $rules = $input['rules'];
                if (!is_array($rules) || count($rules)>2500) throw new RuntimeException('Enter a schema object.');
                foreach ($rules as $key => $rule) {
                    if (!is_array($rule) || !preg_match('/^[A-Za-z0-9_.-]+$/D', $key)
                        || (isset($rule['required']) && !is_bool($rule['required']))
                        || (isset($rule['help']) && !is_string($rule['help']))
                        || (isset($rule['choices']) && (!is_array($rule['choices']) || !array_is_list($rule['choices'])))
                        || (isset($rule['min']) && !is_numeric($rule['min']))
                        || (isset($rule['max']) && !is_numeric($rule['max']))
                        || ($rule['min'] ?? -INF) > ($rule['max'] ?? INF)) {
                        throw new RuntimeException('Invalid schema rule for ' . $key);
                    }
                }
            } else {
                if ($schema !== null) {
                    throw new RuntimeException('This configuration already has a schema.');
                }
                $rules = [];
                foreach ($before as $row) {
                    $parts = $row['path'];
                    if (!$parts || in_array($row['type'], ['expression','protected'], true)
                        || array_filter($parts, static fn($key) => !preg_match('/^[a-zA-Z_][a-zA-Z0-9_-]*$/D', $key))) {
                        continue;
                    }
                    $rules[implode('.', $parts)] = ['type' => $row['type'],'required' => true];
                }
                if (!$rules) {
                    throw new RuntimeException('Add named literal settings before generating a schema.');
                }
            }
            $json = json_encode((object)$rules, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
            if (strlen($json) > 500000) {
                throw new RuntimeException('Schema is too large.');
            }
            $violations = self::errors($before, $json);
            if ($violations) throw new RuntimeException(implode(', ', $violations));
            $apply = hash('sha256', serialize(['schema',$file,$revision,$schema,$json]));
            if (!isset($input['apply'])) {
                return ['apply' => $apply,'schemaPreview' => $json,'diff' => []];
            }
            if (!hash_equals($apply, $input['apply'])) {
                throw new RuntimeException('Review the schema again.');
            }
            $schemaPath = substr($path, 0, -4) . '.schema.json';
            return ['saved' => $file] + LocalSettings::save($root, $schemaPath, $schema, $json, basename($schemaPath), false, 'schema');
        }
        $masked = $this->maskedChanges($source ?? '');
        if ($op === 'rewriteReference') {
            $next = self::rewriteReference($source, $input);
        } elseif (in_array($op, ['recover','snapshotRestore'], true)) {
            $next = self::snapshotSource($root, $input['snapshot'], $file);
            if (isset($input['paths'])) {
                $entries = self::selectedEntries($next, $input['paths']);
                $next = $this->importValues($source ?? '<?php return [];', $entries);
            }
        } elseif ($op === 'saveSource') {
            if (!is_string($input['source'] ?? null)) throw new RuntimeException('Provide PHP source.');
            $next = $this->sourceEditor($source, $input['source']);
        } elseif ($op === 'import' || $op === 'createImport') {
            $next = $this->importValues($source ?? "<?php\nreturn [];\n",$input['entries']);
        } elseif ($op === 'create') {
            $next = "<?php\n\ndeclare(strict_types=1);\n\nreturn [];\n";
        } elseif ($op === 'restore') {
            if (!in_array($input['backup'], $history, true)) {
                throw new RuntimeException('Select a backup of this file.');
            }
            $next = LocalSettings::read($backup . '/' . $input['backup']);
        } else {
            $steps = in_array($op,['batch','createBatch'],true) ? $input['steps'] : [$input];
            if (!is_array($steps) || !count($steps) || count($steps) > 50) {
                throw new RuntimeException('Review between one and 50 changes.');
            }
            $next = $source ?? '<?php return [];';
            foreach ($steps as $step) {
                $next = $this->edit($next, $step);
                if (strlen($next) > 500000) {
                    throw new RuntimeException('Keep configuration under 500 KB.');
                }
                $this->inspect($next);
            }
        }
        if (strlen($next) > 500000) throw new RuntimeException('Keep configuration under 500 KB.');
        if ($next === $source) {
            throw new RuntimeException('No configuration change.');
        }
        if (in_array($op, ['restore','snapshotRestore'], true) && !isset($input['paths'])) $this->branch = '';
        $after = $this->inspect($next);
        $errors = self::errors($after, $schema);
        if ($errors) {
            throw new RuntimeException(implode(', ', $errors));
        }
        $apply = hash('sha256', serialize([$file,$revision,$next,$schema,$this->branch]));
        if (!isset($input['apply'])) {
            $this->prepared = compact('path','source','next','suffix');
            $updated = $this->maskedChanges($next);
            $diff = [];
            foreach ($before + $after as $key => $row) {
                if (($before[$key] ?? null) !== ($after[$key] ?? null) || ($masked[$key] ?? null) !== ($updated[$key] ?? null)) {
                    $diff[] = ['path' => $row['path'],'before' => $before[$key] ?? null,'after' => $after[$key] ?? null];
                }
            }
            $warnings = [];
            foreach ($diff as $change) {
                if ($change['before'] && (!$change['after'] || $change['before']['type'] !== $change['after']['type'])) {
                    $warnings[] = implode('.', $change['path']);
                }
            }
            return compact('apply', 'diff','warnings');
        }
        if (!hash_equals($apply, $input['apply'])) {
            throw new RuntimeException('Review the current change again.');
        }
        LocalSettings::directory($dir, true);
        $folder = $dir;
        foreach ($folders as $part) {
            LocalSettings::directory($folder .= '/' . $part,true);
        }
        return ['saved' => $file] + LocalSettings::save($root,$path,$source,$next,$suffix,false,$op);
    }
}
