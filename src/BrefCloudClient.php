<?php declare(strict_types=1);

namespace Bref\Cli;

use Bref\Cli\Cli\LogRenderer;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @phpstan-import-type LogRecord from LogRenderer
 * @phpstan-type Deployment array{
 *     id: int,
 *     status: string,
 *     message: string,
 *     error_message: string|null,
 *     git_ref: string|null,
 *     git_message: string|null,
 *     author: string|null,
 *     created_at: string|null,
 *     finished_at: string|null,
 *     url: string,
 * }
 * @phpstan-type Preview array{
 *     status: 'pending'|'done',
 *     id?: string,
 *     output?: string,
 *     preview?: array<string, mixed>|null,
 * }
 */
class BrefCloudClient
{
    private const PRODUCTION_URL = 'https://bref.cloud';
    private const STAGING_URL = 'https://staging.bref.cloud';
    private const SANDBOX_URL = 'https://sandbox.bref.cloud';
    private const LOCAL_URL = 'http://localhost:8000';

    public const AWS_REGIONS = [
        'us-east-1',
        'us-east-2',
        'us-west-1',
        'us-west-2',
        'eu-west-1',
        'eu-west-2',
        'eu-west-3',
        'eu-central-1',
        'eu-north-1',
        'ap-northeast-1',
        'ap-northeast-2',
        'ap-northeast-3',
        'ap-south-1',
        'ap-southeast-1',
        'ap-southeast-2',
        'ca-central-1',
        'sa-east-1',
    ];

    public readonly string $url;
    private HttpClientInterface $client;

    /**
     * @param HttpClientInterface|null $client Replaces the HTTP client (and the token), for tests.
     */
    public function __construct(?string $token = null, ?HttpClientInterface $client = null)
    {
        $this->url = self::getUrl();
        if ($client) {
            $this->client = $client;
            return;
        }
        if ($token === null) {
            $token = Token::getToken($this->url);
        }

        $this->client = HttpClient::createForBaseUri($this->url, [
            'timeout' => 15,
            'auth_bearer' => $token,
            'headers' => [
                'User-Agent' => 'Bref CLI',
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ],
        ]);
    }

    public static function getUrl(): string
    {
        $env = $_SERVER['BREF_ENV'] ?? 'prod';
        return match($env) {
            'staging' => self::STAGING_URL,
            'sandbox' => self::SANDBOX_URL,
            'local' => self::LOCAL_URL,
            default => self::PRODUCTION_URL,
        };
    }

    /**
     * @return array{id: int, name: string, email: string}
     * @throws HttpExceptionInterface
     * @throws ExceptionInterface
     */
    public function getUserInfo(): array
    {
        /** @var array{id: int, name: string, email: string} $result */
        $result = $this->client->request('GET', '/api/v1/user')->toArray();

        return $result;
    }

    /**
     * @param array<string, mixed> $config
     * @return array{
     *     deploymentId: int,
     *     message: string,
     *     url: string,
     *     credentials?: array{
     *         accessKeyId: string,
     *         secretAccessKey: string,
     *         sessionToken: string,
     *     },
     *     packageUrls?: array<string, string>,
     *     image?: array{uri: string, platform: string, dockerConfig: array{auths: array<string, array{auth: string}>}},
     * }
     *
     * @throws HttpExceptionInterface
     * @throws ExceptionInterface
     */
    public function createDeployment(string $environment, array $config, string|null $gitRef, string $gitMessage, ?string $awsAccountName = null, bool $force = false): array
    {
        $body = [
            'environment' => $environment,
            'config' => $config,
            'git_ref' => $gitRef,
            'git_message' => $gitMessage,
        ];
        if ($awsAccountName) {
            $body['aws_account_name'] = $awsAccountName;
        }
        if ($force) {
            $body['force'] = true;
        }
        /** @var array{deploymentId: int, message: string, url: string, credentials?: array{accessKeyId: string, secretAccessKey: string, sessionToken: string}, packageUrls?: array<string, string>, image?: array{uri: string, platform: string, dockerConfig: array{auths: array<string, array{auth: string}>}}} $result */
        $result = $this->client->request('POST', '/api/v1/deployments', [
            'json' => $body,
        ])->toArray();

        return $result;
    }

    public function startDeployment(int $deploymentId): void
    {
        $this->client->request('POST', "/api/v1/deployments/$deploymentId/start");
    }

    /**
     * @return array{
     *     status: string,
     *     message: string,
     *     error_message: string|null,
     *     url: string,
     *     app_url: string|null,
     *     logs: list<array{line: string, timestamp: int}>,
     *     warnings?: list<string>,
     *     outputs?: array<string, string>,
     *     id?: int,
     *     git_ref?: string|null,
     *     git_message?: string|null,
     *     author?: string|null,
     *     created_at?: string|null,
     *     finished_at?: string|null,
     *     environment?: array{id: int, name: string},
     *     app?: array{id: int, name: string},
     * }
     * The keys that are optional were added to Bref Cloud later.
     *
     * @throws HttpExceptionInterface
     * @throws ExceptionInterface
     */
    public function getDeployment(int $deploymentId): array
    {
        /** @var array{status: string, message: string, error_message: string|null, url: string, app_url: string|null, logs: list<array{line: string, timestamp: int}>, warnings?: list<string>, outputs?: array<string, string>, id?: int, git_ref?: string|null, git_message?: string|null, author?: string|null, created_at?: string|null, finished_at?: string|null, environment?: array{id: int, name: string}, app?: array{id: int, name: string}} $result */
        $result = $this->client->request('GET', "/api/v1/deployments/$deploymentId")->toArray();

        return $result;
    }

    /**
     * @return list<Deployment> The most recent first.
     *
     * @throws HttpExceptionInterface
     * @throws ExceptionInterface
     */
    public function listDeployments(int $environmentId, int $limit): array
    {
        /** @var list<Deployment> $result */
        $result = $this->client->request('GET', "/api/v1/environments/$environmentId/deployments", [
            'query' => ['limit' => $limit],
        ])->toArray();

        return $result;
    }

    /**
     * @param array{since?: int, until?: int, search?: string, regex?: bool, functions?: list<string>, limit?: int, all?: bool, full?: bool} $query
     * @return array{from: string, to: string, limit: int, has_more: bool, records: list<LogRecord>}
     *
     * @throws HttpExceptionInterface
     * @throws ExceptionInterface
     */
    public function getLogs(int $environmentId, array $query): array
    {
        /** @var array{from: string, to: string, limit: int, has_more: bool, records: list<LogRecord>} $result */
        $result = $this->client->request('GET', "/api/v1/environments/$environmentId/logs", [
            // Booleans are sent as 0/1
            'query' => array_map(fn($value) => is_bool($value) ? (int) $value : $value, $query),
            // Searching logs takes several seconds, and up to Bref Cloud's own timeout
            'timeout' => 40,
        ])->toArray();

        return $result;
    }

    public function pushDeploymentLogs(int $deploymentId, string $newLogs): void
    {
        $this->client->request('POST', "/api/v1/deployments/$deploymentId/logs", [
            'json' => [
                'logs' => $newLogs,
            ],
        ]);
    }

    /**
     * @param array<string, string> $outputs
     */
    public function markDeploymentFinished(
        int $deploymentId,
        bool $success,
        ?string $errorMessage,
        string $logs,
        ?string $region = null,
        ?string $stackName = null,
        ?array $outputs = null,
    ): void
    {
        $body = [
            'success' => $success,
            'errorMessage' => $errorMessage,
            'logs' => $logs,
        ];
        if ($region) {
            $body['region'] = $region;
        }
        if ($stackName) {
            $body['stackName'] = $stackName;
        }
        if ($outputs) {
            $body['outputs'] = $outputs;
        }
        $this->client->request('POST', "/api/v1/deployments/$deploymentId/finished", [
            'json' => $body,
        ]);
    }

    /**
     * Ask what deploying this configuration would change in AWS, without deploying.
     *
     * @param array<string, mixed> $config
     * @return Preview
     *
     * @throws HttpExceptionInterface
     * @throws ExceptionInterface
     */
    public function createPreview(int $environmentId, array $config): array
    {
        /** @var Preview $result */
        $result = $this->client->request('POST', "/api/v1/environments/$environmentId/previews", [
            'json' => ['config' => $config],
            // Bref Cloud reads the environment in AWS first
            'timeout' => 40,
        ])->toArray();

        return $result;
    }

    /**
     * @return Preview
     *
     * @throws HttpExceptionInterface
     * @throws ExceptionInterface
     */
    public function getPreview(int $environmentId, string $previewId): array
    {
        /** @var Preview $result */
        $result = $this->client->request('GET', "/api/v1/environments/$environmentId/previews/$previewId", [
            'timeout' => 40,
        ])->toArray();

        return $result;
    }

    /**
     * @return array{
     *     id: int,
     *     name: string,
     *     region: string|null,
     *     url: string|null,
     *     outputs: array<string, string>,
     *     app: array{id: int, name: string},
     *     aws_account_id: int|null,
     *     removal?: array{status: string, message: string|null}|null,
     * }
     *
     * @throws HttpExceptionInterface
     * @throws ExceptionInterface
     */
    public function getEnvironment(int $id): array
    {
        /** @var array{id: int, name: string, region: string|null, url: string|null, outputs: array<string, string>, app: array{id: int, name: string}, aws_account_id: int|null, removal?: array{status: string, message: string|null}|null} $result */
        $result = $this->client->request('GET', '/api/v1/environments/' . $id)->toArray();

        return $result;
    }

    /**
     * @return array{
     *     id: int,
     *     name: string,
     *     region: string|null,
     *     url: string|null,
     *     dns_target?: string|null,
     *     outputs: array<string, string>,
     *     app: array{id: int, name: string},
     *     aws_account_id: int|null,
     * }
     *
     * @throws HttpExceptionInterface
     * @throws ExceptionInterface
     */
    public function findEnvironment(string $teamSlug, string $appName, string $environment): array
    {
        /** @var array{id: int, name: string, region: string|null, url: string|null, dns_target?: string|null, outputs: array<string, string>, app: array{id: int, name: string}, aws_account_id: int|null} $result */
        $result = $this->client->request('GET', '/api/v1/environments/find?' . http_build_query([
            'teamSlug' => $teamSlug,
            'appName' => $appName,
            'environmentName' => $environment,
        ]))->toArray();

        return $result;
    }

    /**
     * @return string|null A message from Bref Cloud to show once the environment is removed.
     */
    public function removeEnvironment(int $environmentId, bool $deleteSecrets = false): ?string
    {
        /** @var array{message?: string|null} $result */
        $result = $this->client->request('DELETE', '/api/v1/environments/' . $environmentId, [
            'json' => ['delete_secrets' => $deleteSecrets],
        ])->toArray();

        return $result['message'] ?? null;
    }

    /**
     * @param bool $ansi Ask for colors: Bref Cloud adds `--ansi` to the command when the application's console supports it.
     * @throws HttpExceptionInterface
     * @throws ExceptionInterface
     */
    public function startCommand(int $environmentId, string $command, bool $ansi = false): int
    {
        return $this->client->request('POST', '/api/v1/commands/start', [
            'json' => [
                'environmentId' => $environmentId,
                'command' => $command,
                'ansi' => $ansi,
            ],
        ])->toArray()['id'];
    }

    /**
     * @return array{
     *     status: 'not_started'|'started'|'success'|'failed',
     *     output: string,
     * }
     *
     * @throws HttpExceptionInterface
     * @throws ExceptionInterface
     */
    public function getCommand(int $id): array
    {
        /** @var array{status: 'not_started'|'started'|'success'|'failed', output: string} $result */
        $result = $this->client->request('GET', "/api/v1/commands/$id")->toArray();

        return $result;
    }

    /**
     * The output of the command from $offset: what has not been printed yet.
     *
     * @return array{
     *     status: 'not_started'|'started'|'success'|'failed',
     *     output: string,
     *     offset: int,
     *     error: string|null,
     * } `offset`: where the next call starts. `error`: why the command failed, when known.
     *
     * @throws HttpExceptionInterface
     * @throws ExceptionInterface
     */
    public function getCommandOutput(int $id, int $offset): array
    {
        /** @var array{status: 'not_started'|'started'|'success'|'failed', output: string, offset: int, error: string|null} $result */
        $result = $this->client->request('GET', "/api/v1/commands/$id", [
            'query' => ['offset' => $offset],
        ])->toArray();

        return $result;
    }

    /**
     * @return list<array{id: int, name: string, role_arn: string, team_id: int}>
     *
     * @throws HttpExceptionInterface
     * @throws ExceptionInterface
     */
    public function listAwsAccounts(): array
    {
        /** @var list<array{id: int, name: string, role_arn: string, team_id: int}> $result */
        $result = $this->client->request('GET', '/api/v1/aws-accounts')->toArray();

        return $result;
    }

    /**
     * @return list<array{id: int, name: string, slug: string}>
     *
     * @throws HttpExceptionInterface
     * @throws ExceptionInterface
     */
    public function listTeams(): array
    {
        /** @var list<array{id: int, name: string, slug: string}> $result */
        $result = $this->client->request('GET', '/api/v1/teams')->toArray();

        return $result;
    }

    /**
     * @return array{
     *     region: string,
     *     template_url: string,
     *     stack_name: string,
     *     bref_cloud_account_id: string,
     *     unique_external_id: string,
     *     role_name: string|null,
     * }
     *
     * @throws HttpExceptionInterface
     * @throws ExceptionInterface
     */
    public function prepareConnectAwsAccount(int $teamId): array
    {
        /** @var array{region: string, template_url: string, stack_name: string, bref_cloud_account_id: string, unique_external_id: string, role_name: string|null} $result */
        $result = $this->client->request('GET', '/api/v1/aws-accounts/connect?team_id=' . $teamId)->toArray();

        return $result;
    }

    public function addAwsAccount(mixed $teamId, string $accountName, string $roleArn): void
    {
        $this->client->request('POST', '/api/v1/aws-accounts', [
            'json' => [
                'team_id' => $teamId,
                'name' => $accountName,
                'role_arn' => $roleArn,
            ],
        ]);
    }

    /**
     * @return array{secret_path: string, redeploy_environment_id?: int|null} `redeploy_environment_id` is set when
     *     the environment reads its secrets when deploying (`bref.php`): redeploying it applies the secret.
     *     Bref Cloud added it later.
     *
     * @throws HttpExceptionInterface
     * @throws ExceptionInterface
     */
    public function createSecret(int $teamId, string $appName, string $environmentName, string $name, string $value, ?int $awsAccountId = null, ?string $region = null): array
    {
        $body = [
            'team_id' => $teamId,
            'app_name' => $appName,
            'environment_name' => $environmentName,
            'name' => $name,
            'value' => $value,
        ];
        if ($awsAccountId !== null) {
            $body['aws_account_id'] = $awsAccountId;
        }
        if ($region !== null) {
            $body['region'] = $region;
        }
        /** @var array{secret_path: string, redeploy_environment_id?: int|null} $result */
        $result = $this->client->request('POST', '/api/v1/secrets', [
            'json' => $body,
        ])->toArray();

        return $result;
    }

    /**
     * Deploy a deployment of a `bref.php` environment again: the last successful one by default, e.g. to apply changed secrets.
     *
     * @return array{deploymentId: int, message: string, url: string}
     *
     * @throws HttpExceptionInterface
     * @throws ExceptionInterface
     */
    public function redeployEnvironment(int $environmentId, ?int $deploymentId = null): array
    {
        /** @var array{deploymentId: int, message: string, url: string} $result */
        $result = $this->client->request('POST', "/api/v1/environments/$environmentId/redeploy", [
            'json' => ['deployment' => $deploymentId],
        ])->toArray();

        return $result;
    }
}
