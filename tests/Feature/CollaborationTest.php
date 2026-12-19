<?php

declare(strict_types=1);

namespace App\Tests\Feature;

use App\Engine\Auth\Identity;
use App\Engine\Auth\TenantContext;
use App\Engine\Auth\TenantScope;
use App\Engine\Collaboration\Collaboration;
use App\Engine\Collaboration\EditorEndpoint;
use App\Engine\Hook\HookEngine;
use App\Engine\Http\JsonResponse;
use App\Engine\Http\Request;
use App\Engine\Mail\Mailer;
use App\Engine\Mail\Transports\ArrayTransport;
use App\Engine\Notifications\Notifications;
use App\Engine\Presentation\FormBuilder;
use App\Engine\Queue\JobRunner;
use App\Engine\Queue\Queue;
use App\Engine\Queue\Stores\MemoryStore;
use App\Engine\Routing\Router;
use App\Tests\Support\TestCase;

final class CollaborationTest extends TestCase
{
    private EditorEndpoint $endpoint;
    private TenantContext $tenants;
    private Identity $author;
    private Identity $editor;

    protected function setUp(): void
    {
        $app = $this->shippedApplication([
            'Collaboration' => ['enabled' => true, 'retain' => 2],
            'database' => ['connections' => ['default' => ['dsn' => 'sqlite::memory:']]],
        ])->boot();
        $this->migrate($app);
        $this->endpoint = $app->container()->get(EditorEndpoint::class);
        $this->tenants = $app->container()->get(TenantContext::class);
        $this->author = new Identity('1', 'Asha', ['collaboration.contributor']);
        $this->editor = new Identity('2', 'Rafi', ['collaboration.editor']);
        self::assertNotNull($app->container()->get(Router::class)->route('collaboration.write'));
    }

    /** @param array<string,mixed> $params */
    private function call(Identity $actor, array $params = []): JsonResponse
    {
        $params += ['document' => 'story:1'];
        $request = isset($params['action'])
            ? Request::create('POST', '/editor/collaboration', ['body' => $params])
            : Request::create('GET', '/editor/collaboration', ['query' => $params]);
        return ($this->endpoint)($request, $actor);
    }

    public function test_collaboration_is_optional_and_scoped_to_an_html_field(): void
    {
        $app = $this->shippedApplication()->boot();
        self::assertNull($app->container()->get(Router::class)->route('collaboration.read'));
        $request = Request::create('GET', '/demo/edit', ['basePath' => '/demo']);
        $form = $app->container()->get(FormBuilder::class)->create('form', $request)
            ->richText('story', 'html')->collaboration('story:1')->liveEditing()->editorSocket('wss://example.test/live')->editorPreset('document')->comments()->trackChanges()
            ->revisionHistory()->authorAttribution(false)->richText('other', 'html');
        $page = \html_entity_decode($form->render(), ENT_QUOTES);
        self::assertStringContainsString('"live":2', $page);
        self::assertSame(1, \substr_count($page, '"collaboration":'));
        self::assertStringContainsString('/demo/editor/collaboration', \str_replace('\\/', '/', $page));
        self::assertStringContainsString('"authorAttribution":false', $page);
    }

    public function test_threads_are_scoped_and_use_the_authenticated_author(): void
    {
        self::assertSame(401, $this->call(Identity::guest())->status());
        self::assertSame(403, $this->call(new Identity('3'))->status());
        $post = ['action' => 'comment', 'anchor' => 'Tea', 'content' => 'Which garden?', 'author' => 'Other'];
        self::assertSame(403, $this->call(new Identity('4', 'User', ['collaboration.reader']), $post)->status());
        $id = $this->call($this->author, $post)->data()['id'];
        $reply = ['action' => 'reply', 'id' => $id, 'content' => 'Sylhet'];
        self::assertSame(404, $this->call($this->editor, $reply + ['document' => 'story:2'])->status());
        self::assertSame(200, $this->call($this->editor, $reply)->status());
        $comments = $this->call($this->author)->data()['comments'];
        self::assertCount(2, $comments);
        self::assertSame('Asha', \array_column($comments, 'author', 'id')[$id]);
        self::assertContains($id, \array_column($comments, 'parent_id'));
        $scope = new TenantScope('other', $this->author, 'member');
        $this->tenants->run($scope, function () use ($id): void {
            self::assertSame([], $this->call($this->author)->data()['comments']);
            self::assertSame(404, $this->call($this->author, ['id' => $id])->status());
        });
    }

    public function test_document_directory_supplies_mentions_and_opt_in_delivery(): void
    {
        $app = $this->shippedApplication([
            'Collaboration' => ['enabled' => true],
            'Notifications' => ['enabled' => true],
            'database' => ['connections' => ['default' => ['dsn' => 'sqlite::memory:']]],
        ])->boot();
        $this->migrate($app);
        $container = $app->container();
        $inbox = $container->get(Notifications::class);
        $team = $container->get(Collaboration::class);
        $store = new MemoryStore();
        $queue = new Queue($store, $container->get(JobRunner::class), $container->get(HookEngine::class));
        $member = new Identity('2', 'Rafi', ['collaboration.editor'], ['email' => 'rafi@example.test']);
        $team->participants(static fn(string $doc): array => $doc === 'story' ? [$member] : [], $inbox, new Mailer(new ArrayTransport(), queue: $queue));
        self::assertSame(['Rafi'], $team->read($this->author, ['document' => 'story'])['mentions']);
        $comment = ['action' => 'comment', 'anchor' => 'Tea', 'content' => '@Rafi check this'];
        $team->write($this->author, $comment + ['document' => 'other']);
        self::assertSame(0, $inbox->unreadCount($member));
        $team->write($this->author, $comment + ['document' => 'story']);
        self::assertSame(1, $inbox->unreadCount($member));
        self::assertSame(1, $store->size('default'));
    }

    public function test_character_decisions_only_select_server_text(): void
    {
        $this->call($this->editor, ['action' => 'save', 'version' => 0, 'content' => '<p><strong>Tea</strong> 🍵</p>']);
        $id = $this->call($this->author, ['action' => 'suggest', 'version' => 1, 'content' => '<p><strong>Tea!</strong> ☕</p>'])->data()['id'];
        $diff = $this->call($this->editor, ['id' => $id, 'blocks' => 'characters'])->data();
        self::assertSame(['!', '☕'], \array_column($diff['characters'], 'after'));
        $accept = ['action' => 'accept', 'id' => $id, 'mode' => 'characters', 'version' => 1];
        self::assertSame(422, $this->call($this->editor, $accept + ['choices' => '1'])->status());
        $result = $this->call($this->editor, $accept + ['choices' => '10'])->data();
        self::assertSame('<p><strong>Tea!</strong> 🍵</p>', $result['content']);
    }

    public function test_review_decisions_conflicts_and_non_destructive_restores(): void
    {
        $save = ['action' => 'save', 'content' => '<p>Tea</p><script>skip</script>', 'version' => 0];
        self::assertSame(403, $this->call($this->author, $save)->status());
        $first = $this->call($this->editor, $save)->data();
        self::assertSame('<p>Tea</p>', $first['content']);
        self::assertSame(409, $this->call($this->editor, $save)->status());
        $suggest = ['action' => 'suggest', 'content' => '<p>Green tea</p>', 'version' => 1];
        $change = $this->call($this->author, $suggest)->data()['id'];
        $other = $this->call($this->author, $suggest)->data()['id'];
        $accept = ['action' => 'accept', 'version' => 1, 'id' => $change];
        self::assertSame(403, $this->call($this->author, $accept)->status());
        self::assertSame(2, $this->call($this->editor, $accept)->data()['version']);
        self::assertSame(409, $this->call($this->editor, ['id' => $other, 'version' => 2] + $accept)->status());
        self::assertSame(409, $this->call($this->editor, ['action' => 'reject', 'id' => $change])->status());
        self::assertSame(200, $this->call($this->editor, ['action' => 'reject', 'id' => $other])->status());
        $list = $this->call($this->editor)->data();
        self::assertSame('Asha', $list['revisions'][0]['author']);
        self::assertSame('Rafi', $list['changes'][0]['reviewer']);
        self::assertSame(2, $list['version']);
        $restore = ['action' => 'restore', 'version' => 2, 'id' => $first['id']];
        $result = $this->call($this->editor, $restore)->data();
        self::assertSame(3, $result['version']);
        self::assertSame('<p>Tea</p>', $result['content']);
        self::assertSame('<p>Green tea</p>', $this->call($this->editor, ['id' => $change])->data()['content']);
    }

    public function test_mentions_thread_states_and_partial_reviews(): void
    {
        $message = ['action' => 'comment', 'anchor' => 'Tea', 'content' => 'Hi @Rafi!'];
        $id = $this->call($this->author, $message)->data()['id'];
        self::assertSame([$id], $this->call($this->editor)->data()['notifications']);
        self::assertContains('Asha', $this->call($this->editor)->data()['mentions']);
        $read = ['action' => 'read', 'id' => $id];
        self::assertSame(404, $this->call($this->editor, $read + ['document' => 'other'])->status());
        self::assertSame(200, $this->call($this->editor, $read)->status());
        self::assertSame(['read' => true], $this->call($this->editor, $read)->data());
        self::assertSame([], $this->call($this->editor)->data()['notifications']);
        self::assertSame([], $this->call($this->author)->data()['notifications']);
        $resolve = ['action' => 'resolve', 'id' => $id];
        self::assertSame(403, $this->call($this->author, $resolve)->status());
        self::assertTrue($this->call($this->editor, $resolve)->data()['resolved']);
        $reply = ['action' => 'reply', 'content' => 'Great', 'id' => $id];
        self::assertSame(409, $this->call($this->author, $reply)->status());
        $this->call($this->editor, ['action' => 'reopen', 'id' => $id]);
        self::assertSame(200, $this->call($this->author, $reply)->status());
        $this->call($this->editor, ['action' => 'save', 'version' => 0, 'content' => '<p>Tea</p><p>Milk</p>']);
        $change = $this->call($this->author, ['action' => 'suggest', 'version' => 1, 'content' => '<p>Green</p><p>Water</p>'])->data();
        $accept = ['action' => 'accept', 'id' => $change['id'], 'version' => 1];
        self::assertCount(2, $this->call($this->editor, ['id' => $change['id'], 'blocks' => 1])->data()['blocks']);
        self::assertSame(422, $this->call($this->editor, $accept + ['choices' => '1'])->status());
        self::assertSame('<p>Green</p><p>Milk</p>', $this->call($this->editor, $accept + ['choices' => '10'])->data()['content']);
        foreach ([2, 3] as $version) {
            $this->call($this->editor, ['action' => 'save', 'version' => $version, 'content' => '<p>Tea</p>']);
        }
        self::assertSame([4, 3, 1], \array_column($this->call($this->editor)->data()['revisions'], 'version'));
    }
}
