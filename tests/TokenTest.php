<?php declare(strict_types=1);

namespace Bref\Cli\Test;

use Bref\Cli\Token;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

class TokenTest extends TestCase
{
    private string $home;
    /** @var array<mixed> */
    private array $server;

    protected function setUp(): void
    {
        $this->server = $_SERVER;
        $this->home = sys_get_temp_dir() . '/bref-cli-test-' . bin2hex(random_bytes(4));
        mkdir($this->home);
        $_SERVER['HOME'] = $this->home;
        unset($_SERVER['BREF_TOKEN']);
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        (new Filesystem)->remove($this->home);
    }

    public function test_the_token_is_stored_in_a_file_of_the_user_only(): void
    {
        Token::storeToken('https://bref.cloud', 'secret');

        self::assertSame('secret', Token::getToken('https://bref.cloud'));
        self::assertSame('0600', $this->permissions());
    }

    public function test_the_permissions_of_an_existing_file_are_restricted(): void
    {
        mkdir("$this->home/.bref");
        file_put_contents("$this->home/.bref/config.json", '{"tokens":{"https://bref.cloud":"secret"}}');
        chmod("$this->home/.bref/config.json", 0644);

        self::assertSame('secret', Token::getToken('https://bref.cloud'));
        self::assertSame('0600', $this->permissions());
    }

    private function permissions(): string
    {
        clearstatcache();
        return substr(sprintf('%o', fileperms("$this->home/.bref/config.json")), -4);
    }
}
