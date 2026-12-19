<?php

declare(strict_types=1);

namespace App\Engine\Media;

use App\Engine\Core\Application;
use App\Engine\Http\JsonResponse;
use App\Engine\Http\Request;
use App\Engine\Http\Response;
use App\Engine\Storage\LocalDisk;

/** Register GET for readers and POST for permitted authors at the same path. */
final class EditorAttachments
{
    private const TYPES = [
        'audio/mpeg' => 'mp3', 'audio/ogg' => 'ogg', 'audio/x-wav' => 'wav',
        'video/mp4' => 'mp4', 'video/webm' => 'webm', 'application/pdf' => 'pdf',
        'text/plain' => 'txt', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
    ];

    public function __construct(private Application $app) {}

    public function __invoke(Request $request): Response
    {
        $disk = new LocalDisk($this->app->basePath('system/Storage/editor-attachments'));
        if ($request->isMethod('GET')) {
            $name = $request->query('file');
            if (!\is_string($name) || !\preg_match('/^[a-f0-9]{32}\.([a-z0-9]+)$/D', $name, $match)
                || !($mime = \array_search($match[1], self::TYPES, true)) || !$disk->exists($name)) {
                return new Response('Not found', 404);
            }
            $inline = \str_starts_with($mime, 'video/') || \str_starts_with($mime, 'audio/');
            return new Response($disk->get($name), 200, [
                'Content-Type' => $mime, 'X-Content-Type-Options' => 'nosniff',
                'Content-Disposition' => ($inline ? 'inline' : 'attachment') . '; filename="' . $name . '"',
                'Cache-Control' => 'private, no-store',
            ]);
        }
        $file = $request->file('attachment');
        if (!$request->isMethod('POST') || !$file || !$file->isValid() || $file->size() > 10485760) {
            return new JsonResponse(['message' => 'Choose a supported file up to 10 MB within the PHP upload limit.'], 422);
        }
        if (!\extension_loaded('fileinfo')) {
            return new JsonResponse(['message' => 'Enable PHP fileinfo for attachments.'], 503);
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file->temporaryPath());
        if (!$mime || !isset(self::TYPES[$mime]) || self::TYPES[$mime] !== $file->clientExtension()) {
            return new JsonResponse(['message' => 'Unsupported attachment format or extension.'], 422);
        }
        $name = \bin2hex(\random_bytes(16)) . '.' . self::TYPES[$mime];
        $disk->put($name, (string) \file_get_contents($file->temporaryPath()));
        return new JsonResponse([
            'name' => $name, 'title' => $file->displayName(), 'type' => $mime,
        ], 201);
    }
}
