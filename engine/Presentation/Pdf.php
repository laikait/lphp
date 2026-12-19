<?php

declare(strict_types=1);

namespace App\Engine\Presentation;

use App\Engine\Http\Response;
use App\Engine\Storage\Storage;
use App\Engine\Template\TemplateManager;

/** Each call starts a separate document, even when the factory is shared. */
final class Pdf
{
    public function __construct(
        private readonly ?TemplateManager $templates = null,
        private readonly ?Storage $storage = null,
    ) {}

    /** @param array<string, mixed> $data */
    public function template(string $name, array $data = []): PdfDocument
    {
        $templates = $this->templates ?? throw new \LogicException('Inject Pdf or supply a TemplateManager to render templates.');

        return $this->html($templates->render($name, $data));
    }

    /** Pass trusted application markup. Escape user data before interpolation. */
    public function html(string $html): PdfDocument
    {
        return new PdfDocument($html, $this->storage);
    }

    /** @param iterable<list<scalar|null>> $rows */
    public function table(string $title, iterable $rows): PdfDocument
    {
        $html = '<style>body { font-size: 10pt; } h1 { font-size: 16pt; color: #173453; }'
            . 'table { width: 100%; border-collapse: collapse; } tr { page-break-inside: avoid; }'
            . 'td { border: 1px solid #cbd5e1; padding: 6pt; overflow-wrap: break-word; }'
            . 'tr:nth-child(even) { background: #f1f5f9; }</style>'
            . '<h1>' . self::escape($title) . '</h1><table>';
        foreach ($rows as $row) {
            $html .= '<tr>';
            foreach ($row as $value) {
                $html .= '<td>' . self::escape((string) $value) . '</td>';
            }
            $html .= '</tr>';
        }

        return $this->html($html . '</table>')->title($title);
    }

    /** @param iterable<list<scalar|null>> $rows */
    public function report(string $title, iterable $rows, string $filename = 'report.pdf'): Response
    {
        return $this->table($title, $rows)->download($filename);
    }

    private static function escape(string $value): string
    {
        return \htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
