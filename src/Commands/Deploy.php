<?php declare(strict_types=1);

namespace Bref\Cli\Commands;

use Amp\ByteStream\BufferException;
use Amp\Http\Client\HttpClientBuilder;
use Amp\Http\Client\Interceptor\SetRequestHeader;
use Amp\Http\Client\Interceptor\SetRequestTimeout;
use Amp\Http\Client\Request;
use Amp\Http\Client\StreamedContent;
use Amp\Http\Client\TimeoutException;
use Amp\Process\Process;
use Amp\Process\ProcessException;
use Bref\Cli\BrefCloudClient;
use Bref\Cli\Cli\IO;
use Bref\Cli\Cli\Styles;
use Bref\Cli\Components\ServerlessFramework;
use Bref\Cli\Helpers\DependencyAnalyzer;
use Exception;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ChoiceQuestion;
use Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface;
use Throwable;
use ZipArchive;
use function Amp\async;
use function Amp\ByteStream\buffer;
use function Amp\delay;
use function Amp\Future\await;

class Deploy extends ApplicationCommand
{
    protected function configure(): void
    {
        ini_set('memory_limit', '512M');

        $this
            ->setName('deploy')
            ->setDescription('Deploy the application')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Force the deployment')
            ->addOption('osls3', null, InputOption::VALUE_NONE, 'Deploy with osls 3 instead of osls 4 (for applications that osls 4 rejects)')
            // osls 4 is the default now, the option is kept for the scripts that pass it
            ->addOption('osls4', null, InputOption::VALUE_NONE, 'Deprecated: osls 4 is the default')
            ->addOption('param', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Pass a parameter to serverless.yml, e.g. --param="key=value" (can be repeated)');
        parent::configure();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        IO::writeln([Styles::brefHeader(), '']);

        [
            'appName' => $appName,
            'environmentName' => $environment,
            'config' => $config,
        ] = $this->parseStandardOptions($input);

        $isServerlessFrameworkDeploy = $config['type'] === 'serverless-framework';
        if (! $isServerlessFrameworkDeploy && $input->getOption('param')) {
            throw new Exception('The --param option is only supported for serverless.yml applications');
        }

        $brefCloud = new BrefCloudClient;

        IO::writeln([
            sprintf("Deploying %s to environment %s", Styles::bold($appName), Styles::bold($environment)),
        ]);

        $dependencyWarnings = [
            ...DependencyAnalyzer::analyzeDevDependencies(),
            ...DependencyAnalyzer::analyzeComposerDependencies(),
        ];
        if (!empty($dependencyWarnings)) {
            IO::writeln('');
            foreach ($dependencyWarnings as $warning) {
                IO::warning($warning);
            }
            IO::writeln('');
        }

        IO::spin('creating deployment');

        // Retrieve the current git ref and commit message to serve as a label for the deployment
        [$gitRef, $gitMessage] = $this->getGitDetails();

        try {
            $deployment = $brefCloud->createDeployment($environment, $config, $gitRef, $gitMessage);
        } catch (ClientExceptionInterface $e) {
            $body = $this->badRequestBody($e);
            // Errors that the user fixes in the configuration: show the message from Bref Cloud
            if (in_array($body['code'] ?? '', ['no_aws_account', 'region_mismatch', 'region_not_supported'], true)) {
                IO::spinError();
                throw new Exception($body['message'] ?? $e->getMessage());
            }
            if (! ($body['selectAwsAccount'] ?? false)) {
                IO::spinError();
                throw $e;
            }

            IO::spinClear();
            IO::writeln(['', "Environment $appName/$environment does not exist and will be created."]);
            $awsAccountName = $this->selectAwsAccount($body['selectAwsAccount']);
            IO::spin('deploying');
            try {
                $deployment = $brefCloud->createDeployment($environment, $config, $gitRef, $gitMessage, $awsAccountName);
            } catch (ClientExceptionInterface $e) {
                IO::spinError();
                throw $e;
            }
        }

        $deploymentId = $deployment['deploymentId'];
        $credentials = $deployment['credentials'] ?? null;

        IO::writeln("<href={$deployment['url']}>" . Styles::gray($deployment['url']) . '</>');

        if ($isServerlessFrameworkDeploy) {
            if ($credentials === null) {
                IO::spinError();
                throw new Exception('Internal error: Bref Cloud did not provide AWS credentials, it should have in its response. Please report this issue.');
            }

            IO::spin('deploying');
            (new ServerlessFramework())->deploy($deploymentId, $environment, $credentials, $brefCloud, $input);
        } else {
            try {
                // Upload artifacts
                if (isset($deployment['packageUrls'])) {
                    $brefCloud->pushDeploymentLogs($deploymentId, 'Packaging and uploading artifacts');

                    $this->uploadArtifacts($config, $deployment['packageUrls']);
                }

                // Start the deployment now that the artifacts are uploaded
                IO::spin('deploying');
                $brefCloud->startDeployment($deploymentId);
            } catch (Throwable $e) {
                try {
                    $brefCloud->markDeploymentFinished($deploymentId, false, 'Error: ' . $e->getMessage(), '');
                } catch (Exception $e) {
                    // If we cannot mark the deployment as finished, we still want to throw the original exception
                }
                throw $e;
            }
        }

        // A deployment can wait for another one of the same environment before it starts:
        // the timeout only counts from the moment it no longer waits
        $timeout = 15 * 60;
        $deadline = time() + $timeout;
        $deployLogs = [];
        $spinnerMessage = null;

        while (time() < $deadline) {
            $deployment = $brefCloud->getDeployment($deploymentId);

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
            if (! $isServerlessFrameworkDeploy) {
                // Diff between all the deployment logs and the ones we already know about
                $newLogs = array_slice($deployment['logs'], count($deployLogs));
                IO::verbose(array_map(fn ($record) => $record['line'], $newLogs));
                $deployLogs = $deployment['logs'];
            }

            if ($deployment['status'] === 'success') {
                IO::spinSuccess($deployment['message'], $deployment['app_url'] ?? null);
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
                return 1;
            }

            delay(1);
        }

        IO::spinError('timeout');
        IO::writeln(['', Styles::gray('Deployment logs: ' . $deployment['url'])]);

        throw new Exception('Deployment timed out after 15 minutes');
    }

    /**
     * @param array{ name: string }[] $selectAwsAccount
     * @throws Exception
     */
    private function selectAwsAccount(array $selectAwsAccount): string
    {
        $awsAccountName = IO::ask(new ChoiceQuestion(
            'Please select the AWS account to deploy to:',
            array_map(fn($account) => $account['name'], $selectAwsAccount),
        ));
        if (! is_string($awsAccountName)) {
            throw new Exception('No AWS account selected');
        }
        return $awsAccountName;
    }

    /**
     * The JSON body of a 400 response, empty for any other error or a body that is not JSON.
     *
     * @return array{ code?: string, message?: string, selectAwsAccount?: array{ name: string }[] }
     */
    private function badRequestBody(ClientExceptionInterface $e): array
    {
        $response = $e->getResponse();
        if ($response->getStatusCode() !== 400) {
            return [];
        }
        try {
            /** @var array{ code?: string, message?: string, selectAwsAccount?: array{ name: string }[] } */
            return $response->toArray(false);
        } catch (DecodingExceptionInterface) {
            return [];
        }
    }

    /**
     * @return array{string, string}
     * @throws BufferException
     * @throws ProcessException
     */
    private function getGitDetails(): array
    {
        IO::verbose('Retrieving git ref and commit message');

        $gifRefProcess = Process::start('git rev-parse HEAD');
        $gitMessageProcess = Process::start('git log -1 --pretty=%B');
        // Await both processes
        $gifRefProcess->join();
        $gitMessageProcess->join();
        $gitRef = buffer($gifRefProcess->getStdout());
        $gitMessage = trim(buffer($gitMessageProcess->getStdout()));
        // Keep only the 1st line
        $gitMessage = explode("\n", $gitMessage)[0];

        IO::verbose('Git ref: ' . $gitRef);
        $gitMessageLog = explode("\n", $gitMessage)[0];
        IO::verbose(sprintf(
            'Git commit message: "%s%s"',
            substr($gitMessageLog, 0, 80),
            strlen($gitMessage) > 80 ? '…' : '',
        ));

        return [$gitRef, $gitMessage];
    }

    /**
     * @param array{name: string, team: string, type: string, packages?: mixed} $config
     * @param array<string, string> $packageUrls Map of package ID to pre-signed URL
     */
    private function uploadArtifacts(array $config, array $packageUrls): void
    {
        if (! isset($config['packages'])) return;
        if (! is_array($config['packages'])) return;
        if (empty($config['packages'])) return;

        IO::spin('packaging');

        $archivePaths = [];
        foreach ($packageUrls as $id => $url) {
            $package = $config['packages'][$id] ?? null;
            if (! is_array($package) || ! isset($package['path'], $package['patterns']) || ! is_string($package['path']) || ! is_array($package['patterns'])) {
                throw new Exception("Invalid package configuration for '$id'");
            }
            $patterns = array_values(array_filter($package['patterns'], 'is_string'));
            $archivePaths[$id] = $this->packageArtifact($id, $package['path'], $patterns);
        }

        IO::spin('uploading');

        $timeout = 120;
        $client = (new HttpClientBuilder)
            ->retry(0)
            ->intercept(new SetRequestHeader('User-Agent', 'Bref CLI'))
            ->intercept(new SetRequestHeader('Content-Type', 'application/json'))
            ->intercept(new SetRequestHeader('Accept', 'application/json'))
            ->intercept(new SetRequestTimeout(10, 10, $timeout, 60))
            ->build();

        try {
            $promises = [];
            foreach ($archivePaths as $id => $archivePath) {
                $url = $packageUrls[$id];

                IO::verbose(sprintf(
                    'Uploading %s (%d MB)',
                    $archivePath,
                    round(((float) filesize($archivePath)) / 1024. / 1024., 1)
                ));

                $request = new Request($url, 'PUT', StreamedContent::fromFile($archivePath));
                $promises[] = async(fn() => $client->request($request));
            }

            try {
                await($promises);
            } catch (TimeoutException) {
                throw new Exception("Timeout while uploading packages after $timeout seconds. This is likely due to a slow network connection");
            } catch (Exception $e) {
                throw new Exception('Error while uploading packages: ' . $e->getMessage(), 0, $e);
            }
        } finally {
            foreach ($archivePaths as $archivePath) {
                @unlink($archivePath);
            }
        }
    }

    /**
     * @param string[] $patterns
     */
    private function packageArtifact(string $id, string $path, array $patterns): string
    {
        // Turn the package patterns into regexes
        $patternRegexes = [];
        foreach ($patterns as $pattern) {
            $include = ! str_starts_with($pattern, '!');
            $pattern = ltrim($pattern, '!');
            // Prepend the root path
            $pattern = $path . DIRECTORY_SEPARATOR . $pattern;
            // Turn the pattern into a regex
            $pattern = str_replace(['\\', '/', '.', '**', '*'], ['\\\\', '\/', '\.', '.+', '[^\/\\\\]+'], $pattern);
            $regex = "/^$pattern$/";
            $patternRegexes[$regex] = $include;
        }

        // The archive is written outside the project so that it cannot end up inside another
        // deployment package (e.g. a `serverless.yml` deployment of the same project), and it
        // is deleted after the upload
        $archivePath = tempnam(sys_get_temp_dir(), "bref-package-$id-");
        if ($archivePath === false) {
            throw new Exception('Could not create a temporary file to package the application');
        }

        $zip = new ZipArchive;
        $zip->open($archivePath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $this->addFolderToArchive($zip, $path, $patternRegexes, $path);
        IO::verbose("Writing $archivePath");
        $zip->close();

        return $archivePath;
    }

    /**
     * @param array<string, bool> $patternRegexes
     */
    private function addFolderToArchive(ZipArchive $zip, string $path, array $patternRegexes, string $trimFromPath): void
    {
        $list = scandir($path);
        if ($list === false) {
            throw new Exception('Could not read directory: ' . $path);
        }

        foreach ($list as $filename) {
            if (in_array($filename, ['.', '..'])) continue;

            $filepath = $path . DIRECTORY_SEPARATOR . $filename;

            // Apply the patterns
            // The last pattern that matches wins, so we start from the end
            foreach (array_reverse($patternRegexes) as $regex => $shouldInclude) {
                try {
                    $match = preg_match($regex, $filepath);
                } catch (Exception $e) {
                    throw new Exception("Invalid packaging pattern regex: $regex (path: $filepath)", 0, $e);
                }
                if ($match) {
                    if (! $shouldInclude) {
                        continue 2;
                    }
                    // Get out of the loop because this file needs to be included
                    break;
                }
            }

            if (is_dir($filepath)) {
                $this->addFolderToArchive($zip, $filepath, $patternRegexes, $trimFromPath);
            } elseif (is_file($filepath)) {
                $zip->addFile($filepath, str_replace($trimFromPath, '', $filepath));
                delay(0); // Yield to the event loop
            } else {
                throw new Exception('Unsupported file type: ' . $filepath);
            }
        }
    }
}
