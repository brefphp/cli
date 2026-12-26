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
     * @param list<string> $options Options of `docker build`, e.g. `--target=prod`.
     * @throws Exception
     */
    public function build(array $image, string $path, string $dockerfile, array $options = []): void
    {
        $this->docker(
            ['build', ...$options, '--platform', $image['platform'], '--file', $dockerfile, '--tag', $image['uri'], $path],
            // AWS Lambda rejects the images that have attestations
            ['BUILDX_NO_DEFAULT_ATTESTATIONS' => '1'],
            'The container image could not be built',
            // For the paths in the options, e.g. `--secret=id=composer,src=auth.json`
            $path,
        );
    }

    /**
     * Pushes the image, then removes it from this machine: each deployment has its own tag, so they would pile up.
     * The build cache stays, for the next build.
     *
     * @param Image $image
     * @throws Exception
     */
    public function push(array $image): void
    {
        // Instead of `docker login`: that would replace the user's own credentials for the registry of the AWS account,
        // and needs the keychain to be unlocked on macOS
        $dockerConfig = sys_get_temp_dir() . '/bref-docker-' . bin2hex(random_bytes(8));
        $filesystem = new Filesystem;
        $filesystem->mkdir($dockerConfig, 0700);
        try {
            $registry = $image['registry'];
            $filesystem->dumpFile("$dockerConfig/config.json", json_encode([
                'auths' => [$registry['server'] => ['auth' => base64_encode("{$registry['username']}:{$registry['password']}")]],
            ], JSON_THROW_ON_ERROR));

            $this->docker(
                ['push', $image['uri']],
                ['DOCKER_CONFIG' => $dockerConfig, 'DOCKER_HOST' => $this->dockerHost()],
                'The container image could not be pushed',
            );
        } finally {
            $filesystem->remove($dockerConfig);
            try {
                $this->docker(['image', 'rm', $image['uri']], [], 'The container image could not be removed from this machine');
            } catch (Exception $e) {
                IO::verbose($e->getMessage());
            }
        }
    }

    /**
     * How the user's own configuration reaches Docker, e.g. with Docker Desktop, OrbStack or Colima.
     */
    private function dockerHost(): string
    {
        return trim($this->docker(
            ['context', 'inspect', '--format', '{{.Endpoints.docker.Host}}'],
            [],
            'Could not find how to reach Docker',
        ));
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $variables
     * @return string The standard output, without the warnings.
     * @throws Exception
     */
    private function docker(array $arguments, array $variables, string $error, ?string $workingDirectory = null): string
    {
        IO::verbose('Running docker ' . implode(' ', $arguments));

        $process = Process::start(['docker', ...$arguments], $workingDirectory, [...getenv(), ...$variables]);
        $output = '';
        $read = function (ReadableStream $stream) use (&$output): string {
            $content = '';
            while (($chunk = $stream->read()) !== null) {
                IO::verbose($chunk);
                $output .= $chunk;
                $content .= $chunk;
            }

            return $content;
        };
        $stdout = async($read, $process->getStdout());
        $stderr = async($read, $process->getStderr());
        $exitCode = $process->join();
        /** @var string $standardOutput */
        $standardOutput = $stdout->await();
        $stderr->await();

        if ($exitCode === 127) {
            throw new Exception('useDockerfile() builds a container image with Docker, which is not installed on this machine: https://docs.docker.com/get-docker/');
        }
        if ($exitCode !== 0) {
            $lines = array_slice(explode("\n", trim($output)), -self::ERROR_LINES);
            // The last line is the error: first, for where Bref Cloud only shows the beginning of the message
            throw new Exception("$error: " . end($lines) . "\n\n" . implode("\n", $lines));
        }

        return $standardOutput;
    }
}
