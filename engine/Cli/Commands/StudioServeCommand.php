<?php

declare(strict_types=1);

namespace App\Engine\Cli\Commands;

use App\Engine\Cli\Output;
use App\Engine\Core\Application;
use App\Engine\System\Process\DevServer;

final class StudioServeCommand
{
    public function __construct(
        private readonly Application $application,
        private readonly DevServer $server,
    ) {}

    public function __invoke(Output $output, string $port = '8787'): int
    {
        if (\PHP_SAPI !== 'cli') {
            $output->error('Studio requires a local PHP CLI process.');

            return 1;
        }
        if (!DevServer::validPort($port) || (int) $port < 1024) {
            $output->error('Choose a port from 1024 to 65535.');

            return 2;
        }

        $launcher = $this->application->basePath('tools/studio/serve.php');
        if (!\is_file($launcher)) {
            $output->error('Studio is missing. Install tools/studio in a development checkout.');

            return 1;
        }

        $output->warning('Local development only. Studio can write PHP and run database commands. Keep the link private.');
        $status = $this->server->run(
            [\PHP_BINARY, $launcher, (string) (int) $port],
            $this->application->basePath(),
            [\STDIN, \STDOUT, \STDERR],
        );

        return $status ?? 1;
    }
}
