<?php

declare(strict_types=1);

namespace App\Engine\Presentation;

use App\Engine\Http\UploadedFile;
use App\Engine\Schema\Field;
use App\Engine\Schema\FieldType;

/** Options attached to one field while the form is being composed. */
final class FormField
{
    public const DEFAULT_YEAR_RANGE = 100;

    public ColorFormat $colorFormat = ColorFormat::Hex;
    /** @var list<string>|null */
    public ?array $palette = null;
    public int $yearsBackward = self::DEFAULT_YEAR_RANGE;
    public int $yearsForward = self::DEFAULT_YEAR_RANGE;
    public bool $disabled = false;
    public bool $readonly = false;
    public bool $searchable = false;
    public bool $preview = false;
    public bool $drop = false;
    public bool $toggle = false;
    public ?string $rich = null;
    public ?string $imageLibrary = null;
    /** @var array<string,int|string|bool|list<string>> */
    public array $editor = [];
    /** @var array<string,string> */
    public array $editorLabels = [];
    public bool $repeat = false;
    public int $limit = 1;
    public ?string $remote = null;
    public ?string $parent = null;
    public ?string $condition = null;
    public string $expected = '';
    public int $section = 0;
    public ?SelectOptions $select = null;
    /** @var array<int|string,SelectOptions> */
    public array $dependent = [];
    /** @var (\Closure(string,string):bool)|null */
    public ?\Closure $allowed = null;
    public string $label;
    public string $class = '';
    public string $placeholder = '';
    public string $accept = '';
    public ?string $template = null;
    public ?string $icon = null;
    public int $rows = 4;
    public int $span = 1;
    public int $maxBytes = 10485760;
    public int|float|null $min = null;
    public int|float|null $max = null;
    /** @var array<int|string,string> */
    public array $options = [];

    public function __construct(public Field $field, public string $type)
    {
        $this->label = \ucfirst(\str_replace('_', ' ', $field->name));
    }

    /** @param array<string,mixed> $values */
    public function parentValue(array $values): string
    {
        $value = $values[$this->parent ?? ''] ?? '';
        return \is_scalar($value) ? (string) $value : '';
    }

    /** @param array<string,mixed> $values
     */
    public function choices(array $values): SelectOptions
    {
        return $this->dependent ? ($this->dependent[$this->parentValue($values)] ?? new SelectOptions()) : ($this->select ?? new SelectOptions());
    }

    /** @param array<string,mixed> $values */
    public function definition(array $values = []): Field
    {
        $field = $this->field;
        if ($this->min !== null || $this->max !== null) {
            $field = $field->range($this->min, $this->max);
        }
        if ($this->allowed !== null) {
            $parent = $this->parentValue($values);
            $allowed = $this->allowed;
            $enabled = $this->choices($values)->enabled;
            $field = $field->check('an available option', static fn(string|int $id): bool => ($enabled[$id] ?? true) && $allowed((string) $id, $parent));
        } elseif ($this->type === 'select' || $this->type === 'radio') {
            $choices = \array_keys($this->type === 'radio' ? $this->options : \array_filter($this->choices($values)->enabled));
            if ($field->type === FieldType::String) {
                $choices = \array_map('strval', $choices);
            }
            if (!$choices) {
                $field = $field->check('an available option', static fn(): bool => false);
            } else {
                $field = isset($field->describe()['oneOf'])
                    ? $field->check('an available option', static fn(string|int $id): bool => \in_array($id, $choices, true))
                    : $field->oneOf($choices);
            }
        }
        if ($this->type === 'date') {
            $field = $field->check('a valid date', static function (string $value): bool {
                return \preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $m)
                    && \checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
            });
        }
        if ($this->type === 'email') {
            $field = $field->check('an email address', static fn(string $value): bool => \filter_var($value, FILTER_VALIDATE_EMAIL) !== false);
        }

        if ($this->type === 'color') {
            $format = $this->colorFormat;
            $pattern = '/^' . $format->pattern() . '$/D';
            $field = $field->check('a color like ' . $format->example(), static fn(string $value): bool => \preg_match($pattern, $value) === 1);
        }
        if ($this->type === 'time' || $this->type === 'datetime-local') {
            $format = $this->type === 'time' ? 'H:i' : 'Y-m-d\TH:i';
            $field = $field->check('a valid local time', static fn(string $v): bool =>
                !\str_contains($v, "\0") && ($date = \DateTimeImmutable::createFromFormat('!' . $format, $v)) !== false && $date->format($format) === $v);
        }
        if ($this->limit > 1) {
            $list = Field::listOf($field->name, $field->required())->size(1, $this->limit);
            return $field->isRequired() ? $list : $list->optional();
        }
        return $field;
    }

    public function uploadError(?UploadedFile $file): ?string
    {
        if ($file === null || $file->error() === UPLOAD_ERR_NO_FILE) {
            return $this->field->isRequired() ? 'is required' : null;
        }
        if (!$file->isValid() || !\is_file($file->temporaryPath())) {
            return 'upload failed';
        }
        $size = \filesize($file->temporaryPath());
        if ($size === false || $file->size() > $this->maxBytes || $size > $this->maxBytes) {
            return 'file is too large';
        }
        if ($this->accept === '') {
            return null;
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file->temporaryPath());
        foreach (\explode(',', \strtolower($this->accept)) as $rule) {
            $rule = \trim($rule);
            if ($rule === '') {
                continue;
            }
            if (\str_starts_with($rule, '.') && \str_ends_with(\strtolower($file->clientName()), $rule)) {
                return null;
            }
            if ($mime && ($rule === $mime || (\str_ends_with($rule, '/*') && \str_starts_with($mime, \substr($rule, 0, -1))))) {
                return null;
            }
        }

        return 'file type is not accepted';
    }
}
