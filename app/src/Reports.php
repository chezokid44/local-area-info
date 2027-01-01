<?php
declare(strict_types=1);

namespace App;

/** Anyone, logged in or not, can report something; staff then hide it or close the report. */
final class Reports
{
    /** For each kind of thing: where it is, what to show, and who put it there. */
    private const SOURCES = [
        'post' => "SELECT p.id, t.title, p.body AS text, p.hidden OR t.hidden AS hidden, p.user_id, p.topic_id FROM posts p JOIN topics t ON t.id = p.topic_id WHERE p.id = ?",
        'photo' => "SELECT id, title, description AS text, status = 'rejected' AS hidden, user_id FROM photos WHERE id = ?",
        'event' => "SELECT id, title, description AS text, status = 'rejected' AS hidden, user_id FROM events WHERE id = ?",
        'business' => "SELECT id, name AS title, description AS text, status = 'rejected' AS hidden, owner_id AS user_id FROM businesses WHERE id = ?",
    ];

    private static function item(string $type, int $id): ?array
    {
        $source = self::SOURCES[$type] ?? throw new ApiError(422, 'We can\'t tell what you are reporting.');
        return Db::row($source, [$id]);
    }

    public static function count(): int
    {
        return (int) Db::value("SELECT COUNT(DISTINCT type, item_id) FROM reports WHERE status = 'open'");
    }

    public static function create(): array
    {
        $user = Auth::user();
        $ip = Request::ip();
        $type = Request::text('type');
        $id = Request::int('id');
        $reason = Request::required('reason', 500);
        $item = self::item($type, $id);
        if (!$item || $item['hidden']) {
            throw new ApiError(404, 'That has already been removed.');
        }
        if (!$user && ($ban = Bans::find(null, null, $ip))) {
            throw Bans::error($ban);
        }
        RateLimit::checkAndHit('report', $user ? 'user ' . $user['id'] : $ip, 10, 3600);
        Db::run('INSERT INTO reports (type, item_id, user_id, reason, created_at) VALUES (?, ?, ?, ?, ?)', [$type, $id, $user['id'] ?? null, $reason, db_time()]);
        return ['message' => 'Thank you. Our moderators will look at this.'];
    }

    public static function index(): array
    {
        Auth::require('moderator');
        $groups = [];
        foreach (Db::all("SELECT r.type, r.item_id, r.reason, r.created_at, u.username FROM reports r LEFT JOIN users u ON u.id = r.user_id
            WHERE r.status = 'open' ORDER BY r.id LIMIT 300") as $row) {
            $key = "{$row['type']}-{$row['item_id']}";
            if (!isset($groups[$key])) {
                $item = self::item($row['type'], $row['item_id']);
                if (!$item) {
                    // Deleted since it was reported, so there is nothing left to do.
                    Db::run("UPDATE reports SET status = 'closed' WHERE type = ? AND item_id = ?", [$row['type'], $row['item_id']]);
                    continue;
                }
                $author = $item['user_id'] ? Db::row('SELECT username, role FROM users WHERE id = ?', [$item['user_id']]) : null;
                $groups[$key] = ['type' => $row['type'], 'id' => $row['item_id'], 'title' => $item['title'], 'text' => mb_substr($item['text'], 0, 1000),
                    'topic_id' => $item['topic_id'] ?? null, 'hidden' => (bool) $item['hidden'], 'author' => $author['username'] ?? null, 'reasons' => []];
            }
            $groups[$key]['reasons'][] = ['reason' => $row['reason'], 'username' => $row['username'], 'created_at' => $row['created_at']];
        }
        return ['reports' => array_values($groups)];
    }

    public static function resolve(): array
    {
        $actor = Auth::require('moderator');
        $type = Request::text('type');
        $id = Request::int('id');
        $item = self::item($type, $id);
        $hide = Request::bool('hide');
        if ($item && $hide) {
            if ($type === 'post') {
                Forum::hide($actor, $id);
            } else {
                $table = ['photo' => 'photos', 'event' => 'events', 'business' => 'businesses'][$type];
                Db::run("UPDATE $table SET status = 'rejected' WHERE id = ?", [$id]);
                Admin::log($actor, 'hide', "$type {$item['title']}");
            }
        } elseif ($item) {
            Admin::log($actor, 'keep', "$type {$item['title']}");
        }
        Db::run("UPDATE reports SET status = 'closed' WHERE type = ? AND item_id = ?", [$type, $id]);
        return ['message' => $hide ? 'Hidden. Only staff can see it now.' : 'Report closed. Nothing was changed.'];
    }
}
