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
use Bref\Cli\Components\ContainerImage;
use Bref\Cli\Components\DeploymentProgress;
use Bref\Cli\Components\ServerlessFramework;
use Bref\Cli\Helpers\DependencyAnalyzer;
use Closure;
use Revolt\EventLoop;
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
    public function __construct(
        private readonly ?BrefCloudClient $brefCloud = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        ini_set('memory_limit', '512M');

        $this
            ->setName('deploy')
            ->setDescription('Deploy the application')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Force the deployment. Required to replace a serverless.yml deployment with bref.php')
            ->addOption('preview', null, InputOption::VALUE_NONE, 'Show what the deployment would create, update and delete in AWS, without deploying (bref.php only)')
            ->addOption('json', null, InputOption::VALUE_NONE, 'With --preview: output JSON')
            ->addOption('osls3', null, InputOption::VALUE_NONE, 'Deploy with osls 3 instead of osls 4 (for applications that osls 4 rejects)')
            // osls 4 is the default now, the option is kept for the scripts that pass it
            ->addOption('osls4', null, InputOption::VALUE_NONE, 'Deprecated: osls 4 is the default')
            ->addOption('param', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Pass a parameter to serverless.yml, e.g. --param="key=value" (can be repeated)');
        parent::configure();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $json = (bool) $input->getOption('json');
        if ($input->getOption('preview')) {
            return $json
                ? $this->withJsonErrors($output, fn() => $this->preview($input, $output, json: true))
                : $this->preview($input, $output, json: false);
        }
        if ($json) {
            throw new Exception('The --json option only works with --preview');
        }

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

        $brefCloud = $this->brefCloud ?? new BrefCloudClient;
        $force = ! $isServerlessFrameworkDeploy && $input->getOption('force');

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
            $deployment = $brefCloud->createDeployment($environment, $config, $gitRef, $gitMessage, force: $force);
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
                $deployment = $brefCloud->createDeployment($environment, $config, $gitRef, $gitMessage, $awsAccountName, $force);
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
                    $this->uploadArtifacts($config, $deployment['packageUrls'], $brefCloud, $deploymentId);
                }
                if (isset($deployment['image'])) {
                    $this->uploadImage($config, $deployment['image'], $brefCloud, $deploymentId);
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

        return (new DeploymentProgress($brefCloud))->follow($deploymentId, logs: ! $isServerlessFrameworkDeploy);
    }

    /**
     * Bref Cloud compares and writes the report, the CLI only shows it.
     */
    private function preview(InputInterface $input, OutputInterface $output, bool $json): int
    {
        [
            'appName' => $appName,
            'environmentName' => $environmentName,
            'team' => $team,
            'config' => $config,
        ] = $this->parseStandardOptions($input);
        if ($config['type'] === 'serverless-framework') {
            throw new Exception('The --preview option is only supported for bref.php applications');
        }

        $brefCloud = $this->brefCloud ?? new BrefCloudClient;
        if (! $json) {
            IO::spin('comparing with what is deployed');
        }
        try {
            $environmentId = $brefCloud->findEnvironment($team, $appName, $environmentName)['id'];
            $preview = $brefCloud->createPreview($environmentId, $config);
            while ($preview['status'] === 'pending') {
                delay(1);
                $preview = $brefCloud->getPreview($environmentId, $preview['id'] ?? '');
            }
        } catch (Throwable $e) {
            if (! $json) {
                IO::spinError();
            }
            throw $e;
        }

        if ($json) {
            // Amp makes it non-blocking, where Symfony truncates long outputs, see IO::safeWrite()
            stream_set_blocking(STDOUT, true);
            $this->writeJson($output, $preview['preview'] ?? null);
        } else {
            IO::spinClear();
            IO::writeRaw($preview['output'] ?? '');
        }

        return 0;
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
    private function uploadArtifacts(array $config, array $packageUrls, BrefCloudClient $brefCloud, int $deploymentId): void
    {
        if (! isset($config['packages'])) return;
        if (! is_array($config['packages'])) return;
        if (empty($config['packages'])) return;

        $this->logSteps($brefCloud, $deploymentId, function (Closure $startStep) use ($config, $packageUrls) {
            $startStep('Packaging the code');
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

            $size = array_sum(array_map(fn(string $path) => (int) filesize($path), $archivePaths));
            $startStep(sprintf('Uploading the packages (%s)', self::formatSize($size)));

            $this->uploadArchives($archivePaths, $packageUrls);
        });
    }

    /**
     * Builds and pushes the container image of `useDockerfile()`.
     *
     * @param array<string, mixed> $config
     * @param array{uri: string, platform: string, dockerConfig: array{auths: array<string, array{auth: string}>}} $image
     */
    private function uploadImage(array $config, array $image, BrefCloudClient $brefCloud, int $deploymentId): void
    {
        $source = $config['image'] ?? null;
        if (! is_array($source) || ! is_string($source['path'] ?? null) || ! is_string($source['dockerfile'] ?? null)) {
            throw new Exception('Invalid container image configuration');
        }
        $options = array_values(array_filter((array) ($source['options'] ?? []), 'is_string'));

        $this->logSteps($brefCloud, $deploymentId, function (Closure $startStep) use ($source, $options, $image) {
            $containerImage = new ContainerImage;

            $startStep('Building the container image');
            IO::spin('building the container image');
            $containerImage->build($image, $source['path'], $source['dockerfile'], $options);

            $startStep('Pushing the container image');
            IO::spin('pushing the container image');
            $containerImage->push($image);
        });
    }

    /**
     * Sends the steps to Bref Cloud, which fails a deployment that shows no activity for a few minutes while it waits
     * for the code (the CLI was stopped): logs regularly so that a slow step is not mistaken for that.
     *
     * @param Closure(Closure(string): void): void $work Receives the function that starts a step.
     */
    private function logSteps(BrefCloudClient $brefCloud, int $deploymentId, Closure $work): void
    {
        $step = '';
        $heartbeat = EventLoop::repeat(30, function () use ($brefCloud, $deploymentId, &$step) {
            try {
                $brefCloud->pushDeploymentLogs($deploymentId, "$step (still running)");
            } catch (Throwable $e) {
                IO::verbose('Could not send the deployment logs: ' . $e->getMessage());
            }
        });

        try {
            $work(function (string $newStep) use ($brefCloud, $deploymentId, &$step) {
                $step = $newStep;
                $brefCloud->pushDeploymentLogs($deploymentId, $step);
            });
        } finally {
            EventLoop::cancel($heartbeat);
        }
    }

    /**
     * @param array<string, string> $archivePaths
     * @param array<string, string> $packageUrls
     */
    private function uploadArchives(array $archivePaths, array $packageUrls): void
    {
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
                    'Uploading %s (%s)',
                    $archivePath,
                    self::formatSize((int) filesize($archivePath)),
                ));

                $request = new Request($url, 'PUT', StreamedContent::fromFile($archivePath));
                $promises[] = async(function () use ($client, $request) {
                    $response = $client->request($request);
                    if (! $response->isSuccessful()) {
                        throw new Exception(self::uploadError($response->getStatus(), $response->getBody()->buffer()));
                    }
                });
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
     * S3 explains the error in XML, e.g. `<Error><Code>AccessDenied</Code><Message>Request has expired</Message>…`.
     */
    private static function uploadError(int $status, string $body): string
    {
        $details = [];
        foreach (['Code', 'Message'] as $tag) {
            if (preg_match("#<$tag>(.+?)</$tag>#s", $body, $matches)) {
                $details[] = html_entity_decode($matches[1], ENT_QUOTES | ENT_XML1);
            }
        }

        return "HTTP $status" . ($details ? ' ' . implode(': ', $details) : '');
    }

    /**
     * E.g. `12 MB`, or `350 KB` under 1 MB.
     */
    private static function formatSize(int $bytes): string
    {
        $kilobytes = (int) ceil($bytes / 1024);

        return $kilobytes < 1024 ? "$kilobytes KB" : round($kilobytes / 1024) . ' MB';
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
            // Turn the pattern into a regex, that applies to the path relative to the root of the package
            $pattern = str_replace(['\*\*', '\*'], ['.+', '[^\/\\\\]+'], preg_quote($pattern, '/'));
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
        $this->addFolderToArchive($zip, $path, $patternRegexes);
        IO::verbose("Writing $archivePath");
        $zip->close();

        return $archivePath;
    }

    /**
     * @param array<string, bool> $patternRegexes
     */
    private function addFolderToArchive(ZipArchive $zip, string $rootPath, array $patternRegexes, string $relativeFolder = ''): void
    {
        $path = $rootPath . $relativeFolder;
        $list = scandir($path);
        if ($list === false) {
            throw new Exception('Could not read directory: ' . $path);
        }

        foreach ($list as $filename) {
            if (in_array($filename, ['.', '..'])) continue;

            $relativePath = $relativeFolder . DIRECTORY_SEPARATOR . $filename;
            $filepath = $rootPath . $relativePath;

            // Apply the patterns
            // The last pattern that matches wins, so we start from the end
            foreach (array_reverse($patternRegexes) as $regex => $shouldInclude) {
                try {
                    $match = preg_match($regex, substr($relativePath, 1));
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
                $this->addFolderToArchive($zip, $rootPath, $patternRegexes, $relativePath);
            } elseif (is_file($filepath)) {
                $zip->addFile($filepath, $relativePath);
                delay(0); // Yield to the event loop
            } else {
                throw new Exception('Unsupported file type: ' . $filepath);
            }
        }
    }
}
