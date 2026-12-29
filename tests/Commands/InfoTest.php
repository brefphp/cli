<?php declare(strict_types=1);

namespace Bref\Cli\Test\Commands;

use Bref\Cli\Cli\IO;
use Bref\Cli\Commands\Info;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

class InfoTest extends CommandTestCase
{
    public function test_shows_where_the_dns_records_point(): void
    {
        $display = $this->info(['url' => 'https://example.com', 'dns_target' => 'd123.cloudfront.net']);

        $this->assertStringContainsString("url: https://example.com\ndns target: d123.cloudfront.net\n", $display);
    }

    public function test_there_is_no_dns_target_without_a_custom_domain(): void
    {
        $display = $this->info(['url' => 'https://d123.cloudfront.net', 'dns_target' => null]);

        $this->assertStringContainsString("url: https://d123.cloudfront.net\n", $display);
        $this->assertStringNotContainsString('dns target', $display);
    }

    /**
     * @param array<string, mixed> $environment
     */
    private function info(array $environment): string
    {
        $configFile = sys_get_temp_dir() . '/bref-cli-test-' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($configFile, '<?php echo json_encode(["team" => "acme", "environment" => "prod", "apps" => [["name" => "shop", "type" => "laravel"]]]);');
        $input = new ArrayInput(['--config' => $configFile]);
        $output = new BufferedOutput;
        IO::init($input, $output);

        try {
            $command = new Info($this->brefCloud(['/api/v1/environments/find' => $environment + $this->environment()]));
            $this->assertSame(0, $command->run($input, $output));
        } finally {
            unlink($configFile);
        }

        return $output->fetch();
    }
}
