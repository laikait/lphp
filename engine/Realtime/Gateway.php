<?php

declare(strict_types=1);

namespace App\Engine\Realtime;

use App\Engine\Config\Config;
use App\Engine\Http\Client\Client;

final class Gateway
{
    public function __construct(private Config $config, private Client $http) {}

    /** @param array<string,mixed> $payload */
    public function send(string $service, array $payload): void
    {
        if (!\in_array($service, ['sms', 'webhook', 'websocket'], true)) {
            throw new \InvalidArgumentException('Unsupported gateway.');
        }
        $url = $this->config->string('gateways.' . $service . '.url');
        if (!$url || !\str_starts_with($url, 'https://')) {
            throw new \LogicException('Configure an HTTPS URL for ' . $service);
        }
        $client = $this->http->publicOnly()->withoutRedirects();
        $token = $this->config->string('gateways.' . $service . '.token');
        if ($token) {
            $client = $client->withToken($token);
        }
        if (!$client->post($url, $payload)->throw()->successful()) {
            throw new \RuntimeException('Gateway declined delivery.');
        }
    }
}
