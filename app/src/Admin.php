<?php
declare(strict_types=1);

namespace App;

/** Moderators can find people and ban members. Only admins change roles and settings. */
final class Admin
{
    private const PAGE = 25;

    public static function log(array $actor, string $action, string $detail): void
    {
        Db::run('INSERT INTO admin_log (user_id, action, detail, created_at) VALUES (?, ?, ?, ?)',
            [$actor['id'], $action, mb_substr($detail, 0, 500), db_time()]);
    }

    public static function overview(): array
    {
        Auth::require('moderator');
        return [
            'members' => (int) Db::value('SELECT COUNT(*) FROM users WHERE email_verified_at IS NOT NULL'),
            'unconfirmed' => (int) Db::value('SELECT COUNT(*) FROM users WHERE email_verified_at IS NULL'),
            'new_this_week' => (int) Db::value('SELECT COUNT(*) FROM users WHERE email_verified_at IS NOT NULL AND created_at > ?', [db_time(-7 * 86400)]),
            'bans' => (int) Db::value('SELECT COUNT(*) FROM bans WHERE expires_at IS NULL OR expires_at > ?', [db_time()]),
            'waiting' => Approvals::count(),
            'reports' => Reports::count(),
            'your_ip' => Request::ip(),
            'log' => Db::all('SELECT l.id, l.action, l.detail, l.created_at, u.username FROM admin_log l
                LEFT JOIN users u ON u.id = l.user_id ORDER BY l.id DESC LIMIT 20'),
        ];
    }

    public static function users(): array
    {
        Auth::require('moderator');
        $q = Request::query('q');
        $page = Request::page();
        $like = Db::like($q);
        $where = 'username LIKE ? OR email LIKE ? OR last_ip = ? OR signup_ip = ?';
        $params = [$like, $like, $q, $q];
        $total = (int) Db::value("SELECT COUNT(*) FROM users WHERE $where", $params);
        $users = Db::all("SELECT id, username, email, role, email_verified_at, signup_ip, last_ip, last_seen_at, created_at
            FROM users WHERE $where ORDER BY id DESC LIMIT " . self::PAGE . ' OFFSET ' . ($page - 1) * self::PAGE, $params);
        foreach ($users as &$user) {
            $user['banned'] = Bans::find($user['username'], $user['email'], null) !== null;
        }
        return ['users' => $users, 'total' => $total, 'page' => $page, 'pages' => max(1, (int) ceil($total / self::PAGE))];
    }

    public static function setRole(): array
    {
        $actor = Auth::require('admin');
        $role = Request::text('role');
        if (!in_array($role, ['member', 'moderator', 'admin'], true)) {
            throw new ApiError(422, 'Choose a valid role.', 'role');
        }
        $user = self::target();
        if ($user['id'] === $actor['id']) {
            // This also means the site can never be left without an admin.
            throw new ApiError(422, 'You cannot change your own role.');
        }
        if ($role !== 'member' && $user['email_verified_at'] === null) {
            throw new ApiError(422, 'This person has not confirmed their email address yet.');
        }
        Db::run('UPDATE users SET role = ? WHERE id = ?', [$role, $user['id']]);
        self::log($actor, 'role', "{$user['username']}: {$user['role']} to $role");
        return ['message' => "{$user['username']} is now " . ($role === 'admin' ? 'an admin' : "a $role") . '.'];
    }

    private static function target(): array
    {
        $user = Db::row('SELECT * FROM users WHERE id = ?', [Request::int('user_id')]);
        return $user ?? throw new ApiError(404, 'That person no longer has an account.');
    }

    /** For someone who asks to be forgotten but can't log in to do it themselves. */
    public static function deleteUser(): array
    {
        $actor = Auth::require('admin');
        $user = self::target();
        Account::erase($user, true);
        self::log($actor, 'delete', "an account (number {$user['id']}) and everything it posted");
        return ['message' => "{$user['username']} and everything they posted has been deleted."];
    }

    public static function bans(): array
    {
        Auth::require('moderator');
        return ['bans' => Db::all('SELECT b.id, b.type, b.value, b.reason, b.expires_at, b.created_at, u.username AS created_by,
                (b.expires_at IS NOT NULL AND b.expires_at <= ?) AS expired
            FROM bans b LEFT JOIN users u ON u.id = b.created_by ORDER BY b.id DESC LIMIT 500', [db_time()])];
    }

    /** Add one ban by hand. */
    public static function addBan(): array
    {
        $actor = Auth::require('moderator');
        $type = Request::text('type');
        $value = Bans::normalise($type, Request::text('value', 190));
        self::saveBans($actor, [[$type, $value]]);
        return ['message' => "Banned $value."];
    }

    /** Ban a member by username and email, and by IP address if asked. */
    public static function banUser(): array
    {
        $actor = Auth::require('moderator');
        $user = self::target();
        $bans = [
            ['username', Bans::normalise('username', $user['username'])],
            ['email', Bans::normalise('email', $user['email'])],
        ];
        $ip = $user['last_ip'] ?? $user['signup_ip'];
        if (Request::bool('include_ip')) {
            if ($ip === null) {
                throw new ApiError(422, 'We have no IP address for this person.');
            }
            $bans[] = ['ip', Bans::normalise('ip', $ip)];
        }
        self::saveBans($actor, $bans);
        if (Request::bool('hide_posts')) {
            Forum::hideAllBy($user['id']);
            foreach (['photos', 'events'] as $table) {
                Db::run("UPDATE $table SET status = 'rejected' WHERE user_id = ?", [$user['id']]);
            }
            self::log($actor, 'hide', "everything posted by {$user['username']}");
        }
        return ['message' => "{$user['username']} has been banned."];
    }

    private static function saveBans(array $actor, array $bans): void
    {
        $reason = Request::text('reason');
        $days = Request::int('days');
        if ($days < 0 || $days > 3650) {
            throw new ApiError(422, 'Choose a valid length.', 'days');
        }
        $expires = $days === 0 ? null : db_time($days * 86400);

        foreach ($bans as [$type, $value]) {
            if ($type === 'ip') {
                if (Bans::ipMatches(Request::ip(), $value)) {
                    throw new ApiError(422, 'That is the IP address you are using now.', 'value');
                }
                continue;
            }
            $match = match (true) {
                $type === 'username' => ['username = ?', $value],
                $value[0] === '@' => ['RIGHT(email_canonical, CHAR_LENGTH(?)) = ?', $value, $value],
                default => ['email_canonical = ?', $value],
            };
            $staff = Db::row("SELECT username FROM users WHERE role <> 'member' AND " . array_shift($match), $match);
            if ($staff) {
                throw new ApiError(422, "That would ban {$staff['username']}, who is a moderator or admin. Change their role first.", 'value');
            }
        }

        Db::transaction(function () use ($actor, $bans, $reason, $expires): void {
            foreach ($bans as [$type, $value]) {
                Db::run('INSERT INTO bans (type, value, reason, expires_at, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE reason = VALUES(reason), expires_at = VALUES(expires_at),
                    created_by = VALUES(created_by), created_at = VALUES(created_at)',
                    [$type, $value, $reason, $expires, $actor['id'], db_time()]);
                self::log($actor, 'ban', "$type $value" . ($expires ? " until $expires" : ' permanently') . ($reason !== '' ? ": $reason" : ''));
            }
        });
    }

    public static function removeBan(): array
    {
        $actor = Auth::require('moderator');
        $ban = Db::row('SELECT * FROM bans WHERE id = ?', [Request::int('id')]);
        if (!$ban) {
            throw new ApiError(404, 'That ban has already been removed.');
        }
        Db::run('DELETE FROM bans WHERE id = ?', [$ban['id']]);
        self::log($actor, 'unban', "{$ban['type']} {$ban['value']}");
        return ['message' => "{$ban['value']} is no longer banned."];
    }

    public static function saveSettings(): array
    {
        $actor = Auth::require('admin');
        $name = Request::text('site_name', 60);
        $tagline = Request::text('tagline', 200);
        $contact = Request::text('contact_email', 190);
        $operator = Request::text('operator_name', 120);
        $radius = Request::int('radius_miles');
        if ($radius < 1 || $radius > 50) {
            throw new ApiError(422, 'Choose between 1 and 50 miles.', 'radius_miles');
        }
        if ($name === '') {
            throw new ApiError(422, 'The site needs a name.', 'site_name');
        }
        if ($contact !== '' && !filter_var($contact, FILTER_VALIDATE_EMAIL)) {
            throw new ApiError(422, 'Enter a valid email address.', 'contact_email');
        }
        Settings::set('site_name', $name);
        Settings::set('tagline', $tagline);
        Settings::set('operator_name', $operator);
        Settings::set('contact_email', $contact);
        Settings::set('radius_miles', (string) $radius);
        Settings::set('registration_open', Request::bool('registration_open') ? '1' : '0');
        self::log($actor, 'settings', 'Updated the site settings');
        return ['message' => 'Settings saved.'];
    }
}
