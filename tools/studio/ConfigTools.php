<?php

declare(strict_types=1);

use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;

/** Source transformations for the local Studio configuration editor. */
trait ConfigTools
{
    private array $items = [];
    private array $hidden = [];

    private static function binding(Expr $node): ?array
    {
        if (!$node instanceof Expr\StaticCall || !$node->class instanceof PhpParser\Node\Name\FullyQualified
            || $node->class->toString() !== App\Engine\Config\Env::class
            || !$node->name instanceof PhpParser\Node\Identifier
            || !isset($node->args[0]) || !($node->args[0]->value ?? null) instanceof Scalar\String_) {
            return null;
        }
        $type = array_search($node->name->name, ['string'=>'string','integer'=>'int','boolean'=>'bool','array'=>'list'], true);
        $name = $node->args[0]->value->value;
        return $type && preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,119}$/D', $name) ? compact('name','type') + ['fallback'=>isset($node->args[1])] : null;
    }

    private static function encodeBinding(array $input): string
    {
        $method = ['string'=>'string','integer'=>'int','boolean'=>'bool','array'=>'list'][$input['type'] ?? 'string'] ?? null;
        $variable = $input['variable'] ?? '';
        if (!$method || !preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,119}$/D', $variable)) {
            throw new RuntimeException('Select an environment variable and a supported type.');
        }
        $args = var_export($variable, true);
        if (array_key_exists('fallback', $input)) {
            $value = $input['fallback'];
            if ($method === 'list') {
                if (!is_array($value) || !array_is_list($value) || count($value) > 100) {
                    throw new RuntimeException('Use a list of up to 100 strings.');
                }
                $encoded = array_map(static fn($v) => self::encode('string', $v), $value);
                $args .= ', [' . implode(', ', $encoded) . ']';
            } else {
                $args .= ', ' . self::encode($input['type'] ?? 'string', $value);
            }
        }
        return '\\App\\Engine\\Config\\Env::' . $method . '(' . $args . ')';
    }

    private static function slice(string $source, PhpParser\Node $node): string
    {
        return substr($source, $node->getStartFilePos(), $node->getEndFilePos() - $node->getStartFilePos() + 1);
    }

    private function moveItem(string $source, array $path, string $direction): string
    {
        $parent = $this->targets[json_encode(array_slice($path, 0, -1), JSON_THROW_ON_ERROR)][1];
        $keys = array_map('strval', array_keys($parent));
        $i = array_search(end($path), $keys, true);
        $j = $i + ($direction === 'up' ? -1 : 1);
        if ($i === false || !isset($keys[$j]) || (array_filter($parent, static fn($entry) => !$entry->key)
            && array_filter($parent, static fn($entry) => $entry->key))) {
            throw new RuntimeException('Choose adjacent entries in a named group or sequential list.');
        }
        $a = $parent[$keys[min($i, $j)]];
        $b = $parent[$keys[max($i, $j)]];
        return substr($source, 0, $a->getStartFilePos()) . self::slice($source, $b)
            . substr($source, $a->getEndFilePos()+1, $b->getStartFilePos()-$a->getEndFilePos()-1)
            . self::slice($source, $a) . substr($source, $b->getEndFilePos()+1);
    }

    /** Only the returned array goes to the editor. Preserve comments, preamble and opaque values on disk. */
    private function sourceEditor(string $source, ?string $submitted): string
    {
        $root = $this->targets['[]'][0];
        $body = self::slice($source, $root);
        $tokens = [];
        $offset = $root->getStartFilePos();
        $edits = [];
        foreach ($this->hidden as $key => $value) {
            $node = $this->items[$key]->value;
            $marker = '__STUDIO_KEEP_' . substr(hash('sha256', $key), 0, 20) . '__';
            $tokens[$key] = [$marker, self::slice($source, $node)];
            $edits[$node->getStartFilePos()-$offset] = [$node->getEndFilePos()-$node->getStartFilePos()+1, var_export($marker, true)];
        }
        krsort($edits);
        foreach ($edits as $pos => [$length,$text]) {
            $body = substr_replace($body, $text, $pos, $length);
        }
        $comments = [];
        $masked = '';
        foreach (token_get_all('<?php return ' . $body . ';') as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT,T_DOC_COMMENT], true)) {
                $id = '/*studio-comment-' . count($comments) . '*/';
                $comments[$id] = $token[1];
                $masked .= $id;
            } else {
                $masked .= is_array($token) ? $token[1] : $token;
            }
        }
        if ($submitted === null) {
            return $masked;
        }
        if (strlen($submitted) > 500000) {
            throw new RuntimeException('Keep configuration under 500 KB.');
        }
        $parser = new self();
        $parser->inspect($submitted);
        $array = $parser->targets['[]'][0];
        if (trim(substr($submitted, 0, $array->getStartFilePos())) !== '<?php return'
            || trim(substr($submitted, $array->getEndFilePos()+1)) !== ';') {
            throw new RuntimeException('Edit only the returned PHP array.');
        }
        $replacements = [];
        foreach ($tokens as $key => [$marker,$original]) {
            $node = $parser->items[$key]->value ?? null;
            if (!$node instanceof Scalar\String_ || $node->value !== $marker || substr_count($submitted, $marker) !== 1) {
                throw new RuntimeException('Keep masked values at their original paths. Use Replace or Bind for these settings.');
            }
            $replacements[$node->getStartFilePos()-$array->getStartFilePos()] = [strlen(self::slice($submitted,$node)), $original];
        }
        $body = self::slice($submitted, $array);
        // Restore only actual comment tokens, never a marker inside a user string.
        $pos = -strlen('<?php ');
        foreach (token_get_all('<?php ' . $body) as $token) {
            $text = is_array($token) ? $token[1] : $token;
            if (is_array($token) && $token[0] === T_COMMENT && isset($comments[$text])) {
                $replacements[$pos] = [strlen($text), $comments[$text]];
                unset($comments[$text]);
            }
            $pos += strlen($text);
        }
        if ($comments) {
            throw new RuntimeException('Keep the existing comment markers.');
        }
        krsort($replacements);
        foreach ($replacements as $pos => [$length,$text]) {
            $body = substr_replace($body, $text, $pos, $length);
        }
        return substr_replace($source, $body, $offset, strlen(self::slice($source,$root)));
    }

    private function maskedChanges(string $source): array
    {
        $values = [];
        foreach ($this->hidden as $key => $_) {
            $values[$key] = self::slice($source, $this->items[$key]->value);
        }
        return $values;
    }

    private function importValues(string $source, array $entries): string
    {
        if (!array_is_list($entries) || !$entries || count($entries)>2500) {
            throw new RuntimeException('Import a Studio JSON export with up to 2500 entries.');
        }
        $seen = $replace = $add = [];
        foreach ($entries as $row) {
            $path = $row['path'] ?? null;
            if (!is_array($path) || !array_is_list($path) || !$path || count($path)>16 || array_filter($path, static fn($p) => !is_string($p))) {
                throw new RuntimeException('Invalid setting path.');
            }
            $key = json_encode($path, JSON_THROW_ON_ERROR);
            if (isset($this->hidden[$key]) || isset($seen[$key])) {
                throw new RuntimeException('Cannot import a duplicate, protected or dynamic setting.');
            }
            $seen[$key] = true;
            $type = $row['type'] ?? '';
            $value = self::encode($type, (string)($row['value'] ?? ''));
            $item = $this->items[$key] ?? null;
            if (!$item) {
                $add[] = $row;
                continue;
            }
            $node = $item->value;
            if (($node instanceof Expr\Array_) !== ($type === 'array')) {
                throw new RuntimeException('Import cannot replace a group with a scalar or vice versa.');
            }
            if ($type !== 'array' && self::literal($node) !== [$type,(string)($row['value'] ?? '')]) {
                $replace[$node->getStartFilePos()] = [strlen(self::slice($source,$node)),$value];
            }
        }
        krsort($replace);
        foreach ($replace as $offset => [$length,$value]) {
            $source = substr_replace($source, $value, $offset, $length);
        }
        if (count($add)>250) throw new RuntimeException('Import at most 250 new keys at once.');
        foreach ($add as $row) {
            $this->inspect($source);
            $path = $row['path'];
            $key = array_pop($path);
            $parent = $this->targets[json_encode($path, JSON_THROW_ON_ERROR)][1] ?? null;
            $list = ctype_digit($key);
            if (!is_array($parent) || ($list && $key !== (string)count($parent))) {
                throw new RuntimeException('Import parent groups first and keep list indexes sequential.');
            }
            $source = $this->edit($source, ['operation'=>$list ? 'append' : 'add','path'=>$path,'key'=>$key,
                'type'=>$row['type'],'value'=>(string)($row['value'] ?? '')]);
        }
        return $source;
    }

    private static function references(string $root, string $file, array $path): array
    {
        $name = substr($file, 0, -4) . ($path ? '.' . implode('.', $path) : '');
        $pattern = '~([\x27"])' . preg_quote($name, '~') . '(?:\.[a-zA-Z0-9_.-]+)?\1~';
        $matches = [];
        $checked = $bytes = 0;
        $limited = false;
        foreach (['modules','templates','app','routes','engine'] as $dir) {
            $start = "$root/$dir";
            if (!is_dir($start) || realpath($start) !== $start) continue;
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($start, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD);
            $files->setMaxDepth(12);
            foreach ($files as $entry) {
                if ($entry->isLink() || !$entry->isFile() || !$entry->isReadable() || $entry->getSize() > 500000 || !in_array($entry->getExtension(), ['php','twig'], true)) continue;
                if (++$checked > 5000 || ($bytes += $entry->getSize()) > 30000000 || count($matches) >= 100) {
                    $limited = true;
                    break 2;
                }
                $lines = new SplFileObject($entry->getPathname());
                foreach ($lines as $line => $text) {
                    if (preg_match($pattern, (string)$text)) {
                        $matches[] = ['file'=>substr($entry->getPathname(), strlen($root)+1),'line'=>$line+1];
                        if (count($matches) >= 100) {
                            $limited = true;
                            break 3;
                        }
                    }
                }
            }
        }
        return compact('name','matches','limited');
    }
}
