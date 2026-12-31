<?php declare(strict_types=1);

namespace Bref\Cli\Test\Components;

use Bref\Cli\Cli\IO;
use Bref\Cli\Components\DeploymentProgress;
use Bref\Cli\Test\Commands\CommandTestCase;
use Exception;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface;

class DeploymentProgressTest extends CommandTestCase
{
    #[DataProvider('transientErrors')]
    public function test_keeps_following_the_deployment_after_a_transient_error(MockResponse $error): void
    {
        [$status, $display] = $this->follow([$error, $this->deployment('success', 'deployed')]);

        $this->assertSame(0, $status, $display);
        $this->assertStringContainsString('deployed', $display);
        $this->assertCount(2, $this->requests);
    }

    /**
     * @return iterable<string, array{MockResponse}>
     */
    public static function transientErrors(): iterable
    {
        yield 'server error' => [new MockResponse('', ['http_code' => 503])];
        yield 'response that is not JSON' => [new MockResponse('<html></html>')];
        yield 'rate limit' => [new MockResponse('', ['http_code' => 429])];
        yield 'network error or timeout' => [new MockResponse('', ['error' => 'Connection reset by peer'])];
    }

    public function test_reports_a_failed_deployment_after_a_transient_error(): void
    {
        [$status, $display] = $this->follow([
            new MockResponse('', ['http_code' => 503]),
            $this->deployment('failed', 'failed', 'CloudFormation failed'),
        ]);

        $this->assertSame(1, $status, $display);
        $this->assertStringContainsString('CloudFormation failed', $display);
    }

    public function test_the_retry_period_restarts_after_a_successful_request(): void
    {
        [$status, $display] = $this->follow([
            new MockResponse('', ['http_code' => 503]),
            $this->deployment('deploying', 'deploying'),
            new MockResponse('', ['http_code' => 503]),
            $this->deployment('success', 'deployed'),
        ], maxUnreachableSeconds: 2);

        $this->assertSame(0, $status, $display);
    }

    public function test_gives_up_when_bref_cloud_stays_unreachable(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessageMatches('/Could not get the status .+"\. The deployment may still be running, .+ `bref deployments:show 40`/');
        $this->follow([new MockResponse('', ['http_code' => 503])], maxUnreachableSeconds: 0);
    }

    public function test_does_not_retry_permanent_errors(): void
    {
        $this->expectException(ClientExceptionInterface::class);
        $this->follow([$this->json(['message' => 'Unauthenticated.'], 401)]);
    }

    /**
     * @param list<MockResponse|array<string, mixed>> $responses The successive responses of Bref Cloud
     * @return array{int, string} The exit code and the output
     */
    private function follow(array $responses, int $maxUnreachableSeconds = 120): array
    {
        $input = new ArrayInput([]);
        $output = new BufferedOutput;
        IO::init($input, $output);
        IO::spin('deploying');

        $brefCloud = $this->brefCloud([
            '/api/v1/deployments/40' => function () use (&$responses) {
                return array_shift($responses) ?? $this->fail('Unexpected request');
            },
        ]);
        try {
            $status = (new DeploymentProgress($brefCloud, $maxUnreachableSeconds))->follow(40);
        } finally {
            IO::spinClear();
            IO::stop();
        }

        return [$status, $output->fetch()];
    }
}
