<?php declare(strict_types=1);

namespace Bref\Cli\Components;

use Amp\ByteStream\ReadableStream;
use Amp\Process\Process;
use Bref\Cli\Cli\IO;
use Exception;
use Symfony\Component\Filesystem\Filesystem;
use function Amp\async;

/**
 * Builds the container image of `useDockerfile()` with Docker, and pushes it to the repository that Bref Cloud created.
 *
 * @phpstan-type Image array{uri: string, platform: string, registry: array{server: string, username: string, password: string}}
 */
class ContainerImage
{
    private const ERROR_LINES = 30;

    /**
     * @param Image $image
     * @throws Exception
     */
    public function build(array $image, string $path, string $dockerfile): void
    {
        $this->docker(
            ['build', '--platform', $image['platform'], '--file', $dockerfile, '--tag', $image['uri'], $path],
            // AWS Lambda rejects the images that have attestations
            ['BUILDX_NO_DEFAULT_ATTESTATIONS' => '1'],
            'The container image could not be built',
        );
    }

    /**
     * @param Image $image
     * @throws Exception
     */
    public function push(array $image): void
    {
        $filesystem = new Filesystem;
        $dockerConfig = $this->createDockerConfig($image['registry']);
        try {
            $this->docker(
                ['--config', $dockerConfig, 'push', $image['uri']],
                [],
                'The container image could not be pushed',
            );
        } finally {
            $filesystem->remove($dockerConfig);
        }
    }

    /**
     * A Docker configuration with the credentials of the repository, instead of `docker login`: that would replace
     * the user's own credentials for the registry of the AWS account, and needs the keychain to be unlocked on macOS.
     *
     * @param array{server: string, username: string, password: string} $registry
     */
    private function createDockerConfig(array $registry): string
    {
        $userDirectory = getenv('DOCKER_CONFIG') ?: (getenv('HOME') ?: getenv('USERPROFILE')) . '/.docker';
        $userConfig = is_file("$userDirectory/config.json") ? json_decode((string) file_get_contents("$userDirectory/config.json"), true) : null;

        $config = [
            'auths' => [
                $registry['server'] => ['auth' => base64_encode("{$registry['username']}:{$registry['password']}")],
            ],
        ];
        // How to reach Docker, e.g. with Docker Desktop, OrbStack or Colima
        if (is_array($userConfig) && isset($userConfig['currentContext'])) {
            $config['currentContext'] = $userConfig['currentContext'];
        }

        $directory = sys_get_temp_dir() . '/bref-docker-' . bin2hex(random_bytes(8));
        $filesystem = new Filesystem;
        $filesystem->mkdir($directory, 0700);
        file_put_contents("$directory/config.json", json_encode($config, JSON_THROW_ON_ERROR));
        if (is_dir("$userDirectory/contexts")) {
            $filesystem->mirror("$userDirectory/contexts", "$directory/contexts");
        }

        return $directory;
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $variables
     * @throws Exception
     */
    private function docker(array $arguments, array $variables, string $error): void
    {
        IO::verbose('Running docker ' . implode(' ', $arguments));

        $process = Process::start(['docker', ...$arguments], null, [...getenv(), ...$variables]);
        $output = '';
        $read = function (ReadableStream $stream) use (&$output) {
            while (($chunk = $stream->read()) !== null) {
                IO::verbose($chunk);
                $output .= $chunk;
            }
        };
        $stdout = async($read, $process->getStdout());
        $stderr = async($read, $process->getStderr());
        $exitCode = $process->join();
        $stdout->await();
        $stderr->await();

        if ($exitCode === 127) {
            throw new Exception('useDockerfile() builds a container image with Docker, which is not installed on this machine: https://docs.docker.com/get-docker/');
        }
        if ($exitCode !== 0) {
            $lines = array_slice(explode("\n", trim($output)), -self::ERROR_LINES);
            // The last line is the error: first, for where Bref Cloud only shows the beginning of the message
            throw new Exception("$error: " . end($lines) . "\n\n" . implode("\n", $lines));
        }
    }
}
