<?php

declare(strict_types=1);

use App\Engine\Config\DotEnv;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

trait ConfigProject
{
    private string $branch = '';
    private array $branches = [];
    private const PROFILES = ['local', 'testing', 'staging', 'production'];

    /** Only expose concrete array ranges. Never evaluate conditions, variables or calls. */
    private static function editableArrays(array $statements): array
    {
        $last = array_pop($statements);
        $expr = $last instanceof Stmt\Return_ ? $last->expr : null;
        $conditional = $last instanceof Stmt\If_ ? $last : end($statements);
        if ($conditional instanceof Stmt\If_ && !$conditional->elseifs && count($conditional->stmts) === 1
            && $conditional->stmts[0] instanceof Stmt\Return_) {
            $yes = $conditional->stmts[0]->expr;
            $no = $conditional->else?->stmts ?? [];
            $fallback = $conditional === $last && count($no) === 1 && $no[0] instanceof Stmt\Return_
                ? $no[0]->expr : (!$conditional->else ? $expr : null);
            if ($yes instanceof Expr\Array_ && $fallback instanceof Expr\Array_) {
                return ['If true' => $yes,'Otherwise' => $fallback];
            }
        }
        if ($expr instanceof Expr\Ternary && $expr->if instanceof Expr\Array_ && $expr->else instanceof Expr\Array_) {
            return ['If true' => $expr->if,'Otherwise' => $expr->else];
        }
        if ($expr instanceof Expr\FuncCall && $expr->name instanceof Node\Name
            && in_array($expr->name->toString(), ['array_merge','array_replace','array_replace_recursive'], true)) {
            $arg = $expr->args[array_key_last($expr->args)] ?? null;
            if (($arg->value ?? null) instanceof Expr\Array_ && !$arg->unpack) {
                return ['Final overrides' => $arg->value];
            }
        }
        if ($expr instanceof Expr\Variable && is_string($expr->name)) {
            $statement = end($statements);
            $assign = $statement instanceof Stmt\Expression ? $statement->expr : null;
            if ($assign instanceof Expr\Assign && $assign->var instanceof Expr\Variable
                && $assign->var->name === $expr->name && $assign->expr instanceof Expr\Array_) {
                return ['Assigned array' => $assign->expr];
            }
        }
        if ($expr instanceof Expr\Array_) {
            return ['Returned array' => $expr];
        }
        throw new RuntimeException('Choose a returned array, conditional array, assigned array or literal merge overrides.');
    }

    private static function profiles(string $root, array $input): array
    {
        $active = LocalSettings::read("$root/.env");
        $profiles = [];
        foreach (self::PROFILES as $name) {
            $source = LocalSettings::read("$root/.env.$name");
            $profiles[$name] = [
                'exists' => $source !== null, 'same' => $source !== null && $source === $active,
                'count' => count(DotEnv::parse($source ?? '')),
            ];
        }
        if ($input['operation'] === 'profiles') {
            return compact('profiles') + ['activeExists' => $active !== null];
        }
        $name = $input['profile'] ?? '';
        if (!in_array($name, self::PROFILES, true)) {
            throw new RuntimeException('Choose a profile.');
        }
        $path = "$root/.env.$name";
        $profile = LocalSettings::read($path);
        [$destination,$before,$next] = match ($input['mode'] ?? '') {
            'save' => [$path,$profile,$active],
            'empty' => [$path,$profile,$profile === null ? "APP_ENV=$name\n" : null],
            'activate' => ["$root/.env",$active,$profile],
            default => throw new RuntimeException('Choose a profile operation.'),
        };
        if ($next === null || $next === $before) {
            throw new RuntimeException('No profile changes available.');
        }
        $a = DotEnv::parse($before ?? '');
        $b = DotEnv::parse($next);
        $changes = [];
        foreach (array_keys($a + $b) as $key) {
            if (($a[$key] ?? null) === ($b[$key] ?? null)) {
                continue;
            }
            $changes[] = ['variable' => $key,'change' => !isset($a[$key]) ? 'Add' : (!isset($b[$key]) ? 'Remove' : 'Replace')];
        }
        $apply = hash('sha256', serialize([$destination,$before,$next]));
        if (!isset($input['apply'])) {
            return ['destination' => basename($destination)] + compact('changes', 'apply');
        }
        if (!hash_equals($apply, $input['apply'])) {
            throw new RuntimeException('Profile changed. Review again.');
        }
        return LocalSettings::save($root, $destination, $before, $next, basename($destination), true, 'profile');
    }

    /** Collect only variable names and dotted lookups, including calls inside computed expressions. */
    private static function lookups(string $source, array &$duplicates = []): array
    {
        try {
            $nodes = (new ParserFactory())->createForNewestSupportedVersion()->parse($source);
        } catch (Throwable) {
            throw new RuntimeException('Cannot parse the configuration.');
        }
        $matches = [];
        foreach ((new NodeFinder())->findInstanceOf($nodes, Expr::class) as $node) {
            if ($node instanceof Expr\Array_) {
                $seen = [];
                foreach ($node->items as $item) {
                    $key = $item?->key;
                    if (!$key instanceof Scalar\String_ && !$key instanceof Scalar\Int_) {
                        continue;
                    }
                    if (isset($seen[$key->value])) {
                        $duplicates[] = 'Duplicate key at lines ' . $seen[$key->value] . ' and ' . $key->getStartLine();
                    }
                    $seen[$key->value] = $key->getStartLine();
                }
            }
            $kind = null;
            if ($node instanceof Expr\ArrayDimFetch && $node->var instanceof Expr\Variable
                && in_array($node->var->name, ['_ENV','_SERVER'], true)) {
                $arg = $node->dim;
                $kind = 'Environment';
            } elseif ($node instanceof Expr\CallLike) {
                $arg = $node->args[0]->value ?? null;
                if ($node instanceof Expr\FuncCall && $node->name instanceof Node\Name) {
                    $kind = match (strtolower($node->name->toString())) {
                        'env','getenv' => 'Environment', 'config' => 'Config', default => null,
                    };
                } elseif ($node instanceof Expr\StaticCall && $node->class instanceof Node\Name
                    && in_array(strtolower($node->class->getLast()), ['env','config'], true)) {
                    $kind = strtolower($node->class->getLast()) === 'env' ? 'Environment' : 'Config';
                } elseif ($node instanceof Expr\MethodCall && $node->var instanceof Expr\Variable
                    && in_array($node->var->name, ['config','settings'], true) && $node->name instanceof Node\Identifier
                    && in_array($node->name->name, ['get','has','string','int','bool','float','array','strings'], true)) {
                    $kind = 'Config';
                }
            }
            if (!$kind || !$arg instanceof Scalar\String_) {
                continue;
            }
            $pattern = $kind === 'Environment' ? '~^[a-zA-Z_]\w{0,119}$~D' : '~^[\w/-]+(?:\.[\w-]+)+$~D';
            if (preg_match($pattern, $arg->value)) {
                $hasDefault = $node instanceof Expr\CallLike && isset($node->args[1]) && !($node instanceof Expr\FuncCall && strtolower($node->name->toString()) === 'getenv');
                $matches[] = [$kind,$arg,$hasDefault];
            }
        }
        return $matches;
    }

    private static function rewriteReference(string $source, array $input): string
    {
        $old = $input['from'];
        $new = $input['to'];
        if (!preg_match('~^[\w/-]+(?:\.[\w-]+)+$~D', $new) || $old === $new) {
            throw new RuntimeException('Enter a different dotted configuration path.');
        }
        $changes = [];
        foreach (self::lookups($source) as [$kind,$arg]) {
            if ($kind === 'Config' && ($arg->value === $old || str_starts_with($arg->value, $old . '.'))) {
                $changes[$arg->getStartFilePos()] = [strlen(self::slice($source, $arg)),var_export($new . substr($arg->value, strlen($old)), true)];
            }
        }
        if (!$changes) {
            throw new RuntimeException('No matching configuration calls.');
        }
        krsort($changes);
        foreach ($changes as $offset => [$length,$value]) {
            $source = substr_replace($source, $value, $offset, $length);
        }
        return $source;
    }

    private static function health(string $root, array $files, string $profile): array
    {
        if ($profile !== '' && !in_array($profile, self::PROFILES, true)) {
            throw new RuntimeException('Choose a profile.');
        }
        $env = LocalSettings::read("$root/.env" . ($profile ? ".$profile" : ''));
        if ($profile && $env === null) {
            throw new RuntimeException('Create this profile first.');
        }
        $values = DotEnv::parse($env ?? '');
        $issues = $dependencies = $paths = $leaves = $used = [];
        $availableProfiles = array_values(array_filter(self::PROFILES, static fn($name) =>
            is_file("$root/.env.$name") && !is_link("$root/.env.$name")));
        $bytes = 0;
        foreach ($files as $file) {
            try {
                $src = LocalSettings::read("$root/config/$file");
                if (($bytes += strlen($src)) > 10000000) {
                    throw new LengthException();
                }
                $duplicates = [];
                foreach (self::lookups($src, $duplicates) as [$kind,$arg,$fallback]) {
                    if ($kind === 'Config') {
                        $used[$arg->value] = true;
                    }
                    $dependencies[] = ['file' => $file,'line' => $arg->getStartLine(),'kind' => $kind,'name' => $arg->value,'fallback' => $fallback];
                }
                foreach ($duplicates as $message) {
                    $issues[] = [$file,$message];
                }
                $manager = new self();
                $schema = LocalSettings::read("$root/config/" . substr($file, 0, -4) . '.schema.json');
                $manager->parse($src);
                foreach ($manager->branches as $branch) {
                    $manager->branch = $branch;
                    $map = $manager->inspect($src);
                    foreach (self::errors($map, $schema) as $error) {
                        $issues[] = [$file,"$branch · $error"];
                    }
                    foreach ($map as $row) {
                        $path = substr($file, 0, -4) . '.' . implode('.', $row['path']);
                        $paths[$path] = true;
                        if (!in_array($row['type'], ['array','protected','expression'], true) && !($row['listItem'] ?? false)) {
                            $leaves[$path] = $file;
                        }
                        if ($file === 'database.php' && count($row['path']) === 3 && $row['path'][0] === 'connections' && $row['path'][2] === 'dsn') {
                            $connection = $manager->items[json_encode($row['path'], JSON_THROW_ON_ERROR)]->value;
                            if ($connection instanceof Scalar\String_) {
                                $driver = explode(':', $connection->value, 2)[0];
                                if (in_array($driver, ['mysql','pgsql','sqlite','sqlsrv'], true) && !in_array($driver, PDO::getAvailableDrivers(), true)) {
                                    $issues[] = [$file, "Install the $driver PDO driver for " . $row['path'][1] . '.'];
                                }
                            }
                        }
                        $value = isset($row['binding']) ? ($values[$row['binding']['name']] ?? null) : $row['value'];
                        if ($path === 'app.debug' && filter_var($value, FILTER_VALIDATE_BOOLEAN) && ($profile ?: ($values['APP_ENV'] ?? '')) === 'production') {
                            $issues[] = [$file,'Turn off debug for production.'];
                        }
                    }
                }
            } catch (LengthException) {
                throw new RuntimeException('Health scan exceeds 10 MB.');
            } catch (Throwable) {
                $issues[] = [$file,'Check PHP syntax, array structure and schema.'];
            }
        }
        foreach ($dependencies as &$dep) {
            $name = $dep['name'];
            $dep['status'] = $dep['kind'] === 'Environment'
                ? (($values[$name] ?? '') !== '' ? 'Defined' : ($dep['fallback'] ? 'Uses fallback' : 'Missing or empty'))
                : (isset($paths[$name]) ? 'Found' : 'Unresolved');
            if (in_array($dep['status'], ['Missing or empty','Unresolved'], true)) {
                $issues[] = [$dep['file'],$dep['status'] . ' · ' . $name . ' · line ' . $dep['line']];
            }
        }
        $unused = [];
        $limited = self::indexReferences($root, $used);
        foreach ($leaves as $path => $file) {
            $part = $path;
            do {
                if (isset($used[$part])) {
                    continue 2;
                }
                $dot = strrpos($part, '.');
                if ($dot === false) {
                    break;
                }
                $part = substr($part, 0, $dot);
            } while (str_contains($part, '.'));
            if (count($unused) >= 500) {
                $limited = true;
                break;
            }
            $unused[] = compact('file', 'path');
        }
        return compact('issues', 'dependencies', 'availableProfiles', 'unused', 'limited');
    }

    /** One bounded pass for all candidate keys, including reads of parent groups. */
    private static function indexReferences(string $root, array &$used): bool
    {
        $bytes = $count = 0;
        $limited = false;
        foreach (['modules','app','engine','templates','routes'] as $folder) {
            $dir = "$root/$folder";
            if (!is_dir($dir) || realpath($dir) !== $dir) {
                continue;
            }
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD);
            foreach ($files as $file) {
                if ($file->isLink() || !$file->isFile() || !in_array($file->getExtension(), ['php','twig'], true)) {
                    continue;
                }
                if (!$file->isReadable() || $file->getSize() > 500000) {
                    $limited = true;
                    continue;
                }
                if (++$count > 5000 || ($bytes += $file->getSize()) > 30000000) {
                    return true;
                }
                $text = file_get_contents($file->getPathname(), false, null, 0, 500001);
                if ($text === false) {
                    $limited = true;
                    continue;
                }
                preg_match_all('~[\x22\x27]([\w/-]+(?:\.[\w-]+)+)[\x22\x27]~', $text, $matches);
                foreach ($matches[1] as $key) {
                    $used[$key] = true;
                }
            }
        }
        return $limited;
    }

    private static function portableRows(string $source): array
    {
        $editor = new self();
        $rows = $editor->inspect($source);
        if ($editor->branches !== ['Returned array']) {
            throw new RuntimeException('Transfer a direct return array or restore the whole snapshot file.');
        }
        return array_values(array_filter($rows, static fn($r) => $r['path'] && !in_array($r['type'], ['protected','expression'], true)));
    }

    private static function selectedEntries(string $source, array $paths): array
    {
        $rows = self::portableRows($source);
        $keep = [];
        foreach ($paths as $path) {
            if (!is_array($path) || count($path) > 16) {
                throw new RuntimeException('Choose literal settings.');
            }
            while ($path) {
                $keep[json_encode($path, JSON_THROW_ON_ERROR)] = true;
                array_pop($path);
            }
        }
        return array_values(array_filter($rows, static fn($row) => isset($keep[json_encode($row['path'], JSON_THROW_ON_ERROR)])));
    }

    private static function snapshotDirectory(string $root, bool $create = false): string
    {
        foreach (['system','Backups','studio-snapshots'] as $segment) {
            LocalSettings::directory($root .= '/' . $segment, $create);
        }
        return $root;
    }

    private static function snapshotIndex(string $root, string $id): array
    {
        if (!preg_match('/^\d{8}-\d{6}-[a-f0-9]{12}$/D', $id)) {
            throw new RuntimeException('Invalid snapshot.');
        }
        $dir = self::snapshotDirectory($root) . '/' . $id;
        LocalSettings::directory($dir);
        $manifest = LocalSettings::read("$dir/index.json");
        if (!$manifest) {
            throw new RuntimeException('Snapshot missing or incomplete.');
        }
        return json_decode($manifest, true, 8, JSON_THROW_ON_ERROR);
    }

    private static function snapshotSource(string $root, string $id, string $file): string
    {
        $index = self::snapshotIndex($root, $id);
        $path = self::snapshotDirectory($root) . '/' . $id . '/' . hash('sha256', $file) . '.bak';
        $source = LocalSettings::read($path);
        if ($source === null || ($index[$file] ?? null) !== hash('sha256', $source)) {
            throw new RuntimeException('Snapshot file missing or modified.');
        }
        return $source;
    }

    private static function snapshot(string $root, array $files): array
    {
        if (!$files || count($files) > 1000) {
            throw new RuntimeException('Snapshot between 1 and 1000 files.');
        }
        $id = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(6));
        $dir = self::snapshotDirectory($root, true) . '/' . $id;
        if (!mkdir($dir, 0700)) {
            throw new RuntimeException('Cannot create a snapshot.');
        }
        $index = [];
        $write = static function (string $path, string $content): void {
            if (file_put_contents($path, $content) !== strlen($content) || !chmod($path, 0600)) {
                throw new RuntimeException('Snapshot write failed.');
            }
        };
        foreach ($files as $file) {
            $source = LocalSettings::read("$root/config/$file") ?? throw new RuntimeException('Reload the file list.');
            $index[$file] = hash('sha256', $source);
            $write($dir . '/' . hash('sha256', $file) . '.bak', $source);
        }
        $write("$dir/index.json", json_encode($index, JSON_THROW_ON_ERROR));
        return compact('id');
    }

    /** Probe only saved literal connections. Keep DSNs, credentials and PDO errors server-side. */
    private static function probe(string $root, array $input): array
    {
        $source = LocalSettings::read("$root/config/database.php");
        if (!$source || hash('sha256', $source) !== ($input['revision'] ?? '')) {
            throw new RuntimeException('Reload database.php.');
        }
        $manager = new self();
        $manager->branch = $input['branch'] ?? '';
        $manager->inspect($source);
        $values = [];
        foreach (['dsn','username','password'] as $key) {
            $id = json_encode(['connections',$input['connection'],$key], JSON_THROW_ON_ERROR);
            $node = $manager->items[$id]->value ?? null;
            if (!$node) {
                continue;
            }
            [$type,$value] = self::literal($node);
            if ($type === 'null') {
                continue;
            }
            if ($type !== 'string') {
                throw new RuntimeException('Only saved literal connections can be tested.');
            }
            $values[$key] = $value;
        }
        $dsn = $values['dsn'] ?? '';
        $driver = explode(':', $dsn, 2)[0];
        if (!in_array($driver, ['sqlite','mysql','pgsql','sqlsrv'], true)) {
            throw new RuntimeException('Choose a supported saved DSN.');
        }
        if (!in_array($driver, PDO::getAvailableDrivers(), true)) {
            throw new RuntimeException("Install the $driver PDO driver.");
        }
        $options = [];
        if ($driver === 'sqlite') {
            $file = substr($dsn, 7);
            if ($file !== ':memory:') {
                $path = realpath(str_starts_with($file, '/') ? $file : "$root/$file");
                if (!$path || !str_starts_with($path, "$root/") || !is_file($path)) {
                    throw new RuntimeException('Choose an existing SQLite file inside the project.');
                }
                $dsn = 'sqlite:' . $path;
                if (PHP_VERSION_ID >= 80400) {
                    $options[PDO\Sqlite::ATTR_OPEN_FLAGS] = PDO\Sqlite::OPEN_READONLY;
                } else {
                    $options[PDO::SQLITE_ATTR_OPEN_FLAGS] = PDO::SQLITE_OPEN_READONLY;
                }
            }
        } else {
            $patterns = [
                'mysql' => '~^mysql:host=[\w.:\[\]-]+;port=\d{1,5};dbname=[\w .-]+(?:;charset=utf8mb4)?$~D',
                'pgsql' => '~^pgsql:host=[\w.:\[\]-]+;port=\d{1,5};dbname=[\w .-]+$~D',
                'sqlsrv' => '~^sqlsrv:Server=[\w.:\[\]-]+,\d{1,5};Database=[\w .-]+(?:;TrustServerCertificate=1)?$~D',
            ];
            if (!preg_match($patterns[$driver], $dsn)) {
                throw new RuntimeException('Use a DSN generated by the connection builder.');
            }
            if ($driver === 'mysql') {
                $options[PDO::ATTR_TIMEOUT] = 4;
            } else {
                $dsn .= $driver === 'pgsql' ? ';connect_timeout=4' : ';LoginTimeout=4';
            }
        }
        $start = hrtime(true);
        try {
            $pdo = new PDO($dsn, $values['username'] ?? null, $values['password'] ?? null, $options);
            $pdo->query($driver === 'sqlite' ? 'PRAGMA schema_version' : 'SELECT 1')->fetchColumn();
        } catch (Throwable) {
            throw new RuntimeException('Connection failed. Check server availability, credentials and database permissions.');
        }
        return ['driver' => $driver,'ms' => round((hrtime(true) - $start) / 1e6, 1)];
    }

    private function projectAction(string $root, array $files, string $operation, array $input): array
    {
        if ($operation === 'profiles' || $operation === 'switchProfile') {
            return self::profiles($root, $input);
        }
        if ($operation === 'health') {
            return self::health($root, $files, $input['profile'] ?? '');
        }
        if ($operation === 'probe') {
            return self::probe($root, $input);
        }
        if ($operation === 'snapshot') {
            return self::snapshot($root, $files);
        }
        if ($operation === 'snapshotRows') {
            return ['entries' => self::portableRows(self::snapshotSource($root, $input['snapshot'], $input['file']))];
        }
        if ($operation === 'catalog') {
            $snapshots = [];
            foreach (array_reverse(glob(self::snapshotDirectory($root) . '/*/index.json') ?: []) as $path) {
                if (realpath($path) !== $path) {
                    continue;
                }
                $id = basename(dirname($path));
                $snapshots[$id] = array_keys(self::snapshotIndex($root, $id));
            }
            return compact('snapshots');
        }
        $configs = $skipped = [];
        $size = 0;
        foreach ($files as $file) {
            try {
                $entries = self::portableRows(LocalSettings::read("$root/config/$file"));
                if (!$entries) {
                    throw new RuntimeException();
                }
            } catch (Throwable) {
                $skipped[] = $file;
                continue;
            }
            $size += strlen(json_encode($entries, JSON_THROW_ON_ERROR));
            if ($size > 5000000) {
                throw new RuntimeException('Export smaller files individually.');
            }
            $configs[$file] = $entries;
        }
        return ['format' => 'studio-config-1'] + compact('configs','skipped');
    }
}
