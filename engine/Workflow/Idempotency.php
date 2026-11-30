<?php

declare(strict_types=1);

namespace App\Engine\Workflow;

use App\Engine\Database\Connection;
use App\Engine\Error\FrameworkException;
use App\Engine\Http\HttpException;
use App\Engine\Http\Request;
use App\Engine\Http\Response;
use App\Engine\Http\StreamResponse;

/** Runs a write and saves its replayable response in one database transaction. */
final class Idempotency
{
    public const TABLE = 'idempotent_requests';

    private const HEADERS = ['Content-Type', 'Location', 'ETag'];

    /** @param \Closure(Connection): Response $write */
    public function run(Connection $db, Request $request, string $scope, \Closure $write, int $ttl = 86400): Response
    {
        $key = $request->header('Idempotency-Key');

        if ($key === null || \preg_match('/^[!-~]{1,128}$/D', $key) !== 1) {
            throw HttpException::badRequest('Supply a valid Idempotency-Key header.');
        }

        if (\trim($scope) === '' || $ttl < 1 || $ttl > \PHP_INT_MAX - \time()) {
            throw new \InvalidArgumentException('Idempotency needs a caller scope and a positive lifetime.');
        }

        $id = self::hash([$scope, $request->method(), $request->path(), $key]);
        $fingerprint = self::hash([$request->uri(), $request->header('Content-Type'), \hash('sha256', $request->body())]);

        return $db->transaction(function (Connection $db) use ($id, $fingerprint, $write, $ttl): Response {
            $record = $db->table(self::TABLE)->where('id', $id);
            $claimed = UniqueClaim::insert($db, self::TABLE, ['id' => $id, 'fingerprint' => $fingerprint, 'expires_at' => 0]);

            if (!$claimed) {
                $saved = $record->lockForUpdate()->first();

                if ($saved === null) {
                    throw new HttpException(409, 'The idempotency key changed concurrently. Retry the request.');
                }

                if ((int) $saved['expires_at'] > \time()) {
                    if ($saved['fingerprint'] !== $fingerprint) {
                        throw new HttpException(409, 'That idempotency key was used with a different request.');
                    }

                    return self::replay($saved);
                }
            }

            $response = $write($db);

            if ($response instanceof StreamResponse || $response->cookies() !== [] || $response->hasHeader('Set-Cookie')
                || $response->status() < 200 || $response->status() > 599
                || \strlen($response->body()) > 32768) {
                throw new FrameworkException('Idempotent responses must be buffered, cookie-free and at most 32 KiB.');
            }

            $headers = [];

            foreach (self::HEADERS as $name) {
                $value = $response->header($name);

                if ($value !== null) {
                    $headers[$name] = $value;
                }
            }

            $record->update([
                'fingerprint' => $fingerprint,
                'response_status' => $response->status(),
                'response_body' => \base64_encode($response->body()),
                'response_headers' => \json_encode($headers, \JSON_THROW_ON_ERROR),
                'expires_at' => \time() + $ttl,
            ]);

            return $response;
        }, retries: $db->inTransaction() ? 0 : 2);
    }

    public function prune(Connection $db): int
    {
        return $db->table(self::TABLE)->where('expires_at', '<=', \time())->delete();
    }

    /** @param list<?string> $parts */
    private static function hash(array $parts): string
    {
        return \hash('sha256', \serialize($parts));
    }

    /** @param array<string, mixed> $saved */
    private static function replay(array $saved): Response
    {
        $headers = \json_decode((string) $saved['response_headers'], true, flags: \JSON_THROW_ON_ERROR);
        $body = \base64_decode((string) $saved['response_body'], true);
        $status = (int) $saved['response_status'];

        if ($body === false || !\is_array($headers) || $status < 200 || $status > 599) {
            throw new FrameworkException('The stored idempotent response is invalid.');
        }

        $response = new Response($body, $status);

        foreach (self::HEADERS as $name) {
            if (\is_string($headers[$name] ?? null)) {
                $response = $response->withHeader($name, $headers[$name]);
            }
        }

        return $response->withHeader('Idempotency-Replayed', 'true');
    }
}
