<?php

declare(strict_types=1);

namespace App\Engine\Presentation;

use App\Engine\Cache\Cache;
use App\Engine\Container\Container;
use App\Engine\Mail\Mailer;
use App\Engine\Mail\Message;
use App\Engine\Storage\Storage;

/** Queue data only. Use application-defined task classes and trusted destinations. */
final readonly class TableWork
{
    public string $id;

    /** @param class-string<TableTask> $task
     * @param array<string,scalar|null> $context */
    public function __construct(private string $task, private array $context, private string $format = 'csv', private ?string $disk = null, private ?string $recipient = null, private ?string $action = null)
    {
        if (!\is_a($task, $action === null ? TableTask::class : TableBulkTask::class, true) || !\in_array($format, ['csv','xlsx','pdf'], true)) {
            throw new \InvalidArgumentException('Invalid table task.');
        }
        $this->id = \bin2hex(\random_bytes(16));
    }

    public static function progress(Cache $cache, string $id): mixed
    {
        return $cache->get('table.job.' . $id);
    }

    public function run(Container $container, Cache $cache): void
    {
        $done = 0;
        $total = null;
        $path = null;
        $status = function (string $state) use ($cache, &$done, &$total, &$path): void {
            $cache->set('table.job.' . $this->id, \compact('state', 'done', 'total', 'path'), 86400);
        };
        try {
            $status('running');
            $task = $container->get($this->task);
            $table = $task->table($this->context);
            if ($this->action !== null && $task instanceof TableBulkTask) {
                $total = $table->matching()->count();
                foreach ($table->matchingBatches($this->action) as $rows) {
                    $task->apply($this->action, $rows, $this->context);
                    $done += \count($rows);
                    $status('running');
                }
            } else {
                $disk = $container->get(Storage::class)->disk($this->disk);
                $filename = 'reports/' . $this->id . '.' . $this->format;
                if ($this->format === 'csv') {
                    $stream = \tmpfile();
                    if (!$stream) {
                        throw new \RuntimeException('Cannot open report stream.');
                    }
                    try {
                        Table::writeCsv($table->exportRows(), $stream);
                        \rewind($stream);
                        $disk->put($filename, $stream);
                    } finally {
                        if (\is_resource($stream)) {
                            \fclose($stream);
                        }
                    }
                } else {
                    $disk->put($filename, ($this->format === 'xlsx' ? $table->xlsx() : $table->pdf())->body());
                }
                $path = $filename;
                if ($this->recipient !== null) {
                    $message = Message::create()->to($this->recipient)->subject('Scheduled report')->text('Your report is attached.')->attachData($disk->get($filename), 'report.' . $this->format);
                    $container->get(Mailer::class)->queue($message);
                }
            }
            $status('complete');
        } catch (\Throwable $error) {
            $status('failed');
            throw $error;
        }
    }
}
