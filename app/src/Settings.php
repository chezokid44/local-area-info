<?php
declare(strict_types=1);

namespace App;

final class Settings
{
    private static ?array $all = null;

    public static function all(): array
    {
        return self::$all ??= array_column(Db::all('SELECT name, value FROM settings'), 'value', 'name');
    }

    public static function get(string $name): string
    {
        return self::all()[$name] ?? '';
    }

    public static function set(string $name, string $value): void
    {
        Db::run('INSERT INTO settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)', [$name, $value]);
        self::$all = null;
    }
}
