<?php

use Illuminate\Support\Str;
use PDO\MYSQL;

$redisClient = env('REDIS_CLIENT', 'phpredis');

if ($redisClient === 'predis' && ! class_exists('Predis\\Client')) {
    $redisClient = 'phpredis';
}

// Client-side (emulated) prepares turn each statement into one COM_QUERY round trip
// instead of Prepare + Execute + Close. Default off; enabled per Deployment as a canary.
// Kept outside array_filter(), which would drop false values. STRINGIFY_FETCHES stays false
// so PHP 8.1+ mysqlnd returns native int/float under emulation too.
$mysqlPrepareOptions = [
    PDO::ATTR_EMULATE_PREPARES => filter_var(env('NNTMUX_DB_EMULATE_PREPARES', false), FILTER_VALIDATE_BOOL),
    PDO::ATTR_STRINGIFY_FETCHES => false,
];

return [

    'default' => env('DB_CONNECTION', 'mysql'),

    'connections' => [
        'sqlite' => [
            'driver' => 'sqlite',
            'url' => env('DB_URL'),
            'database' => env('DB_DATABASE', database_path('database.sqlite')),
            'prefix' => '',
            'foreign_key_constraints' => env('DB_FOREIGN_KEYS', true),
        ],

        'testing' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ],

        'mysql' => [
            'driver' => 'mysql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'nntmux'),
            'username' => env('DB_USERNAME', 'nntmux'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'strict' => false,
            'engine' => 'InnoDB ROW_FORMAT=DYNAMIC',
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                MYSQL::ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) + $mysqlPrepareOptions : [],
        ],

        'pgsql' => [
            'driver' => 'pgsql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '5432'),
            'database' => env('DB_DATABASE', 'nntmux'),
            'username' => env('DB_USERNAME', 'nntmux'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => 'utf8',
            'prefix' => '',
            'schema' => 'public',
            'sslmode' => 'prefer',
        ],

        'mariadb' => [
            'driver' => 'mariadb',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'nntmux'),
            'username' => env('DB_USERNAME', 'nntmux'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'strict' => false,
            'engine' => 'InnoDB ROW_FORMAT=DYNAMIC',
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                MYSQL::ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) + $mysqlPrepareOptions : [],
        ],
    ],

    'redis' => [
        'client' => $redisClient,
        'options' => [
            'cluster' => env('REDIS_CLUSTER', 'redis'),
            'prefix' => Str::slug(env('APP_NAME', 'laravel'), '_').'_database_',
        ],
        'default' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME', 'default'),
            'password' => env('REDIS_PASSWORD', null),
            'port' => env('REDIS_PORT', 6379),
            'database' => env('REDIS_DB', 0),
            'timeout' => (float) env('REDIS_CONNECT_TIMEOUT', 2.0),
            'read_timeout' => (float) env('REDIS_READ_TIMEOUT', 2.0),
        ],
        'cache' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME', 'default'),
            'password' => env('REDIS_PASSWORD', null),
            'port' => env('REDIS_PORT', 6379),
            'database' => env('REDIS_CACHE_DB', 1),
            'timeout' => (float) env('REDIS_CONNECT_TIMEOUT', 2.0),
            'read_timeout' => (float) env('REDIS_READ_TIMEOUT', 2.0),
        ],
        'session' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME', 'default'),
            'password' => env('REDIS_PASSWORD', null),
            'port' => env('REDIS_PORT', 6379),
            'database' => env('REDIS_CACHE_DB', 2),
            'timeout' => (float) env('REDIS_CONNECT_TIMEOUT', 2.0),
            'read_timeout' => (float) env('REDIS_READ_TIMEOUT', 2.0),
        ],
    ],

    'migrations' => [
        'table' => 'migrations',
        'update_date_on_publish' => false, // disable to preserve original behavior for existing applications
    ],

];
