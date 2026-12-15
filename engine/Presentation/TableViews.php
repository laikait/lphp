<?php

declare(strict_types=1);

namespace App\Engine\Presentation;

use App\Engine\Database\Connection;
use App\Engine\Database\Structure\Table as Definition;
use App\Engine\Database\Structure\Tables;
use App\Engine\Http\HttpException;
use App\Engine\Http\JsonResponse;
use App\Engine\Http\Request;

/** Opt-in storage. The application supplies the authenticated workspace and user. */
final readonly class TableViews
{
    public function __construct(private Connection $db) {}

    public static function install(Tables $tables): void
    {
        $tables->create('table_views', static function (Definition $table): void {
            $table->string('id', 64)->primary();
            $table->text('settings');
        });
    }

    public function respond(Request $request, string $workspace, string $user, string $table): JsonResponse
    {
        if (!$request->isMethod('POST') || $workspace === '' || $user === '' || $table === '' || $request->input('table') !== $table) {
            throw HttpException::forbidden();
        }
        $key = \hash('sha256', \serialize([$workspace,$user,$table]));
        $query = $this->db->table('table_views');
        $raw = $request->input('views');
        if ($raw === null) {
            $raw = $query->where('id', $key)->first()['settings'] ?? '[]';
        }
        $views = \is_string($raw) && \strlen($raw) <= 32000 ? \json_decode($raw, true, 10) : null;
        if (!\is_array($views) || !\array_is_list($views) || \count($views) > 30) {
            throw HttpException::badRequest('Invalid saved views.');
        }
        foreach ($views as $view) {
            if (!\is_string($view['name'] ?? null) || !\is_string($view['query'] ?? null) || !\str_starts_with($view['query'], '?') || !\is_array($view['layout']['columns'] ?? null)) {
                throw HttpException::badRequest('Invalid view.');
            }
            foreach ($view['layout']['columns'] as $column) {
                if (!\is_string($column['name'] ?? null)) {
                    throw HttpException::badRequest('Invalid layout.');
                }
            }
        }
        if ($request->input('views') !== null) {
            $query->upsert([['id' => $key,'settings' => $raw]], ['id']);
        }
        return new JsonResponse($views, headers: ['Cache-Control' => 'private, no-store']);
    }
}
