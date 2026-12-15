<?php

declare(strict_types=1);

namespace App\Engine\Presentation;

use App\Engine\Http\Response;
use App\Engine\Storage\Storage;
use Dompdf\Dompdf;
use Dompdf\Options;

/** Immutable layout options. Rendering happens once per configured document. */
final class PdfDocument
{
    private const POINTS_PER_MM = 72 / 25.4;

    private string $paper = 'a4';
    private string $orientation = 'portrait';
    private float $margin = 15;
    private ?string $title = null;
    private string $header = '';
    private string $footer = '';
    private ?string $logo = null;
    private ?string $bytes = null;

    public function __construct(private readonly string $html, private readonly ?Storage $storage = null) {}

    public function __clone()
    {
        $this->bytes = null;
    }

    public function paper(string $paper): self
    {
        $paper = \strtolower($paper);
        if (!\in_array($paper, ['a3', 'a4', 'a5', 'letter', 'legal'], true)) {
            throw new \InvalidArgumentException('Choose A3, A4, A5, Letter or Legal paper.');
        }
        $copy = clone $this;
        $copy->paper = $paper;

        return $copy;
    }

    public function orientation(string $orientation): self
    {
        $orientation = \strtolower($orientation);
        if (!\in_array($orientation, ['portrait', 'landscape'], true)) {
            throw new \InvalidArgumentException('Choose portrait or landscape orientation.');
        }
        $copy = clone $this;
        $copy->orientation = $orientation;

        return $copy;
    }

    public function margin(float $millimetres): self
    {
        if (!\is_finite($millimetres) || $millimetres < 0 || $millimetres > 50) {
            throw new \InvalidArgumentException('Use a margin between 0 and 50 mm.');
        }
        $copy = clone $this;
        $copy->margin = $millimetres;

        return $copy;
    }

    public function title(string $title): self
    {
        $copy = clone $this;
        $copy->title = $title;

        return $copy;
    }

    public function header(string $text): self
    {
        $copy = clone $this;
        $copy->header = $text;

        return $copy;
    }

    public function footer(string $text): self
    {
        $copy = clone $this;
        $copy->footer = $text;

        return $copy;
    }

    /** Load a local or remote storage object through the configured disk. */
    public function logo(string $path, ?string $disk = null): self
    {
        $source = $this->storage()->disk($disk);
        if ($source->size($path) > 2_097_152) {
            throw new \InvalidArgumentException('Use a logo up to 2 MiB.');
        }
        $data = $source->get($path);
        $size = @\getimagesizefromstring($data);
        if (!$size || !\in_array($size[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true) || $size[0] * $size[1] > 4_000_000) {
            throw new \InvalidArgumentException('Use a JPEG or PNG logo up to four megapixels.');
        }
        $copy = clone $this;
        $copy->logo = 'data:' . $size['mime'] . ';base64,' . \base64_encode($data);

        return $copy;
    }

    public function preview(string $filename = 'report.pdf'): Response
    {
        return $this->response('inline', $filename);
    }

    public function download(string $filename = 'report.pdf'): Response
    {
        return $this->response('attachment', $filename);
    }

    public function save(string $path, ?string $disk = null): void
    {
        $this->storage()->disk($disk)->put($path, $this->output());
    }

    public function output(): string
    {
        if ($this->bytes !== null) {
            return $this->bytes;
        }
        if (!\class_exists(Dompdf::class)) {
            throw new \LogicException('Install dompdf/dompdf to generate PDFs.');
        }

        $options = new Options();
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setAllowedProtocols(['data://']);
        $options->setDefaultFont('DejaVu Sans');
        $pdf = new Dompdf($options);
        $pdf->setPaper($this->paper, $this->orientation);
        $pdf->loadHtml($this->html, 'UTF-8');
        $this->layout($pdf);
        $pdf->render();
        if ($this->title !== null) {
            $pdf->addInfo('Title', $this->title);
        }
        $this->pageText($pdf);

        return $this->bytes = $pdf->output();
    }

    private function layout(Dompdf $pdf): void
    {
        $dom = $pdf->getDom();
        $top = $this->margin + ($this->logo !== null ? 16 : ($this->header !== '' ? 9 : 0));
        $bottom = $this->margin + ($this->footer !== '' ? 9 : 0);
        $style = $dom->createElement('style');
        $style->textContent = \sprintf('@page { margin: %.3Fmm %.3Fmm %.3Fmm; }', $top, $this->margin, $bottom);
        $dom->getElementsByTagName('head')->item(0)?->appendChild($style);

        if ($this->logo !== null) {
            $image = $dom->createElement('img');
            $image->setAttribute('src', $this->logo);
            $image->setAttribute('style', 'position:fixed; left:0; top:-16mm; max-width:32mm; max-height:12mm;');
            $body = $dom->getElementsByTagName('body')->item(0);
            $body?->insertBefore($image, $body->firstChild);
        }
    }

    private function pageText(Dompdf $pdf): void
    {
        if ($this->header === '' && $this->footer === '') {
            return;
        }
        $canvas = $pdf->getCanvas();
        $font = $pdf->getFontMetrics()->getFont('DejaVu Sans') ?? throw new \RuntimeException('PDF font unavailable.');
        $margin = $this->margin * self::POINTS_PER_MM;
        $tokens = ['{page}' => '{PAGE_NUM}', '{pages}' => '{PAGE_COUNT}'];
        if ($this->header !== '') {
            $x = $margin + ($this->logo === null ? 0 : 36 * self::POINTS_PER_MM);
            $canvas->page_text($x, $margin, \strtr($this->header, $tokens), $font, 10);
        }
        if ($this->footer !== '') {
            $canvas->page_text($margin, $canvas->get_height() - $margin - 14, \strtr($this->footer, $tokens), $font, 9);
        }
    }

    private function response(string $disposition, string $filename): Response
    {
        if (!\preg_match('/^[a-zA-Z0-9_-]+\.pdf$/D', $filename)) {
            throw new \InvalidArgumentException('Invalid PDF filename.');
        }

        return new Response($this->output(), headers: [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => $disposition . '; filename="' . $filename . '"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function storage(): Storage
    {
        return $this->storage ?? throw new \LogicException('Inject Pdf or supply Storage to access a disk.');
    }
}
