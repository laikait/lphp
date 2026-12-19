<?php

declare(strict_types=1);

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

final class PhpSymbols
{
    public static function diagnostics(string $content): array
    {
        if (strlen($content) > 512000) {
            return [];
        }
        try {
            token_get_all($content, TOKEN_PARSE);
            return [];
        } catch (ParseError $error) {
            return [['line'=>$error->getLine(), 'message'=>$error->getMessage()]];
        }
    }

    public static function references(string $content, string $symbol): array
    {
        $lines = [];
        foreach (PhpToken::tokenize($content) as $token) {
            if ($token->is([T_STRING, T_VARIABLE, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE])
                && strcasecmp(basename(str_replace('\\','/', ltrim($token->text, '$'))), $symbol) === 0) {
                $lines[$token->line] = true;
            }
        }
        return array_keys($lines);
    }

    /** Only rewrite resolved class names and direct references to private, non-promoted members. */
    public static function rename(Changes $changes, array $paths, array $input): array
    {
        $file = $input['file'];
        $old = $input['symbol'];
        $new = $input['replacement'];
        $kind = $input['symbolKind'];
        foreach ([$old, $new] as $word) {
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $word) || str_starts_with($word, '__')) {
                throw new InvalidArgumentException('Choose a simple PHP identifier outside the magic method names.');
            }
        }
        if (!in_array($kind, ['class','method','property'], true) || !in_array($file, $paths, true)
            || !str_ends_with($file, '.php') || str_contains('/'.$file, '/Database/Migrations/') || basename($file) === 'module.php' || !strcasecmp($old, $new)) {
            throw new InvalidArgumentException('Choose a PHP class file and a distinct new name.');
        }
        $parser = (new ParserFactory())->createForHostVersion();
        $finder = new NodeFinder();
        $parse = static fn(string $code) => (new NodeTraverser(new NameResolver(null, ['replaceNodes'=>false])))
            ->traverse($parser->parse($code) ?? []);
        $code = $changes->read($file);
        $nodes = $parse($code);
        $classes = $finder->findInstanceOf($nodes, Node\Stmt\ClassLike::class);
        if (count($classes) !== 1 || !$classes[0] instanceof Node\Stmt\Class_ || !$classes[0]->name || $classes[0]->getTraitUses()) {
            throw new RuntimeException('Select a single named class without trait composition.');
        }
        $class = $classes[0];
        $positions = [];
        $mark = static function (Node $node, string $path) use (&$positions, $old): void {
            $positions[$path][$node->getEndFilePos() + 1 - strlen($old)] = true;
        };
        if ($kind === 'class') {
            $target = (dirname($file) === '.' ? '' : dirname($file).'/') . $new . '.php';
            if (strcasecmp($new, 'module') === 0 || $class->name->name !== $old || basename($file) !== "$old.php" || $changes->read($target) !== null) {
                throw new RuntimeException('Check the class name and choose an unused PSR-4 filename.');
            }
            $fqcn = (string) $class->namespacedName;
            $mark($class->name, $file);
            foreach ($paths as $path) {
                if (!str_ends_with($path,'.php')) continue;
                $text = $changes->read($path);
                if (stripos($text, $old) === false) continue;
                $tree = $path === $file ? $nodes : $parse($text);
                foreach ($finder->findInstanceOf($tree, Node\Stmt\GroupUse::class) as $use) {
                    foreach ($use->uses as $part) {
                        if (!strcasecmp($use->prefix.'\\'.$part->name, $fqcn)) throw new RuntimeException("Expand grouped imports in $path first.");
                    }
                }
                foreach ($finder->findInstanceOf($tree, Node\Stmt\Use_::class) as $use) {
                    if ($use->type !== Node\Stmt\Use_::TYPE_NORMAL) continue;
                    foreach ($use->uses as $part) {
                        if (strcasecmp((string) $part->name, $fqcn)) continue;
                        if ($part->alias || str_contains('/'.$path, '/Database/Migrations/')) {
                            throw new RuntimeException("Review aliases or migrations in $path first.");
                        }
                        $mark($part->name, $path);
                    }
                }
                foreach ($finder->findInstanceOf($tree, Node\Expr\FuncCall::class) as $call) {
                    if ($call->name instanceof Node\Name) $call->name->setAttribute('notClass', true);
                }
                foreach ($finder->findInstanceOf($tree, Node\Expr\ConstFetch::class) as $constant) {
                    $constant->name->setAttribute('notClass', true);
                }
                foreach ($finder->findInstanceOf($tree, Node\Name::class) as $name) {
                    $resolved = $name->getAttribute('resolvedName');
                    if ($resolved && !$name->getAttribute('notClass') && !strcasecmp((string) $resolved, $fqcn) && !strcasecmp($name->getLast(), $old)) {
                        if (str_contains('/'.$path,'/Database/Migrations/')) throw new RuntimeException('A migration still references this class.');
                        $mark($name, $path);
                    }
                }
            }
        } else {
            $method = $kind === 'method';
            $member = $method ? $class->getMethod($old) : $class->getProperty($old);
            if (!$member || !$member->isPrivate() || $member->isStatic()
                || ($method ? $class->getMethod($new) : $class->getProperty($new))) {
                throw new RuntimeException('Choose a private instance member and an unused name.');
            }
            if ($method) {
                foreach ($finder->findInstanceOf($class->stmts, Node\Expr\StaticCall::class) as $call) {
                    if ($call->name instanceof Node\Identifier && !strcasecmp($call->name->name, $old)) {
                        throw new RuntimeException('Review static calls to this method before renaming.');
                    }
                }
                $mark($member->name, $file);
            } else {
                foreach ($member->props as $prop) {
                    if ($prop->name->name === $old) $mark($prop->name, $file);
                }
            }
            foreach ($finder->find($class->stmts, static fn($n) => $n instanceof Node\Expr\CallLike
                || $n instanceof Node\Expr\PropertyFetch || $n instanceof Node\Expr\NullsafePropertyFetch) as $node) {
                if (!isset($node->var, $node->name) || !($node->name instanceof Node\Identifier)) continue;
                if ($method !== ($node instanceof Node\Expr\CallLike)) continue;
                if ($method ? strcasecmp($node->name->name, $old) : $node->name->name !== $old) continue;
                if (!$node->var instanceof Node\Expr\Variable || $node->var->name !== 'this') {
                    throw new RuntimeException('Another receiver uses this name. Review references manually.');
                }
                $mark($node->name, $file);
            }
        }
        $files = [];
        foreach ($positions as $path => $offsets) {
            $body = $changes->read($path);
            krsort($offsets);
            foreach ($offsets as $pos => $_) $body = substr_replace($body, $new, $pos, strlen($old));
            $parse($body);
            $files[$path] = $body;
        }
        if (isset($target)) {
            $files[$target] = $files[$file];
            $files[$file] = null;
        }
        return $changes->apply(array_intersect_key($input, ['apply'=>true]), $files, array_keys($positions), '');
    }
}
