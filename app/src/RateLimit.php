<?php
declare(strict_types=1);

namespace App;

final class RateLimit
{
    private static function bucket(string $action, string $who): string
    {
        return hash('sha256', "$action|" . mb_strtolower($who));
    }

    /** Throw if $who has already done $action $max times within $seconds. */
    public static function check(string $action, string $who, int $max, int $seconds): void
    {
        $count = Db::value(
            'SELECT COUNT(*) FROM rate_hits WHERE bucket = ? AND created_at > ?',
            [self::bucket($action, $who), db_time(-$seconds)]
        );
        if ($count >= $max) {
            throw new ApiError(429, 'Too many attempts. Please wait a while and try again.');
        }
    }

    public static function hit(string $action, string $who): void
    {
        Db::run('INSERT INTO rate_hits (bucket, created_at) VALUES (?, ?)', [self::bucket($action, $who), db_time()]);
        if (random_int(1, 50) === 1) {
            Db::run('DELETE FROM rate_hits WHERE created_at < ?', [db_time(-86400)]);
        }
    }

    public static function checkAndHit(string $action, string $who, int $max, int $seconds): void
    {
        self::check($action, $who, $max, $seconds);
        self::hit($action, $who);
    }
}
