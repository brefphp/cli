<?php declare(strict_types=1);

namespace Bref\Cli\Commands;

use Bref\Cli\BrefCloudClient;
use Bref\Cli\Cli\IO;
use Bref\Cli\Cli\Styles;
use Bref\Cli\Components\DeploymentProgress;
use Exception;
use Symfony\Component\Console\Input\InputArgument;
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
            ->setDescription('Deploy the code of a deployment again, e.g. to apply changed secrets or go back to an older version (bref.php applications)')
            ->addArgument('id', InputArgument::OPTIONAL, 'The deployment ID (default: the last successful deployment of the environment)')
            ->setHelp(<<<'HELP'
                Deploys the code of a successful deployment again, with the current secrets.

                Examples:

                  <info>bref redeploy --env=prod</info>        the last successful deployment, e.g. to apply changed secrets
                  <info>bref redeploy 42 --env=prod</info>     go back to the version of deployment 42 (see <info>bref deployments</info>)

                The database does not go back to an older version: the migrations that ran since then stay.
                HELP)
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

        $deploymentId = $input->getArgument('id');
        if ($deploymentId !== null && (! is_string($deploymentId) || ! ctype_digit($deploymentId))) {
            throw new Exception('The deployment ID must be a number, for example 42.');
        }

        $brefCloud = $this->brefCloud ?? new BrefCloudClient;
        $environment = $brefCloud->findEnvironment($team, $appName, $environmentName);

        return self::redeploy($brefCloud, $environment['id'], $appName, $environmentName, $deploymentId === null ? null : (int) $deploymentId);
    }

    /**
     * Also used after `secret:create`.
     */
    public static function redeploy(BrefCloudClient $brefCloud, int $environmentId, string $appName, string $environmentName, ?int $deploymentId = null): int
    {
        IO::writeln([
            sprintf('Redeploying %senvironment %s of %s', $deploymentId === null ? '' : "deployment #$deploymentId to ", Styles::bold($environmentName), Styles::bold($appName)),
        ]);
        IO::spin('creating deployment');

        try {
            $deployment = $brefCloud->redeployEnvironment($environmentId, $deploymentId);
        } catch (Throwable $e) {
            IO::spinError();
            throw $e;
        }

        IO::writeln("<href={$deployment['url']}>" . Styles::gray($deployment['url']) . '</>');
        IO::spin('deploying');

        return (new DeploymentProgress($brefCloud))->follow($deployment['deploymentId']);
    }
}
