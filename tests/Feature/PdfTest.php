<?php

declare(strict_types=1);

namespace App\Tests\Feature;

use App\Engine\Presentation\Pdf;
use App\Engine\Storage\Storage;
use App\Engine\Template\TemplateManager;
use App\Tests\Support\TestCase;

final class PdfTest extends TestCase
{
    public function test_twig_invoice_is_rendered_once_for_preview_download_and_storage(): void
    {
        $container = $this->shippedApplication()->boot()->container();
        $storage = Storage::fake(['local', 'archive']);
        $container->instance(Storage::class, $storage);
        $document = $container->get(Pdf::class)->template('reports/invoice', [
            'invoice' => [
                'number' => 'INV-01',
                'seller' => 'Studio',
                'customer' => 'Meadow & Co.',
                'issued' => '14 Dec',
                'due' => '28 Dec',
                'currency' => 'BDT',
                'total' => '2,000.00',
            ],
            'items' => [
                ['description' => 'Print', 'quantity' => 2, 'unitPrice' => '1,000.00', 'amount' => '2,000.00'],
            ],
        ])->paper('A4')->orientation('portrait')->margin(15)->footer('Page {page} of {pages}');

        $preview = $document->preview('invoice.pdf');
        self::assertSame('application/pdf', $preview->header('Content-Type'));
        self::assertSame('inline; filename="invoice.pdf"', $preview->header('Content-Disposition'));
        self::assertSame('private, no-store', $preview->header('Cache-Control'));
        self::assertStringStartsWith('%PDF-', $preview->body());
        $download = $document->download('invoice.pdf');
        self::assertSame('attachment; filename="invoice.pdf"', $download->header('Content-Disposition'));
        self::assertSame($preview->body(), $download->body());
        $document->save('invoices/invoice.pdf', 'archive');
        self::assertSame($document->output(), $storage->disk('archive')->get('invoices/invoice.pdf'));
        self::assertFalse($storage->disk()->exists('invoices/invoice.pdf'));
    }

    public function test_module_template_and_layout_variants_are_independent(): void
    {
        $container = $this->shippedApplication()->boot()->container();
        $folder = \sys_get_temp_dir() . '/invoice-test-' . \bin2hex(\random_bytes(6));
        \mkdir($folder);
        try {
            \file_put_contents($folder . '/statement.twig', '<h1>{{ title }}</h1><p style="page-break-before: always">Details</p>');
            $container->get(TemplateManager::class)->registry()->add('Billing', $folder);
            $document = $container->get(Pdf::class)->template('@Billing/statement', ['title' => 'Quarterly statement']);
            $original = $document->output();
            $variant = $document->paper('A5')->orientation('landscape')->margin(8)->header('Billing')->footer('{page}/{pages}')->output();
            self::assertStringContainsString('/Count 2', $variant);
            self::assertMatchesRegularExpression('~/MediaBox\s*\[0\S* 0\S* 595\S* 419\S*\]~', $variant);
            self::assertMatchesRegularExpression('~/MediaBox\s*\[0\S* 0\S* 595\S* 841\S*\]~', $original);
            self::assertSame($original, $document->output());
        } finally {
            self::removeTemporaryDirectory($folder);
        }
    }

    public function test_logo_comes_from_the_selected_disk(): void
    {
        $storage = Storage::fake(['local', 'brand']);
        $storage->disk('brand')->put('logo.png', \base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='));
        $doc = (new Pdf(storage: $storage))->html('<h1>Receipt</h1>')->logo('logo.png', 'brand');
        self::assertStringContainsString('/Subtype /Image', $doc->output());
        $storage->disk()->put('bad.jpg', 'invalid');
        $this->expectException(\InvalidArgumentException::class);
        $doc->logo('bad.jpg');
    }

    public function test_report_cells_are_text_and_preserve_the_download_api(): void
    {
        $response = (new Pdf())->report('Sales', [['<div style="page-break-before:always">Text</div>', 1]], 'sales.pdf');
        self::assertSame('attachment; filename="sales.pdf"', $response->header('Content-Disposition'));
        self::assertStringContainsString('/Count 1', $response->body());
    }

    public function test_invalid_filename_and_layout_are_rejected(): void
    {
        $document = (new Pdf())->html('test');
        foreach ([
            static fn() => $document->preview('../invoice.pdf'),
            static fn() => $document->download("bad\nname.pdf"),
            static fn() => $document->paper('bad'),
            static fn() => $document->orientation('bad'),
            static fn() => $document->margin(-1),
            static fn() => $document->margin(\NAN),
        ] as $invalid) {
            try {
                $invalid();
                self::fail('Invalid PDF option was accepted.');
            } catch (\InvalidArgumentException $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }
    }
}
