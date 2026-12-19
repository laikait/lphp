<?php

declare(strict_types=1);

/** Commands are argument vectors. No shell or arbitrary command input. */
final class Development
{
    private const READ = ['about', 'route:list', 'module:list', 'config:validate', 'log:status', 'auth:access', 'asset:list', 'template:list', 'engine:check', 'openapi:export', 'migrate:status', 'migrate --pretend', 'queue:status', 'schedule:list'];
    private const WRITE = ['migrate', 'migrate:rollback', 'db:seed', 'cache:clear', 'cache:rebuild', 'cache:warm', 'test', 'test:module'];

    public function __construct(private string $root) {}

    public static function commands(): array
    {
        return ['read' => self::READ, 'write' => self::WRITE];
    }

    public function run(array $input, array $modules): array
    {
        $action = $input['action'];
        if ($action === 'cache') {
            $path = "$this->root/system/Cache";
            $files = [];
            if (realpath($path) === $path) {
                $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS));
                foreach ($entries as $entry) {
                    if ($entry->isFile() && !$entry->isLink() && !str_starts_with($entry->getFilename(), '.')) {
                        $files[] = ['file' => substr($entry->getPathname(), strlen($path) + 1), 'bytes' => $entry->getSize(),
                            'modified (UTC)' => gmdate('Y-m-d H:i:s', $entry->getMTime())];
                        if (count($files) >= 500) {
                            break;
                        }
                    }
                }
            }
            return ['files' => $files];
        }
        if ($action === 'logs') {
            $folder = "$this->root/system/Logs";
            if (realpath($folder) !== $folder) {
                return ['files' => [], 'output' => 'No local log folder.'];
            }
            $files = array_map('basename', array_filter(glob("$folder/*") ?: [], static fn($p) => is_file($p) && !is_link($p) && preg_match('/\.(log|jsonl|txt)$/D', $p)));
            rsort($files);
            $name = $input['file'] ?? ($files[0] ?? '');
            $output = '';
            if (in_array($name, $files, true)) {
                $path = "$folder/$name";
                $output = file_get_contents($path, false, null, max(0, filesize($path) - 200000), 200000);
            }
            return compact('files', 'output');
        }
        if ($action === 'command') {
            $cmd = $input['command'];
            if (in_array($cmd, self::WRITE, true)) {
                if (($input['confirm'] ?? '') !== $cmd) {
                    throw new RuntimeException("Confirmation required for $cmd.");
                }
            } elseif (!in_array($cmd, self::READ, true)) {
                throw new InvalidArgumentException('Unknown command.');
            }
            $module = $input['module'] ?? '';
            if ($module !== '' && !in_array($module, $modules, true)) {
                throw new InvalidArgumentException('Unknown module.');
            }
            if ($cmd === 'test' || $cmd === 'test:module') {
                $args = ['vendor/bin/phpunit', '--no-progress'];
                if ($cmd === 'test:module') {
                    $path = "$this->root/modules/$module/Tests";
                    if (!$module || !is_dir($path) || is_link($path)) {
                        throw new RuntimeException('Generate a module test first.');
                    }
                    $args[] = $path;
                }
            } else {
                $args = ['laika', ...explode(' ', $cmd)];
                if ($cmd === 'db:seed' && $module) {
                    $args[] = '--module=' . $input['moduleId'];
                }
            }
            return $this->process($args, cancellable: !empty($input['cancellable']) && PHP_SAPI === 'cli-server');
        }
        if ($action === 'format') {
            $text = $input['content'];
            if (strlen($text) > 512000) {
                throw new RuntimeException('File too large.');
            }
            $path = tempnam(sys_get_temp_dir(), 'studio-format-');
            try {
                file_put_contents($path, $text);
                $result = $this->process(['vendor/bin/php-cs-fixer', 'fix', '--using-cache=no', '--rules=@PER-CS2.0', '--sequential', $path]);
                if ($result['exit'] !== 0) {
                    throw new RuntimeException($result['output']);
                }
                return ['content' => file_get_contents($path)];
            } finally {
                unlink($path);
            }
        }
        if ($action === 'request' && ($input['confirm'] ?? '') !== 'request') {
            throw new RuntimeException('Confirm the local application request.');
        }
        $debug = $action === 'request' && !empty($input['debug']);
        $args = [];
        if ($debug) {
            if (($input['method'] ?? '') !== 'GET' || ($input['debug'] ?? '') !== 'local-ide') {
                throw new InvalidArgumentException('Debug a guest GET in your local IDE.');
            }
            if (!extension_loaded('xdebug')) {
                throw new RuntimeException('Enable Xdebug 3 for CLI PHP and restart Studio.');
            }
            $args = ['-d', 'xdebug.mode=debug', '-d', 'xdebug.start_with_request=no',
                '-d', 'xdebug.discover_client_host=0', '-d', 'xdebug.client_host=127.0.0.1',
                '-d', 'xdebug.client_port=9003', '-d', 'xdebug.log_level=0'];
        }
        $args[] = __DIR__ . '/worker.php';
        $result = $this->process($args, json_encode($input, JSON_THROW_ON_ERROR), debug: $debug);
        $data = json_decode($result['output'], true);
        if (!is_array($data) || isset($data['error'])) {
            throw new RuntimeException($data['error'] ?? substr($result['output'], 0, 1000) ?: 'Application inspection failed.');
        }
        return $data;
    }

    public function assist(array $input): array
    {
        $provider = getenv('STUDIO_ASSISTANT');
        $prompt = trim($input['prompt']);
        if (!$provider || !str_starts_with($provider,'/') || !is_executable($provider) || !is_file($provider)) {
            throw new RuntimeException('Set STUDIO_ASSISTANT to the absolute path of a trusted provider executable before starting Studio.');
        }
        if (!$prompt || strlen($prompt)>16000 || !in_array($input['task'],['application','module','template','relationships','explain','tests','documentation'],true)) {
            throw new InvalidArgumentException('Choose a task and enter a description up to 16 KB.');
        }
        $result = $this->process([],json_encode(['version'=>2,'task'=>$input['task'],'prompt'=>$prompt],JSON_THROW_ON_ERROR),$provider);
        if ($result['exit'] || strlen($result['output'])>200000) throw new RuntimeException('Provider failed or returned more than 200 KB.');
        $entry = Registry::upgrade(json_decode($result['output'],true,24,JSON_THROW_ON_ERROR));
        if ($entry['type']!== (in_array($input['task'],['application','module','template'],true)?$input['task']:'answer')) {
            throw new RuntimeException('The provider returned the wrong result type.');
        }
        return $entry;
    }

    public function branches(array $input): array
    {
        $git = function (array $args): string {
            $result = $this->process(['--no-pager',...$args], '', 'git');
            if ($result['exit']) throw new RuntimeException($result['output'] ?: 'Git command failed.');
            return trim($result['output']);
        };
        $active = $git(['branch','--show-current']);
        $names = array_values(array_filter(explode("\n",$git(['branch','--format=%(refname:short)']))));
        if (!empty($input['operation'])) {
            $branch = $input['branch'];
            if ($active!==$input['base'] || ($input['confirm'] ?? '')!==$branch || !preg_match('~^[A-Za-z0-9][A-Za-z0-9/_-]{0,99}$~D',$branch)) {
                throw new RuntimeException('Refresh Git and confirm a simple local branch name.');
            }
            if ($input['operation']==='create') {
                $git(['branch',$branch,'HEAD']);
            } elseif ($input['operation']==='switch' && in_array($branch,$names,true)) {
                if ($git(['status','--porcelain'])!=='') throw new RuntimeException('Commit or stash working tree changes before switching.');
                $git(['switch','--no-guess',$branch]);
            } else throw new RuntimeException('Choose a local branch.');
            return $this->branches([]);
        }
        return compact('active','names');
    }

    public function selectCommit(string $module, array $input): array
    {
        $prefix = "modules/$module/";
        $run = function (array $args): string {
            $res = $this->process(['--literal-pathspecs','--no-pager',...$args], '', 'git');
            if ($res['exit']) throw new RuntimeException($res['output'] ?: 'Git command failed.');
            return $res['output'];
        };
        if ($this->process(["rev-parse","--verify","HEAD"], "", "git")["exit"]) return ["paths"=>[]];
        $paths = array_filter(explode("\0", $run(['diff','--name-only','--no-renames','-z','HEAD','--',$prefix])),
            static fn($path)=>str_starts_with($path, $prefix) && preg_match(Changes::SOURCE, substr($path,strlen($prefix))));
        $paths = array_values($paths);
        if (!isset($input['selected'])) return ['paths'=>$paths];
        $selected = array_values(array_unique($input['selected']));
        $message = trim($input['message']);
        if (!$selected || array_diff($selected,$paths) || !$message || strlen($message)>200) throw new InvalidArgumentException('Choose changed files and a short commit message.');
        $diff = $run(['diff','--no-ext-diff','--no-textconv','--no-color','--binary','HEAD','--',...$selected]);
        $apply = hash('sha256',serialize([$run(['rev-parse','HEAD']),$selected,$message,$diff]));
        if (!isset($input['apply'])) return compact('diff','apply');
        if ($apply !== $input['apply']) throw new RuntimeException('The selection changed. Preview again.');
        return ['output'=>$run(['commit','--only','-m',$message,'--',...$selected])];
    }

    public function staging(string $module, array $input): array
    {
        $run = function (array $args): string {
            $res = $this->process(['--literal-pathspecs','--no-pager',...$args], '', 'git');
            if ($res['exit']) throw new RuntimeException($res['output'] ?: 'Git staging failed.');
            return $res['output'];
        };
        $prefix = "modules/$module/";
        $raw = $run(['status','--porcelain=v1','--no-renames','--untracked-files=all','-z','--',$prefix]);
        $paths = [];
        foreach (explode("\0", $raw) as $item) {
            $path = substr($item,3);
            if (str_starts_with($path,$prefix) && preg_match(Changes::SOURCE, substr($path,strlen($prefix)))) {
                $paths[$path] = substr($item,0,2);
            }
        }
        if (!isset($input['path'])) return compact('paths');
        $path = $input['path'];
        $stage = ($input['stage'] ?? false) === true;
        if (!isset($paths[$path])) throw new RuntimeException('Refresh the changed files.');
        $diff = $run(['diff','--no-ext-diff','--no-textconv','--no-color',...($stage ? [] : ['--cached']),'--',$path]);
        if ($paths[$path] === '??') {
            if (!$stage) throw new RuntimeException('This file is untracked.');
            $diff = (new Changes($this->root,$module))->read(substr($path,strlen($prefix))) ?? throw new RuntimeException('File missing.');
        }
        $apply = hash('sha256', serialize([$path,$stage,$paths[$path],$diff,$run(['ls-files','-s','--',$path])]));
        if (!isset($input['apply'])) return compact('apply','diff');
        if ($apply !== $input['apply']) throw new RuntimeException('Changes moved. Preview again.');
        if (!$stage && $paths[$path][0] === 'A' && $this->process(['rev-parse','--verify','HEAD'], '', 'git')['exit']) {
            return ['output'=>$run(['rm','--cached','--',$path])];
        }
        return ['output'=>$run([$stage ? 'add' : 'restore', ...($stage ? [] : ['--staged']), '--', $path])];
    }

    public function git(string $module): array
    {
        $scope = 'modules/' . $module;
        $run = function (array $args) use ($scope) {
            $result = $this->process(['--no-optional-locks','--no-pager',...$args,'--',$scope], '', 'git');
            if ($result['exit'] !== 0) {
                throw new RuntimeException('Git could not read this working tree. Check that Git is installed and this checkout is a repository.');
            }
            return $result['output'];
        };
        $diff = ['diff','--no-color','--no-ext-diff','--no-textconv'];
        return ['status' => $run(['status','--short','--untracked-files=all']), 'working' => $run($diff), 'staged' => $run([...$diff,'--cached'])];
    }

    private function process(array $args, string $stdin = '', string $program = PHP_BINARY, bool $debug = false, bool $cancellable = false): array
    {
        $in = tmpfile();
        $out = tmpfile();
        fwrite($in, $stdin);
        rewind($in);
        $env = getenv();
        unset($env['STUDIO_KEY'], $env['STUDIO_HOST']);
        if ($debug) {
            unset($env['XDEBUG_CONFIG'], $env['XDEBUG_MODE'], $env['XDEBUG_TRIGGER']);
        }
        $process = proc_open([$program, ...$args], [$in, $out, ['redirect', 1]], $pipes, $this->root, $env);
        $start = $heartbeat = microtime(true);
        if ($cancellable) ignore_user_abort(true);
        do {
            if ($cancellable && microtime(true) - $heartbeat > 0.25) {
                $heartbeat = microtime(true);
                echo str_repeat(' ', 4096);
                if (ob_get_level()) ob_flush();
                flush();
                if (connection_aborted()) {
                    proc_terminate($process, 9);
                    proc_close($process);
                    throw new RuntimeException('Studio command cancelled.');
                }
            }
            usleep(20000);
            $status = proc_get_status($process);
            if (!$status['running']) {
                break;
            }
            if (microtime(true) - $start > 180 || fstat($out)['size'] > 4000000) {
                proc_terminate($process, 9);
                proc_close($process);
                throw new RuntimeException('Tool exceeded its time or output limit.');
            }
        } while (true);
        proc_close($process);
        rewind($out);
        return ['exit' => $status['exitcode'], 'output' => stream_get_contents($out, 4000000), 'ms' => round((microtime(true) - $start) * 1000)];
    }
}
