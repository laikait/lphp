<?php

declare(strict_types=1);

namespace App\Engine\Developer;

/** Shared templates for module:make and the individual make commands. */
final class ModuleScaffold
{
    /**
     * Every file to write, path inside the module => contents.
     *
     * Nothing user-typed reaches the source except $id and $namespace, and both
     * come from NAME_PATTERN, so they are safe inside PHP and HTML. The other
     * two placeholders are derived from $id.
     *
     * @param list<string> $parts
     *
     * @return array<string, string>
     */
    public static function files(string $id, string $namespace, array $parts, ?string $stamp = null): array
    {
        $snake = \strtolower((string) \preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '_', $id));
        $replace = [
            '{{id}}' => $id,
            '{{handler}}' => 'Index',
            '{{model}}' => $id,
            '{{command}}' => $id . 'Command',
            '{{contract}}' => $id . 'Contract',
            '{{ns}}' => $namespace,
            '{{snake}}' => $snake,
            '{{kebab}}' => \str_replace('_', '-', $snake),
            '{{http}}' => 'App\\Engine\\Http',
            '{{stamp}}' => $stamp ?? \gmdate('Y_m_d_His'),
        ];
        $has = static fn(string $part): bool => \in_array($part, $parts, true);

        $entry = $has('http') ? self::MODULE_WITH_ROUTES : self::MODULE;
        $registration = $has('command') ? self::COMMAND_REGISTRATION : '';
        $files = ['module.php' => \str_replace('{{registration}}', $registration, $entry)];
        if ($has('command')) {
            $files['Commands/{{id}}Command.php'] = self::COMMAND;
        }
        if ($has('contract')) {
            $files['Contracts/{{id}}Contract.php'] = self::CONTRACT;
        }

        // The handler reads the table the migration creates, so it needs both parts.
        $reads = $has('http') && $has('database');

        if ($has('http')) {
            $files['Http/Index.php'] = match (true) {
                $reads && $has('templates') => self::DB_PAGE_HANDLER,
                $reads => self::DB_TEXT_HANDLER,
                $has('templates') => self::PAGE_HANDLER,
                default => self::TEXT_HANDLER,
            };
        }

        if ($has('model')) {
            $files['Model/{{id}}.php'] = self::MODEL;
        }

        if ($has('database')) {
            $files['Database/Migrations/{{stamp}}_create_{{snake}}_table.php'] = self::MIGRATION;
        }

        if ($has('seeder')) {
            $files['Database/Seeders/{{snake}}.php'] = self::SEEDER;
        }

        if ($has('templates')) {
            $files['Templates/index.php'] = $reads ? self::LIST_TEMPLATE : self::TEMPLATE;
        }

        if ($has('assets')) {
            $files['assets/css/{{kebab}}.css'] = self::STYLESHEET;
        }

        if ($has('lang')) {
            $files['lang/en.php'] = self::LANG;
        }

        $rendered = [];

        foreach ($files as $path => $contents) {
            $rendered[\strtr($path, $replace)] = \strtr($contents, $replace);
        }

        return $rendered;
    }

    public static function validName(string $part, string $name): bool
    {
        if ($part === 'seeder') {
            return \preg_match('/^[a-z0-9_]{1,100}$/D', $name) === 1;
        }
        if ($part === 'template' || $part === 'asset' || $part === 'lang') {
            return \preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,99}$/D', $name) === 1;
        }
        if (!\preg_match('/^[A-Z][A-Za-z0-9_]{0,99}$/D', $name)) {
            return false;
        }
        $lower = \strtolower($name);
        if (\in_array($lower, ['self', 'parent', 'static', 'bool', 'int', 'float', 'string', 'true', 'false', 'null', 'void', 'iterable', 'object', 'mixed', 'never'], true)) {
            return false;
        }

        // A PHP keyword such as Class or Match has its own token.
        $tokens = \token_get_all('<?php ' . $name);

        return ($tokens[1][0] ?? null) === \T_STRING;
    }

    /**
     * Render a single starter without changing the module entry file.
     *
     * @return array{string, string}
     */
    public static function starter(string $part, string $name, string $id, string $namespace): array
    {
        [$path, $template] = match ($part) {
            'http' => ["Http/$name.php", self::TEXT_HANDLER],
            'command' => ["Commands/$name.php", self::COMMAND],
            'contract' => ["Contracts/$name.php", self::CONTRACT],
            'model' => ["Model/$name.php", self::MODEL],
            'template' => ["Templates/$name.php", self::TEMPLATE],
            'asset' => ["assets/css/$name.css", self::STYLESHEET],
            'lang' => ["lang/$name.php", self::LANG],
            'seeder' => ["Database/Seeders/$name.php", self::EMPTY_SEEDER],
            default => throw new \InvalidArgumentException('Unknown module part.'),
        };

        return [$path, \strtr($template, [
            '{{id}}' => $id,
            '{{ns}}' => $namespace,
            '{{http}}' => 'App\\Engine\\Http',
            '{{handler}}' => $name,
            '{{command}}' => $name,
            '{{model}}' => $name,
            '{{contract}}' => $name,
            '{{kebab}}' => $name,
        ])];
    }

    private const COMMAND_REGISTRATION = <<<'PHP'

            $module->commands(static function (\App\Engine\Cli\CommandCollector $commands): void {
                $commands->add('{{kebab}}:run', \{{ns}}\Commands\{{command}}::class)
                    ->describe('Run {{id}}.');
            });

        PHP;

    private const COMMAND = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace {{ns}}\Commands;

        final class {{command}}
        {
            public function __invoke(\App\Engine\Cli\Output $output): int
            {
                $output->success('{{command}} completed.');

                return 0;
            }
        }

        PHP;

    private const CONTRACT = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace {{ns}}\Contracts;

        interface {{contract}}
        {
            // Declare the operations shared by implementations.
        }

        PHP;

    private const EMPTY_SEEDER = <<<'PHP'
        <?php

        declare(strict_types=1);

        use App\Engine\Database\Connection;
        use App\Engine\Migration\Seeder;

        return new class implements Seeder {
            public function run(Connection $db): void
            {
                // Add idempotent seed operations for {{id}} here.
            }
        };

        PHP;

    private const MODULE = <<<'PHP'
        <?php

        declare(strict_types=1);

        use App\Engine\Module\ModuleContext;

        return static function (ModuleContext $module): void {
            $module
                ->name('{{id}}')
                ->version('0.1.0')
                ->description('TODO: describe {{id}}.');
        {{registration}}};

        PHP;

    private const MODULE_WITH_ROUTES = <<<'PHP'
        <?php

        declare(strict_types=1);

        use App\Engine\Module\ModuleContext;
        use App\Engine\Routing\RouteCollector;
        use {{ns}}\Http\Index;

        return static function (ModuleContext $module): void {
            $module
                ->name('{{id}}')
                ->version('0.1.0')
                ->description('TODO: describe {{id}}.');

            $module->routes(static function (RouteCollector $routes): void {
                $routes->get('/{{kebab}}', Index::class)->name('{{kebab}}.index');
            });
        {{registration}}};

        PHP;

    private const TEXT_HANDLER = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace {{ns}}\Http;

        final class {{handler}}
        {
            public function __invoke(\{{http}}\Request $request): \{{http}}\Response
            {
                return (new \{{http}}\Response('<h1>{{id}}</h1>'))->withContentType('text/html');
            }
        }

        PHP;

    private const PAGE_HANDLER = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace {{ns}}\Http;

        use {{http}}\Request;
        use {{http}}\Response;
        use App\Engine\Template\TemplateManager;

        final class {{handler}}
        {
            public function __construct(private readonly TemplateManager $templates) {}

            public function __invoke(Request $request): Response
            {
                return (new Response($this->templates->render('@{{id}}/index')))->withContentType('text/html');
            }
        }

        PHP;

    private const DB_TEXT_HANDLER = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace {{ns}}\Http;

        use App\Engine\Database\ConnectionManager;
        use {{http}}\Request;
        use {{http}}\Response;

        final class {{handler}}
        {
            public function __construct(private readonly ConnectionManager $connections) {}

            public function __invoke(Request $request): Response
            {
                $items = '';

                foreach ($this->connections->connection()->table('{{snake}}')->orderBy('name')->get() as $row) {
                    $items .= '<li>' . \htmlspecialchars((string) $row['name'], ENT_QUOTES) . '</li>';
                }

                return (new Response('<h1>{{id}}</h1><ul>' . $items . '</ul>'))->withContentType('text/html');
            }
        }

        PHP;

    private const DB_PAGE_HANDLER = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace {{ns}}\Http;

        use App\Engine\Database\ConnectionManager;
        use {{http}}\Request;
        use {{http}}\Response;
        use App\Engine\Template\TemplateManager;

        final class {{handler}}
        {
            public function __construct(
                private readonly ConnectionManager $connections,
                private readonly TemplateManager $templates,
            ) {}

            public function __invoke(Request $request): Response
            {
                $rows = $this->connections->connection()->table('{{snake}}')->orderBy('name')->get();

                return (new Response($this->templates->render('@{{id}}/index', ['rows' => $rows])))
                    ->withContentType('text/html');
            }
        }

        PHP;

    private const LIST_TEMPLATE = <<<'PHP'
        <?php

        declare(strict_types=1);

        /**
         * @var \App\Engine\Template\TemplateView $view
         * @var \App\Engine\Template\Escaper      $e
         * @var list<array<string, mixed>>        $rows
         */
        ?>
        <h1><?= $e('{{id}}') ?></h1>
        <ul>
        <?php foreach ($rows as $row): ?>
            <li><?= $e($row['name']) ?></li>
        <?php endforeach ?>
        </ul>

        PHP;

    private const MODEL = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace {{ns}}\Model;

        final class {{model}} extends \App\Engine\Model\Model
        {
            public function __construct(private ?int $id = null) {}

            public function identity(): ?int
            {
                return $this->id;
            }
        }

        PHP;

    private const MIGRATION = <<<'PHP'
        <?php

        declare(strict_types=1);

        use App\Engine\Database\Structure\Table;
        use App\Engine\Database\Structure\Tables;
        use App\Engine\Migration\Reversible;

        return new class implements Reversible {
            public function up(Tables $tables): void
            {
                $tables->create('{{snake}}', static function (Table $table): void {
                    $table->id();
                    $table->string('name');
                    $table->timestamps();
                });
            }

            public function down(Tables $tables): void
            {
                $tables->drop('{{snake}}');
            }
        };

        PHP;

    private const SEEDER = <<<'PHP'
        <?php

        declare(strict_types=1);

        use App\Engine\Database\Connection;
        use App\Engine\Migration\Seeder;

        return new class implements Seeder {
            public function run(Connection $db): void
            {
                if (!$db->table('{{snake}}')->where('name', '{{id}}')->exists()) {
                    $db->table('{{snake}}')->insert(['name' => '{{id}}']);
                }
            }
        };

        PHP;

    private const TEMPLATE = <<<'PHP'
        <?php

        declare(strict_types=1);

        /**
         * @var \App\Engine\Template\TemplateView $view
         * @var \App\Engine\Template\Escaper      $e
         */
        ?>
        <h1><?= $e('{{id}}') ?></h1>

        PHP;

    private const STYLESHEET = <<<'PHP'
        /* Served at /assets/module/{{id}}/css/{{kebab}}.css */

        PHP;

    private const LANG = <<<'PHP'
        <?php

        declare(strict_types=1);

        return [
            'title' => '{{id}}',
        ];

        PHP;
}
