<?php

declare(strict_types=1);

namespace Tests\Unit;

use Illuminate\Database\Connectors\MySqlConnector;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * NNTMUX_DB_EMULATE_PREPARES switches client-side prepares on the MySQL and
 * MariaDB connections. It defaults to off, merges with the existing options
 * instead of replacing them, and survives Laravel's connector option merge.
 */
final class DatabaseEmulatePreparesConfigTest extends TestCase
{
    /**
     * @return array<string, array{0: ?string, 1: bool}>
     */
    public static function switchValues(): array
    {
        return [
            'unset' => [null, false],
            'empty' => ['', false],
            'false' => ['false', false],
            '0' => ['0', false],
            'true' => ['true', true],
            '1' => ['1', true],
            'on' => ['on', true],
            'garbage' => ['maybe', false],
        ];
    }

    #[DataProvider('switchValues')]
    public function test_the_switch_resolves_from_env(?string $env, bool $expected): void
    {
        $config = $this->loadConfig(['NNTMUX_DB_EMULATE_PREPARES' => $env]);

        foreach (['mysql', 'mariadb'] as $name) {
            $options = $config['connections'][$name]['options'];
            self::assertArrayHasKey(PDO::ATTR_EMULATE_PREPARES, $options, $name);
            self::assertSame($expected, $options[PDO::ATTR_EMULATE_PREPARES], $name);
            self::assertFalse($options[PDO::ATTR_STRINGIFY_FETCHES], $name);
        }
    }

    public function test_the_ssl_ca_option_is_kept_alongside(): void
    {
        $config = $this->loadConfig([
            'NNTMUX_DB_EMULATE_PREPARES' => 'true',
            'MYSQL_ATTR_SSL_CA' => '/etc/ssl/ca.pem',
        ]);

        foreach (['mysql', 'mariadb'] as $name) {
            $options = $config['connections'][$name]['options'];
            self::assertSame('/etc/ssl/ca.pem', $options[PDO\MYSQL::ATTR_SSL_CA], $name);
            self::assertTrue($options[PDO::ATTR_EMULATE_PREPARES], $name);
        }
    }

    public function test_laravel_connector_keeps_the_configured_value(): void
    {
        $connector = new MySqlConnector;

        foreach ([true, false] as $value) {
            $config = $this->loadConfig(['NNTMUX_DB_EMULATE_PREPARES' => $value ? 'true' : 'false']);
            $options = $connector->getOptions($config['connections']['mysql']);

            self::assertSame($value, $options[PDO::ATTR_EMULATE_PREPARES]);
            self::assertFalse($options[PDO::ATTR_STRINGIFY_FETCHES]);
            self::assertSame(PDO::ERRMODE_EXCEPTION, $options[PDO::ATTR_ERRMODE], 'connector defaults survive the merge');
        }
    }

    /**
     * @param  array<string, ?string>  $env
     * @return array<string, mixed>
     */
    private function loadConfig(array $env): array
    {
        foreach ($env as $key => $value) {
            $value === null ? putenv($key) : putenv($key.'='.$value);
        }
        try {
            return require __DIR__.'/../../config/database.php';
        } finally {
            foreach (array_keys($env) as $key) {
                putenv($key);
            }
        }
    }
}
