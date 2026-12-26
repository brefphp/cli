<?php declare(strict_types=1);

namespace Bref\Cli\Test\Commands;

use Bref\Cli\Application;
use Bref\Cli\Cli\IO;
use Bref\Cli\Commands\Redeploy;
use Exception;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

class RedeployTest extends CommandTestCase
{
    public function test_redeploys_the_environment_and_follows_the_deployment(): void
    {
        [$status, $display] = $this->redeploy([
            '/api/v1/environments/12/redeploy' => $this->json(['deploymentId' => 40, 'message' => 'deploying', 'url' => 'https://bref.cloud/d/40'], 201),
            '/api/v1/deployments/40' => $this->deployment('success', 'deployed'),
        ]);

        $this->assertSame(0, $status, $display);
        $this->assertContains('/api/v1/environments/12/redeploy', $this->requests);
        $this->assertStringContainsString('https://bref.cloud/d/40', $display);
        $this->assertStringContainsString('deployed', $display);
    }

    public function test_redeploys_an_older_deployment(): void
    {
        [$status, $display] = $this->redeploy([
            '/api/v1/environments/12/redeploy' => $this->json(['deploymentId' => 40, 'message' => 'deploying', 'url' => 'https://bref.cloud/d/40'], 201),
            '/api/v1/deployments/40' => $this->deployment('success', 'deployed'),
        ], '31');

        $this->assertSame(0, $status, $display);
        $this->assertSame(['deployment' => 31], $this->requestBodies['/api/v1/environments/12/redeploy']);
        $this->assertStringContainsString('Redeploying deployment #31 to environment prod of shop', $display);
    }

    public function test_the_deployment_id_must_be_a_number(): void
    {
        $this->expectExceptionMessage('The deployment ID must be a number, for example 42.');
        $this->redeploy([], 'abc');
    }

    public function test_shows_why_bref_cloud_refuses_to_redeploy(): void
    {
        try {
            $this->redeploy([
                '/api/v1/environments/12/redeploy' => $this->json(['message' => 'This environment has no successful deployment to redeploy.'], 400),
            ]);
            $this->fail('The command should fail');
        } catch (Exception $e) {
            $this->assertSame('Bref Cloud API error: [400] This environment has no successful deployment to redeploy.', Application::prettifyException($e)->getMessage());
        }
    }

    public function test_a_failed_deployment_fails_the_command(): void
    {
        [$status, $display] = $this->redeploy([
            '/api/v1/environments/12/redeploy' => $this->json(['deploymentId' => 40, 'message' => 'deploying', 'url' => 'https://bref.cloud/d/40'], 201),
            '/api/v1/deployments/40' => $this->deployment('failed', 'failed', 'CloudFormation failed'),
        ]);

        $this->assertSame(1, $status, $display);
        $this->assertStringContainsString('CloudFormation failed', $display);
    }

    public function test_shows_the_warnings_of_bref_cloud(): void
    {
        foreach (['success' => 0, 'failed' => 1] as $result => $exitCode) {
            [$status, $display] = $this->redeploy([
                '/api/v1/environments/12/redeploy' => $this->json(['deploymentId' => 40, 'message' => 'deploying', 'url' => 'https://bref.cloud/d/40'], 201),
                '/api/v1/deployments/40' => [...$this->deployment($result, $result), 'warnings' => ['These variables still have a temporary value: API_KEY.']],
            ]);

            $this->assertSame($exitCode, $status, $display);
            $this->assertStringContainsString('These variables still have a temporary value: API_KEY.', $display);
        }
    }

    /**
     * @param array<string, mixed> $routes
     * @return array{int, string} The exit code and the output
     */
    private function redeploy(array $routes, ?string $deploymentId = null): array
    {
        $input = new ArrayInput(['id' => $deploymentId, '--app' => 'shop', '--team' => 'acme', '--env' => 'prod']);
        $input->setInteractive(false);
        $output = new BufferedOutput;
        IO::init($input, $output);

        $command = new Redeploy($this->brefCloud([
            '/api/v1/environments/find' => $this->environment(),
            ...$routes,
        ]));
        try {
            $status = $command->run($input, $output);
        } finally {
            IO::stop();
        }

        return [$status, $output->fetch()];
    }
}
