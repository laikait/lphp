<?php

declare(strict_types=1);

namespace App\Engine\Presentation;

final class TableColumn
{
    /** @var (\Closure(array<string,mixed>):mixed)|null */
    public ?\Closure $compute = null;
    public ?TableRelation $relation = null;
    /** @var (\Closure(array<string,mixed>):Form)|null */
    public ?\Closure $form = null;
    public ?TableAction $editor = null;
    public bool $sortable = false;
    public bool $searchable = false;
    public bool $badge = false;
    public string $visual = '';
    public string $input = 'text';
    public int $scale = 1;
    /** @var array<int|string,string> */
    public array $tones = [];
    public string $class = '';

    /** @var \Closure(mixed, array<string,mixed>):string|null */
    public ?\Closure $formatter = null;

    public function __construct(public readonly string $name, public readonly string $label) {}

    /** @param array<string,mixed> $row */
    public function display(array $row): string
    {
        $value = $row[$this->name] ?? null;
        if ($this->formatter !== null) {
            return ($this->formatter)($value, $row);
        }
        if (\is_bool($value)) {
            return $value ? '1' : '0';
        }

        return \is_scalar($value) ? (string) $value : '';
    }
}
