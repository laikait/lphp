<?php

declare(strict_types=1);

use App\Engine\Auth\Capability;
use App\Engine\Auth\Role;
use App\Engine\Developer\ModuleScaffold;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

/** Source transformations only operate on literal declarations. Never include a project file. */
final class Source
{
    private static function parse(string $text): array
    {
        if (!class_exists(ParserFactory::class)) {
            throw new RuntimeException('Install Composer development dependencies for PHP parsing.');
        }
        return (new ParserFactory())->createForHostVersion()->parse($text) ?? [];
    }

    public static function metadata(string $entry, array $input): string
    {
        $id = $input['moduleId'];
        $version = $input['version'] ?? '0.1.0';
        \App\Engine\Module\Version::parse($version);
        $entry = str_replace("->version('0.1.0')", '->version(' . var_export($version, true) . ')', $entry);
        if (!empty($input['description'])) {
            $entry = str_replace("'TODO: describe $id.'", var_export($input['description'], true), $entry);
        }
        $required = [];
        foreach (explode("\n", $input['requires'] ?? '') as $line) {
            if (trim($line) === '') {
                continue;
            }
            [$name, $constraint] = array_pad(preg_split('/\s+/', trim($line), 2), 2, '*');
            if ($name === $id || isset($required[$name]) || !preg_match('/^[A-Z][A-Za-z0-9_]*$/D', $name)) {
                throw new InvalidArgumentException("Invalid or duplicate dependency $name.");
            }
            \App\Engine\Module\VersionConstraint::parse($constraint);
            $required[$name] = "    \$module->requires('$name', " . var_export($constraint, true) . ');';
        }
        return $required ? self::append($entry, implode("\n", $required)) : $entry;
    }

    private static function declaration(string $entry): Node\Expr\Closure
    {
        foreach (self::parse($entry) as $stmt) {
            if ($stmt instanceof Node\Stmt\Return_ && $stmt->expr instanceof Node\Expr\Closure
                && is_string($stmt->expr->params[0]->var->name ?? null)) {
                return $stmt->expr;
            }
        }
        throw new RuntimeException('Automatic editing needs a returned closure with a module parameter.');
    }

    public static function append(string $entry, string $block): string
    {
        $closure = self::declaration($entry);
        $param = $closure->params[0]->var->name;
        $block = preg_replace_callback('/^    \$module->/m', static fn() => '    $' . $param . '->', $block);
        return substr_replace($entry, "\n$block\n", $closure->getEndFilePos(), 0);
    }

    public static function dependency(string $text, string $target, string $constraint, bool $remove): string
    {
        if (!\App\Engine\Module\Dependency::isValidId($target)) {
            throw new InvalidArgumentException('Choose a valid dependency ID.');
        }
        \App\Engine\Module\VersionConstraint::parse($constraint);
        $closure = self::declaration($text);
        $method = "requires('$target', " . var_export($constraint, true) . ')';
        foreach ($closure->stmts as $statement) {
            if (!$statement instanceof Node\Stmt\Expression) {
                continue;
            }
            $call = $statement->expr;
            while ($call instanceof Node\Expr\MethodCall) {
                $root = $call->var;
                while ($root instanceof Node\Expr\MethodCall) {
                    $root = $root->var;
                }
                $arg = $call->args[0]->value ?? null;
                if ($root instanceof Node\Expr\Variable && $root->name === $closure->params[0]->var->name
                    && $call->name instanceof Node\Identifier && $call->name->name === 'requires'
                    && $arg instanceof Node\Scalar\String_ && $arg->value === $target) {
                    if (isset($call->args[1]) && !$call->args[1]->value instanceof Node\Scalar\String_) {
                        throw new RuntimeException('Edit dynamic dependencies in the source editor.');
                    }
                    $start = $call->var->getEndFilePos() + 1;
                    $end = $call->getEndFilePos();
                    if ($remove && $call === $statement->expr && $call->var === $root) {
                        $start = $statement->getStartFilePos();
                        $end = $statement->getEndFilePos();
                    }
                    return substr_replace($text, $remove ? '' : "->$method", $start, $end - $start + 1);
                }
                $call = $call->var;
            }
        }
        if ($remove || isset(Packages::metadata($text)['dependencies'][$target])) {
            throw new RuntimeException('Edit this declaration in the source editor.');
        }
        return self::append($text, "    \$module->$method;");
    }

    public static function properties(string $entry, ?array $values = null): array|string
    {
        $closure = self::declaration($entry);
        $nodes = [];
        foreach ($closure->stmts as $statement) {
            if (!$statement instanceof Node\Stmt\Expression) {
                continue;
            }
            $call = $statement->expr;
            $chain = [];
            while ($call instanceof Node\Expr\MethodCall) {
                $chain[] = $call;
                $call = $call->var;
            }
            if (!$call instanceof Node\Expr\Variable || $call->name !== $closure->params[0]->var->name) {
                continue;
            }
            foreach (array_reverse($chain) as $method) {
                if (!$method->name instanceof Node\Identifier) {
                    break;
                }
                $key = $method->name->name;
                if (!in_array($key, ['name','version','description'], true)) {
                    break;
                }
                $literal = $method->args[0]->value ?? null;
                $nodes[$key] = !array_key_exists($key, $nodes) && $literal instanceof Node\Scalar\String_ ? $literal : null;
            }
        }
        $nodes = array_filter($nodes);
        if ($values === null) {
            return array_map(static fn($node) => $node->value, $nodes);
        }
        if (array_diff_key($values, $nodes)) {
            throw new RuntimeException('Only unambiguous literal properties are editable.');
        }
        uasort($nodes, static fn($a, $b) => $b->getStartFilePos() <=> $a->getStartFilePos());
        foreach ($nodes as $key => $node) {
            if (!array_key_exists($key, $values) || $values[$key] === $node->value) {
                continue;
            }
            $value = $values[$key];
            if (!is_string($value) || ($key === 'name' && trim($value) === '')) {
                throw new InvalidArgumentException("Invalid $key.");
            }
            if ($key === 'version') {
                \App\Engine\Module\Version::parse($value);
            }
            $start = $node->getStartFilePos();
            $entry = substr_replace($entry, var_export($value, true), $start, $node->getEndFilePos() - $start + 1);
        }
        return $entry;
    }

    public static function updateFields(string $actual, string $old, string $new): string
    {
        $constant = static function (string $text): Node {
            foreach ((new NodeFinder())->findInstanceOf(self::parse($text), Node\Stmt\ClassConst::class) as $statement) {
                foreach ($statement->consts as $const) {
                    if ($const->name->name === 'FIELDS') {
                        return $const->value;
                    }
                }
            }
            throw new RuntimeException('Missing generated FIELDS constant.');
        };
        $value = static fn($text, $node) => substr($text, $node->getStartFilePos(), $node->getEndFilePos() - $node->getStartFilePos() + 1);
        $node = $constant($actual);
        if ($value($actual, $node) !== $value($old, $constant($old))) {
            throw new RuntimeException('Conflict in Http/Records.php. The generated FIELDS constant was edited.');
        }
        return substr_replace($actual, $value($new, $constant($new)), $node->getStartFilePos(), strlen($value($actual, $node)));
    }

    public static function updateConstructor(string $actual, string $before, string $after): string
    {
        $constructor = static function (string $text): string {
            foreach ((new NodeFinder())->findInstanceOf(self::parse($text), Node\Stmt\ClassMethod::class) as $node) {
                if ($node->name->name === '__construct') {
                    return substr($text, $node->getStartFilePos(), $node->getEndFilePos() - $node->getStartFilePos() + 1);
                }
            }
            throw new RuntimeException('Missing model constructor.');
        };
        $old = $constructor($before);
        if ($constructor($actual) !== $old || substr_count($actual, $old) !== 1) {
            throw new RuntimeException('Conflict in the generated model constructor.');
        }
        return str_replace($old, $constructor($after), $actual);
    }

    public static function translations(string $text): array
    {
        foreach (self::parse($text) as $stmt) {
            if (!$stmt instanceof Node\Stmt\Return_ || !$stmt->expr instanceof Node\Expr\Array_) {
                continue;
            }
            $values = [];
            foreach ($stmt->expr->items as $item) {
                if (!$item->key instanceof Node\Scalar\String_ || !$item->value instanceof Node\Scalar\String_) {
                    throw new RuntimeException('Use the source editor for nested or dynamic translations.');
                }
                $values[$item->key->value] = $item->value->value;
            }
            return $values;
        }
        throw new RuntimeException('Expected a translation array.');
    }

    private const REGISTRATION = '~^    // Studio route ([a-zA-Z][\w.-]*) ([a-f0-9]{64})\R(.*?)\R    // End Studio route$~ms';

    public static function refreshRegistrations(string $before, string $after): string
    {
        $managed = self::registrations($before);
        return preg_replace_callback(self::REGISTRATION, static function ($match) use ($managed) {
            if (!isset($managed[$match[1]]) || !str_contains($managed[$match[1]], $match[2])) {
                return $match[0];
            }
            return substr_replace($match[0], hash('sha256', $match[3]), strpos($match[0], $match[2]), 64);
        }, $after);
    }

    public static function registrations(string $entry): array
    {
        $routes = [];
        preg_match_all(self::REGISTRATION, $entry, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            if (hash('sha256', $match[3]) === $match[2]) {
                $routes[$match[1]] = $match[0];
            }
        }
        return $routes;
    }

    public static function orderRoutes(string $entry, array $names): string
    {
        $routes = self::registrations($entry);
        if (!array_is_list($names) || count($names) < 2 || count($names) !== count($routes)
            || array_diff(array_keys($routes), $names) || array_diff($names, array_keys($routes))) {
            throw new InvalidArgumentException('Refresh the list and keep every managed route exactly once.');
        }
        $position = 0;
        $output = preg_replace_callback(self::REGISTRATION, static function ($match) use ($routes, $names, &$position) {
            if (($routes[$match[1]] ?? null) !== $match[0] || !isset($names[$position])) {
                throw new RuntimeException('Review duplicate or hand-edited route blocks before reordering.');
            }
            return $routes[$names[$position++]];
        }, $entry);
        if ($position !== count($names) || $output === null) throw new RuntimeException('Route order changed.');
        return $output;
    }

    public static function component(array $input, Changes $changes, string $ns): array
    {
        $entry = $changes->read('module.php');
        $id = $input['moduleId'];
        $kind = $input['kind'];
        if ($kind === 'translation') {
            $lang = $input['locale'];
            if (!ModuleScaffold::validName('lang', $lang)) {
                throw new InvalidArgumentException('Invalid locale.');
            }
            $file = "lang/$lang.php";
            $old = $changes->read($file) ?? "<?php\n\ndeclare(strict_types=1);\n\nreturn [];\n";
            self::translations($old);
            $values = $input['values'];
            foreach ($values as $key => $value) {
                if (!is_string($value) || !is_string($key) || $key === '') {
                    throw new InvalidArgumentException('Provide translation keys and strings.');
                }
            }
            foreach (self::parse($old) as $stmt) {
                if ($stmt instanceof Node\Stmt\Return_) {
                    $array = $stmt->expr;
                    return [$file => substr_replace($old, var_export($values, true), $array->getStartFilePos(), $array->getEndFilePos() - $array->getStartFilePos() + 1)];
                }
            }
        }
        if ($kind === 'permission') {
            if (isset($input['grants'])) {
                $role = new Role($input['role'], array_values(array_unique($input['grants'])), array_values(array_unique($input['inherits'] ?? [])));
                if (!empty($input['editRole'])) {
                    $calls = (new NodeFinder())->findInstanceOf(self::parse($entry), Node\Expr\MethodCall::class);
                    $matches = [];
                    foreach ($calls as $call) {
                        if (!$call->var instanceof Node\Expr\Variable || $call->var->name !== 'access'
                            || !$call->name instanceof Node\Identifier || $call->name->name !== 'role'
                            || !(($call->args[0]->value ?? null) instanceof Node\Scalar\String_)
                            || $call->args[0]->value->value !== $role->name) continue;
                        $values = $call->args[1]->value ?? null;
                        if (!$values instanceof Node\Expr\Array_ || $call->args[1]->name !== null) continue;
                        $literal = [];
                        foreach ($values->items as $item) {
                            if (!$item || $item->unpack || !$item->value instanceof Node\Scalar\String_) continue 2;
                            if ($item->key && (!$item->key instanceof Node\Scalar\Int_ || $item->key->value !== count($literal))) continue 2;
                            $literal[] = $item->value->value;
                        }
                        if ($literal === $input['previous']) $matches[] = $values;
                    }
                    if (count($matches) !== 1) throw new RuntimeException('Edit computed or ambiguous role declarations in module.php.');
                    $values = $matches[0];
                    return ['module.php'=>substr_replace($entry, var_export($role->capabilities, true), $values->getStartFilePos(), $values->getEndFilePos()-$values->getStartFilePos()+1)];
                }
                $parents = $role->inherits ? ', ' . var_export($role->inherits, true) : '';
                $line = "        \$access->role('$role->name', " . var_export($role->capabilities, true) . $parents . ');';
                $block = '    $module->access(static function (\App\Engine\Auth\AccessCollector $access): void {' . "\n$line\n    });";
                return ['module.php' => self::append($entry, $block)];
            }
            $cap = $input['permission'];
            Capability::of($cap);
            $lines = [];
            if (!empty($input['declare'])) {
                $lines[] = "        \$access->capability('$cap', " . var_export($input['description'], true) . ');';
            }
            if ($input['role'] !== '') {
                $role = new Role($input['role'], [$cap]);
                $lines[] = "        \$access->role('$role->name', ['$cap']);";
            }
            if (!$lines) {
                throw new InvalidArgumentException('Declare a permission or create a role.');
            }
            $block = '    $module->access(static function (\\App\\Engine\\Auth\\AccessCollector $access): void {' . "\n" . implode("\n", $lines) . "\n    });";
            return ['module.php' => self::append($entry, $block)];
        }
        if ($kind === 'test') {
            return ["Tests/{$id}Test.php" => strtr(file_get_contents(__DIR__ . '/test.stub'), ['{{ns}}' => $ns, '{{id}}' => $id])];
        }
        $original = $input['original'] ?? '';
        if ($original !== '') {
            $previous = self::registrations($entry)[$original] ?? throw new RuntimeException('The route was customized. Edit it in module.php.');
            if (!empty($input['remove'])) {
                return ['module.php' => str_replace($previous, '', $entry)];
            }
        }
        $method = strtolower($input['method']);
        $path = $input['path'];
        $name = $input['name'];
        $handler = $input['handler'];
        if (!in_array($method, ['get','post','put','patch','delete'], true)
            || !preg_match('~^/(?:[A-Za-z0-9_./-]|\{[a-zA-Z_][a-zA-Z0-9_]*\})*$~D', $path)
            || !preg_match('/^[a-zA-Z][\w.-]*$/D', $name) || !ModuleScaffold::validName('http', $handler)) {
            throw new InvalidArgumentException('Check method, /path/{id}, route name and handler class.');
        }
        $meta = ['auth' => (bool) $input['auth'], 'openapi' => (bool) $input['openapi']];
        if ($input['permission'] !== '') {
            Capability::of($input['permission']);
            $meta['can'] = $input['permission'];
        }
        if ($input['rate'] !== '') {
            if (!preg_match('~^[1-9]\d*/[1-9]\d*[smh]$~D', $input['rate'])) {
                throw new InvalidArgumentException('Use a rate such as 60/1m.');
            }
            $meta['rate_limit'] = $input['rate'];
        }
        $files = [];
        if ($changes->read("Http/$handler.php") === null) {
            [$file, $body] = ModuleScaffold::starter('http', $handler, $id, $ns);
            $files[$file] = $body;
        }
        $prefix = trim($input['prefix'] ?? '', '/');
        if ($prefix !== '' && !preg_match('~^[a-zA-Z0-9_/-]+$~D', $prefix)) {
            throw new InvalidArgumentException('Use a prefix such as api/v1.');
        }
        $statement = "\$routes->$method('$path', \\$ns\\Http\\$handler::class)->name('$name')->meta(" . var_export($meta, true) . ');';
        $callback = 'static function (\\App\\Engine\\Routing\\RouteCollector $routes): void {';
        if ($prefix !== '') {
            $statement = "\$routes->group('/$prefix', $callback\n            $statement\n        });";
        }
        $parameter = self::declaration($entry)->params[0]->var->name;
        $block = '    $' . $parameter . "->routes($callback\n        $statement\n    });";
        $block = "    // Studio route $name " . hash('sha256', $block) . "\n$block\n    // End Studio route";
        $files['module.php'] = $original !== '' ? str_replace($previous, $block, $entry) : self::append($entry, $block);
        return $files;
    }
}
