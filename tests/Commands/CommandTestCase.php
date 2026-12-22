<?php declare(strict_types=1);

namespace Bref\Cli\Test\Commands;

use Bref\Cli\BrefCloudClient;
use Closure;
use Laravel\AgentDetector\AgentDetector;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

abstract class CommandTestCase extends TestCase
{
    /** @var array<string, string|false> */
    private array $agentVariables = [];
    /** @var list<string> Paths and query strings of the requests sent to Bref Cloud */
    protected array $requests = [];
    /** @var array<string, mixed> JSON bodies of the requests sent to Bref Cloud, indexed by path */
    protected array $requestBodies = [];

    protected function setUp(): void
    {
        // The tests may run inside an AI agent (e.g. Claude Code): start from a human
        foreach ([...array_keys(AgentDetector::AGENT_ENV_VARS), 'AI_AGENT'] as $variable) {
            $this->agentVariables[$variable] = getenv($variable);
            putenv($variable);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->agentVariables as $variable => $value) {
            putenv($value === false ? $variable : "$variable=$value");
        }
    }

    protected function runByAnAgent(): void
    {
        putenv('AI_AGENT=test-agent');
    }

    /**
     * @param array<string, mixed> $routes Responses indexed by path, a MockResponse or data to return as JSON,
     *                                    or a closure that returns one of those for the HTTP method.
     */
    protected function brefCloud(array $routes): BrefCloudClient
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use ($routes): MockResponse {
            $path = (string) parse_url($url, PHP_URL_PATH);
            $query = (string) parse_url($url, PHP_URL_QUERY);
            $this->requests[] = urldecode($path . ($query ? "?$query" : ''));
            if (is_string($options['body'] ?? null) && $options['body'] !== '') {
                $this->requestBodies[$path] = json_decode($options['body'], true);
            }
            if (! array_key_exists($path, $routes)) {
                $this->fail("Unexpected request: $method $url");
            }

            $response = $routes[$path] instanceof Closure ? $routes[$path]($method) : $routes[$path];

            return $response instanceof MockResponse ? $response : $this->json($response);
        }, 'https://bref.cloud');

        return new BrefCloudClient(client: $client);
    }

    /**
     * Not `JsonMockResponse`, which Symfony 5 does not have.
     */
    protected function json(mixed $data, int $status = 200): MockResponse
    {
        return new MockResponse((string) json_encode($data), [
            'http_code' => $status,
            'response_headers' => ['content-type' => 'application/json'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function environment(): array
    {
        return ['id' => 12, 'name' => 'prod', 'region' => 'us-east-1', 'url' => null, 'outputs' => [], 'app' => ['id' => 3, 'name' => 'shop'], 'aws_account_id' => 1];
    }

    /**
     * A deployment as Bref Cloud returns it to the CLI.
     *
     * @return array<string, mixed>
     */
    protected function deployment(string $status, string $message, ?string $errorMessage = null): array
    {
        return ['status' => $status, 'message' => $message, 'error_message' => $errorMessage, 'url' => 'https://bref.cloud/d/40', 'app_url' => null, 'logs' => []];
    }
}
