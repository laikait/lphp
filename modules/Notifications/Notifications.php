<?php

declare(strict_types=1);

namespace App\Modules\Notifications;

use App\Engine\Auth\Identity;
use App\Engine\Database\ConnectionManager;
use App\Engine\Database\Query\QueryBuilder;
use App\Engine\Http\HttpException;
use App\Engine\Routing\Router;
use App\Engine\Routing\RoutingException;
use App\Engine\Workflow\UniqueClaim;

/**
 * @phpstan-type Notice array{id: string, title: string, message: string, url: ?string, created_at: int, read_at: ?int}
 */
final class Notifications
{
    public const TABLE = 'starter_notifications';

    public function __construct(private readonly ConnectionManager $connections, private readonly Router $router) {}

    /**
     * Deliver inside the caller's transaction when using the default connection.
     *
     * @param array<string, string|int|float> $parameters Parameters for a named local route.
     */
    public function send(
        string $recipient,
        string $title,
        string $message,
        ?string $route = null,
        array $parameters = [],
        ?string $dedupeKey = null,
    ): string {
        if ($recipient === '' || \trim($title) === '' || \mb_strlen($title) > 200) {
            throw new \InvalidArgumentException('A notification needs a recipient and a title of up to 200 characters.');
        }
        if ($route !== null && ($route === '' || \strlen($route) > 191)) {
            throw new \InvalidArgumentException('Use a named local route of up to 191 characters.');
        }

        $id = $dedupeKey === null
            ? \bin2hex(\random_bytes(32))
            : \hash('sha256', \serialize([$recipient, $dedupeKey]));
        UniqueClaim::insert($this->connections->connection(), self::TABLE, [
            'id' => $id,
            'recipient_key' => \hash('sha256', $recipient),
            'title' => $title,
            'message' => $message,
            'target_route' => $route,
            'target_parameters' => \json_encode($parameters, \JSON_THROW_ON_ERROR),
            'created_at' => \time(),
        ]);

        return $id;
    }

    /** @return array{notifications: list<Notice>, next_offset: ?int} */
    public function listing(Identity $identity, int $size, int $offset): array
    {
        $rows = $this->owned($identity)->orderByDesc('created_at')->orderByDesc('id')->limit($size + 1)->offset($offset)->get();
        $more = \count($rows) > $size;

        return [
            'notifications' => \array_map($this->present(...), \array_slice($rows, 0, $size)),
            'next_offset' => $more ? $offset + $size : null,
        ];
    }

    /** @return Notice */
    public function show(Identity $identity, string $id): array
    {
        return $this->present($this->owned($identity)->where('id', $id)->first() ?? throw HttpException::notFound());
    }

    public function unreadCount(Identity $identity): int
    {
        return $this->owned($identity)->whereNull('read_at')->count();
    }

    public function markRead(Identity $identity, string $id): void
    {
        $notice = $this->owned($identity)->where('id', $id);
        if ($notice->whereNull('read_at')->update(['read_at' => \time()]) === 0 && !$notice->exists()) {
            throw HttpException::notFound();
        }
    }

    public function markAllRead(Identity $identity): int
    {
        return $this->owned($identity)->whereNull('read_at')->update(['read_at' => \time()]);
    }

    private function owned(Identity $identity): QueryBuilder
    {
        if ($identity->isGuest()) {
            throw HttpException::unauthorized();
        }

        return $this->connections->connection()->table(self::TABLE)->where('recipient_key', \hash('sha256', $identity->id));
    }

    /**
     * @param array<string, mixed> $row
     * @return Notice
     */
    private function present(array $row): array
    {
        return [
            'id' => (string) $row['id'],
            'title' => (string) $row['title'],
            'message' => (string) $row['message'],
            'url' => $this->target($row['target_route'] ?? null, $row['target_parameters'] ?? null),
            'created_at' => (int) $row['created_at'],
            'read_at' => $row['read_at'] === null ? null : (int) $row['read_at'],
        ];
    }

    private function target(mixed $route, mixed $stored): ?string
    {
        if (!\is_string($route) || !\is_string($stored)) {
            return null;
        }

        $parameters = \json_decode($stored, true);
        if (!\is_array($parameters)) {
            return null;
        }
        foreach ($parameters as $key => $value) {
            if (!\is_string($key) || (!\is_string($value) && !\is_int($value) && !\is_float($value))) {
                return null;
            }
        }
        try {
            $url = $this->router->url($route, $parameters);

            return \str_starts_with($url, '/') && !\str_starts_with($url, '//') && !\str_contains($url, '\\') ? $url : null;
        } catch (RoutingException) {
            return null;
        }
    }
}
