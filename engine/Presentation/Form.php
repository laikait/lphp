<?php

declare(strict_types=1);

namespace App\Engine\Presentation;

use App\Engine\Http\Request;
use App\Engine\Http\UploadedFile;
use App\Engine\Localization\Locale;
use App\Engine\Media\MediaManager;
use App\Engine\Model\Model;
use App\Engine\Routing\Router;
use App\Engine\Schema\Field;
use App\Engine\Schema\FieldType;
use App\Engine\Schema\Schema;
use App\Engine\Schema\SchemaException;
use App\Engine\Schema\ValidationError;
use App\Engine\Schema\ValidationResult;
use App\Engine\Security\Csrf;
use App\Engine\Template\TemplateManager;

final class Form extends Component
{
    /** @var array<string, FormField> */
    private array $fields = [];
    /** @var array<string,mixed> */
    private array $values = [];
    private ?FormField $current = null;
    private ?string $action = null;
    private string $method = 'POST';
    private int $columns = 1;
    private string $button = 'Submit';
    private ?string $buttonIcon = null;
    private bool $bound = false;
    /** @var array<int,array{string,string}> */
    private array $sections = [];
    private bool $multipart = false;

    public function __construct(private readonly string $name, ?Request $request, Csrf $csrf, ?TemplateManager $templates, ?Router $router = null)
    {
        parent::__construct($request, $csrf, $templates, $router);
    }

    /** @param array<string,string|int|float> $parameters */
    public function action(string $path, array $parameters = []): self
    {
        $target = $this->target($path, $parameters);
        if ($target instanceof NamedTarget) {
            $this->method($target->method());
            $this->action = self::local($target->url());
        } else {
            $this->action = $target;
        }

        return $this;
    }

    public function method(string $method): self
    {
        $method = \strtoupper($method);
        if (!\in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            throw new \InvalidArgumentException('Unsupported form method.');
        }
        $this->method = $method;

        return $this;
    }

    public function grid(int $columns): self
    {
        if ($columns < 1 || $columns > 12) {
            throw new \InvalidArgumentException('Use 1 to 12 grid columns.');
        }
        $this->columns = $columns;

        return $this;
    }

    public function field(Field $field, ?string $type = null): self
    {
        $name = self::identifier($field->name);
        if (!$field->type->isScalar() || $name === '_method' || $name === Csrf::FIELD || isset($this->fields[$name])) {
            throw new \InvalidArgumentException('Use distinct scalar fields and reserve the CSRF field.');
        }
        $types = match ($field->type) {
            FieldType::Bool => ['checkbox'],
            FieldType::Int => ['number', 'select', 'radio'],
            FieldType::Float => ['number'],
            default => ['text', 'email', 'textarea', 'select', 'radio', 'date', 'time', 'datetime-local', 'color', 'file', 'password', 'hidden'],
        };
        $type ??= $types[0];
        if (!\in_array($type, $types, true)) {
            throw new \InvalidArgumentException('Control is incompatible with the field type.');
        }
        $this->multipart = $this->multipart || $type === 'file';
        $this->fields[$name] = $this->current = new FormField($field, $type);
        $this->current->section = \count($this->sections);

        return $this;
    }

    public function text(string $name): self
    {
        return $this->field(Field::string($name)->optional());
    }

    public function email(string $name): self
    {
        return $this->field(Field::string($name)->optional(), 'email');
    }

    public function password(string $name): self
    {
        return $this->field(Field::string($name)->optional(), 'password');
    }

    public function hidden(string $name): self
    {
        return $this->field(Field::string($name)->optional(), 'hidden');
    }

    public function number(string $name): self
    {
        return $this->field(Field::float($name)->optional());
    }

    public function integer(string $name): self
    {
        return $this->field(Field::int($name)->optional());
    }

    public function textarea(string $name): self
    {
        return $this->field(Field::string($name)->optional(), 'textarea');
    }

    public function date(string $name): self
    {
        return $this->field(Field::string($name)->optional(), 'date');
    }

    public function file(string $name): self
    {
        return $this->field(Field::string($name)->optional(), 'file');
    }

    public function checkbox(string $name): self
    {
        return $this->field(Field::bool($name)->optional());
    }

    public function select(string $name): self
    {
        return $this->field(Field::string($name)->optional(), 'select');
    }

    public function radio(string $name): self
    {
        return $this->field(Field::string($name)->optional(), 'radio');
    }

    public function time(string $name): self
    {
        return $this->field(Field::string($name)->optional(), 'time');
    }

    public function dateTime(string $name): self
    {
        return $this->field(Field::string($name)->optional(), 'datetime-local');
    }

    /** Dropdown offsets from the displayed year. These do not restrict valid dates. */
    public function yearRange(int $backward = FormField::DEFAULT_YEAR_RANGE, int $forward = FormField::DEFAULT_YEAR_RANGE): self
    {
        $field = $this->last();
        if (!\in_array($field->type, ['date', 'datetime-local'], true)) {
            throw new \LogicException('Add a date or date-time field first.');
        }
        if ($backward < 0 || $forward < 0 || $backward > 9998 || $forward > 9998) {
            throw new \InvalidArgumentException('Year offsets must be between 0 and 9998.');
        }
        $field->yearsBackward = $backward;
        $field->yearsForward = $forward;

        return $this;
    }

    public function color(string $name): self
    {
        return $this->field(Field::string($name)->optional(), 'color');
    }

    private function colorField(): FormField
    {
        $field = $this->last();
        if ($field->type !== 'color') {
            throw new \LogicException('Add a color field first.');
        }
        return $field;
    }

    public function alpha(bool $enabled = true): self
    {
        $field = $this->colorField();
        $field->colorFormat = $field->colorFormat->withAlpha($enabled);
        return $this;
    }

    public function format(string $format): self
    {
        $field = $this->colorField();
        $target = ColorFormat::tryFrom(\strtolower($format)) ?? throw new \InvalidArgumentException('Use hex, hexa, rgb, rgba, hsl or hsla.');
        $field->colorFormat = $target->withAlpha($target->hasAlpha() || $field->colorFormat->hasAlpha());
        return $this;
    }

    /** @param list<string> $colors */
    public function palette(array $colors): self
    {
        foreach ($colors as $color) {
            if (!\is_string($color) || !\preg_match('/^#[a-f0-9]{6}$/iD', $color)) {
                throw new \InvalidArgumentException('Palette colors must use six-digit HEX.');
            }
        }
        $this->colorField()->palette = \array_values($colors);
        return $this;
    }

    public function readonly(): self
    {
        $this->last()->readonly = true;
        return $this;
    }

    public function disabled(): self
    {
        $this->last()->disabled = true;
        return $this;
    }

    public function searchable(): self
    {
        $this->last()->searchable = true;
        return $this;
    }

    public function preview(): self
    {
        $this->last()->preview = true;
        return $this;
    }

    public function dropzone(): self
    {
        $this->last()->drop = true;
        return $this;
    }

    public function toggle(string $name): self
    {
        $this->checkbox($name)->last()->toggle = true;
        return $this;
    }

    public function richText(string $name, string $format = 'markdown', ?string $imageLibrary = null): self
    {
        if (!\in_array($format, ['markdown', 'html'], true)) {
            throw new \InvalidArgumentException('Use markdown or html for rich text.');
        }
        $this->textarea($name)->last()->rich = $format;
        if ($imageLibrary !== null) {
            if ($format !== 'html') {
                throw new \InvalidArgumentException('The image library requires HTML mode.');
            }
            $this->last()->imageLibrary = $this->destination($imageLibrary);
        }
        return $this;
    }

    private function htmlEditor(): FormField
    {
        $field = $this->last();
        if ($field->rich !== 'html') {
            throw new \LogicException('Editor options require a rich text field in HTML mode.');
        }
        return $field;
    }

    private const TOOLS = [
        'undo', 'redo', 'heading', 'size', 'bold', 'italic', 'underline', 'strike', 'subscript', 'superscript',
        'color', 'highlight', 'clear', 'left', 'center', 'right', 'justify', 'bulletList', 'orderedList',
        'indent', 'outdent', 'quote', 'code', 'codeBlock', 'divider', 'link', 'unlink', 'image', 'table',
        'typography', 'find', 'insert',
    ];

    /** @param string|list<string> $preset */
    public function toolbar(string|array $preset): self
    {
        if (\is_array($preset)) {
            $seen = [];
            $separator = true;
            foreach ($preset as $tool) {
                if ($tool === '|' && !$separator) {
                    $separator = true;
                    continue;
                }
                if (!\in_array($tool, self::TOOLS, true) || isset($seen[$tool])) {
                    throw new \InvalidArgumentException('Use distinct toolbar controls and separate groups with a single |.');
                }
                $seen[$tool] = true;
                $separator = false;
            }
            if ($separator || !\array_is_list($preset)) {
                throw new \InvalidArgumentException('Supply an ordered list ending with a toolbar control.');
            }
        } elseif (!\in_array($preset, ['basic', 'full'], true)) {
            throw new \InvalidArgumentException('Choose basic, full or an ordered list of controls.');
        }
        $this->htmlEditor()->editor['toolbar'] = $preset;
        return $this;
    }

    /** @param array<string,string> $labels English interface label to translated text. */
    public function editorLocale(string $locale, array $labels = []): self
    {
        $locale = Locale::normalize($locale) ?? throw new \InvalidArgumentException('Invalid editor locale.');
        foreach ($labels as $key => $value) {
            if (!\is_string($key) || \trim($key) === '' || !\is_string($value) || \trim($value) === '') {
                throw new \InvalidArgumentException('Editor labels require non-empty text keys and values.');
            }
        }
        $field = $this->htmlEditor();
        $field->editor['locale'] = $locale;
        $field->editorLabels = $labels;
        return $this;
    }

    private function editorOptions(FormField $field): string
    {
        $options = $field->editor;
        $labels = $field->editorLabels;
        $locale = $options['locale'] ?? 'en';
        $bengali = \is_string($locale) && \explode('-', $locale)[0] === 'bn';
        if ($bengali || $this->hasTranslator()) {
            foreach (EditorLabels::BENGALI as $key => $fallback) {
                $text = $this->translated($key);
                if ($text !== $key || $bengali) {
                    $labels[$key] ??= $text !== $key ? $text : $fallback;
                }
            }
        }
        if ($labels !== []) {
            $options['labels'] = $labels;
        }
        return $options === [] ? '' : ' data-editor="' . self::e(\json_encode($options, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) . '"';
    }

    /** @param array<string,string|int|float> $parameters */
    public function imageLibrary(string $path, array $parameters = []): self
    {
        $this->htmlEditor()->imageLibrary = $this->destination($path, $parameters);
        return $this;
    }

    /** @param array<string,string|int|float> $parameters */
    public function attachmentLibrary(string $path, array $parameters = []): self
    {
        $this->htmlEditor()->editor['attachments'] = $this->destination($path, $parameters);
        return $this;
    }

    public function autosave(int $seconds = 30, string $key = ''): self
    {
        if ($seconds < 1 || $seconds > 86400) {
            throw new \InvalidArgumentException('Choose an autosave interval of 1 to 86400 seconds.');
        }
        $this->htmlEditor()->editor['autosave'] = $seconds;
        $this->last()->editor['draftKey'] = $key;
        return $this;
    }

    public function wordCount(bool $show = true): self
    {
        $this->htmlEditor()->editor['wordCount'] = $show;
        return $this;
    }

    public function readingTime(bool $show = true): self
    {
        $this->htmlEditor()->editor['readingTime'] = $show;
        return $this;
    }

    public function templates(bool $enable = true): self
    {
        $this->htmlEditor()->editor['templates'] = $enable;
        return $this;
    }

    public function blockEditing(bool $enable = true): self
    {
        $this->htmlEditor()->editor['blockEditing'] = $enable;
        return $this;
    }

    public function outline(bool $enable = true): self
    {
        $this->htmlEditor()->editor['outline'] = $enable;
        return $this;
    }

    public function devicePreview(bool $enable = true): self
    {
        $this->htmlEditor()->editor['devicePreview'] = $enable;
        return $this;
    }

    public function contextMenu(bool $enable = true): self
    {
        $this->htmlEditor()->editor['contextMenu'] = $enable;
        return $this;
    }

    public function editorTheme(string $name): self
    {
        if (!\preg_match('/^[a-zA-Z][a-zA-Z0-9_-]{0,63}$/D', $name)) {
            throw new \InvalidArgumentException('Use a short theme identifier.');
        }
        $this->htmlEditor()->editor['theme'] = $name;
        return $this;
    }

    public function seoMetadata(string $title = 'seo_title', string $description = 'seo_description'): self
    {
        $field = $this->htmlEditor();
        $this->field(Field::string($title)->optional()->length(null, 255), 'hidden');
        $this->field(Field::string($description)->optional()->length(null, 1000), 'hidden');
        $this->current = $field;
        $field->editor['seo'] = [$title, $description];
        return $this;
    }

    public function editorPreset(string $preset): self
    {
        if (!\in_array($preset, ['compact', 'article', 'document'], true)) {
            throw new \InvalidArgumentException('Choose compact, article or document.');
        }
        $this->htmlEditor()->editor['preset'] = $preset;
        return $this;
    }

    public function editorSocket(string $url): self
    {
        $field = $this->htmlEditor();
        if (!isset($field->editor['live']) || !\filter_var($url, FILTER_VALIDATE_URL) || !\in_array(\parse_url($url, PHP_URL_SCHEME), ['ws', 'wss'], true)) {
            throw new \InvalidArgumentException('Enable live editing first and supply a WebSocket URL.');
        }
        $field->editor['socket'] = $url;
        return $this;
    }

    public function liveEditing(int $seconds = 2): self
    {
        $field = $this->htmlEditor();
        if (!isset($field->editor['collaboration']) || $seconds < 1 || $seconds > 10) {
            throw new \InvalidArgumentException('Enable collaboration first and use a live interval of 1–10 seconds.');
        }
        $field->editor['live'] = $seconds;
        return $this;
    }

    public function collaboration(?string $document = null, ?string $endpoint = null): self
    {
        $field = $this->htmlEditor();
        $document ??= ($this->request?->path() ?? '/') . ':' . $this->name . ':' . $field->field->name;
        if (\trim($document) === '' || \mb_strlen($document) > 255) {
            throw new \InvalidArgumentException('Use a stable document key of 1 to 255 characters.');
        }
        $field->editor['document'] = \trim($document);
        $endpoint ??= $this->router?->route('collaboration.read') !== null
            ? 'collaboration.read' : ($this->request?->basePath() ?? '') . '/editor/collaboration';
        $field->editor['collaboration'] = $this->destination($endpoint);
        return $this;
    }

    public function comments(bool $enable = true): self
    {
        $this->htmlEditor()->editor['comments'] = $enable;
        return $this;
    }

    public function trackChanges(bool $enable = true): self
    {
        $this->htmlEditor()->editor['trackChanges'] = $enable;
        return $this;
    }

    public function revisionHistory(bool $enable = true): self
    {
        $this->htmlEditor()->editor['revisionHistory'] = $enable;
        return $this;
    }

    public function authorAttribution(bool $enable = true): self
    {
        $this->htmlEditor()->editor['authorAttribution'] = $enable;
        return $this;
    }

    public function height(int $pixels): self
    {
        if ($pixels < 100 || $pixels > 2000) {
            throw new \InvalidArgumentException('Choose an editor height of 100 to 2000 pixels.');
        }
        $this->htmlEditor()->editor['height'] = $pixels;
        return $this;
    }

    public function fieldset(string $label): self
    {
        $this->sections[] = ['fieldset', $label];
        return $this;
    }

    public function step(string $label): self
    {
        $this->sections[] = ['step', $label];
        return $this;
    }

    public function tab(string $label): self
    {
        $this->sections[] = ['tab', $label];
        return $this;
    }

    public function accordion(string $label): self
    {
        $this->sections[] = ['accordion', $label];
        return $this;
    }

    public function model(Model $model): self
    {
        return $this->fill($model->attributes());
    }

    public function multiple(int $limit = 20): self
    {
        if (!\in_array($this->last()->type, ['select', 'file'], true)) {
            throw new \LogicException('Use multiple for selects and files.');
        }
        return $this->limit($limit);
    }

    public function repeatable(int $limit = 10): self
    {
        if ($this->last()->rich === 'html') {
            throw new \LogicException('Give each HTML editor a distinct field name.');
        }
        if (!\in_array($this->last()->type, ['text','email','number','date','time','datetime-local','color','textarea'], true)) {
            throw new \LogicException('Repeat a text, numeric, date, time or color field.');
        }
        $this->last()->repeat = true;
        return $this->limit($limit);
    }

    private function limit(int $limit): self
    {
        if ($limit < 2 || $limit > 100) {
            throw new \InvalidArgumentException('Use a limit between 2 and 100.');
        }
        $this->last()->limit = $limit;
        return $this;
    }

    private function parentName(string $name): string
    {
        $field = $this->fields[$name] ?? null;
        if (!$field || $field === $this->last() || $field->limit > 1 || \in_array($field->type, ['file','password'], true)) {
            throw new \LogicException('Declare a scalar parent field first.');
        }
        return $name;
    }

    public function visibleWhen(string $field, string|int $value): self
    {
        $this->last()->condition = $this->parentName($field);
        $this->last()->expected = (string) $value;
        return $this;
    }

    /** @param array<int|string,array<int|string,mixed>> $choices */
    public function dependsOn(string $field, array $choices): self
    {
        if ($this->last()->type !== 'select' || $this->last()->remote !== null || !$choices) {
            throw new \LogicException('Use a local select and a non-empty map of choices.');
        }
        $this->last()->parent = $this->parentName($field);
        $this->last()->dependent = \array_map(static fn(array $items): SelectOptions => new SelectOptions($items), $choices);
        return $this;
    }

    /** @param \Closure(string,string):bool $allowed
     *  @param array<string,string|int|float> $parameters
     */
    public function remote(string $url, \Closure $allowed, ?string $parent = null, array $parameters = []): self
    {
        $control = $this->last();
        if ($control->type !== 'select' || $control->dependent) {
            throw new \LogicException('Remote options require a select.');
        }
        $control->remote = $this->destination($url, $parameters);
        $control->allowed = $allowed;
        $control->parent = $parent === null ? null : $this->parentName($parent);
        return $this->searchable();
    }

    private function active(FormField $control): bool
    {
        if ($control->disabled || ($control->readonly && $control->type === 'file')) {
            return false;
        }
        if ($control->condition === null) {
            return true;
        }
        $parent = $this->fields[$control->condition];
        $value = $this->values[$control->condition] ?? ($parent->field->hasDefault() ? $parent->field->defaultValue() : '');
        return $this->active($parent) && \is_scalar($value) && (\is_bool($value) ? (string) (int) $value : (string) $value) === $control->expected;
    }

    private function last(): FormField
    {
        return $this->current ?? throw new \LogicException('Add a field first.');
    }

    public function label(string $label): self
    {
        $this->last()->label = $label;

        return $this;
    }

    public function css(string $classes): self
    {
        $this->last()->class = $classes;

        return $this;
    }

    public function placeholder(string $value): self
    {
        $this->last()->placeholder = $value;

        return $this;
    }

    public function fieldTemplate(string $name): self
    {
        $this->last()->template = $name;

        return $this;
    }

    public function fieldIcon(string $name): self
    {
        $this->last()->icon = $name;

        return $this;
    }

    public function required(): self
    {
        $this->last()->field = $this->last()->field->required();

        return $this;
    }

    public function min(int|float $value): self
    {
        $this->last()->min = $value;

        return $this;
    }

    public function max(int|float $value): self
    {
        $this->last()->max = $value;

        return $this;
    }

    public function length(?int $min, ?int $max): self
    {
        $this->last()->field = $this->last()->field->length($min, $max);

        return $this;
    }

    public function rows(int $rows): self
    {
        $this->last()->rows = \max(1, $rows);

        return $this;
    }

    public function span(int $columns): self
    {
        $this->last()->span = \max(1, $columns);

        return $this;
    }

    public function accept(string $types): self
    {
        $this->last()->accept = $types;

        return $this;
    }

    public function maxBytes(int $bytes): self
    {
        $this->last()->maxBytes = $bytes;

        return $this;
    }

    public function checked(bool $checked = true): self
    {
        $this->values[$this->last()->field->name] = $checked;

        return $this;
    }

    /** @param array<int|string,mixed> $options */
    public function options(array $options): self
    {
        $control = $this->last();
        if ($control->type === 'select') {
            $control->select = new SelectOptions($options);
        } else {
            $control->options = [];
            foreach ($options as $value => $label) {
                if (!\is_string($label)) {
                    throw new \InvalidArgumentException('Grouped choices require a select.');
                }
                $control->options[$value] = $label;
            }
        }

        return $this;
    }

    public function submit(string $label, ?string $icon = null): self
    {
        $this->button = $label;
        $this->buttonIcon = $icon;

        return $this;
    }

    /** @param array<string,mixed> $values */
    public function fill(array $values): self
    {
        $this->values = $values + $this->values;

        return $this;
    }

    /** Bind only declared inputs. File fields are validated separately from scalar data. */
    public function bind(): self
    {
        if (!$this->request || !$this->request->isMethod($this->method)) {
            throw new \LogicException('Bind the form on a request matching its method.');
        }
        if ($this->multipart && $this->method === 'GET') {
            throw new \LogicException('File uploads require a write method.');
        }
        $prefill = $this->values;
        $this->values = [];
        foreach ($this->fields as $name => $control) {
            if ($control->readonly || $control->disabled) {
                if (isset($prefill[$name])) {
                    $this->values[$name] = $control->rich === 'html' && \is_string($prefill[$name])
                        ? RichText::clean($prefill[$name]) : $prefill[$name];
                }
                continue;
            }
            if ($control->type === 'file' || !$this->active($control)) {
                continue;
            }
            $value = $this->method === 'GET' ? $this->request->query($name) : $this->request->input($name);
            if ($control->rich === 'html' && \is_string($value)) {
                $value = RichText::clean($value);
            }
            if ($control->type === 'checkbox' && $value === null) {
                $value = false;
            }
            if ($control->repeat && \is_array($value) && \array_is_list($value)) {
                $value = \array_values(\array_filter($value, static fn(mixed $item): bool => $item !== ''));
            }
            if ($control->limit > 1 && $value === []) {
                continue;
            }
            if ($value !== null && $value !== '') {
                $this->values[$name] = $value;
            }
        }
        $this->bound = true;

        return $this;
    }

    public function schema(): Schema
    {
        $fields = [];
        foreach ($this->fields as $control) {
            if ($control->type !== 'file' && $this->active($control)) {
                $fields[] = $control->definition($this->values);
            }
        }

        return Schema::of($this->name, ...$fields);
    }

    public function validate(): ValidationResult
    {
        return $this->shape()['result'];
    }

    /** @return array{result:ValidationResult,value:array<string,mixed>} */
    private function shape(): array
    {
        $shaped = $this->schema()->shape($this->values);
        $errors = $shaped['result']->errors();
        foreach ($this->fields as $name => $control) {
            if ($control->type === 'file' && $this->active($control)) {
                $files = $this->fileList($name);
                if (\count($files) > $control->limit) {
                    $errors[] = new ValidationError($name, 'too many files');
                    continue;
                }
                foreach ($files ?: [null] as $file) {
                    $error = $control->uploadError($file);
                    if ($error !== null) {
                        $errors[] = new ValidationError($name, $error);
                        break;
                    }
                }
            }
        }

        return ['value' => $shaped['value'], 'result' => ValidationResult::of($errors)];
    }

    /** @return array<string,mixed> */
    public function validated(): array
    {
        if (!$this->bound) {
            $this->bind();
        }
        $shaped = $this->shape();
        $result = $shaped['result'];
        if (!$result->isValid()) {
            throw SchemaException::invalidInput($this->name, $result);
        }

        return $shaped['value'];
    }

    /** @return list<UploadedFile> */
    private function fileList(string $name): array
    {
        $files = $this->request?->files()[$name] ?? [];
        return \array_values(\array_filter(\is_array($files) ? $files : [$files], static fn(UploadedFile $file): bool => $file->error() !== UPLOAD_ERR_NO_FILE));
    }

    /** @return list<UploadedFile> */
    public function uploads(string $name): array
    {
        if (($this->fields[$name]->type ?? null) !== 'file') {
            throw new \InvalidArgumentException('Unknown file field.');
        }
        $this->validated();
        return $this->active($this->fields[$name]) ? $this->fileList($name) : [];
    }

    public function upload(string $name): ?UploadedFile
    {
        return $this->uploads($name)[0] ?? null;
    }

    public function attach(string $name, MediaManager $media, Model $owner, ?int $thumbnail = null): ?string
    {
        $file = $this->upload($name);

        return $file === null ? null : $media->attach($owner, $file, $thumbnail);
    }

    public function render(bool $validate = false): string
    {
        if ($this->multipart && $this->method === 'GET') {
            throw new \LogicException('File uploads require a write method.');
        }
        $html = '<form data-laika-form="' . self::e($this->name) . '" method="' . ($this->method === 'GET' ? 'get' : 'post') . '" action="' . self::e($this->action ?? $this->path()) . '"'
            . $this->style('form', 'laika-' . $this->theme) . ($this->multipart ? ' enctype="multipart/form-data"' : '') . ($this->async ? ' data-laika-ajax data-laika-error="' . $this->caption('Request failed') . '"' : '') . '>';
        if ($this->method !== 'GET') {
            $html .= $this->token();
            if ($this->method !== 'POST') {
                $html .= '<input type="hidden" name="_method" value="' . $this->method . '">';
            }
        }
        $html .= $this->controls($validate);


        return $html . '<button type="submit"' . $this->style('button') . '>' . $this->icon($this->buttonIcon) . $this->caption($this->button) . '</button><output aria-live="polite"></output></form>';
    }

    /** Render inside a table-owned form. */
    public function controls(bool $validate = false): string
    {
        $errors = [];
        if ($validate || $this->bound) {
            foreach ($this->validate() as $error) {
                $errors[\explode('.', $error->path)[0]] ??= $error->message;
            }
        }
        $parts = $groups = [];
        foreach ($this->fields as $name => $control) {
            $value = $this->values[$name] ?? ($control->field->hasDefault() ? $control->field->defaultValue() : '');
            $values = \is_array($value) && $control->limit > 1 ? \array_values(\array_slice($value, 0, $control->limit)) : [$value];
            $values = \array_map(static fn(mixed $v): string => \is_scalar($v) ? (string) $v : '', $values);
            $parts[$name] = $this->control($control, $values, $errors[$name] ?? null);
            $groups[$control->section][] = $parts[$name];
        }
        $grid = '';
        foreach ($groups as $index => $items) {
            $body = '<div class="laika-grid laika-grid-' . $this->columns . '">' . \implode('', $items) . '</div>';
            [$type, $title] = $this->sections[$index - 1] ?? ['', ''];
            $label = $this->caption($title);
            $grid .= match ($type) {
                '' => $body,
                'accordion' => '<details data-accordion><summary>' . $label . '</summary>' . $body . '</details>',
                default => '<fieldset data-section="' . $type . '"><legend>' . $label . '</legend>' . $body . '</fieldset>',
            };
        }
        return $this->view === null ? $grid : $this->manager()->render($this->view, ['fields' => $parts, 'grid' => $grid, 'errors' => $errors]);
    }

    /** @param array<int|string,string> $values */
    private function control(FormField $control, array $values, ?string $error): string
    {
        $value = $values[0] ?? '';
        $type = $control->type;
        $name = $control->field->name;
        $label = $this->icon($control->icon) . $this->caption($control->label);
        $invalid = $error === null ? '' : ' aria-invalid="true"';
        $attrs = ' name="' . $name . ($control->limit > 1 ? '[]' : '') . '"' . $invalid;
        if ($control->disabled || ($control->readonly && \in_array($type, ['select','radio','checkbox','file'], true))) {
            $attrs .= ' disabled data-locked';
        } elseif ($control->readonly) {
            $attrs .= ' readonly';
        }
        if ($control->limit > 1 && !$control->repeat) {
            $attrs .= ' multiple data-limit="' . $control->limit . '"';
        }
        $rules = $control->field->describe();
        if (\in_array($type, ['text','textarea','email','password'], true)) {
            foreach (['min','max'] as $key) {
                if (isset($rules[$key])) {
                    $attrs .= ' ' . $key . 'length="' . (int) $rules[$key] . '"';
                }
            }
        }
        if (isset($rules['oneOf']) && \in_array($type, ['text','textarea','email','number'], true)) {
            $attrs .= ' data-choices="' . self::e(\json_encode($rules['oneOf'], JSON_THROW_ON_ERROR)) . '"';
        }
        $temporal = \in_array($type, ['date', 'time', 'datetime-local'], true);
        if ($temporal) {
            $attrs .= ' data-temporal';
            if ($type !== 'time') {
                $attrs .= ' data-years-backward="' . $control->yearsBackward . '" data-years-forward="' . $control->yearsForward . '"';
            }
        }
        if ($type === 'password') {
            $attrs .= ' data-show-password="' . $this->caption('Show password') . '" data-hide-password="' . $this->caption('Hide password') . '"';
        }
        $inputType = $type;
        if ($type === 'color') {
            $format = $control->colorFormat;
            $inputType = $format === ColorFormat::Hex && !$control->readonly ? 'color' : 'text';
            $attrs .= ' data-color="' . $format->value . '" pattern="' . self::e($format->pattern()) . '" title="' . $format->example() . '"';
            if ($control->palette !== null) {
                $attrs .= ' data-palette="' . \implode(',', $control->palette) . '"';
            }
        }
        if ($control->rich !== null) {
            $attrs .= ' data-rich="' . $control->rich . '"';
            if ($control->rich === 'html') {
                $attrs .= $this->editorOptions($control);
            }
            if ($control->imageLibrary !== null) {
                $attrs .= ' data-image-library="' . self::e($control->imageLibrary) . '"';
            }
        }
        if ($type === 'file') {
            $attrs .= ' data-bytes="' . $control->maxBytes . '"' . ($control->preview ? ' data-preview' : '') . ($control->drop ? ' data-drop' : '');
        }
        if ($control->toggle) {
            $attrs .= ' role="switch"';
        }
        if ($control->field->isRequired() && $type !== 'checkbox' && !$control->readonly) {
            $attrs .= ' required';
        }
        $input = '';
        if ($type === 'radio') {
            foreach ($control->options as $key => $option) {
                $input .= '<label><input type="radio"' . $attrs . $this->style('check', $control->class) . ' value="' . self::e((string) $key) . '"' . ((string) $key === $value ? ' checked' : '') . '>' . $this->caption($option) . '</label>';
            }
        } elseif ($type === 'select') {
            if ($control->searchable) {
                $attrs .= ' data-searchable data-placeholder="' . $this->caption($control->placeholder ?: 'Select') . '"';
            }
            if ($control->parent !== null) {
                $attrs .= ' data-parent="' . $control->parent . '"';
            }
            if ($control->remote !== null) {
                $attrs .= ' data-remote="' . self::e($control->remote) . '"';
            }
            if ($control->dependent) {
                $groups = \array_map(fn(SelectOptions $options): array => $options->translated($this->translated(...)), $control->dependent);
                $attrs .= ' data-options="' . self::e(\json_encode($groups, JSON_THROW_ON_ERROR)) . '"';
            }
            $input = '<select' . $attrs . $this->style('select', $control->class) . '>';
            if ($control->limit === 1) {
                $input .= '<option value="">' . $this->caption($control->placeholder ?: 'Select') . '</option>';
            }
            $choices = $control->choices($this->values);
            foreach ($choices->translated($this->translated(...)) as $group) {
                if ($group['label'] !== null) {
                    $input .= '<optgroup label="' . self::e($group['label']) . '"' . ($group['disabled'] ? ' disabled' : '') . '>';
                }
                foreach ($group['items'] as $option) {
                    $selected = \in_array($option['value'], $values, true);
                    $input .= '<option value="' . self::e($option['value']) . '"' . ($selected ? ' selected' : '') . ($option['disabled'] ? ' disabled' : '') . '>' . self::e($option['label']) . '</option>';
                }
                if ($group['label'] !== null) {
                    $input .= '</optgroup>';
                }
            }
            if ($control->remote !== null) {
                foreach (\array_unique($values) as $id) {
                    if ($id !== '' && !isset($choices->enabled[$id])) {
                        $input .= '<option value="' . self::e($id) . '" selected>' . self::e($id) . '</option>';
                    }
                }
            }
            $input .= '</select>';
        } elseif ($type === 'checkbox') {
            $input = '<input type="hidden" name="' . $name . '" value="0"' . ($control->disabled || $control->readonly ? ' disabled data-locked' : '') . '><input type="checkbox"' . $attrs . $this->style('check', $control->class) . ' value="1"' . (\filter_var($value, FILTER_VALIDATE_BOOLEAN) ? ' checked' : '') . '>';
        } else {
            $attrs .= $this->style('input', $control->class);
            if ($control->placeholder !== '') {
                $attrs .= ' placeholder="' . self::e($control->placeholder) . '"';
            }
            $min = $control->min ?? $rules['min'] ?? null;
            $max = $control->max ?? $rules['max'] ?? null;
            foreach ($control->repeat ? ($values ?: ['']) : [$value] as $itemIndex => $item) {
                $itemAttrs = $attrs;
                if (($temporal || $type === 'color' || $type === 'password' || $control->rich === 'html') && !$control->template) {
                    $itemAttrs .= ' id="laika-' . self::e($this->name) . '-' . $name . '-' . $itemIndex . '"';
                }
                if ($type === 'color' && $control->colorFormat === ColorFormat::Hexa && !$this->bound && \preg_match('/^#[a-f0-9]{6}$/iD', $item)) {
                    $item .= 'FF';
                }
                if ($type === 'textarea') {
                    if ($control->rich === 'html' && !$this->bound) {
                        $item = RichText::clean($item);
                    }
                    $input .= '<textarea' . $itemAttrs . ' rows="' . $control->rows . '">' . self::e($item) . '</textarea>';
                } else {
                    if ($type === 'number') {
                        $itemAttrs .= $control->field->type === FieldType::Float ? ' step="any"' : '';
                        $itemAttrs .= $min === null ? '' : ' min="' . $min . '"';
                        $itemAttrs .= $max === null ? '' : ' max="' . $max . '"';
                    }
                    if ($type === 'file' && $control->accept !== '') {
                        $itemAttrs .= ' accept="' . self::e($control->accept) . '"';
                    }
                    if ($type !== 'file' && $type !== 'password') {
                        $itemAttrs .= ' value="' . self::e($item) . '"';
                    }
                    $input .= '<input type="' . $inputType . '"' . $itemAttrs . '>';
                }
            }
            if ($control->repeat) {
                $input = '<span data-repeat="' . $control->limit . '">' . $input . '</span>';
            }
        }
        if ($type === 'hidden') {
            return $input;
        }
        $message = $error === null ? '' : '<span role="alert"' . $this->style('error') . '>' . $this->caption($error) . '</span>';
        if ($control->template !== null) {
            $body = $this->manager()->render($control->template, ['name' => $name, 'label' => $label, 'input' => $input, 'error' => $message]);
        } elseif ($temporal || $type === 'color' || $type === 'password' || $control->rich === 'html') {
            $body = '<label for="laika-' . self::e($this->name) . '-' . $name . '-0"' . $this->style('label') . '>' . $label . '</label>' . $input . $message;
        } elseif ($type === 'radio') {
            $body = '<fieldset><legend>' . $label . '</legend>' . $input . '</fieldset>' . $message;
        } else {
            $body = '<label' . $this->style('label') . '>' . ($type === 'checkbox' ? $input . ' ' . $label : $label . $input) . '</label>' . $message;
        }

        $condition = $control->condition === null ? '' : ' data-when="' . $control->condition . '" data-equals="' . self::e($control->expected) . '"';
        return '<div' . $condition . $this->style('field', 'laika-span-' . \min($this->columns, $control->span)) . '>' . $body . '</div>';
    }
}
