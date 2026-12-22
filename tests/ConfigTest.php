<?php declare(strict_types=1);

namespace Bref\Cli\Test;

use Bref\Cli\Config;
use PHPUnit\Framework\TestCase;

class ConfigTest extends TestCase
{
    private string $file;

    protected function tearDown(): void
    {
        unlink($this->file);
    }

    public function test_the_environment_of_bref_php_is_used_without_the_env_option(): void
    {
        // Like Bref\Cloud: the `--env` option, or else the default environment of the file
        $this->write('bref.php', <<<'PHP'
            <?php echo json_encode([
                'team' => 'acme',
                'environment' => getenv('BREF_CLI_ENV') ?: 'staging',
                'packages' => [],
                'apps' => [['name' => 'shop', 'type' => 'laravel']],
            ]);
            PHP);

        $result = Config::load($this->file, null, null);
        self::assertSame('staging', $result['environment']);
        self::assertSame(['name' => 'shop', 'type' => 'laravel', 'packages' => [], 'team' => 'acme'], $result['config']);

        self::assertSame('prod', Config::load($this->file, 'prod', null)['environment']);
    }

    public function test_serverless_yml_applications_deploy_dev_by_default(): void
    {
        $this->write('serverless.yml', "service: shop\nbref:\n    team: acme\n");

        self::assertSame('dev', Config::load($this->file, null, null)['environment']);
        self::assertSame('prod', Config::load($this->file, 'prod', null)['environment']);
    }

    private function write(string $name, string $content): void
    {
        $this->file = sys_get_temp_dir() . '/bref-cli-test-' . bin2hex(random_bytes(4)) . "-$name";
        file_put_contents($this->file, $content);
    }
}
