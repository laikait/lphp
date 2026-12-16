<?php

declare(strict_types=1);

/** A short-lived stdio LSP session for explicit type lookups. */
final class LanguageServer
{
    public static function hover(string $root, string $file, array $input): array
    {
        $binary = getenv('STUDIO_PHPACTOR');
        if (!$binary || realpath($binary) !== $binary || !is_executable($binary)) {
            throw new RuntimeException('Set STUDIO_PHPACTOR to the absolute path of an installed PHPActor executable to use type lookup.');
        }
        if (!str_ends_with($file, '.php') || strlen($input['content']) > 512000) {
            throw new RuntimeException('Choose a PHP file up to 500 KiB.');
        }
        $env = getenv();
        unset($env['STUDIO_KEY'], $env['STUDIO_HOST']);
        $process = proc_open([$binary, 'language-server'], [['pipe','r'],['pipe','w'], tmpfile()], $pipes, $root, $env);
        [$in, $out] = $pipes;
        $send = static function (array $message) use ($in): void {
            $body = json_encode(['jsonrpc' => '2.0'] + $message, JSON_THROW_ON_ERROR);
            $packet = 'Content-Length: ' . strlen($body) . "\r\n\r\n" . $body;
            if (fwrite($in, $packet) !== strlen($packet)) {
                throw new RuntimeException('Language server disconnected.');
            }
        };
        $deadline = microtime(true) + 12;
        stream_set_blocking($out, false);
        $buffer = '';
        $receive = static function (int $id) use ($out, &$buffer, $send, $deadline): mixed {
            while (microtime(true) < $deadline) {
                $buffer .= fread($out, 65536);
                if (strlen($buffer) > 4000000 || feof($out)) {
                    throw new RuntimeException('Language server closed or exceeded the response limit.');
                }
                $split = strpos($buffer, "\r\n\r\n");
                if ($split === false || !preg_match('/Content-Length: *(\d+)/i', substr($buffer, 0, $split), $match)
                    || strlen($buffer) < $split + 4 + (int) $match[1]) {
                    usleep(10000);
                    continue;
                }
                $message = json_decode(substr($buffer, $split + 4, (int) $match[1]), true, 64, JSON_THROW_ON_ERROR);
                $buffer = substr($buffer, $split + 4 + (int) $match[1]);
                if (isset($message['method'], $message['id'])) {
                    $send(['id' => $message['id'], 'result' => $message['method'] === 'workspace/configuration' ? [] : null]);
                } elseif (($message['id'] ?? null) === $id) {
                    if (isset($message['error'])) {
                        throw new RuntimeException($message['error']['message']);
                    }
                    return $message['result'] ?? null;
                }
            }
            throw new RuntimeException('Language server timed out.');
        };
        try {
            $uri = 'file://' . str_replace('%2F', '/', rawurlencode($root));
            $document = $uri . '/modules/' . $input['module'] . '/' . $file;
            $send(['id' => 1, 'method' => 'initialize', 'params' => [
                'processId' => getmypid(), 'rootUri' => $uri, 'capabilities' => (object) [],
            ]]);
            $receive(1);
            $send(['method' => 'initialized', 'params' => (object) []]);
            $send(['method' => 'textDocument/didOpen', 'params' => ['textDocument' => [
                'uri' => $document, 'version' => 1, 'languageId' => 'php', 'text' => $input['content'],
            ]]]);
            $send(['id' => 2, 'method' => 'textDocument/hover', 'params' => [
                'textDocument' => ['uri' => $document], 'position' => ['line' => (int) $input['line'], 'character' => (int) $input['character']],
            ]]);
            $hover = $receive(2);
            $send(['id' => 3, 'method' => 'shutdown']);
            $receive(3);
            $send(['method' => 'exit']);
            return ['info' => $hover['contents']['value'] ?? $hover['contents'] ?? 'No type information at this cursor.'];
        } finally {
            fclose($in);
            fclose($out);
            proc_terminate($process, 9);
            proc_close($process);
        }
    }
}
