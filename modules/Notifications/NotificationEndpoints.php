<?php

declare(strict_types=1);

namespace App\Modules\Notifications;

use App\Engine\Auth\Identity;
use App\Engine\Config\Config;
use App\Engine\Http\JsonResponse;
use App\Engine\Http\Request;

final class NotificationEndpoints
{
    private const HEADERS = ['Cache-Control' => 'private, no-store'];

    public function __construct(
        private readonly Notifications $inbox,
        private readonly Config $config,
    ) {}

    public function listing(Identity $identity, Request $request): JsonResponse
    {
        $size = \max(1, \min(100, $this->config->int('Notifications.page_size', 20) ?? 20));
        $offset = \max(0, (int) \filter_var($request->query('offset'), \FILTER_VALIDATE_INT));
        $data = $this->inbox->listing($identity, $size, $offset) + ['unread_count' => $this->inbox->unreadCount($identity)];
        return self::json($data);
    }

    public function count(Identity $identity): JsonResponse
    {
        return self::json(['unread_count' => $this->inbox->unreadCount($identity)]);
    }

    public function show(Identity $identity, string $id): JsonResponse
    {
        return self::json($this->inbox->show($identity, $id));
    }

    public function read(Identity $identity, string $id): JsonResponse
    {
        $this->inbox->markRead($identity, $id);

        return self::json(['read' => true]);
    }

    public function readAll(Identity $identity): JsonResponse
    {
        return self::json(['updated' => $this->inbox->markAllRead($identity)]);
    }

    /** @param array<string, mixed> $data */
    private static function json(array $data): JsonResponse
    {
        return new JsonResponse($data, 200, self::HEADERS);
    }
}
