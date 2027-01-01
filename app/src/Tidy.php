<?php
declare(strict_types=1);

namespace App;

/** Deletes what the site no longer needs, once a day. The times here are promised on privacy.html: change both together. */
final class Tidy
{
    private const YEAR = 365 * 86400;

    /** Called on ordinary visits, because there is no scheduled job to set up. */
    public static function daily(): void
    {
        // Only one visitor's request gets to change this row, so the work runs once.
        if (Db::run("UPDATE settings SET value = ? WHERE name = 'last_tidy' AND value < ?", [db_time(), db_time(-86400)])->rowCount() !== 1) {
            return;
        }
        try {
            self::run();
        } catch (\Throwable $e) {
            error_log('Daily tidy-up failed: ' . $e); // Never spoil somebody's visit over this.
        }
    }

    public static function run(): void
    {
        $year = db_time(-self::YEAR);
        Db::run('DELETE FROM users WHERE email_verified_at IS NULL AND created_at < ?', [db_time(-7 * 86400)]);
        Db::run('UPDATE users SET signup_ip = NULL WHERE created_at < ?', [$year]);
        Db::run('UPDATE users SET last_ip = NULL WHERE last_seen_at < ?', [$year]);
        Db::run('DELETE FROM sessions WHERE expires_at < ?', [db_time()]);
        Db::run('DELETE FROM email_tokens WHERE expires_at < ?', [db_time()]);
        Db::run('DELETE FROM rate_hits WHERE created_at < ?', [db_time(-86400)]);
        Db::run('DELETE FROM bans WHERE expires_at < ?', [$year]);
        Db::run("DELETE FROM reports WHERE status = 'closed' AND created_at < ?", [$year]);
        Db::run("DELETE FROM messages WHERE status = 'closed' AND created_at < ?", [$year]);
        Db::run('DELETE FROM admin_log WHERE created_at < ?', [db_time(-2 * self::YEAR)]);

        // Note when things were hidden, then erase what has stayed hidden for a year.
        Db::run('UPDATE posts SET hidden_at = IF(hidden = 1, COALESCE(hidden_at, ?), NULL)', [db_time()]);
        Db::run("UPDATE photos SET hidden_at = IF(status = 'rejected', COALESCE(hidden_at, ?), NULL)", [db_time()]);
        Db::run("UPDATE posts SET body = '' WHERE hidden_at < ?", [$year]);
        foreach (Db::all('SELECT id FROM photos WHERE hidden_at < ?', [$year]) as $photo) {
            Photos::remove($photo['id']);
        }
    }
}
