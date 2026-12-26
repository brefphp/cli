<?php declare(strict_types=1);

namespace Bref\Cli\Test\Commands;

use Bref\Cli\Cli\IO;
use Bref\Cli\Commands\Deploy;
use Exception;
use ReflectionMethod;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use ZipArchive;
use function Amp\async;
use function Amp\Socket\listen;

class DeployTest extends CommandTestCase
{
    public function test_params_are_only_supported_for_serverless_yml_applications(): void
    {
        $configFile = sys_get_temp_dir() . '/bref-cli-test-' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($configFile, '<?php echo json_encode(["name" => "shop", "team" => "acme", "type" => "laravel"]);');
        $input = new ArrayInput(['--config' => $configFile, '--param' => ['domain=example.com']]);
        $input->setInteractive(false);
        $output = new BufferedOutput;
        IO::init($input, $output);

        try {
            $this->expectException(Exception::class);
            $this->expectExceptionMessage('The --param option is only supported for serverless.yml applications');
            (new Deploy)->run($input, $output);
        } finally {
            unlink($configFile);
        }
    }

    public function test_the_package_only_contains_the_files_of_the_patterns(): void
    {
        // `app` is also in the path of the files, and the other characters mean something in a regex
        $root = sys_get_temp_dir() . '/bref-cli-test-' . bin2hex(random_bytes(4)) . '/my app (1) [c++]/app';
        $files = ['.env', 'index.php', 'src/app/Kernel.php', 'src/app/Kernel.phpt', 'node_modules/a/b.js', 'c++/a.txt', 'c++/b.log'];
        foreach ($files as $file) {
            @mkdir(dirname("$root/$file"), recursive: true);
            file_put_contents("$root/$file", '');
        }

        IO::init(new ArrayInput([]), new BufferedOutput);
        $archive = (new ReflectionMethod(Deploy::class, 'packageArtifact'))
            ->invoke(new Deploy, 'test', $root, ['**', '!.env', '!node_modules/**', '!c++/*.log']);

        self::assertIsString($archive);
        $zip = new ZipArchive;
        $zip->open($archive);
        $packaged = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $packaged[] = $zip->getNameIndex($i);
        }
        $zip->close();
        unlink($archive);
        self::assertEqualsCanonicalizing(['/index.php', '/src/app/Kernel.php', '/src/app/Kernel.phpt', '/c++/a.txt'], $packaged);
    }

    public function test_an_upload_refused_by_s3_stops_the_deployment(): void
    {
        $server = listen('127.0.0.1:0');
        $status = '';
        async(function () use ($server, &$status) {
            while ($socket = $server->accept()) {
                $request = '';
                while (! str_contains($request, 'package content') && ($chunk = $socket->read()) !== null) {
                    $request .= $chunk;
                }
                $body = '<Error><Code>AccessDenied</Code><Message>Request has expired</Message></Error>';
                $socket->write("HTTP/1.1 $status\r\nConnection: close\r\nContent-Length: " . strlen($body) . "\r\n\r\n$body");
                $socket->end();
            }
        });
        IO::init(new ArrayInput([]), new BufferedOutput);
        $upload = function () use ($server) {
            $archive = (string) tempnam(sys_get_temp_dir(), 'bref-cli-test-');
            file_put_contents($archive, 'package content');
            (new ReflectionMethod(Deploy::class, 'uploadArchives'))
                ->invoke(new Deploy, ['test' => $archive], ['test' => "http://{$server->getAddress()->toString()}/package.zip"]);
        };

        try {
            $status = '200 OK';
            $upload();

            $status = '403 Forbidden';
            $this->expectExceptionMessage('Error while uploading packages: HTTP 403 AccessDenied: Request has expired');
            $upload();
        } finally {
            IO::spinClear();
            $server->close();
        }
    }

    public function test_preview(): void
    {
        [$status, $display] = $this->preview();

        $this->assertSame(0, $status);
        $this->assertStringContainsString('Deleted: <b>Table</b>', $display);
        $this->assertSame([
            '/api/v1/environments/find?teamSlug=acme&appName=shop&environmentName=prod',
            '/api/v1/environments/12/previews',
            '/api/v1/environments/12/previews/bref-preview-abc',
        ], $this->requests);
        /** @var array{config: array<string, mixed>} $body */
        $body = $this->requestBodies['/api/v1/environments/12/previews'];
        $this->assertSame('shop', $body['config']['name']);
    }

    public function test_preview_in_json(): void
    {
        [$status, $display] = $this->preview(['--json' => true]);

        $this->assertSame(0, $status);
        $this->assertSame('{"deleted":[{"logicalId":"Table"}]}' . PHP_EOL, $display);
    }

    public function test_preview_errors_in_json(): void
    {
        [$status, $display] = $this->preview(['--json' => true], [
            '/api/v1/environments/12/previews' => $this->json(['message' => 'Unknown resource'], 400),
        ]);

        $this->assertSame(1, $status);
        $this->assertSame(['error' => ['message' => 'Bref Cloud API error: [400] Unknown resource']], json_decode($display, true));
    }

    public function test_preview_is_only_for_bref_php(): void
    {
        $this->expectExceptionMessage('The --preview option is only supported for bref.php applications');
        $this->preview(type: 'serverless-framework');
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $routes
     * @return array{int, string} The exit code and the output
     */
    private function preview(array $options = [], array $routes = [], string $type = 'laravel'): array
    {
        $configFile = sys_get_temp_dir() . '/bref-cli-test-' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($configFile, "<?php echo json_encode(['name' => 'shop', 'team' => 'acme', 'type' => '$type']);");
        $input = new ArrayInput(['--config' => $configFile, '--env' => 'prod', '--preview' => true, ...$options]);
        $input->setInteractive(false);
        $output = new BufferedOutput;
        IO::init($input, $output);

        try {
            $status = (new Deploy($this->brefCloud([
                '/api/v1/environments/find' => $this->environment(),
                '/api/v1/environments/12/previews' => $this->json(['status' => 'pending', 'id' => 'bref-preview-abc'], 201),
                '/api/v1/environments/12/previews/bref-preview-abc' => ['status' => 'done', 'output' => 'Deleted: <b>Table</b>', 'preview' => ['deleted' => [['logicalId' => 'Table']]]],
                ...$routes,
            ])))->run($input, $output);
        } finally {
            unlink($configFile);
        }

        return [$status, $output->fetch()];
    }
}
