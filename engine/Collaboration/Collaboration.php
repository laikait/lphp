<?php

declare(strict_types=1);

namespace App\Engine\Collaboration;

use App\Engine\Auth\Authorizer;
use App\Engine\Auth\Identity;
use App\Engine\Auth\TenantContext;
use App\Engine\Config\Config;
use App\Engine\Database\Connection;
use App\Engine\Database\ConnectionManager;
use App\Engine\Database\Query\QueryBuilder;
use App\Engine\Http\HttpException;
use App\Engine\Mail\Mailer;
use App\Engine\Mail\Message;
use App\Engine\Notifications\Notifications;
use App\Engine\Presentation\RichText;
use App\Engine\Workflow\UniqueClaim;

final class Collaboration
{
    public const TABLE = 'editor_entries';

    public function __construct(
        private readonly ConnectionManager $connections,
        private readonly Authorizer $access,
        private readonly TenantContext $tenants,
        private readonly ?Config $config = null,
    ) {}

    /** @var (\Closure(string): iterable<Identity>)|null */
    private ?\Closure $directory = null;
    private ?Notifications $inbox = null;
    private ?Mailer $mailer = null;

    /** @param \Closure(string): iterable<Identity> $directory Authorized members of the current tenant and document only. */
    public function participants(\Closure $directory, ?Notifications $inbox = null, ?Mailer $mailer = null): void
    {
        $this->directory = $directory;
        $this->inbox = $inbox;
        $this->mailer = $mailer;
    }

    /** @return array<string,Identity> */
    private function members(string $document, Identity $actor): array
    {
        $members = [];
        if ($this->directory !== null) {
            foreach (($this->directory)($document) as $person) {
                if (!$person->isGuest() && !$person->is($actor->id)) {
                    $members[\hash('sha256', $person->id)] = $person;
                }
            }
        }
        return $members;
    }

    private static function mentioned(string $name, string $text): bool
    {
        return $name !== '' && (bool) \preg_match('/(?<![\pL\pN_])@' . \preg_quote($name, '/') . '(?![\pL\pN_])/iu', $text);
    }

    /** @param array<string,mixed> $data
     *  @return array<string,mixed>
     */
    public function read(Identity $actor, array $data): array
    {
        [$key, $rights] = $this->scope($actor, $data);
        $db = $this->connections->connection();
        if (isset($data['id'])) {
            $entry = self::find($db, $key, $data);
            if ($entry['kind'] === 'change' && isset($data['blocks'])) {
                $base = self::rows($db, $key, 'revision')->where('version', $entry['version'])->first();
                if (!$base) {
                    throw self::conflict();
                }
                if ($data['blocks'] === 'characters') {
                    return CharacterReview::review($base['content'], $entry['content']);
                }
                return ['blocks' => BlockReview::pairs($base['content'], $entry['content'])];
            }
            return ['content' => $entry['content']];
        }
        $version = self::version($db, $key);
        $fields = ['id', 'version', 'author', 'created_at', 'parent_id'];
        $comments = self::rows($db, $key, 'comment')->select(...[...$fields, 'anchor', 'anchor_pos', 'content', 'decision', 'author_key'])
            ->orderBy('created_at')->orderBy('id')->get();
        $own = [];
        foreach ($comments as $comment) {
            if ($comment['author_key'] === \hash('sha256', $actor->id)) {
                $own[$comment['id']] = true;
            }
        }
        $notifications = [];
        $read = \array_flip(\array_column(self::rows($db, $key, 'receipt')->where('author_key', \hash('sha256', $actor->id))->select('parent_id')->get(), 'parent_id'));
        $names = \array_column($this->members(\trim($data['document']), $actor), 'name');
        foreach (['presence', 'revision', 'comment'] as $kind) {
            $query = self::rows($db, $key, $kind)->where('author_key', '<>', \hash('sha256', $actor->id));
            $names = [...$names, ...\array_column($query->select('author')->orderByDesc('created_at')->limit(100)->get(), 'author')];
        }
        foreach ($comments as $i => $comment) {
            unset($comments[$i]['author_key']);
            if (!isset($read[$comment['id']]) && !isset($own[$comment['id']]) && (isset($own[$comment['parent_id'] ?? '']) ||
                self::mentioned($actor->name, $comment['content']))) {
                $notifications[] = $comment['id'];
            }
        }
        return [
            'mentions' => \array_values(\array_unique($names)),
            'notifications' => $notifications,
            'version' => $version,
            'permissions' => $rights,
            'comments' => $comments,
            'changes' => self::rows($db, $key, 'change')->select(...[...$fields, 'decision', 'reviewer', 'reviewed_at'])
                ->orderByDesc('created_at')->orderByDesc('id')->get(),
            'revisions' => self::rows($db, $key, 'revision')->select(...$fields)
                ->orderByDesc('version')->get(),
        ];
    }

    /** @param array<string,mixed> $data
     *  @return array<string,mixed>
     */
    public function write(Identity $actor, array $data): array
    {
        [$key, $rights] = $this->scope($actor, $data);
        $action = $data['action'] ?? '';
        $permission = match ($action) {
            'save', 'restore' => 'save',
            'accept', 'reject', 'resolve', 'reopen' => 'review',
            'presence', 'read' => 'view',
            'comment', 'reply' => 'comment',
            'suggest' => 'suggest',
            default => throw new HttpException(422, 'Unknown editor action.'),
        };
        if ($permission !== 'view' && !$rights[$permission]) {
            throw HttpException::forbidden();
        }
        $db = $this->connections->connection();
        $retain = $this->config?->int('Collaboration.retain') ?? 0;
        $members = $action === 'comment' || $action === 'reply' ? $this->members(\trim($data['document']), $actor) : [];
        return $db->transaction(function () use ($members, $rights, $retain, $actor, $db, $key, $data, $action): array {
            $version = self::version($db, $key);
            $name = \mb_substr(\trim($actor->name) ?: 'Contributor', 0, 191);
            $author = \hash('sha256', $actor->id);
            $row = [
                'id' => \bin2hex(\random_bytes(32)), 'document_key' => $key, 'version' => $version,
                'author_key' => $author, 'author' => $name, 'created_at' => \time(),
            ];
            if ($action === 'read') {
                $row['parent_id'] = self::find($db, $key, $data, 'comment')['id'];
                $row['id'] = \hash('sha256', 'read:' . $author . ':' . $row['parent_id']);
                UniqueClaim::insert($db, self::TABLE, $row + ['kind' => 'receipt', 'content' => '']);
                return ['read' => true];
            }
            if ($action === 'presence') {
                $people = self::rows($db, $key, 'presence');
                $people->where('created_at', '<', \time() - 15)->delete();
                $row['kind'] = 'presence';
                $row['content'] = '';
                $row['version'] = (int) ($data['version'] ?? 0);
                $row['anchor_pos'] = \max(0, \min(2147483647, (int) ($data['position'] ?? 0)));
                $people->where('author_key', $author)->delete();
                $db->table(self::TABLE)->insert($row);
                return ['channel' => $key, 'version' => $version, 'permissions' => $rights, 'latest' => \hash('sha256', $key . ':' . $version),
                    'people' => $people->where('author_key', '<>', $author)->select('author', 'anchor_pos', 'version')->get()];
            }
            if ($action === 'resolve' || $action === 'reopen') {
                $thread = self::find($db, $key, $data, 'comment');
                if ($thread['parent_id'] !== null) {
                    throw new HttpException(422, 'Choose the original comment.');
                }
                $resolved = $action === 'resolve';
                self::rows($db, $key, 'comment')->where('id', $thread['id'])->update([
                    'decision' => $resolved ? 'resolved' : null, 'reviewer' => $name,
                    'reviewer_key' => $author, 'reviewed_at' => \time(),
                ]);
                return ['resolved' => $resolved];
            }
            if ($action === 'comment' || $action === 'reply') {
                $row['kind'] = 'comment';
                $row['content'] = self::text($data['content'] ?? null, 4000);
                if ($action === 'reply') {
                    $parent = self::find($db, $key, $data, 'comment');
                    if ($parent['decision'] === 'resolved') {
                        throw new HttpException(409, 'Reopen the thread before replying.');
                    }
                    if ($parent['parent_id'] !== null) {
                        throw new HttpException(422, 'Reply to the original comment.');
                    }
                    $row['parent_id'] = $parent['id'];
                } else {
                    $row['anchor'] = self::text($data['anchor'] ?? null, 1000);
                    $pos = \filter_var($data['position'] ?? null, FILTER_VALIDATE_INT);
                    if ($pos !== false && $pos > 0 && $pos <= 2147483647) {
                        $row['anchor_pos'] = $pos;
                    }
                }
                $db->table(self::TABLE)->insert($row);
                foreach ($members as $hash => $person) {
                    if ($hash !== ($parent['author_key'] ?? null) && !self::mentioned($person->name, $row['content'])) {
                        continue;
                    }
                    $title = 'New editor comment';
                    $message = $name . ' mentioned you or replied to your comment in ' . \trim($data['document']) . '.';
                    $this->inbox?->send($person->id, $title, $message, dedupeKey: $row['id']);
                    $email = $person->attributes['email'] ?? null;
                    if (\is_string($email) && \filter_var($email, FILTER_VALIDATE_EMAIL)) {
                        $this->mailer?->queue(Message::create()->to($email)->subject($title)->text($message));
                    }
                }
                return ['id' => $row['id']];
            }
            if ($action !== 'reject' && \filter_var($data['version'] ?? null, FILTER_VALIDATE_INT) !== $version) {
                throw self::conflict();
            }
            if ($action === 'accept' || $action === 'reject') {
                $change = self::find($db, $key, $data, 'change');
                if ($action === 'accept' && (int) $change['version'] !== $version) {
                    throw self::conflict();
                }
                $decision = $action;
                $reviewed = $change['content'];
                if ($action === 'accept' && isset($data['choices'])) {
                    $base = self::rows($db, $key, 'revision')->where('version', $version)->first();
                    $reviewed = ($data['mode'] ?? '') === 'characters'
                        ? CharacterReview::review($base['content'] ?? '', $change['content'], $data['choices'])['content']
                        : BlockReview::select($base['content'] ?? '', $change['content'], $data['choices']);
                    if ($reviewed === ($base['content'] ?? '')) {
                        $decision = 'reject';
                    } elseif ($reviewed !== $change['content']) {
                        $decision = 'partial';
                    }
                }
                $updated = self::rows($db, $key, 'change')->where('id', $change['id'])->whereNull('decision')
                    ->update(['decision' => $decision, 'reviewer_key' => $author, 'reviewer' => $name, 'reviewed_at' => \time()]);
                if (!$updated) {
                    throw new HttpException(409, 'This change was already reviewed.');
                }
                if ($decision === 'reject') {
                    return ['version' => $version, 'decision' => 'reject'];
                }
                $row['content'] = $reviewed;
                $row['parent_id'] = $change['id'];
                $row['author'] = $change['author'];
                $row['author_key'] = $change['author_key'];
            } elseif ($action === 'restore') {
                $source = self::find($db, $key, $data, 'revision');
                $row['parent_id'] = $source['id'];
                $row['content'] = $source['content'];
            } else {
                $source = $data['content'] ?? null;
                if (!\is_string($source) || \strlen($source) > 1048576 || !\mb_check_encoding($source, 'UTF-8')) {
                    throw new HttpException(422, 'Use UTF-8 HTML up to 1 MB.');
                }
                $row['content'] = RichText::clean($source);
                if ($source !== '' && $row['content'] === '') {
                    throw new HttpException(422, 'No supported content remains.');
                }
                if ($action === 'suggest') {
                    if (!$version) {
                        throw new HttpException(409, 'Save an initial revision before suggesting edits.');
                    }
                    $row['kind'] = 'change';
                    $db->table(self::TABLE)->insert($row);
                    return ['id' => $row['id'], 'version' => $version];
                }
            }
            // A competing writer claiming this version rolls back the review decision too.
            $row['kind'] = 'revision';
            $row['version'] = $version + 1;
            $row['id'] = \hash('sha256', $key . ':' . $row['version']);
            if (!UniqueClaim::insert($db, self::TABLE, $row)) {
                throw self::conflict();
            }
            if ($retain > 0 && $row['version'] > $retain) {
                $cutoff = $row['version'] - $retain;
                $old = self::rows($db, $key, 'revision')->where('version', '<=', $cutoff);
                $protected = self::rows($db, $key, 'change')->where('version', '<=', $cutoff)->select('version')->get();
                $keep = \array_unique(\array_column($protected, 'version'));
                if (\count($keep) < 900) {
                    ($keep ? $old->whereNotIn('version', $keep) : $old)->delete();
                } else {
                    $versions = \array_column($old->select('version')->get(), 'version');
                    foreach (\array_chunk(\array_diff($versions, $keep), 400) as $batch) {
                        $old->whereIn('version', $batch)->delete();
                    }
                }
            }
            return ['id' => $row['id'], 'version' => $row['version'], 'content' => $row['content']];
        });
    }

    /** @param array<string,mixed> $data
     *  @return array{string,array<string,bool>}
     */
    private function scope(Identity $actor, array $data): array
    {
        if ($actor->isGuest()) {
            throw HttpException::unauthorized();
        }
        $document = self::text($data['document'] ?? null, 255);
        $tenant = $this->tenants->current();
        if ($tenant !== null && !$actor->is($tenant->actor->id)) {
            throw HttpException::forbidden();
        }
        $this->access->authorize($actor, 'collaboration.view', $document);
        $rights = [];
        foreach (['save', 'comment', 'suggest', 'review'] as $right) {
            $rights[$right] = $this->access->allows($actor, 'collaboration.' . $right, $document);
        }
        return [\hash('sha256', ($tenant->id ?? '') . ':' . $document), $rights];
    }

    private static function text(mixed $value, int $limit): string
    {
        if (!\is_string($value) || \trim($value) === '' || !\mb_check_encoding($value, 'UTF-8') || \mb_strlen($value) > $limit) {
            throw new HttpException(422, 'Enter non-empty text up to ' . $limit . ' characters.');
        }
        return \trim($value);
    }

    private static function conflict(): HttpException
    {
        return new HttpException(409, 'The shared revision has changed. Compare the latest version before continuing.');
    }

    private static function rows(Connection $db, string $key, string $kind): QueryBuilder
    {
        return $db->table(self::TABLE)->where('document_key', $key)->where('kind', $kind);
    }

    private static function version(Connection $db, string $key): int
    {
        $latest = self::rows($db, $key, 'revision')->select('version')->orderByDesc('version')->first();
        return (int) ($latest['version'] ?? 0);
    }

    /** @param array<string,mixed> $data
     *  @return array<string,mixed>
     */
    private static function find(Connection $db, string $key, array $data, ?string $kind = null): array
    {
        $id = self::text($data['id'] ?? null, 64);
        $entry = $db->table(self::TABLE)->where('document_key', $key)->where('id', $id)->first();
        if (!$entry || ($kind !== null && $entry['kind'] !== $kind)) {
            throw HttpException::notFound();
        }
        return $entry;
    }
}
