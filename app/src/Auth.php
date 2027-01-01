<?php
declare(strict_types=1);

namespace App;

final class Auth
{
    private const COOKIE = 'session';
    private const LIFETIME = 14 * 86400;
    private static array|null|false $user = false;

    public static function user(): ?array
    {
        if (self::$user === false) {
            self::$user = self::load();
        }
        return self::$user;
    }

    /** Bans are checked on every request, so a ban takes effect at once. */
    private static function load(): ?array
    {
        $token = $_COOKIE[self::COOKIE] ?? '';
        if (!is_string($token) || $token === '') {
            return null;
        }
        $user = Db::row(
            'SELECT u.* FROM sessions s JOIN users u ON u.id = s.user_id WHERE s.token_hash = ? AND s.expires_at > ?',
            [hash('sha256', $token), db_time()]
        );
        if (!$user || self::banOn($user)) {
            return null;
        }
        $ip = Request::ip();
        if ($user['last_ip'] !== $ip || $user['last_seen_at'] < db_time(-300)) {
            Db::run('UPDATE users SET last_ip = ?, last_seen_at = ? WHERE id = ?', [$ip, db_time(), $user['id']]);
        }
        return $user;
    }

    /** Staff are not caught by IP bans, so a ban on a shared address can't lock them out. */
    public static function banOn(array $user): ?array
    {
        return Bans::find($user['username'], $user['email'], self::isStaff($user) ? null : Request::ip());
    }

    public static function isStaff(array $user): bool
    {
        return $user['role'] !== 'member';
    }

    public static function login(array $user): void
    {
        $token = bin2hex(random_bytes(32));
        Db::run('DELETE FROM sessions WHERE expires_at < ?', [db_time()]);
        Db::run(
            'INSERT INTO sessions (token_hash, user_id, created_at, expires_at) VALUES (?, ?, ?, ?)',
            [hash('sha256', $token), $user['id'], db_time(), db_time(self::LIFETIME)]
        );
        Db::run('UPDATE users SET last_ip = ?, last_seen_at = ? WHERE id = ?', [Request::ip(), db_time(), $user['id']]);
        self::cookie($token, time() + self::LIFETIME);
        self::$user = $user;
    }

    public static function logout(): void
    {
        $token = $_COOKIE[self::COOKIE] ?? '';
        if (is_string($token) && $token !== '') {
            Db::run('DELETE FROM sessions WHERE token_hash = ?', [hash('sha256', $token)]);
        }
        self::cookie('', 1);
        self::$user = null;
    }

    public static function endSessions(int $userId): void
    {
        Db::run('DELETE FROM sessions WHERE user_id = ?', [$userId]);
    }

    private static function cookie(string $value, int $expires): void
    {
        setcookie(self::COOKIE, $value, [
            'expires' => $expires,
            'path' => '/',
            'secure' => str_starts_with((string) config('base_url'), 'https://'),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    /** Require a signed-in user with at least this role. */
    public static function require(string $role = 'member'): array
    {
        $user = self::user();
        if (!$user) {
            throw new ApiError(401, 'Please log in first.');
        }
        $rank = ['member' => 0, 'moderator' => 1, 'admin' => 2];
        if ($rank[$user['role']] < $rank[$role]) {
            throw new ApiError(403, 'You do not have permission to do that.');
        }
        return $user;
    }
}
