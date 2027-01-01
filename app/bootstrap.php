<?php
declare(strict_types=1);

date_default_timezone_set('UTC');
ini_set('display_errors', PHP_SAPI === 'cli' ? '1' : '0');
ini_set('log_errors', '1');

spl_autoload_register(function (string $class): void {
    if (str_starts_with($class, 'App\\')) {
        $file = __DIR__ . '/src/' . substr($class, 4) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

function config_file(): string
{
    return getenv('APP_CONFIG') ?: __DIR__ . '/config.php';
}

/** Read a setting from config.php, e.g. config('db'). */
function config(string $key): mixed
{
    static $config = null;
    if ($config === null) {
        $file = config_file();
        if (!is_file($file)) {
            throw new RuntimeException('Missing app/config.php. Copy config.example.php and fill it in.');
        }
        $config = require $file;
    }
    return $config[$key] ?? null;
}

/** Current UTC time in the form the database stores, optionally shifted by some seconds. */
function db_time(int $offset = 0): string
{
    return gmdate('Y-m-d H:i:s', time() + $offset);
}
