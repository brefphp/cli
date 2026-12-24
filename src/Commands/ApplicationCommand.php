<?php declare(strict_types=1);

namespace Bref\Cli\Commands;

use Bref\Cli\Application;
use Bref\Cli\Cli\OutputMode;
use Bref\Cli\Config;
use Closure;
use Exception;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class ApplicationCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('env', 'e', InputOption::VALUE_REQUIRED, 'The environment (default: dev, unless bref.php sets another default)')
            ->addOption('config', 'c', InputOption::VALUE_REQUIRED, 'The location of the configuration file to use')
            ->addOption('team', null, InputOption::VALUE_REQUIRED, 'Override the team');
    }

    /**
     * @return array{
     *     appName: string,
     *     environmentName: string,
     *     team: string,
     *     config: array{name: string, team: string, type: string, region?: string|null},
     *     configFileName: string|null,
     * }
     */
    protected function parseStandardOptions(InputInterface $input): array
    {
        /** @var string|null $environment */
        $environment = $input->getOption('env');
        /** @var string|null $configFileName */
        $configFileName = $input->getOption('config');
        /** @var string|null $overrideTeam */
        $overrideTeam = $input->getOption('team');
        ['environment' => $environment, 'config' => $config] = Config::load($configFileName, $environment, $overrideTeam);

        return [
            'appName' => $config['name'],
            'config' => $config,
            'environmentName' => $environment,
            'team' => $config['team'],
            ...['configFileName' => $configFileName],
        ];
    }

    /**
     * For the commands that only need to identify the environment, and that have an `--app` option.
     *
     * With `--app` and `--team`, no config file is needed: the command works outside the project directory.
     *
     * @return array{appName: string, environmentName: string, team: string, region: string|null} The region is the one set in the config file, if any.
     */
    protected function parseEnvironmentOptions(InputInterface $input): array
    {
        $app = $input->getOption('app');
        $app = is_string($app) && $app !== '' ? $app : null;
        $team = $input->getOption('team');
        $team = is_string($team) && $team !== '' ? $team : null;

        if ($app && $team) {
            /** @var string $environment */
            $environment = $input->getOption('env') ?? Config::DEFAULT_ENVIRONMENT;

            return ['appName' => $app, 'environmentName' => $environment, 'team' => $team, 'region' => null];
        }

        if (! $input->getOption('config') && ! is_file('bref.php') && ! is_file('serverless.yml')) {
            throw new Exception('No "bref.php" or "serverless.yml" file in the current directory: run the command in the project directory, or set the application with the --app and --team options.');
        }
        ['appName' => $appName, 'environmentName' => $environment, 'team' => $configTeam, 'config' => $config] = $this->parseStandardOptions($input);
        $region = $config['region'] ?? null;

        return [
            'appName' => $app ?? $appName,
            'environmentName' => $environment,
            'team' => $configTeam,
            'region' => is_string($region) && $region !== '' ? $region : null,
        ];
    }

    protected function writeJson(OutputInterface $output, mixed $data): void
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;
        if (OutputMode::isHuman($output)) {
            $flags |= JSON_PRETTY_PRINT;
        }
        $output->writeln(json_encode($data, $flags), OutputInterface::OUTPUT_RAW);
    }

    /**
     * For `--json`: a program reading JSON cannot parse the error rendered for humans.
     *
     * @param Closure(): int $run
     */
    protected function withJsonErrors(OutputInterface $output, Closure $run): int
    {
        try {
            return $run();
        } catch (Throwable $e) {
            $this->writeJson($output, ['error' => ['message' => Application::prettifyException($e)->getMessage()]]);

            return 1;
        }
    }
}
