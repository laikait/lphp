<?php

declare(strict_types=1);

namespace App\Engine\Observability;

use App\Engine\Http\Response;
use App\Engine\Http\StreamResponse;
use App\Engine\Module\ModuleRegistry;

final class Toolbar
{
    public function __construct(private Profiler $profiler, private Tracer $tracer, private ModuleRegistry $modules) {}

    public function __invoke(Response $response): Response
    {
        if ($response instanceof StreamResponse || $response->status() !== 200 || $response->hasHeader('Content-Disposition') || $response->hasHeader('Content-Encoding') || \strtolower(\trim(\explode(';', $response->header('Content-Type') ?? '')[0])) !== 'text/html') {
            return $response;
        }
        $body = $response->body();
        $pos = \strripos($body, '</body>');
        if ($pos === false) {
            return $response;
        }
        $data = $this->profiler->summary();
        $text = 'Modules ' . \implode(', ', $this->modules->ids()) . "\n";
        foreach ($data['categories'] as $category => $stats) {
            $text .= \sprintf("%s × %d  %.2f ms\n", $category, $stats['count'], $stats['ms']);
            foreach ($data['slowest'][$category] ?? [] as $entry) {
                $text .= \sprintf("  %s × %d  %.2f ms\n", $entry['name'], $entry['count'], $entry['ms']);
            }
        }
        $html = \sprintf('<details id="laika-toolbar"><summary>Laika · %.2f ms · %.1f MiB peak</summary><pre>%s</pre></details>', $this->tracer->current()->elapsedMilliseconds(), \memory_get_peak_usage(true) / 1048576, \htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));

        return $response->withBody(\substr_replace($body, $html, $pos, 0))->withoutHeader('Content-Length')->withoutHeader('ETag')->withoutHeader('Last-Modified')->withHeader('Cache-Control', 'private, no-store');
    }
}
