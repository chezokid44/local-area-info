<?php
declare(strict_types=1);

namespace App;

/** Local news, written by moderators and admins. */
final class News
{
    private const PAGE = 10;

    public static function latest(int $limit, string $village = '', int $offset = 0): array
    {
        [$where, $params] = self::filter($village);
        return Db::all("SELECT id, title, summary, village, published_at, photo_id FROM news WHERE $where
            ORDER BY published_at DESC, id DESC LIMIT $limit OFFSET $offset", $params);
    }

    private static function filter(string $village): array
    {
        return in_array($village, ['cheslyn_hay', 'great_wyrley'], true)
            ? ["published_at IS NOT NULL AND village IN ('both', ?)", [$village]]
            : ['published_at IS NOT NULL', []];
    }

    public static function index(): array
    {
        $village = Request::query('village');
        $page = Request::page();
        [$where, $params] = self::filter($village);
        $total = (int) Db::value("SELECT COUNT(*) FROM news WHERE $where", $params);
        return ['news' => self::latest(self::PAGE, $village, ($page - 1) * self::PAGE), 'page' => $page, 'pages' => max(1, (int) ceil($total / self::PAGE))];
    }

    public static function item(): array
    {
        $user = Auth::user();
        $staff = $user && Auth::isStaff($user);
        $item = Db::row('SELECT n.*, u.username AS author, p.title AS photo_alt, p.width AS photo_width, p.height AS photo_height FROM news n LEFT JOIN photos p ON p.id = n.photo_id LEFT JOIN users u ON u.id = n.author_id WHERE n.id = ?', [(int) Request::query('id')]);
        if (!$item || ($item['published_at'] === null && !$staff)) {
            throw new ApiError(404, 'We can\'t find that story.');
        }
        unset($item['author_id']);
        return ['item' => $item, 'can_edit' => $staff];
    }

    public static function all(): array
    {
        Auth::require('moderator');
        return ['news' => Db::all('SELECT id, title, village, published_at, updated_at FROM news ORDER BY id DESC LIMIT 200')];
    }

    public static function save(): array
    {
        $user = Auth::require('moderator');
        $id = Request::int('id');
        $title = Request::required('title', 120);
        $summary = Request::required('summary', 300);
        $body = Request::required('body', 20000);
        $village = Places::village(Request::text('village'));
        $publish = Request::bool('publish');
        WordFilter::check(['title' => $title, 'summary' => $summary, 'body' => $body]);
        $alt = Request::text('photo_alt', 120);
        $hasImage = Request::text('image', 12_000_000) !== '';
        if ($hasImage && $alt === '') {
            throw new ApiError(422, 'Describe the picture, for people who can\'t see it.', 'photo_alt');
        }
        WordFilter::check(['photo_alt' => $alt]);
        if ($id) {
            $old = Db::row('SELECT * FROM news WHERE id = ?', [$id]) ?? throw new ApiError(404, 'We can\'t find that story.');
            Db::run('UPDATE news SET title = ?, summary = ?, body = ?, village = ?, published_at = ?, updated_at = ? WHERE id = ?',
                [$title, $summary, $body, $village, $publish ? ($old['published_at'] ?? db_time()) : null, db_time(), $id]);
        } else {
            Db::run('INSERT INTO news (title, summary, body, village, published_at, author_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [$title, $summary, $body, $village, $publish ? db_time() : null, $user['id'], db_time(), db_time()]);
            $id = (int) Db::pdo()->lastInsertId();
        }
        $photo = Db::value('SELECT photo_id FROM news WHERE id = ?', [$id]);
        if ($hasImage) {
            $new = Photos::forNews($user, $alt);
            Db::run('UPDATE news SET photo_id = ? WHERE id = ?', [$new, $id]);
        } elseif ($photo && $alt !== '') {
            Db::run('UPDATE photos SET title = ? WHERE id = ?', [$alt, $photo]);
        }
        if ($photo && ($hasImage || Request::bool('remove_photo'))) {
            Photos::remove((int) $photo);
        }
        Admin::log($user, 'news', "$title (" . ($publish ? 'published' : 'draft') . ')');
        return ['id' => $id, 'message' => $publish ? 'Published.' : 'Saved as a draft. Only staff can see it.'];
    }

    public static function delete(): array
    {
        $user = Auth::require('moderator');
        $item = Db::row('SELECT id, title, photo_id FROM news WHERE id = ?', [Request::int('id')]) ?? throw new ApiError(404, 'That story has already been deleted.');
        Db::run('DELETE FROM news WHERE id = ?', [$item['id']]);
        $item['photo_id'] && Photos::remove($item['photo_id']);
        Admin::log($user, 'delete', "news story {$item['title']}");
        return ['message' => 'Story deleted.'];
    }
}
