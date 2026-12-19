<?php

declare(strict_types=1);

namespace App\Tests\Unit\Database;

use App\Engine\Auth\Authorizer;
use App\Engine\Auth\Identity;
use App\Engine\Auth\TenantContext;
use App\Engine\Collaboration\Collaboration;
use App\Engine\Database\ConnectionConfig;
use App\Engine\Database\ConnectionManager;
use App\Engine\Http\HttpException;
use App\Tests\Support\TestCase;
use App\Tests\Support\TestDatabases;
use PHPUnit\Framework\Attributes\DataProvider;

final class CollaborationStoreTest extends TestCase
{
    /** @return array<string,array{ConnectionConfig}> */
    public static function databases(): array
    {
        return TestDatabases::available();
    }

    #[DataProvider('databases')]
    public function test_review_workflow_on_each_database(ConnectionConfig $config): void
    {
        $connections = new ConnectionManager([$config]);
        $tables = $connections->connection()->tables();
        self::assertFalse($tables->exists(Collaboration::TABLE), 'Use an empty scratch database. Existing editor data must be preserved.');
        $access = $this->shippedApplication(['Collaboration' => ['enabled' => true]])->boot()->container()->get(Authorizer::class);
        $store = new Collaboration($connections, $access, new TenantContext());
        $migration = require $this->basePath('engine/Collaboration/Database/Migrations/2026_12_15_000100_create_editor_entries.php');
        $migration->up($tables);
        try {
            $editor = new Identity('one', 'Editor', ['collaboration.editor']);
            $writer = new Identity('two', 'লেখক', ['collaboration.contributor']);
            $doc = ['document' => 'article:1'];
            $first = $store->write($editor, $doc + ['version' => 0, 'action' => 'save', 'content' => '<p>Tea</p>']);
            $comment = $store->write($writer, $doc + ['action' => 'comment', 'anchor' => 'Tea', 'position' => 1, 'content' => 'চা']);
            $store->write($editor, $doc + ['action' => 'reply', 'id' => $comment['id'], 'content' => 'Yes']);
            self::assertCount(1, $store->read($writer, $doc)['notifications']);
            $thread = $doc + ['id' => $comment['id']];
            $store->write($editor, $thread + ['action' => 'resolve']);
            self::assertContains('resolved', \array_column($store->read($writer, $doc)['comments'], 'decision'));
            $store->write($editor, $thread + ['action' => 'reopen']);
            $heartbeat = $doc + ['action' => 'presence', 'version' => 1, 'position' => 2];
            $store->write($writer, $heartbeat);
            $online = $store->write($editor, $heartbeat);
            self::assertSame('লেখক', $online['people'][0]['author']);
            self::assertSame(2, (int) $online['people'][0]['anchor_pos']);
            self::assertSame($first['id'], $online['latest']);
            $html = '<p>' . \str_repeat('নতুন চা ', 4000) . '</p>';
            $proposal = $doc + ['action' => 'suggest', 'version' => 1, 'content' => $html];
            $change = $store->write($writer, $proposal);
            $other = $store->write($writer, $proposal);
            $accepted = $store->write($editor, $doc + ['action' => 'accept', 'version' => 1, 'id' => $change['id']]);
            self::assertSame(2, $accepted['version']);
            self::assertSame($html, $accepted['content']);
            try {
                $store->write($editor, $doc + ['action' => 'accept', 'version' => 2, 'id' => $other['id']]);
                self::fail('A stale proposal must be refused.');
            } catch (HttpException $exception) {
                self::assertSame(409, $exception->status());
            }
            $store->write($editor, $doc + ['action' => 'reject', 'id' => $other['id']]);
            $store->write($editor, $doc + ['action' => 'restore', 'version' => 2, 'id' => $first['id']]);
            $state = $store->read($writer, $doc);
            self::assertSame(3, $state['version']);
            self::assertSame('লেখক', $state['revisions'][1]['author']);
            self::assertEqualsCanonicalizing(['accept', 'reject'], \array_column($state['changes'], 'decision'));
            self::assertEqualsCanonicalizing(['চা', 'Yes'], \array_column($state['comments'], 'content'));
            self::assertSame([], $store->read($writer, ['document' => 'article:2'])['revisions']);
        } finally {
            $migration->down($tables);
        }
        self::assertFalse($tables->exists(Collaboration::TABLE));
    }
}
