<?php

declare(strict_types=1);

namespace App\Engine\Collaboration;

use App\Engine\Auth\Identity;
use App\Engine\Http\HttpException;
use App\Engine\Http\JsonResponse;
use App\Engine\Http\Request;

final class EditorEndpoint
{
    public function __construct(private readonly Collaboration $service) {}

    public function __invoke(Request $request, Identity $identity): JsonResponse
    {
        $headers = ['Cache-Control' => 'private, no-store'];
        try {
            $data = match (true) {
                $request->isMethod('GET') => $this->service->read($identity, $request->query()),
                $request->isMethod('POST') => $this->service->write($identity, $request->input()),
                default => throw new HttpException(405),
            };
            return new JsonResponse($data, headers: $headers);
        } catch (HttpException $e) {
            return new JsonResponse(['message' => $e->getMessage()], $e->status(), $headers);
        }
    }
}
