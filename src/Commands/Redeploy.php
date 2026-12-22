<?php declare(strict_types=1);

namespace Bref\Cli\Commands;

use Bref\Cli\BrefCloudClient;
use Bref\Cli\Cli\IO;
use Bref\Cli\Cli\Styles;
use Bref\Cli\Components\DeploymentProgress;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class Redeploy extends ApplicationCommand
{
    public function __construct(
        private readonly ?BrefCloudClient $brefCloud = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('redeploy')
            ->setDescription('Deploy the code of the last deployment again, e.g. to apply changed secrets (bref.php applications)')
            ->addOption('app', null, InputOption::VALUE_REQUIRED, 'The app name (if no config file exists)');
        parent::configure();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        [
            'appName' => $appName,
            'environmentName' => $environmentName,
            'team' => $team,
        ] = $this->parseEnvironmentOptions($input);

        $brefCloud = $this->brefCloud ?? new BrefCloudClient;
        $environment = $brefCloud->findEnvironment($team, $appName, $environmentName);

        return self::redeploy($brefCloud, $environment['id'], $appName, $environmentName);
    }

    /**
     * Also used after `secret:create`.
     */
    public static function redeploy(BrefCloudClient $brefCloud, int $environmentId, string $appName, string $environmentName): int
    {
        IO::writeln([
            sprintf('Redeploying environment %s of %s', Styles::bold($environmentName), Styles::bold($appName)),
        ]);
        IO::spin('creating deployment');

        try {
            $deployment = $brefCloud->redeployEnvironment($environmentId);
        } catch (Throwable $e) {
            IO::spinError();
            throw $e;
        }

        IO::writeln("<href={$deployment['url']}>" . Styles::gray($deployment['url']) . '</>');
        IO::spin('deploying');

        return (new DeploymentProgress($brefCloud))->follow($deployment['deploymentId']);
    }
}
