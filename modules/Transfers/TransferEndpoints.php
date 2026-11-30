<?php

declare(strict_types=1);

namespace App\Modules\Transfers;

use App\Engine\Auth\Identity;
use App\Engine\Config\Config;
use App\Engine\Http\HttpException;
use App\Engine\Http\JsonResponse;
use App\Engine\Http\Request;
use App\Engine\Http\StreamResponse;

final class TransferEndpoints
{
    public function __construct(private readonly Transfers $transfers, private readonly Config $config)
    {
        if (!$this->config->bool('workflows.enabled')) {
            throw HttpException::serviceUnavailable(message: 'Enable WORKFLOWS_ENABLED and migrate the default database to use Transfers.');
        }
    }

    public function catalog(Identity $identity, Request $request): JsonResponse
    {
        return $this->reply($this->transfers->catalog($identity, $this->workspace($request->query('workspace'))));
    }

    public function listing(Identity $identity, Request $request): JsonResponse
    {
        $offset = \max(0, (int) \filter_var($request->query('offset', '0'), \FILTER_VALIDATE_INT));

        return $this->reply(['transfers' => $this->transfers->listing($identity, $this->workspace($request->query('workspace')), $offset)]);
    }

    public function startImport(Identity $identity, Request $request, string $type): JsonResponse
    {
        $file = $request->file('file');
        if ($file === null || !$file->isValid()) {
            throw HttpException::badRequest('Upload a readable CSV file in the file field.');
        }
        if ($file->size() > Transfers::MAX_BYTES) {
            throw HttpException::payloadTooLarge(Transfers::MAX_BYTES);
        }
        $source = \fopen($file->temporaryPath(), 'rb');
        if ($source === false) {
            throw HttpException::badRequest('Could not open the uploaded CSV.');
        }
        try {
            $id = $this->transfers->startImport($identity, $this->workspace($request->input('workspace')), $type, $source);
        } finally {
            \fclose($source);
        }

        return $this->reply(['id' => $id, 'state' => 'queued'], 202);
    }

    public function startExport(Identity $identity, Request $request, string $type): JsonResponse
    {
        $id = $this->transfers->startExport($identity, $this->workspace($request->input('workspace')), $type);

        return $this->reply(['id' => $id, 'state' => 'queued'], 202);
    }

    public function status(Identity $identity, string $id): JsonResponse
    {
        return $this->reply($this->transfers->status($identity, $id));
    }

    public function download(Identity $identity, string $id): StreamResponse
    {
        return $this->transfers->download($identity, $id, report: false);
    }

    public function report(Identity $identity, string $id): StreamResponse
    {
        return $this->transfers->download($identity, $id, report: true);
    }

    private function workspace(mixed $value): ?string
    {
        if ($value !== null && (!\is_string($value) || \preg_match('/\A[0-9a-f]{32}\z/', $value) !== 1)) {
            throw HttpException::badRequest('Supply a valid workspace ID.');
        }

        return $value;
    }

    /** @param array<string, mixed> $body */
    private function reply(array $body, int $status = 200): JsonResponse
    {
        return new JsonResponse($body, $status, ['Cache-Control' => 'no-store']);
    }
}
