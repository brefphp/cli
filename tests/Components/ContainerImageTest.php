<?php declare(strict_types=1);

namespace Bref\Cli\Test\Components;

use Bref\Cli\Cli\IO;
use Bref\Cli\Components\ContainerImage;
use Exception;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Runs a fake `docker` command, that writes what it receives to a file.
 */
class ContainerImageTest extends TestCase
{
    private const IMAGE = [
        'uri' => '123456789012.dkr.ecr.eu-west-3.amazonaws.com/bref/app-dev-1:deployment-1',
        'platform' => 'linux/arm64',
        'registry' => ['server' => '123456789012.dkr.ecr.eu-west-3.amazonaws.com', 'username' => 'AWS', 'password' => 'secret'],
    ];

    private string $directory;
    private string $path;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/bref-cli-test-' . bin2hex(random_bytes(4));
        mkdir("$this->directory/bin", 0777, true);
        mkdir("$this->directory/docker");
        $this->path = (string) getenv('PATH');
        putenv("PATH=$this->directory/bin:$this->path");
        putenv("DOCKER_CONFIG=$this->directory/docker");
        IO::init(new ArrayInput([]), new BufferedOutput);
    }

    protected function tearDown(): void
    {
        putenv("PATH=$this->path");
        putenv('DOCKER_CONFIG');
        (new Filesystem)->remove($this->directory);
    }

    public function test_builds_the_image_for_the_platform(): void
    {
        $this->fakeDocker('echo "$BUILDX_NO_DEFAULT_ATTESTATIONS $@" > ' . "$this->directory/build");

        (new ContainerImage)->build(self::IMAGE, $this->directory, '/app/Dockerfile');

        self::assertSame('1 build --platform linux/arm64 --file /app/Dockerfile --tag ' . self::IMAGE['uri'] . " $this->directory", $this->read('build'));
    }

    public function test_shows_the_error_of_docker(): void
    {
        $this->fakeDocker('echo "Step 1"; echo "COPY failed: file not found" >&2; exit 1');

        $this->expectException(Exception::class);
        $this->expectExceptionMessage("The container image could not be built: COPY failed: file not found\n\nStep 1");
        (new ContainerImage)->build(self::IMAGE, $this->directory, '/app/Dockerfile');
    }

    public function test_docker_must_be_installed(): void
    {
        // What the shell returns for a command that does not exist
        $this->fakeDocker('exit 127');

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Docker, which is not installed');
        (new ContainerImage)->build(self::IMAGE, $this->directory, '/app/Dockerfile');
    }

    public function test_builds_with_the_options_from_the_directory_of_the_application(): void
    {
        $this->fakeDocker("echo \"\$@\" > $this->directory/build; pwd -P > $this->directory/pwd");

        (new ContainerImage)->build(self::IMAGE, $this->directory, "$this->directory/Dockerfile", ['--target=prod', '--secret=id=composer,src=auth.json']);

        self::assertStringStartsWith('build --target=prod --secret=id=composer,src=auth.json --platform linux/arm64 ', $this->read('build'));
        self::assertSame(realpath($this->directory), $this->read('pwd'));
    }

    public function test_pushes_with_the_credentials_of_the_repository_then_removes_the_image(): void
    {
        $this->fakeDocker(<<<SH
            case "\$1" in
                context) echo "unix:///colima.sock"; echo "a warning" >&2 ;;
                push) echo "\$2 \$DOCKER_HOST \$DOCKER_CONFIG" > $this->directory/push; cp "\$DOCKER_CONFIG/config.json" $this->directory/config ;;
                *) echo "\$@ \$DOCKER_CONFIG" > $this->directory/remove ;;
            esac
            SH);

        (new ContainerImage)->push(self::IMAGE);

        [$uri, $host, $config] = explode(' ', $this->read('push'));
        self::assertSame([self::IMAGE['uri'], 'unix:///colima.sock'], [$uri, $host]);
        self::assertNotSame("$this->directory/docker", $config);
        self::assertDirectoryDoesNotExist($config);
        self::assertSame([
            'auths' => ['123456789012.dkr.ecr.eu-west-3.amazonaws.com' => ['auth' => base64_encode('AWS:secret')]],
        ], json_decode($this->read('config'), true));
        self::assertSame('image rm ' . self::IMAGE['uri'] . " $this->directory/docker", $this->read('remove'));
    }

    public function test_a_push_that_fails_removes_the_image_too(): void
    {
        $this->fakeDocker("[ \"\$1\" = push ] && echo denied && exit 1; echo \"\$@\" >> $this->directory/commands");

        try {
            (new ContainerImage)->push(self::IMAGE);
            self::fail('The push should have failed');
        } catch (Exception $e) {
            self::assertStringStartsWith('The container image could not be pushed: denied', $e->getMessage());
        }
        self::assertStringEndsWith('image rm ' . self::IMAGE['uri'], $this->read('commands'));
    }

    private function fakeDocker(string $script): void
    {
        file_put_contents("$this->directory/bin/docker", "#!/bin/sh\n$script\n");
        chmod("$this->directory/bin/docker", 0755);
    }

    private function read(string $file): string
    {
        return trim((string) file_get_contents("$this->directory/$file"));
    }
}
