<?php

declare(strict_types=1);

use App\Engine\Cli\Commands\ModuleMakeCommand;
use App\Engine\Developer\ModuleScaffold;
use App\Engine\Module\ModuleDiscovery;
use App\Engine\Module\ModuleIdentity;
use App\Engine\Module\ModulePath;

foreach (['PhpSymbols','ProjectStudio','ProjectEdits','PortalLogic','Portal','Registry','Workspace','MappedApi','StudioMedia','RecordRules', 'Schema', 'Changes', 'Source', 'Development', 'Packages', 'LanguageServer','Refactor','ViewLibrary','ViewDesigner'] as $service) {
    require_once __DIR__ . "/$service.php";
}

final class Studio
{
    public const VERSION = '1.0.0-rc.1';
    private string $modules;

    public function __construct(private string $root)
    {
        $this->modules = $root . '/modules';
        if (is_link($this->modules) || !is_dir($this->modules)) {
            throw new RuntimeException('Expected a local modules directory.');
        }
    }

    private array $ids = [];

    private function files(string $dir): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS | FilesystemIterator::UNIX_PATHS));
        foreach ($iterator as $file) {
            $path = substr($file->getPathname(), strlen($dir) + 1);
            if (!$file->isLink() && $file->isFile() && $file->getSize() <= 512000
                && preg_match(Changes::SOURCE, $path)) {
                $files[] = $path;
            }
        }
        natcasesort($files);
        return array_values($files);
    }

    public function handle(array $input): array
    {
        if ($input['action'] === 'liveDraft') {
            require_once __DIR__ . '/LiveDraft.php';
            return LiveDraft::sync($this->root, $input);
        }
        if ($input['action'] === 'environment') {
            require_once __DIR__ . '/LocalSettings.php';
            return LocalSettings::environment($this->root, $input);
        }
        if ($input['action'] === 'configManager') {
            require_once __DIR__ . '/ConfigManager.php';
            return (new ConfigManager())->handle($this->root, $input);
        }
        $action=$input['action'];
        if ($action === 'sandbox') return ProjectStudio::sandbox($input);
        if ($action === 'phpDiagnostics') return ['issues'=>PhpSymbols::diagnostics($input['content'])];
        if ($action === 'routeAccess') {
            $runtime = (new Development($this->root))->run(['action'=>'inspect'], array_keys(ModuleDiscovery::catalog($this->modules)));
            $access = [];
            foreach ($runtime['capabilities'] as $name) {
                $capability = App\Engine\Auth\Capability::of($name);
                $access[$name] = array_keys(array_filter($runtime['grants'], $capability->coveredByAny(...)));
            }
            return ['roles'=>$runtime['roles'], 'access'=>$access, 'routes'=>$runtime['routes']];
        }
        if ($action==='registry') return Registry::catalog($this->root);
        if ($action==='assist') return (new Development($this->root))->assist($input);
        if ($action==='projectDefaults') return Workspace::defaults($this->root,$input);
        if ($action === 'sharedDrafts') {
            $input['scope'] = 'builder.' . $input['scope'];
            return Workspace::drafts($this->root, $input);
        }
        return $this->dispatch($input, []);
    }

    private function dispatch(array $input, array $pending): array
    {
        $this->ids = ModuleDiscovery::catalog($this->modules);
        $modules = array_keys($this->ids);
        $action = $input['action'];
        $library = new ViewLibrary($this->root, $this->ids);
        if ($action === 'viewLibrary') {
            return $library->catalog();
        }
        if ($action === 'mediaPreview') {
            $src = $library->thumbnail($input['url']);
            return ['src'=>$src, 'revision'=>hash('sha256', base64_decode(explode(',', $src, 2)[1]))];
        }
        if ($action === 'saveMedia') {
            return (new StudioMedia($this->root))->save($input);
        }
        if ($action === 'designSource') {
            $engine = ViewDesigner::engine($input['engine']);
            return ['source' => ViewDesigner::source($input['design'], $library, [], $engine)];
        }
        if ($action === 'previewLayout') {
            return ['html' => $library->includeView($input['layout'], $input['sample'] ?? [], [], ['content' => '<slot></slot>'])];
        }
        if ($action === 'exportViews') {
            return $library->bundle($input['name']);
        }
        if ($action === 'renderDesign') {
            $library->overlay($input['drafts'] ?? []);
            $design = isset($input['summaryColumns']) ? ViewDesigner::recordSummary($input['summaryColumns']) : $input['design'];
            return ['html' => ViewDesigner::render($design, $input['sample'] ?? [], $library)];
        }
        $reserved = ModuleDiscovery::CORE;
        $identities = [];
        foreach ($modules as $path) {
            $identity = ModuleDiscovery::identity("$this->modules/$path");
            if ($identity) {
                $reserved = [...$reserved, ...$identity->aliases];
                $identities[$path] = $identity->toArray();
            }
        }
        if ($action === 'projectReadiness') return $this->projectReadiness($identities);
        $taken = [...array_values($this->ids), ...$reserved];
        if ($action === 'simulateMigration') {
            return Schema::simulate($input);
        }
        if ($action==='assemble') {
            $group=$input['group'];
            $files = [];
            foreach (ProjectStudio::application($input) as $name => $request) {
                $plan = $this->dispatch($request, $pending);
                if (isset($plan['files']['builder.json'])) {
                    $pending[ModulePath::id($request['module'], true)] = $plan['files']['builder.json'];
                }
                foreach ($plan['files'] as $key => $body) {
                    $files["$name/$key"] = $body;
                }
            }
            $archive=Packages::export($group,$files,true)['archive'];
            return ['archive'=>$archive]+$this->group(['action'=>'installGroup','archive'=>$archive,'group'=>$group],$taken,$identities);
        }
        if (in_array($action, ['exportGroup','installGroup'], true)) {
            return $this->group($input, $taken, $identities);
        }
        if ($action === 'documentPdf') return ProjectStudio::pdf($input,$library);
        if ($action === 'restSource') return ProjectStudio::sources($input);
        if ($action === 'simulatePortal') {
            $portal = $input['portal'];
            if (!empty($input['account'])) {
                return ['allowed'=>true,'cards'=>[],'html'=>Portal::preview($portal, [], $library, $input['sample'] ?? [], true, $input['role'] === '')];
            }
            if ($input['role'] === '' || $input['role'] !== $portal['role']) return ['allowed'=>false];
            $dev = new Development($this->root);
            $cards = [];
            Portal::plan($input + ['moduleId'=>'Preview'], 'Preview', $library, static function ($plan, $dynamic) use ($dev, $modules, &$cards, $portal, $input) {
                foreach ($dynamic as $key=>$scope) {
                    $value = $input['sample'][$scope] ?? '';
                    if ($value==='') throw new InvalidArgumentException("Enter a sample $scope value.");
                    $plan['filters'][$key]['value']=$value;
                }
                $result = $dev->run(['action'=>'dataView','plan'=>$plan], $modules);
                $rows = [];
                foreach ($result['rows'] as $row) $rows[] = array_combine(str_replace('.', '_', array_keys($row)), array_values($row));
                $cards[] = $rows;
                return $result;
            });
            foreach ($cards as $i=>$rows) $cards[$i] = Portal::transform($rows, $portal['widgets'][$i]['steps']);
            return ['allowed'=>true, 'cards'=>$cards, 'html'=>Portal::preview($portal, $cards, $library, $input['sample'] ?? [], false, false)];
        }
        if ($action === 'branches') return (new Development($this->root))->branches($input);
        if ($action === 'version' && ($input['module']===ViewLibrary::PROJECT || isset($this->ids[$input['module']]))) {
            return Workspace::version(new Changes($this->root, $input['module']), $input);
        }
        if ($action === 'validateTwig') {
            Changes::validateTwig($input['file'], $input['content']);
            return ['valid' => true];
        }
        if ($action === 'rename') {
            return (new Refactor($this->root, $this->ids))->run($input);
        }
        if ($action === 'list') {
            return ['workspace'=>hash('sha256',$this->root),'studioVersion'=>self::VERSION,'defaults'=>Workspace::defaults($this->root),'modules' => $modules, 'ids' => $this->ids, 'reserved' => $reserved, 'identities' => $identities, 'parts' => ModuleMakeCommand::PARTS, 'commands' => Development::commands(),
                'php' => PHP_VERSION, 'version' => \App\Engine\Core\Application::VERSION];
        }
        if (in_array($action, ['dataView','workflowRuns','command','inspect','request','database','format','logs','cache'], true)) {
            $input['moduleId'] = $this->ids[$input['module'] ?? ''] ?? '';
            return (new Development($this->root))->run($input, $modules);
        }
        if ($action === 'search') {
            return $this->search($modules, $input['query'], !empty($input['whole']));
        }
        if ($action === 'index') {
            return $this->index($modules, $taken);
        }
        if ($action === 'package') {
            $package = Packages::unpack($input['archive']);
            return ['manifest' => $package['manifest'], 'installed' => in_array($package['manifest']['module'], $modules, true)];
        }
        $module = $input['module'];
        if ($module === '@modules') {
            $changes = new Changes($this->root, $module);
            if ($action === 'backups') return ['items'=>$changes->revisions()];
            if ($action === 'generate' && $input['kind'] === 'undo') {
                $files = $changes->rollback($input['revision']);
                return $changes->apply(array_intersect_key($input, ['apply'=>true]), $files, array_keys($files), '');
            }
            if ($action !== 'generate' || $input['kind'] !== 'renameSymbol' || $input['symbolKind'] !== 'class') {
                throw new InvalidArgumentException('Select a class for a project rename.');
            }
            $paths = [];
            foreach ($modules as $owner) {
                foreach ($this->files("$this->modules/$owner") as $file) {
                    if (str_ends_with($file, '.php')) $paths[] = "$owner/$file";
                }
            }
            return PhpSymbols::rename($changes, $paths, $input);
        }
        if ($action === 'snapshot' || ($action==='generate' && $input['kind']==='restoreSnapshot')) {
            if ($module===ViewLibrary::PROJECT || isset($this->ids[$module])) {
                $folder=$module===ViewLibrary::PROJECT ? "$this->root/templates" : "$this->modules/$module";
                return ProjectStudio::snapshots($this->root,$input,realpath($folder)===$folder?$this->files($folder):[]);
            }
            $paths=[];
            if (ModulePath::valid($module)) {
                foreach ($modules as $member) {
                    if (!str_starts_with($member,$module.'/')) continue;
                    foreach ($this->files("$this->modules/$member") as $path) {
                        $paths[]=substr($member,strlen($module)+1).'/'.$path;
                    }
                }
            }
            if (!$paths) throw new RuntimeException('Select a module group.');
            return ProjectStudio::snapshots($this->root,$input,$paths);
        }
        if ($action === 'generate' && in_array($input['kind'], ['replaceSources','moveSources'], true)
            && ($module === ViewLibrary::PROJECT || isset($this->ids[$module]))) {
            $dir = $module === ViewLibrary::PROJECT ? "$this->root/templates" : "$this->modules/$module";
            if (!is_dir($dir) || realpath($dir) !== $dir) throw new RuntimeException('Choose a local source directory.');
            return ProjectEdits::edit($input, new Changes($this->root,$module), $this->files($dir));
        }
        if ($action === 'generate' && ($input['kind'] ?? '') === 'syncInstances'
            && ($module === ViewLibrary::PROJECT || isset($this->ids[$module]))) {
            $changes = new Changes($this->root, $module);
            $files = ViewDesigner::syncInstances($changes, $input, $library);
            return $changes->apply(array_intersect_key($input, ['apply'=>true]), $files, array_keys($files), '');
        }
        if ($action === 'syncDesignText' && ($module === ViewLibrary::PROJECT || isset($this->ids[$module]))) {
            return ViewDesigner::syncText($input, $library);
        }
        if ($action === 'compareDesign' && ($module === ViewLibrary::PROJECT || isset($this->ids[$module]))) {
            return ViewDesigner::plan(new Changes($this->root, $module), $input, $library, true);
        }
        if ($module === ViewLibrary::PROJECT) {
            $changes = new Changes($this->root, $module);
            if ($action === 'read' && str_ends_with($input['file'], '.studio.json')) {
                ViewLibrary::name(substr($input['file'], 0, -12));
                $content = $changes->read($input['file']) ?? throw new RuntimeException('Layout unavailable.');
                return ['content' => $content, 'hash' => hash('sha256', $content)];
            }
            if ($action === 'backups') {
                return ['items' => $changes->revisions(), 'moves' => []];
            }
            if ($action !== 'generate' || !empty($input['page'])) {
                throw new InvalidArgumentException('Choose a module to register a page.');
            }
            $files = match ($input['kind']) {
                'restoreFile'=>Workspace::restore($changes,$input),
                'installViews' => $library->installBundle($changes, $input['bundle']),
                'palette' => DesignStyle::publishPalette($changes,$input['design']),
                'templateSet' => ViewDesigner::templateSet($changes, $input, $library),
                'design' => ViewDesigner::plan($changes, $input, $library),
                'undo' => $changes->rollback($input['revision']),
                default => throw new InvalidArgumentException('Unsupported project template action.'),
            };
            return $changes->apply(array_intersect_key($input, ['apply' => true]), $files, array_keys($files), '');
        }
        $dir = "$this->modules/$module";
        $kind = $input['kind'] ?? '';
        if ($kind === 'duplicate' && !empty($input['from']) && $module === $input['from']) {
            throw new InvalidArgumentException('Choose a different module name.');
        }
        $new = $action === 'generate' && in_array($kind, ['module','duplicate','install'], true);
        if ($new) {
            $id = ModulePath::allocate($module, $taken, !empty($input['qualified']));
            $parent = $this->modules;
            foreach (explode('/', $module) as $segment) {
                $next = "$parent/$segment";
                if (is_link($next) || is_file($next) || is_file("$next/module.php") || is_link("$next/module.php")
                    || (is_dir($parent) && !is_dir($next) && in_array(strtolower($segment), array_map('strtolower', scandir($parent)), true))) {
                    throw new InvalidArgumentException('Choose an unused local module path outside existing modules.');
                }
                $parent = $next;
            }
            if (is_dir($dir)) {
                throw new InvalidArgumentException('Directory already exists.');
            }
        } elseif (!in_array($module, $modules, true)) {
            throw new InvalidArgumentException('Select a local module.');
        }
        $input['moduleId'] = $new ? $id : $this->ids[$module];
        $changes = new Changes($this->root, $module);
        if ($action === 'generate' && $kind === 'renameSymbol') {
            return PhpSymbols::rename($changes, $this->files($dir), $input);
        }
        if ($action === 'symbolReferences') {
            $matches = [];
            foreach ($modules as $owner) {
                $reader = new Changes($this->root, $owner);
                foreach ($this->files("$this->modules/$owner") as $file) {
                    if (!str_ends_with($file, '.php')) continue;
                    $body = $reader->read($file);
                    if (stripos($body, $input['symbol']) === false) continue;
                    $lines = explode("\n",$body);
                    foreach (PhpSymbols::references($body,$input['symbol']) as $line) {
                        $matches[] = compact('owner','file','line') + ['source'=>trim($lines[$line-1])];
                        if (count($matches) >= 500) break 3;
                    }
                }
            }
            return compact('matches');
        }
        if ($action === 'pageProviders') {
            $runtime = (new Development($this->root))->run(['action'=>'inspect'], $modules);
            $models = array_filter($library->catalog()['models'], static fn($k) => dirname($k) === $module, ARRAY_FILTER_USE_KEY);
            $tables = [];
            $offline = false;
            if ($models) {
                try {
                    $tables = (new Development($this->root))->run(['action'=>'dataView'], $modules)['tables'];
                } catch (RuntimeException) {
                    $offline = true;
                }
            }
            $sources = MappedApi::providers($changes, $module, $input['moduleId'], $runtime);
            return compact('sources', 'models', 'tables', 'offline');
        }
        if ($action === 'inferModel') return ProjectStudio::infer($changes->read($input['file']) ?? '');
        if ($action === 'openPortal') return Portal::open($changes,$input['moduleId'],'App\\Modules\\'.str_replace('/','\\',$module));
        if ($action === 'watchModule') {
            $hash = hash_init('sha256');
            foreach ($this->files($dir) as $file) {
                hash_update($hash, $file . filemtime("$dir/$file") . ':' . filesize("$dir/$file"));
            }
            return ['hash'=>hash_final($hash)];
        }
        if ($action === 'staging') return (new Development($this->root))->staging($module, $input);
        if ($action === 'selectCommit') return (new Development($this->root))->selectCommit($module,$input);
        if ($action === 'git') {
            return (new Development($this->root))->git($module);
        }
        if ($action === 'backups') {
            return ['items' => $changes->revisions(),'moves' => $changes->moves()];
        }
        if ($action === 'properties') {
            $entry = $changes->read('module.php');
            return ['properties' => Source::properties($entry), 'digest' => hash('sha256', $entry)];
        }
        if ($action === 'files') {
            return ['files' => $this->files($dir)];
        }
        if ($action === 'hover') {
            if ($changes->read($input['file']) === null) {
                throw new RuntimeException('File unavailable.');
            }
            return LanguageServer::hover($this->root, $input['file'], $input);
        }
        if ($action === 'history') {
            return $changes->history($input['file'], $input['revision'] ?? null);
        }
        if ($action === 'languages') {
            $langs = [];
            foreach ($this->files($dir) as $file) {
                if (preg_match('~^lang/([\w-]+)\.php$~D', $file, $match)) {
                    $langs[$match[1]] = Source::translations($changes->read($file));
                }
            }
            return ['languages' => $langs];
        }
        if ($action === 'releaseReport') return $this->releaseReport($input,$identities);
        if ($action === 'export') {
            $files = $this->sources($module);
            return Packages::export($module, $files);
        }
        if ($action === 'read' || $action === 'save') {
            $file = $input['file'];
            $old = $changes->read($file) ?? throw new RuntimeException('File unavailable.');
            if ($action === 'save' && $file === ModuleIdentity::FILE) {
                throw new RuntimeException('Use Rename / Move to change the module identity.');
            }
            $hash = hash('sha256', $old);
            if ($action === 'read') {
                return ['content' => $old, 'hash' => $hash];
            }
            if ($hash !== $input['hash']) {
                throw new RuntimeException('File changed on disk. Reopen it before editing.');
            }
            $body = $input['content'];
            if (str_contains($old, "\r\n") && !str_contains(str_replace("\r\n", '', $old), "\n")) {
                $body = str_replace("\n", "\r\n", str_replace("\r\n", "\n", $body));
            }
            $result = $changes->apply(['expected' => $hash], [$file => $body], [$file], '');
            return ['hash' => hash('sha256', $body), 'backup' => "system/Backups/studio/{$result['revision']}/$module/$file.bak"];
        }
        if ($action !== 'generate') {
            throw new InvalidArgumentException('Unknown action.');
        }
        $stamp = $input['stamp'] ?? gmdate('Y_m_d_His');
        if (!preg_match('/^\d{4}_\d\d_\d\d_\d{6}$/D', $stamp)) {
            throw new InvalidArgumentException('Invalid migration timestamp.');
        }
        if (in_array($kind, ['migration','regenerate'], true)) {
            foreach ($this->files($dir) as $path) {
                if (preg_match('~^Database/Migrations/(\d{4}_\d{2}_\d{2}_\d{6})_~', $path, $match) && $match[1] >= $stamp) {
                    $latest = DateTimeImmutable::createFromFormat('Y_m_d_His', $match[1], new DateTimeZone('UTC'));
                    if ($latest) {
                        $stamp = $latest->modify('+1 second')->format('Y_m_d_His');
                    }
                }
            }
        }
        $replace = [];
        $ns = 'App\\Modules\\' . str_replace('/', '\\', $module);
        if (in_array($kind, ['module','regenerate'], true)) {
            $input = Registry::blueprint($input);
            $links = $input['fields'] ?? [];
            if (!empty($input['pivotLink'])) {
                $links[] = ['relation' => $input['pivotLink']];
            }
            foreach ($links as $field) {
                if (empty($field['relation'])) {
                    continue;
                }
                $link = $field['relation'];
                $target = array_search($link['id'], $this->ids, true);
                if (($target === false && !isset($pending[$link['id']])) || $target === $module) {
                    throw new InvalidArgumentException('Select another installed module to link.');
                }
                $raw = $pending[$link['id']] ?? (new Changes($this->root, $target))->read('builder.json');
                $source = json_decode($raw ?? '{}', true, 32, JSON_THROW_ON_ERROR);
                $display = array_column($source['fields'] ?? [], null, 'name')[$link['display']] ?? [];
                if (empty($source['crud']) || $link['table'] !== $source['table'] || $link['soft'] !== !empty($source['soft'])
                    || $link['split'] !== !empty($source['split']) || !($display['list'] ?? true)
                    || !in_array($display['type'] ?? '', ['string','integer','decimal'], true)) {
                    throw new InvalidArgumentException('Choose a listed field on the current related module.');
                }
            }
        }
        $summaryFiles = [];
        if (in_array($kind, ['module','regenerate'], true) && isset($input['screen'])) {
            foreach ($input['screen']['pages'] ?? [] as $page) {
                if (!empty($page['view'])) {
                    $library->includeView($page['view'], null, ["$module/Templates/index"]);
                }
            }
            if (!empty($input['screen']['pageLayout'])) {
                $library->includeView($input['screen']['pageLayout'], null, ["$module/Templates/index"], ['content' => '']);
            }
            $ref = $input['screen']['view'] ?? '';
            if ($ref === ':summary') {
                $columns = array_column(array_filter($input['fields'], static fn($f) => $f['list'] ?? true), 'name');
                $summaryFiles = ViewDesigner::plan($changes, [
                    'module' => $module, 'name' => 'record_summary', 'engine' => $input['engine'] ?? 'php',
                    'design' => ViewDesigner::recordSummary($columns),
                ], $library);
                $input['screen']['view'] = '@' . $input['moduleId'] . '/record_summary';
            } elseif ($ref !== '') {
                $library->includeView($ref, null, ["$module/Templates/index"]);
            }
            if ($kind === 'regenerate' && ($input['blueprintHash'] ?? '') !== hash('sha256', $changes->read('builder.json') ?? '')) {
                throw new RuntimeException('The module changed. Reopen the visual builder before editing.');
            }
        }
        if ($kind === 'mappedApi') {
            $mapping = $input['mapping'];
            $input = MappedApi::route($input, $changes);
            $kind = 'route';
        }
        if ($kind === 'design') {
            $files = ViewDesigner::plan($changes, $input, $library);
            $replace = array_keys($files);
            if (!empty($input['page'])) {
                $files += $this->page($input, $changes, $ns, $modules);
                $replace[] = 'module.php';
            }
        } elseif ($kind === 'scheduleBatch') {
            $files = WorkflowEffects::batch($input, $changes, $ns);
            $replace=['module.php'];
        } elseif ($kind === 'scheduleReport') {
            $files = WorkflowEffects::report($input, $changes, $ns);
            $replace = ['module.php'];
        } elseif ($kind === 'viewPage') {
            $library->includeView($input['reference'], null, []);
            $files = $this->page($input, $changes, $ns, $modules);
            $replace = ['module.php'];
        } elseif ($kind === 'dependency') {
            $files = $this->dependency($input, $identities, $changes);
            $replace = array_keys($files);
        } elseif ($kind === 'qualify') {
            if (!str_contains($module, '/') || $changes->read(ModulePath::QUALIFIED) !== null || $changes->read('builder.json') !== null) {
                throw new RuntimeException('Choose an unqualified handwritten module in a group.');
            }
            $target = ModulePath::allocate($module, $taken, true);
            if (($input['target'] ?? null) !== $target) {
                throw new RuntimeException("Confirm the new module ID $target.");
            }
            $files = [ModulePath::QUALIFIED => ''];
        } elseif ($kind === 'properties') {
            $entry = $changes->read('module.php');
            if (hash('sha256', $entry) !== ($input['digest'] ?? null)) {
                throw new RuntimeException('Module changed. Reopen module details.');
            }
            $files = ['module.php' => Source::properties($entry, $input['values'])];
            $replace = ['module.php'];
        } elseif ($kind === 'restoreFile') {
            $files = Workspace::restore($changes,$input);
            $replace = array_keys($files);
        } elseif ($kind === 'undo') {
            $files = $changes->rollback($input['revision']);
            $replace = array_keys($files);
        } elseif ($kind === 'regenerate') {
            $files = Schema::regenerate($input, $stamp, $ns, $changes);
            $blueprint = json_decode($files['builder.json'] ?? '{}', true);
            $replace = array_filter(array_keys($files), Schema::managedAsset(...));
            $replace = array_merge($replace, ['module.php', 'builder.json', 'Http/Records.php', 'Templates/index.php', 'Templates/index.twig', 'Templates/navigation.php', 'Templates/navigation.twig', 'Model/' . ($blueprint['modelClass'] ?? $input['moduleId']) . '.php']);
        } elseif ($kind === 'orderRoutes') {
            $files = ['module.php'=>Source::orderRoutes($changes->read('module.php'), $input['names'])];
            $replace = ['module.php'];
        } elseif (in_array($kind, ['route','permission','translation','test'], true)) {
            if ($kind === 'permission' && isset($input['grants'])) {
                $access = (new Development($this->root))->run(['action' => 'inspect'], $modules);
                $declaration = $access['declarations'][$input['role']] ?? null;
                if (!empty($input['editRole'])) {
                    if (($declaration['module'] ?? null) !== $input['moduleId'] || $declaration['direct'] !== $input['previous']) {
                        throw new RuntimeException('Refresh Permissions and select the declaring module.');
                    }
                } elseif ($declaration || (!$input['grants'] && empty($input['inherits']))) {
                    throw new InvalidArgumentException('Choose a new role and select a grant or parent role.');
                }
                if (isset($input['inherits']) && (!is_array($input['inherits']) || !array_is_list($input['inherits'])
                    || array_diff($input['inherits'], $access['roles']) || (!empty($input['editRole']) && $input['inherits']))) {
                    throw new InvalidArgumentException('Choose declared parents for a new role.');
                }
                if (array_diff($input['grants'], array_merge($access['capabilities'], ...array_values($access['grants'])))) {
                    throw new InvalidArgumentException('Select known grants.');
                }
            }
            if ($kind === 'route') {
                $runtime = (new Development($this->root))->run(['action' => 'inspect'], $modules);
                if (empty($input['remove']) && $input['permission'] !== '' && !in_array($input['permission'], $runtime['capabilities'], true)) {
                    throw new RuntimeException('Declare this capability in Permissions first.');
                }
                $fullPath = '/' . trim(trim($input['prefix'] ?? '', '/') . '/' . trim($input['path'], '/'), '/');
                foreach ($runtime['routes'] as $route) {
                    if (!empty($input['remove']) || (!empty($input['original']) && $route['name'] === $input['original'] && $route['module'] === $input['moduleId'])) {
                        continue;
                    }
                    if ($input['name'] === $route['name'] || (strtoupper($input['method']) === $route['method']
                        && preg_replace('/\{\w+\}/', '{}', $fullPath) === preg_replace('/\{\w+\}/', '{}', $route['path']))) {
                        throw new RuntimeException('Route name or method and path already registered.');
                    }
                }
            }
            $files = Source::component($input, $changes, $ns);
            if (isset($mapping)) {
                $files = array_replace($files, MappedApi::generate($ns, $input, $mapping));
            }
            $replace = $kind === 'translation' ? array_keys($files) : ['module.php'];
        } elseif ($kind === 'duplicate') {
            $from = $input['from'];
            if (!in_array($from, $modules, true)) {
                throw new InvalidArgumentException('Choose a source module.');
            }
            $source = $this->sources($from);
            $blueprint = json_decode($source['builder.json'] ?? '{}', true);
            unset($source[ModulePath::QUALIFIED], $source[ModuleIdentity::FILE]);
            $old = $this->ids[$from];
            $id = $input['moduleId'];
            $snake = static fn($name) => strtolower(preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '_', $name));
            $table = $blueprint['table'] ?? $snake($old);
            $next = ($input['table'] ?? '') ?: $snake($id);
            if (!preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $next) || $table === $next) {
                throw new InvalidArgumentException('Choose a new lowercase table name.');
            }
            $originalNamespace = 'App\\Modules\\' . str_replace('/', '\\', $from);
            $oldSlug = str_replace('_', '-', $table);
            $slug = str_replace('_', '-', $next);
            $map = [$originalNamespace => $ns, $old => $id, $table => $next];
            $files = [];
            $namespace = preg_quote($originalNamespace, '~');
            $class = preg_quote($old, '~');
            $tableName = preg_quote($table, '~');
            $route = preg_quote($oldSlug, '~');
            // Keep SQL identifiers separate from URL slugs even when the original
            // table was a single word. Never rewrite method names such as orderBy.
            $pattern = "~(?<![a-zA-Z0-9])(?:(?<route>$route)(?=\\.(?:index|css)|:run)|(?<url>(?<=/)$route)(?=['\"/])|(?<name>$namespace|$class)(?![a-z0-9])|(?<table>$tableName)(?![a-zA-Z0-9(]))~";
            $rename = static fn(string $text) => preg_replace_callback($pattern, static function ($match) use ($map, $slug) {
                return !empty($match['url']) || !empty($match['route']) ? $slug : $map[$match[0]];
            }, $text);
            foreach ($source as $file => $text) {
                $target = $rename($file);
                if (isset($files[$target])) {
                    throw new RuntimeException('Duplicate file after renaming.');
                }
                $files[$target] = $rename($text);
            }
            if (isset($blueprint['crud'])) {
                $copy = json_decode($files['builder.json'], true, 32, JSON_THROW_ON_ERROR);
                $copy['module'] = $module;
                $copy['moduleId'] = $id;
                $files['builder.json'] = Schema::blueprint($copy, $files);
            }
        } elseif ($kind === 'install' || $kind === 'upgrade') {
            ['files' => $files, 'manifest' => $manifest] = Packages::unpack($input['archive']);
            if ($manifest['format'] !== 1 || $module !== $manifest['module']) {
                throw new RuntimeException('Module name mismatch.');
            }
            $versions = [];
            foreach ($modules as $installed) {
                $version = Packages::metadata((new Changes($this->root, $installed))->read('module.php'))['version'];
                foreach ([$this->ids[$installed], ...($identities[$installed]['aliases'] ?? [])] as $key) {
                    $versions[$key] = $version;
                }
            }
            $package = isset($files[ModuleIdentity::FILE]) ? ModuleIdentity::from(json_decode($files[ModuleIdentity::FILE], true, 32, JSON_THROW_ON_ERROR)) : null;
            $packageId = $package?->id ?? ModulePath::id($module, isset($files[ModulePath::QUALIFIED]));
            if ($kind === 'upgrade' && $package?->toArray() !== ($identities[$module] ?? null)) {
                throw new RuntimeException('Package would replace the module identity.');
            }
            if ($package && $kind === 'install' && (in_array($package->uuid, array_column($identities, 'uuid'), true)
                || array_intersect(array_map('strtolower', $taken), array_map('strtolower', [$package->id, ...$package->aliases])))) {
                throw new RuntimeException('Package identity or alias is already installed.');
            }
            if ($kind === 'install') {
                $input['moduleId'] = $package?->id ?? ModulePath::allocate($module, $taken, isset($files[ModulePath::QUALIFIED]));
            }
            if ($packageId !== $input['moduleId']) {
                throw new RuntimeException('Package ID conflicts with the installed modules. Preserve the original module ID.');
            }
            Packages::check($manifest, $versions, $kind === 'upgrade', $packageId);
            if ($kind === 'upgrade') {
                foreach ($files as $file => $text) {
                    if (str_starts_with($file, 'Database/Migrations/') && $changes->read($file) !== null && $changes->read($file) !== $text) {
                        throw new RuntimeException("Cannot replace migration $file.");
                    }
                }
                $replace = array_keys($files);
            }
        } else {
            if ($kind === 'campaign') {
                $files=ProjectStudio::campaign($input,$ns,$library);
            } elseif (in_array($kind,['module','updatePortal'],true) && isset($input['portal'])) {
                if ($kind === 'updatePortal') {
                    $saved = Portal::open($changes,$input['moduleId'],$ns);
                    if ($saved['revision'] !== ($input['revision'] ?? '')) throw new RuntimeException('Page changed on disk. Reopen it.');
                    if ($saved['custom']) throw new RuntimeException('Custom files preserved. Create a copy or merge manually · '.implode(', ',$saved['custom']));
                    $replace = ['Http/Portal.php','Http/PortalLogic.php','Templates/index.php','module.php','portal.json'];
                }
                $dev = new Development($this->root);
                $files = Portal::plan($input, $ns, $library, static fn($plan) =>
                    $dev->run(['action'=>'dataView','plan'=>$plan,'compile'=>true], $modules));
            } else {
                $files = $this->plan($input, $stamp);
            }
        }
        $files += $summaryFiles;
        if (in_array($kind, ['module','duplicate'], true) && $input['moduleId'] !== basename($module)) {
            $files[ModulePath::QUALIFIED] = '';
        }
        $uuid = null;
        if (in_array($kind, ['module','duplicate'], true) && basename($module) !== 'Shared') {
            $uuid = $input['uuid'] ?? ModuleIdentity::uuid();
            if (in_array($uuid, array_column($identities, 'uuid'), true)) {
                throw new RuntimeException('Duplicate module UUID.');
            }
            $files[ModuleIdentity::FILE] = ModuleIdentity::from(['id' => $input['moduleId'], 'uuid' => $uuid, 'aliases' => []])->json();
        }
        return $changes->apply(array_intersect_key($input, ['apply' => true]), $files, $replace, $stamp) + ['uuid' => $uuid];
    }

    private function page(array $input, Changes $changes, string $ns, array $modules): array
    {
        $view = ViewLibrary::name($input['name']);
        $path = trim($input['page']);
        if (!preg_match('~^/[a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_-]+)*$~D', $path)) {
            throw new InvalidArgumentException('Use a static page path such as /billing/summary.');
        }
        $handler = 'Show' . str_replace(' ', '', ucwords(str_replace(['-','_','/'], ' ', $view))) . 'Page';
        $id = $input['moduleId'];
        $name = strtolower("$id." . str_replace('/', '.', $view) . ".page");
        if ($changes->read("Http/$handler.php") !== null) {
            throw new RuntimeException("Http/$handler.php already exists. Choose another view name.");
        }
        $runtime = (new Development($this->root))->run(['action' => 'inspect'], $modules);
        foreach ($runtime['routes'] as $route) {
            if ($route['name'] === $name || ($route['method'] === 'GET' && $route['path'] === $path)) {
                throw new RuntimeException('This route already exists.');
            }
        }
        $provider = $input['provider'] ?? '';
        $permission = $input['permission'] ?? '';
        $rate = $input['rate'] ?? '';
        if ($provider === '@model') {
            $model = $input['model'];
            $properties = (new ViewLibrary($this->root, $this->ids))->catalog()['models'][$model] ?? [];
            $fields = $input['providerFields'] ?? [];
            $table = $input['providerTable'];
            if ($permission === '' || dirname($model) !== $input['module'] || !$fields || !array_is_list($fields)
                || array_diff($fields, $properties) || count($fields) > 16) {
                throw new InvalidArgumentException('Choose a local model, 1–16 matching columns and an existing page capability.');
            }
            $plan = ['table'=>$table, 'columns'=>array_map(static fn($f)=>"$table.$f", $fields), 'limit'=>25, 'sortBy'=>'Label'];
            $compiled = (new Development($this->root))->run(['action'=>'dataView','compile'=>true,'plan'=>$plan], $modules);
        } elseif ($provider !== '') {
            $source = MappedApi::providers($changes, $input['module'], $id, $runtime)[$provider] ?? throw new InvalidArgumentException('Refresh the page providers.');
            $fields = $input['providerFields'] ?? [];
            if (!$fields || !array_is_list($fields) || array_diff($fields, $source['fields'])) {
                throw new InvalidArgumentException('Select fields from the current provider.');
            }
            $permission = $source['permission'];
            $rate = $source['rate'] ?: $rate;
        }
        if ($permission !== '' && !in_array($permission, $runtime['capabilities'], true)) {
            throw new InvalidArgumentException('Declare the page capability first.');
        }
        $files = Source::component([
            'kind' => 'route','name' => $name,'path' => $path,'handler' => $handler,'method' => 'GET',
            'auth' => true,'openapi' => false,'rate' => $rate,'permission' => $permission,'module' => $input['module'],'moduleId' => $id,
        ], $changes, $ns);
        $starter = ModuleScaffold::files($id, $ns, ['http','templates'])['Http/Index.php'];
        $reference = $input['kind'] === 'viewPage' ? $input['reference'] : "@$id/$view";
        if ($provider === '@model') {
            $files["Http/$handler.php"] = strtr(file_get_contents(__DIR__.'/model-page.stub'), [
                '{{ns}}'=>$ns, '{{handler}}'=>$handler, '{{sql}}'=>var_export($compiled['sql'],true),
                '{{view}}'=>var_export($reference,true), '{{fields}}'=>var_export(array_values(array_unique($fields)),true),
            ]);
            return $files;
        }
        if ($provider !== '') {
            $files["Http/$handler.php"] = MappedApi::page($ns, $handler, $provider, $reference, $fields, $source);
            return $files;
        }
        $files["Http/$handler.php"] = str_replace(['final class Index', "@$id/index"], ["final class $handler", $reference], $starter);
        return $files;
    }

    private function dependency(array $input, array $identities, Changes $changes): array
    {
        $owner = $input['moduleId'];
        $target = $input['target'];
        $remove = !empty($input['remove']);
        $graph = $aliases = [];
        foreach ($this->ids as $path => $id) {
            $graph[$id] = Packages::metadata((new Changes($this->root, $path))->read('module.php'));
            foreach ($identities[$path]['aliases'] ?? [] as $alias) {
                $aliases[$alias] = $id;
            }
        }
        $canonical = $aliases[$target] ?? $target;
        $constraint = $input['constraint'] ?: '*';
        if (!$remove) {
            if (!isset($graph[$canonical]) || $owner === 'Shared') {
                throw new RuntimeException('Choose an installed application dependency for a non-Shared module.');
            }
            $pending = [$canonical];
            $visited = [];
            while ($pending) {
                $id = array_pop($pending);
                if ($id === $owner) {
                    throw new RuntimeException('This dependency would create a cycle.');
                }
                if (!isset($visited[$id])) {
                    $visited[$id] = true;
                    foreach (array_keys($graph[$id]['dependencies'] ?? []) as $dep) {
                        $pending[] = $aliases[$dep] ?? $dep;
                    }
                }
            }
            Packages::check(['dependencies' => [$canonical => $constraint]], [$canonical => $graph[$canonical]['version']], false, $owner);
        }
        $before = $changes->read('module.php');
        $files = ['module.php' => Source::dependency($before, $target, $constraint, $remove)];
        if (($raw = $changes->read('builder.json')) !== null) {
            $bp = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
            if (($bp['format'] ?? null) === 2) {
                $lines = [];
                foreach (Packages::metadata($files['module.php'])['dependencies'] as $key => $version) {
                    $lines[] = "$key $version";
                }
                $bp['requires'] = implode("\n", $lines);
                if (($bp['generated']['module.php'] ?? null) === hash('sha256', $before)) {
                    $bp['generated']['module.php'] = hash('sha256', $files['module.php']);
                }
                $files['builder.json'] = json_encode($bp, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
            }
        }
        return $files;
    }

    private function group(array $input, array $known, array $identities): array
    {
        $group = $input['group'];
        if (!ModulePath::valid($group)) {
            throw new RuntimeException('Choose a valid module group.');
        }
        if ($input['action'] === 'exportGroup') {
            $files = [];
            foreach ($this->ids as $module => $id) {
                if (str_starts_with($module, "$group/")) {
                    $folder = substr($module, strlen($group) + 1);
                    foreach ($this->sources($module) as $path => $body) {
                        $files["$folder/$path"] = $body;
                    }
                }
            }
            if (!$files || count($files) > 350 || array_sum(array_map('strlen', $files)) > 6000000) {
                throw new RuntimeException('Select a group with 1–350 source files up to 6 MB.');
            }
            return Packages::export($group, $files, true);
        }
        $dir = $this->modules;
        foreach (explode('/', $group) as $part) {
            if (is_dir($dir) && in_array(strtolower($part), array_map('strtolower', scandir($dir)), true) && !in_array($part, scandir($dir), true)) {
                throw new RuntimeException('Use the same case as the existing group.');
            }
            $dir .= "/$part";
            if (is_link($dir) || is_file($dir) || is_file("$dir/module.php")) {
                throw new RuntimeException('Choose a group outside any existing module.');
            }
        }
        if (file_exists($dir)) {
            throw new RuntimeException('Group already exists. Group installation only creates new groups.');
        }
        ['manifest' => $manifest,'files' => $files] = Packages::unpack($input['archive']);
        if ($manifest['format'] !== 2 || $manifest['module'] !== $group) {
            throw new RuntimeException('Group mismatch.');
        }
        $versions = $members = [];
        $uuids = array_column($identities, 'uuid');
        foreach ($this->ids as $path => $id) {
            $version = Packages::metadata((new Changes($this->root, $path))->read('module.php'))['version'];
            foreach ([$id,...($identities[$path]['aliases'] ?? [])] as $key) {
                $versions[$key] = $version;
            }
        }
        foreach ($files as $file => $body) {
            if (basename($file) !== 'module.php') {
                continue;
            }
            $path = dirname($file);
            if (!ModulePath::valid($path)) {
                throw new RuntimeException('Each module must have a valid group path.');
            }
            $identity = isset($files["$path/module.identity.json"]) ? ModuleIdentity::from(json_decode($files["$path/module.identity.json"], true, 32, JSON_THROW_ON_ERROR)) : null;
            if ($identity && in_array($identity->uuid, $uuids, true)) {
                throw new RuntimeException('A module UUID is already installed.');
            }
            if ($identity) {
                $uuids[] = $identity->uuid;
            }
            $id = $identity?->id ?? ModulePath::id("$group/$path", isset($files["$path/module.qualified"]));
            $members[$path] = Packages::metadata($body);
            foreach ([$id,...($identity?->aliases ?? [])] as $key) {
                if (in_array(strtolower($key), array_map('strtolower', $known), true) || $key === 'Shared') {
                    throw new RuntimeException("Conflicting module ID $key.");
                }
                $known[] = $key;
                $versions[$key] = $members[$path]['version'];
            }
        }
        foreach ($files as $file => $body) {
            if (count(array_filter(array_keys($members), static fn($member) => str_starts_with($file, "$member/"))) !== 1) {
                throw new RuntimeException("Unowned or nested module file $file.");
            }
        }
        foreach ($members as $member => $meta) {
            Packages::check($meta, $versions, false, $member);
        }
        if (!$members) {
            throw new RuntimeException('Empty group.');
        }
        return (new Changes($this->root, $group))->apply(array_intersect_key($input, ['apply' => true]), $files, [], '');
    }

    private function projectReadiness(array $identities): array
    {
        require_once __DIR__ . '/ConfigManager.php';
        $checks = [];
        $add = static function (string $area, string $name, array $issues, string $detail) use (&$checks): void {
            $checks[] = ['area' => $area,'name' => $name,'result' => $issues ? 'Failed' : 'Pass','details' => $issues ? implode(' · ', $issues) : $detail];
        };
        $owners = $versions = $issues = [];
        foreach ($this->ids as $path => $id) {
            foreach ([$id,...($identities[$path]['aliases'] ?? [])] as $key) {
                if (isset($owners[$key])) {
                    $issues[$path][] = $issues[$owners[$key]][] = "Duplicate identity $key";
                }
                $owners[$key] = $path;
            }
        }
        $catalog = $this->index(array_keys($this->ids), array_keys($owners))['catalog'];
        foreach ($owners as $key => $path) {
            $versions[$key] = $catalog[$path]['version'];
        }
        $visiting = $done = [];
        $visit = static function ($path) use (&$visit, &$visiting, &$done, $owners, $catalog, $versions, &$issues): void {
            if (isset($done[$path])) {
                return;
            }
            if (isset($visiting[$path])) {
                foreach (array_slice(array_keys($visiting), array_search($path, array_keys($visiting), true)) as $cycle) {
                    $issues[$cycle][] = "Dependency cycle through $path";
                }
                return;
            }
            $visiting[$path] = true;
            try {
                Packages::check($catalog[$path], $versions, false, $path);
                foreach ($catalog[$path]['dependencies'] as $name => $constraint) {
                    $visit($owners[$name]);
                }
            } catch (Throwable $error) {
                $issues[$path][] = $error->getMessage();
            }
            unset($visiting[$path]);
            $done[$path] = true;
        };
        foreach ($catalog as $path => $entry) {
            $visit($path);
        }
        foreach ($catalog as $path => $entry) {
            $problems = array_merge($entry['problems'], $issues[$path] ?? []);
            try {
                (new ViewLibrary($this->root, $this->ids))->releaseLinks($this->sources($path));
            } catch (Throwable $error) {
                $problems[] = $error->getMessage();
            }
            $add('Module', $path, $problems, count($entry['files']) . ' files checked');
        }
        $manager = new ConfigManager();
        foreach (ConfigManager::files($this->root . '/config') as $file) {
            try {
                $path = $this->root . '/config/' . $file;
                token_get_all(LocalSettings::read($path), TOKEN_PARSE);
                $schema = substr($path, 0, -4) . '.schema.json';
                $errors = is_file($schema) ? $manager->handle($this->root, ['file' => $file])['errors'] : [];
                $add('Config', $file, $errors, is_file($schema) ? 'Syntax and schema valid' : 'Syntax valid');
            } catch (Throwable) {
                $add('Config', $file, ['Check PHP syntax, schema or file size'], '');
            }
        }
        try {
            $env = LocalSettings::environment($this->root, []);
            $missing = array_column(array_filter($env['rows'], static fn($r) => !$r['present']), 'name');
            $add('Environment', '.env', $missing ? ['Absent locally · ' . implode(', ', $missing)] : [], 'No missing example keys');
        } catch (Throwable) {
            $add('Environment', '.env', ['Check local environment file format'], '');
        }
        $add('Cache', 'Configuration', [], is_file($this->root . '/system/Cache/config.php') ? 'Cached · refresh after config changes' : 'No generated cache');
        return ['checks' => $checks,'ready' => !in_array('Failed', array_column($checks, 'result'), true)];
    }

    private function releaseReport(array $input, array $identities): array
    {
        $module = $input['module'];
        $metadata = $versions = $checks = [];
        foreach ($this->ids as $path=>$id) {
            $data = Packages::metadata((new Changes($this->root,$path))->read('module.php'));
            foreach ([$id,...($identities[$path]['aliases']??[])] as $alias) {
                $metadata[$alias]=$data;
                $versions[$alias]=$data['version'];
            }
        }
        $check=static function(string $title, callable $run) use (&$checks):void {
            try {
                $checks[]=['check'=>$title,'result'=>'Pass','details'=>$run()];
            } catch (Throwable $e) {
                $checks[]=['check'=>$title,'result'=>'Failed','details'=>$e->getMessage()];
            }
        };
        $check('Local PHP',static function(){
            foreach(['intl','mbstring','pdo','zip'] as $extension) {
                if(!extension_loaded($extension))throw new RuntimeException("Missing $extension");
            }
            return PHP_VERSION;
        });
        $id=$this->ids[$module];
        $check('Requirements',static function()use($metadata,$versions,$id){
            $seen=$stack=[];
            $visit=static function($key)use(&$visit,&$seen,&$stack,$metadata,$versions){
                if(isset($stack[$key]))throw new RuntimeException("Dependency cycle at $key");
                if(isset($seen[$key]))return;
                $stack[$key]=true;
                Packages::check($metadata[$key],$versions,false,$key);
                foreach($metadata[$key]['dependencies'] as $dep=>$constraint)$visit($dep);
                unset($stack[$key]);
                $seen[$key]=true;
            };
            $visit($id);
            return implode(' → ',array_keys($seen));
        });
        $files=$this->sources($module);
        $check('Source',function()use($module,$versions,$files){
            $entry=$this->index([$module],array_keys($versions))['catalog'][$module];
            if($entry['problems'])throw new RuntimeException(implode(', ',$entry['problems']));
            foreach($files as $name=>$body)if(str_ends_with($name,'.twig'))Changes::validateTwig($name,$body);
            return count($files).' source files';
        });
        $linked = [];
        $check('Template links', function () use ($files, &$linked) {
            $linked = (new ViewLibrary($this->root, $this->ids))->releaseLinks($files);
            return count($linked) . ' linked template sources resolved';
        });
        $routeAccess = [];
        $check('Runtime',function()use($id, &$routeAccess){
            $runtime=(new Development($this->root))->run(['action'=>'inspect','reviewAccess'=>$id],array_keys($this->ids));
            $routeAccess = $runtime['routeAccess'] ?? [];
            if(!in_array($id,$runtime['moduleIds'],true)) throw new RuntimeException('Module not discovered. Check configured paths.');
            return count($runtime['routes']).' registered routes';
        });
        $configHashes = [];
        if (!empty($input['configFiles'])) {
            $check('Required configuration', function () use ($input, &$configHashes) {
                require_once __DIR__ . '/ConfigManager.php';
                $manager = new ConfigManager();
                $available = $manager->handle($this->root, [])['files'];
                foreach ($input['configFiles'] as $name) {
                    if (!in_array($name,$available,true)) throw new RuntimeException("Missing config file $name");
                    $schema=substr($name,0,-4).'.schema.json';
                    if (is_file("$this->root/config/$schema")) {
                        $errors=$manager->handle($this->root,['file'=>$name])['errors'];
                        if ($errors) throw new RuntimeException($name.' · '.implode(', ',$errors));
                        $configHashes[$schema]=hash_file('sha256',"$this->root/config/$schema");
                    }
                    token_get_all(LocalSettings::read("$this->root/config/$name"),TOKEN_PARSE);
                    $configHashes[$name] = hash_file('sha256', "$this->root/config/$name");
                }
                return implode(', ', array_keys($configHashes));
            });
        }
        $ready=!in_array('Failed',array_column($checks,'result'),true);
        $digest=hash('sha256',serialize([$files,$versions,$linked,$configHashes,$routeAccess]));
        $result=compact('checks','ready','digest','module','routeAccess')+['version'=>$versions[$id],'studio'=>self::VERSION,'framework'=>\App\Engine\Core\Application::VERSION];
        if ($ready && !empty($input['build'])) {
            $package=Packages::export($module,$files);
            Packages::unpack($package['archive']);
            $result['archive']=$package['archive'];
        }
        return $result;
    }

    private function sources(string $module): array
    {
        $files = [];
        $changes = new Changes($this->root, $module);
        $size = 0;
        foreach ($this->files("$this->modules/$module") as $file) {
            $files[$file] = $changes->read($file);
            $size += strlen($files[$file]);
            if ($size > 6000000 || count($files) > 350) {
                throw new RuntimeException('Package exceeds 350 sources or 6 MB.');
            }
        }
        return $files;
    }

    private function search(array $modules, string $query, bool $whole): array
    {
        $matches = [];
        if ($query === '') {
            return compact('matches');
        }
        $pattern = '~(?<![a-zA-Z0-9_])' . preg_quote($query, '~') . '(?![a-zA-Z0-9_])~i';
        foreach ($modules as $module) {
            $changes = new Changes($this->root, $module);
            foreach ($this->files("$this->modules/$module") as $file) {
                try {
                    $source = $changes->read($file);
                } catch (RuntimeException) {
                    continue;
                }
                if ($source === null || stripos($source, $query) === false) {
                    continue;
                }
                foreach (explode("\n", $source) as $number => $text) {
                    if ($whole ? preg_match($pattern, $text) : stripos($text, $query) !== false) {
                        $matches[] = compact('module', 'file') + ['line' => $number + 1, 'text' => mb_substr(trim($text), 0, 180)];
                        if (count($matches) >= 250) {
                            break 3;
                        }
                    }
                }
            }
        }
        return compact('matches');
    }

    private function index(array $modules, array $known): array
    {
        $known = array_fill_keys($known, true);
        $counts = array_count_values($this->ids);
        $catalog = $matches = $symbols = [];
        foreach ($modules as $module) {
            $changes = new Changes($this->root, $module);
            $files = $this->files("$this->modules/$module");
            $entry = $changes->read('module.php') ?? '';
            $catalog[$module] = Packages::metadata($entry) + ['files' => $files, 'problems' => []];
            $id = $this->ids[$module];
            if ($counts[$id] > 1) {
                $catalog[$module]['problems'][] = "Duplicate ID $id. Open Module details on the new grouped module to qualify it.";
            }
            $catalog[$module]['managedRoutes'] = array_keys(Source::registrations($entry));
            foreach ($catalog[$module]['dependencies'] as $required => $constraint) {
                if (!isset($known[$required])) {
                    $catalog[$module]['problems'][] = "Cannot find $required $constraint locally";
                }
            }
            if (in_array('builder.json', $files, true)) {
                $fileSet = array_fill_keys($files, true);
                $blueprint = json_decode($changes->read('builder.json'), true);
                foreach (($blueprint['generated'] ?? []) as $generated => $digest) {
                    if (!isset($fileSet[$generated])) {
                        $catalog[$module]['problems'][] = "Missing $generated";
                    } elseif (hash('sha256', $changes->read($generated)) !== $digest) {
                        $catalog[$module]['customized'][] = $generated;
                    }
                }
            }
            foreach ($files as $file) {
                if (!str_ends_with($file, '.php')) {
                    continue;
                }
                try {
                    $source = $file === 'module.php' ? $entry : $changes->read($file);
                    $tokens = token_get_all($source ?? '', TOKEN_PARSE);
                } catch (RuntimeException $error) {
                    $catalog[$module]['problems'][] = $error->getMessage();
                    continue;
                } catch (ParseError $error) {
                    $catalog[$module]['problems'][] = "$file: " . $error->getMessage() . ' at line ' . $error->getLine();
                    continue;
                }
                $sourceLines = explode("\n", $source ?? "");
                $declaration = false;
                foreach ($tokens as $token) {
                    if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG], true)) {
                        continue;
                    }
                    if ($declaration && is_array($token) && $token[0] === T_STRING) {
                        $symbols[] = compact('module', 'file') + ['name' => $token[1], 'line' => $token[2], 'signature'=>substr(trim($sourceLines[$token[2]-1]),0,240)];
                    }
                    $declaration = is_array($token) && in_array($token[0], [T_FUNCTION, T_CLASS, T_INTERFACE, T_ENUM, T_TRAIT], true);
                }
            }
        }
        return compact('catalog', 'matches', 'symbols');
    }

    private function plan(array $input, string $stamp): array
    {
        $module = $input['module'];
        $id = $input['moduleId'];
        $ns = 'App\\Modules\\' . str_replace('/', '\\', $module);
        $kind = $input['kind'];
        if ($kind === 'migration') {
            return Schema::migration($input, $stamp);
        }
        if ($kind === 'module') {
            $parts = $input['parts'];
            if (array_diff($parts, ModuleMakeCommand::PARTS) || (in_array('seeder', $parts) && !in_array('database', $parts))) {
                throw new InvalidArgumentException('Select database when generating a seeder.');
            }
            if (!empty($input['crud'])) {
                $files = Schema::crud($input, $stamp, $ns);
            } else {
                $files = ModuleScaffold::files($id, $ns, $parts, $stamp);
                if (isset($files['Templates/index.php']) && ViewDesigner::engine($input['engine'] ?? 'php') === 'twig') {
                    unset($files['Templates/index.php']);
                    $files['Templates/index.twig'] = "<h1>$id</h1>\n";
                    if (in_array('database', $parts, true) && in_array('http', $parts, true)) {
                        $files['Templates/index.twig'] .= "<ul>{% for row in rows %}<li>{{ row.name }}</li>{% endfor %}</ul>\n";
                    }
                }
            }
            $files['module.php'] = Source::metadata($files['module.php'], $input);
            if (!empty($input['crud'])) {
                $files['builder.json'] = Schema::blueprint($input, $files);
            }
            if (!empty($input['test'])) {
                $files["Tests/{$id}Test.php"] = strtr(file_get_contents(__DIR__ . '/test.stub'), ['{{ns}}' => $ns, '{{id}}' => $id]);
            }
            return $files;
        }
        $name = $input['name'];
        if (!ModuleScaffold::validName($kind, $name)) {
            throw new InvalidArgumentException('Use a valid component name. Classes start uppercase and seeders use lowercase.');
        }
        if ($kind === 'template') {
            foreach (['php', 'twig', 'html.twig', 'phtml'] as $ext) {
                if ((new Changes($this->root, $module))->read("Templates/$name.$ext") !== null) {
                    throw new RuntimeException("A template named $name already exists.");
                }
            }
            if (ViewDesigner::engine($input['engine'] ?? 'php') === 'twig') {
                return ["Templates/$name.twig" => "<h1>$id</h1>\n"];
            }
        }
        [$file, $body] = ModuleScaffold::starter($kind, $name, $id, $ns);
        return [$file => $body];
    }

}
