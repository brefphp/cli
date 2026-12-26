<?php declare(strict_types=1);

namespace Bref\Cli\Test\Commands;

use Bref\Cli\Cli\IO;
use Bref\Cli\Commands\Deploy;
use Exception;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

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
