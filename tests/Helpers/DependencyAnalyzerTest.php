<?php declare(strict_types=1);

namespace Bref\Cli\Test\Helpers;

use Bref\Cli\Helpers\DependencyAnalyzer;
use PHPUnit\Framework\TestCase;

class DependencyAnalyzerTest extends TestCase
{
    private string $vendorDir;

    protected function setUp(): void
    {
        $this->vendorDir = sys_get_temp_dir() . '/bref-cli-test-vendor-' . bin2hex(random_bytes(4));
        mkdir($this->vendorDir . '/composer', 0777, true);
    }

    protected function tearDown(): void
    {
        @unlink($this->vendorDir . '/composer/installed.json');
        @rmdir($this->vendorDir . '/composer');
        @rmdir($this->vendorDir);
    }

    public function test_warns_when_dev_dependencies_are_installed(): void
    {
        $this->writeInstalledJson(['packages' => [], 'dev' => true, 'dev-package-names' => ['laravel/boost', 'phpunit/phpunit']]);

        $warnings = DependencyAnalyzer::analyzeDevDependencies($this->vendorDir);

        $this->assertSame([
            'Development dependencies are installed (2 packages in vendor/) and will be deployed. Run `composer install --no-dev --optimize-autoloader` before deploying.',
        ], $warnings);
    }

    public function test_no_warning_after_composer_install_no_dev(): void
    {
        $this->writeInstalledJson(['packages' => [], 'dev' => false, 'dev-package-names' => []]);

        $this->assertSame([], DependencyAnalyzer::analyzeDevDependencies($this->vendorDir));
    }

    public function test_no_warning_without_dev_packages(): void
    {
        $this->writeInstalledJson(['packages' => [], 'dev' => true, 'dev-package-names' => []]);

        $this->assertSame([], DependencyAnalyzer::analyzeDevDependencies($this->vendorDir));
    }

    public function test_no_warning_without_vendor_directory(): void
    {
        $this->assertSame([], DependencyAnalyzer::analyzeDevDependencies($this->vendorDir . '/missing'));
    }

    /**
     * @param array<string, mixed> $content
     */
    private function writeInstalledJson(array $content): void
    {
        file_put_contents($this->vendorDir . '/composer/installed.json', json_encode($content));
    }
}
