<?php
declare(strict_types=1);

namespace App;

use PDOException;

/** Sign-up, login and password handling. */
final class Account
{
    private const RESERVED = ['admin', 'administrator', 'moderator', 'mod', 'staff', 'support', 'system', 'root', 'webmaster', 'official'];

    public static function validUsername(string $username): void
    {
        if (!preg_match('/^[A-Za-z0-9_]{3,20}$/', $username)) {
            throw new ApiError(422, 'Use 3 to 20 letters, numbers or underscores.', 'username');
        }
    }

    public static function validEmail(string $email): void
    {
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new ApiError(422, 'Enter a valid email address.', 'email');
        }
    }

    public static function validPassword(string $password, string $field = 'password'): void
    {
        // bcrypt ignores everything after 72 bytes, so longer passwords are refused, not cut.
        if (mb_strlen($password) < 10 || strlen($password) > 72) {
            throw new ApiError(422, 'Use between 10 and 72 characters.', $field);
        }
    }

    public static function register(): array
    {
        $ip = Request::ip();
        if (Settings::get('registration_open') !== '1') {
            throw new ApiError(403, 'New sign-ups are closed at the moment.');
        }
        $username = Request::text('username');
        $email = mb_strtolower(Request::text('email', 190));
        $password = Request::text('password', 200, false);
        self::validUsername($username);
        self::validEmail($email);
        self::validPassword($password);
        if (!Request::bool('agree')) {
            throw new ApiError(422, 'Please tick this box to sign up.', 'agree');
        }
        if (in_array(strtolower($username), self::RESERVED, true)) {
            throw new ApiError(422, 'That username is not available.', 'username');
        }
        if (WordFilter::find($username, true) !== null) {
            throw new ApiError(422, 'That username is not available.', 'username');
        }
        if ($ban = Bans::find($username, $email, $ip)) {
            throw Bans::error($ban);
        }
        $done = ['message' => 'Check your email for a link to finish signing up.'];
        if (Request::text('website') !== '') {
            return $done; // A hidden field only bots fill in.
        }
        RateLimit::checkAndHit('register', $ip, 10, 3600);
        RateLimit::checkAndHit('mail', $email, 5, 3600);

        // Free up names and addresses from sign-ups that were never confirmed.
        Db::run('DELETE FROM users WHERE email_verified_at IS NULL AND created_at < ?', [db_time(-7 * 86400)]);

        $hash = password_hash($password, PASSWORD_DEFAULT);
        $owner = Db::row('SELECT * FROM users WHERE username = ?', [$username]);
        if ($owner && !($owner['email'] === $email && $owner['email_verified_at'] === null)) {
            throw new ApiError(422, 'That username is not available.', 'username');
        }
        $existing = Db::row('SELECT * FROM users WHERE email = ?', [$email]);
        if ($existing && $existing['email_verified_at'] !== null) {
            // Same answer as a new sign-up, so nobody can test which addresses have accounts.
            Mailer::send($email, 'You already have an account', "Hello {$existing['username']},\n\n"
                . "Someone tried to sign up with this email address, but you already have an account.\n\n"
                . "Log in: " . config('base_url') . "/login.html\n"
                . "Forgotten your password? " . config('base_url') . "/forgot.html\n\n"
                . "If this wasn't you, you can ignore this email.");
            return $done;
        }
        try {
            $id = Db::transaction(function () use ($existing, $username, $email, $hash, $ip): int {
                if ($existing) {
                    Db::run('DELETE FROM users WHERE id = ? AND email_verified_at IS NULL', [$existing['id']]);
                }
                return self::create($username, $email, $hash, $ip);
            });
        } catch (PDOException $e) {
            throw Db::isDuplicate($e) ? new ApiError(422, 'That username is not available.', 'username') : $e;
        }
        self::sendVerification($id, $username, $email);
        return $done;
    }

    public static function create(string $username, string $email, string $hash, ?string $ip, string $role = 'member', bool $verified = false): int
    {
        Db::run(
            'INSERT INTO users (username, email, email_canonical, password_hash, role, email_verified_at, signup_ip, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$username, $email, Bans::canonicalEmail($email), $hash, $role, $verified ? db_time() : null, $ip, db_time()]
        );
        return (int) Db::pdo()->lastInsertId();
    }

    private static function sendVerification(int $id, string $username, string $email): void
    {
        $token = self::issueToken($id, 'verify', 86400);
        Mailer::send($email, 'Confirm your email address', "Hello $username,\n\n"
            . "Thanks for signing up. Open this link within 24 hours to confirm your email address:\n\n"
            . config('base_url') . "/verify.html#$token\n\n"
            . "If you didn't sign up, ignore this email and no account will be opened.");
    }

    private static function issueToken(int $userId, string $purpose, int $seconds): string
    {
        $token = bin2hex(random_bytes(32));
        Db::run('DELETE FROM email_tokens WHERE (user_id = ? AND purpose = ?) OR expires_at < ?', [$userId, $purpose, db_time()]);
        Db::run('INSERT INTO email_tokens (token_hash, user_id, purpose, expires_at) VALUES (?, ?, ?, ?)',
            [hash('sha256', $token), $userId, $purpose, db_time($seconds)]);
        return $token;
    }

    /** Look up a token and use it up in one step, so it can only ever work once. */
    private static function takeToken(string $purpose): array
    {
        $hash = hash('sha256', Request::text('token', 100));
        $user = Db::row(
            'SELECT u.* FROM email_tokens t JOIN users u ON u.id = t.user_id WHERE t.token_hash = ? AND t.purpose = ? AND t.expires_at > ?',
            [$hash, $purpose, db_time()]
        );
        if (!$user || Db::run('DELETE FROM email_tokens WHERE token_hash = ?', [$hash])->rowCount() !== 1) {
            throw new ApiError(410, 'This link has expired or has already been used.');
        }
        return $user;
    }

    public static function verify(): array
    {
        $user = self::takeToken('verify');
        if ($ban = Auth::banOn($user)) {
            throw Bans::error($ban);
        }
        Db::run('UPDATE users SET email_verified_at = ? WHERE id = ?', [db_time(), $user['id']]);
        Auth::login($user);
        return ['message' => 'Your email address is confirmed and you are logged in.'];
    }

    public static function login(): array
    {
        $ip = Request::ip();
        $login = mb_strtolower(Request::text('login', 190));
        $password = Request::text('password', 200, false);
        RateLimit::check('login-ip', $ip, 50, 900);
        RateLimit::check('login', "$ip|$login", 8, 900);

        $user = Db::row('SELECT * FROM users WHERE ' . (str_contains($login, '@') ? 'email' : 'username') . ' = ?', [$login]);
        // Check a dummy hash when there is no such user, so the response takes as long either way.
        // PHP 8.4 raised the default cost from 10 to 12, and the dummy must match it.
        $hash = $user['password_hash'] ?? '$2y$' . (PHP_VERSION_ID >= 80400 ? '12' : '10') . '$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG';
        if (!password_verify($password, $hash) || !$user) {
            RateLimit::hit('login-ip', $ip);
            RateLimit::hit('login', "$ip|$login");
            throw new ApiError(401, 'That username or password is not right.');
        }
        if ($ban = Auth::banOn($user)) {
            throw Bans::error($ban);
        }
        if ($user['email_verified_at'] === null) {
            RateLimit::checkAndHit('mail', $user['email'], 5, 3600);
            self::sendVerification($user['id'], $user['username'], $user['email']);
            throw new ApiError(403, 'Please confirm your email address first. We have sent you a new link.');
        }
        if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
            Db::run('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $user['id']]);
        }
        Auth::login($user);
        return ['user' => self::publicUser($user)];
    }

    public static function forgot(): array
    {
        $email = mb_strtolower(Request::text('email', 190));
        self::validEmail($email);
        RateLimit::checkAndHit('forgot', Request::ip(), 10, 3600);
        RateLimit::checkAndHit('mail', $email, 5, 3600);
        $user = Db::row('SELECT * FROM users WHERE email = ? AND email_verified_at IS NOT NULL', [$email]);
        if ($user) {
            $token = self::issueToken($user['id'], 'reset', 3600);
            Mailer::send($email, 'Reset your password', "Hello {$user['username']},\n\n"
                . "Open this link within one hour to choose a new password:\n\n"
                . config('base_url') . "/reset.html#$token\n\n"
                . "If you didn't ask for this, ignore this email and your password stays the same.");
        }
        return ['message' => 'If that address has an account, we have sent it a link to reset the password.'];
    }

    public static function reset(): array
    {
        $password = Request::text('password', 200, false);
        self::validPassword($password);
        $user = self::takeToken('reset');
        Db::run('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $user['id']]);
        Auth::endSessions($user['id']);
        return ['message' => 'Your password has been changed. You can now log in.'];
    }

    public static function changePassword(): array
    {
        $user = Auth::require();
        $new = Request::text('new_password', 200, false);
        RateLimit::check('change-password', (string) $user['id'], 8, 900);
        if (!password_verify(Request::text('password', 200, false), $user['password_hash'])) {
            RateLimit::hit('change-password', (string) $user['id']);
            throw new ApiError(422, 'That is not your current password.', 'password');
        }
        self::validPassword($new, 'new_password');
        Db::run('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($new, PASSWORD_DEFAULT), $user['id']]);
        Auth::endSessions($user['id']);
        Auth::login($user);
        return ['message' => 'Your password has been changed. Any other devices have been logged out.'];
    }

    /** Someone closing their own account. */
    public static function close(): array
    {
        $user = Auth::require();
        RateLimit::check('change-password', (string) $user['id'], 8, 900);
        if (!password_verify(Request::text('password', 200, false), $user['password_hash'])) {
            RateLimit::hit('change-password', (string) $user['id']);
            throw new ApiError(422, 'That is not your current password.', 'password');
        }
        self::erase($user, Request::bool('erase_posts'));
        Auth::logout();
        return ['message' => 'Your account has been deleted.'];
    }

    /** Delete a member with their photos and events. Listings they looked after stay, with no owner. */
    public static function erase(array $user, bool $posts): void
    {
        if (Auth::isStaff($user)) {
            throw new ApiError(422, 'This account belongs to a moderator or admin. An admin needs to change its role to Member first.');
        }
        Db::transaction(function () use ($user, $posts): void {
            $posts && Forum::eraseAllBy($user['id']);
            Db::run('DELETE FROM events WHERE user_id = ?', [$user['id']]);
            Photos::removeAllBy($user['id']);
            Db::run('DELETE FROM users WHERE id = ?', [$user['id']]);
        });
    }

    public static function logout(): array
    {
        Auth::logout();
        return [];
    }

    public static function publicUser(array $user): array
    {
        return [
            'id' => (int) $user['id'],
            'username' => $user['username'],
            'email' => $user['email'],
            'role' => $user['role'],
            'created_at' => $user['created_at'],
        ];
    }

    /** What the home page shows from each part of the site. */
    public static function home(): array
    {
        return [
            'news' => News::latest(3),
            'events' => Events::upcoming(5),
            'topics' => Forum::latest(5),
            'photos' => Photos::latest(6),
            'businesses' => (int) Db::value("SELECT COUNT(*) FROM businesses WHERE status = 'approved'"),
        ];
    }

    /** What every page needs: the site's details and who is logged in. */
    public static function site(): array
    {
        Tidy::daily();
        $user = Auth::user();
        return [
            'site_name' => Settings::get('site_name'),
            'tagline' => Settings::get('tagline'),
            'operator_name' => Settings::get('operator_name'),
            'contact_email' => Settings::get('contact_email'),
            'registration_open' => Settings::get('registration_open') === '1',
            'radius_miles' => Businesses::radius(),
            'waiting' => $user && Auth::isStaff($user) ? Approvals::count() : 0,
            'reports' => $user && Auth::isStaff($user) ? Reports::count() : 0,
            'messages' => $user && $user['role'] === 'admin' ? Messages::count() : 0,
            'user' => $user ? self::publicUser($user) : null,
        ];
    }
}
