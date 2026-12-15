<?php

declare(strict_types=1);

namespace App\Engine\Realtime;

use App\Engine\Http\StreamResponse;

final class Events
{
    public function __construct(private Gateway $gateway) {}

    /** @param array<string,mixed> $data */
    public function broadcast(string $channel, string $event, array $data): void
    {
        $this->gateway->send('websocket', \compact('channel', 'event', 'data'));
    }

    /** @param iterable<array{event:string,data:mixed,id?:string}> $events */
    public function stream(iterable $events): StreamResponse
    {
        return new StreamResponse($this->frames($events), headers: ['Content-Type' => 'text/event-stream; charset=utf-8', 'Cache-Control' => 'private, no-store', 'X-Accel-Buffering' => 'no']);
    }

    /** @param iterable<array{event:string,data:mixed,id?:string}> $events
     * @return \Generator<int,string>
     */
    public function frames(iterable $events): \Generator
    {
        foreach ($events as $item) {
            if (\connection_aborted()) {
                return;
            }
            if (\strpbrk($item['event'] . ($item['id'] ?? ''), "\r\n\0") !== false) {
                throw new \InvalidArgumentException('Invalid event or ID.');
            }
            yield (isset($item['id']) ? 'id: ' . $item['id'] . "\n" : '') . 'event: ' . $item['event'] . "\ndata: " . \json_encode($item['data'], JSON_THROW_ON_ERROR) . "\n\n";
        }
    }
}
