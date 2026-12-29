<?php declare(strict_types=1);

namespace Bref\Cli\Test;

use Bref\Cli\Application;
use Bref\Cli\Cli\IO;
use Bref\Cli\Helpers\DependencyAnalyzer;
use Composer\InstalledVersions;
use ErrorException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpClient\Exception\ClientException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class ApplicationTest extends TestCase
{
    public function test_a_forbidden_error_shows_the_message_of_the_api(): void
    {
        $e = Application::prettifyException($this->apiError(403, [
            'message' => 'Bref Cloud is not authorized to access the AWS account "production": it could not assume the role arn:aws:iam::123456789012:role/BrefCloudAccess.',
        ]));

        $this->assertSame(
            'Bref Cloud API error: [403] Bref Cloud is not authorized to access the AWS account "production": it could not assume the role arn:aws:iam::123456789012:role/BrefCloudAccess.',
            $e->getMessage(),
        );
    }

    public function test_a_failed_authorization_suggests_logging_in_to_another_team(): void
    {
        $expected = 'Bref Cloud API error: [403] Forbidden. You do not have the required permissions. Do you need to login to a different team?';

        $this->assertSame($expected, Application::prettifyException($this->apiError(403, ['message' => 'This action is unauthorized.']))->getMessage());
        $this->assertSame($expected, Application::prettifyException($this->apiError(403, ['message' => '']))->getMessage());
        $this->assertSame($expected, Application::prettifyException($this->apiError(403, []))->getMessage());
    }

    public function test_errors_of_the_api_are_shown_without_a_stack_trace(): void
    {
        $errorReporting = error_reporting();
        $application = new Application; // registers the error handler
        $output = new BufferedOutput;
        // Not interactive, like CI and AI agents: verbose logs are shown, stack traces included
        IO::init(new ArrayInput([]), $output);

        try {
            $application->renderThrowable($this->apiError(400, ['message' => 'Try again in a few minutes.']), $output);
            $apiError = $output->fetch();
            $application->renderThrowable(new RuntimeException('A bug'), $output);
            $bug = $output->fetch();
        } finally {
            IO::stop();
            restore_error_handler();
            error_reporting($errorReporting);
        }

        $this->assertStringContainsString('Bref Cloud API error: [400] Try again in a few minutes.', $apiError);
        $this->assertStringNotContainsString('#0 ', $apiError);
        $this->assertStringContainsString('A bug', $bug);
        $this->assertStringContainsString('#0 ', $bug);
    }

    public function test_the_version_is_the_one_of_the_installed_package(): void
    {
        $errorReporting = error_reporting();
        $application = new Application; // registers the error handler
        restore_error_handler();
        error_reporting($errorReporting);

        $this->assertSame('bref ' . InstalledVersions::getPrettyVersion('bref/cli'), strip_tags($application->getLongVersion()));
    }

    public function test_a_project_without_vendor_directory_can_be_deployed(): void
    {
        $errorReporting = error_reporting();
        new Application; // registers the error handler

        try {
            $this->assertSame([], DependencyAnalyzer::analyzeDevDependencies(__DIR__ . '/missing'));
        } finally {
            restore_error_handler();
            error_reporting($errorReporting);
        }
    }

    public function test_warnings_are_turned_into_exceptions(): void
    {
        $errorReporting = error_reporting();
        new Application; // registers the error handler

        try {
            $this->expectException(ErrorException::class);
            file_get_contents(__DIR__ . '/missing');
        } finally {
            restore_error_handler();
            error_reporting($errorReporting);
        }
    }

    /**
     * @param array<string, mixed> $body
     */
    private function apiError(int $statusCode, array $body): ClientException
    {
        $client = new MockHttpClient(new MockResponse(json_encode($body, JSON_THROW_ON_ERROR), [
            'http_code' => $statusCode,
            'response_headers' => ['content-type' => 'application/json'],
        ]));

        return new ClientException($client->request('POST', 'https://bref.cloud/api/v1/deployments'));
    }
}
