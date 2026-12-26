<?php declare(strict_types=1);

namespace Bref\Cli\Components;

use Bref\Cli\BrefCloudClient;
use Bref\Cli\Cli\IO;
use Bref\Cli\Cli\Styles;
use Exception;
use function Amp\delay;

/**
 * Shows the progress of a deployment that Bref Cloud runs, until it finishes.
 */
class DeploymentProgress
{
    public function __construct(
        private readonly BrefCloudClient $brefCloud,
    ) {}

    /**
     * @param bool $logs Whether to show the deployment logs in verbose mode: `serverless.yml` deployments show those of osls instead.
     * @return int The exit code of the command.
     */
    public function follow(int $deploymentId, bool $logs = true): int
    {
        // A deployment can wait for another one of the same environment before it starts:
        // the timeout only counts from the moment it no longer waits
        $timeout = 15 * 60;
        $deadline = time() + $timeout;
        $deployLogs = [];
        $spinnerMessage = null;
        $url = null;

        while (time() < $deadline) {
            $deployment = $this->brefCloud->getDeployment($deploymentId);
            $url = $deployment['url'];

            if ($deployment['status'] === 'deploying') {
                if ($deployment['message'] === 'waiting') {
                    $deadline = time() + $timeout;
                }
                // E.g. "waiting" while another deployment of the environment runs
                if ($deployment['message'] !== $spinnerMessage) {
                    $spinnerMessage = $deployment['message'];
                    IO::spin($spinnerMessage);
                }
            }

            // Logs
            if ($logs) {
                // Diff between all the deployment logs and the ones we already know about
                $newLogs = array_slice($deployment['logs'], count($deployLogs));
                IO::verbose(array_map(fn ($record) => $record['line'], $newLogs));
                $deployLogs = $deployment['logs'];
            }

            if ($deployment['status'] === 'success') {
                IO::spinSuccess($deployment['message'], $deployment['app_url'] ?? null);
                $this->showWarnings($deployment['warnings'] ?? []);
                return 0;
            }
            // Superseded by a newer deployment of the environment, which is not an error
            if ($deployment['status'] === 'canceled') {
                IO::spinSuccess($deployment['message']);
                IO::writeln([
                    Styles::gray($deployment['error_message'] ?? 'The deployment was canceled'),
                    '',
                    Styles::gray('Deployment logs: ' . $deployment['url']),
                ]);
                return 0;
            }
            if ($deployment['status'] === 'failed') {
                IO::spinError($deployment['message']);
                IO::writeln([
                    Styles::bold(Styles::red($deployment['error_message'] ?? 'Unknown error')),
                    '',
                    Styles::gray('Deployment logs: ' . $deployment['url']),
                ]);
                $this->showWarnings($deployment['warnings'] ?? []);
                return 1;
            }

            delay(1);
        }

        IO::spinError('timeout');
        IO::writeln(['', Styles::gray('Deployment logs: ' . $url)]);

        throw new Exception('Deployment timed out after 15 minutes');
    }

    /**
     * @param list<string> $warnings
     */
    private function showWarnings(array $warnings): void
    {
        foreach ($warnings as $warning) {
            IO::writeln('');
            IO::warning($warning);
        }
    }
}
