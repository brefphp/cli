<?php declare(strict_types=1);

namespace Bref\Cli;

use Exception;
use JsonException;
use Symfony\Component\Filesystem\Filesystem;

class Token
{
    public static function storeToken(string $url, string $token): void
    {
        $config = self::loadConfig();
        if (! isset($config['tokens']) || ! is_array($config['tokens'])) {
            $config['tokens'] = [];
        }
        $config['tokens'][$url] = $token;
        self::saveConfig($config);
    }

    public static function getToken(string $url): string
    {
        // For CI/CD
        $envToken = $_SERVER['BREF_TOKEN'] ?? null;
        if (is_string($envToken) && $envToken !== '') {
            return $envToken;
        }

        $config = self::loadConfig();
        $tokens = $config['tokens'] ?? null;
        $token = is_array($tokens) ? ($tokens[$url] ?? null) : null;
        if (! is_string($token) || $token === '') {
            throw new Exception('You are not logged in Bref Cloud. Please run "bref login" first.');
        }
        return $token;
    }

    /**
     * @return array<string, mixed>
     */
    private static function loadConfig(): array
    {
        $configPath = self::getConfigPath();
        if (! file_exists($configPath)) return [];
        // The file may have been created by an older version
        self::restrictPermissions($configPath);
        $json = file_get_contents($configPath);
        if ($json === false) return [];
        try {
            $array = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($array)) return [];
            $config = [];
            foreach ($array as $key => $value) {
                if (is_string($key)) {
                    $config[$key] = $value;
                }
            }
            return $config;
        } catch (JsonException) {
            return [];
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function saveConfig(array $config): void
    {
        $configPath = self::getConfigPath();
        $json = json_encode($config, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        $fs = new Filesystem;
        // Before writing: `dumpFile()` keeps the permissions of an existing file
        if (! file_exists($configPath)) {
            $fs->mkdir(dirname($configPath));
            $fs->touch($configPath);
        }
        self::restrictPermissions($configPath);
        $fs->dumpFile($configPath, $json);
    }

    private static function restrictPermissions(string $configPath): void
    {
        // Not an error when it is not possible, e.g. a file that belongs to another user
        @chmod($configPath, 0600);
    }

    private static function getConfigPath(): string
    {
        $home = $_SERVER['HOME'] ?? null;
        if ($home === null) {
            $homeDrive = $_SERVER['HOMEDRIVE'] ?? null;
            $homePath = $_SERVER['HOMEPATH'] ?? null;
            if (is_string($homeDrive) && is_string($homePath)) {
                $home = $homeDrive . $homePath;
            }
        }
        if (! is_string($home) || $home === '') {
            throw new Exception('Cannot determine home directory');
        }

        return $home . DIRECTORY_SEPARATOR . '.bref' . DIRECTORY_SEPARATOR . 'config.json';
    }
}