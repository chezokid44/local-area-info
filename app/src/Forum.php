<?php
declare(strict_types=1);

namespace App;

/** The forum. Posts appear at once, after the word filter; staff can hide, lock, pin and move. */
final class Forum
{
    private const TOPICS = 25;
    private const POSTS = 20;

    private static function staff(): bool
    {
        $user = Auth::user();
        return $user !== null && Auth::isStaff($user);
    }

    // Counts of replies are kept for staff work only and never sent out. Showing people how others
    // reacted to what they posted is one of the features that can bring a site under the UK's
    // under-16 social media rules, so check those before adding likes, views or reply counts.

    public static function latest(int $limit): array
    {
        return Db::all("SELECT t.id, t.title, t.last_post_at, c.name AS category FROM topics t JOIN forum_categories c ON c.id = t.category_id
            WHERE t.hidden = 0 ORDER BY t.last_post_at DESC, t.id DESC LIMIT $limit");
    }

    public static function categories(): array
    {
        return ['categories' => Db::all('SELECT c.id, c.name, c.description, c.position, COUNT(t.id) AS topics, MAX(t.last_post_at) AS last_post_at
            FROM forum_categories c LEFT JOIN topics t ON t.category_id = c.id AND t.hidden = 0 GROUP BY c.id ORDER BY c.position, c.id')];
    }

    /** Topics in one category, or matching a search. */
    public static function topics(): array
    {
        $where = self::staff() ? ['1 = 1'] : ['t.hidden = 0'];
        $params = [];
        if ($category = (int) Request::query('category')) {
            $where[] = 't.category_id = ?';
            $params[] = $category;
        }
        if (($q = Request::query('q')) !== '') {
            $where[] = '(t.title LIKE ? OR EXISTS (SELECT 1 FROM posts p WHERE p.topic_id = t.id AND p.hidden = 0 AND p.body LIKE ?))';
            array_push($params, Db::like($q), Db::like($q));
        }
        $where = implode(' AND ', $where);
        $page = Request::page();
        $total = (int) Db::value("SELECT COUNT(*) FROM topics t WHERE $where", $params);
        return [
            'category' => $category ? Db::row('SELECT id, name, description FROM forum_categories WHERE id = ?', [$category]) : null,
            'topics' => Db::all("SELECT t.id, t.title, t.pinned, t.locked, t.hidden, t.last_post_at, u.username, c.name AS category
                FROM topics t JOIN forum_categories c ON c.id = t.category_id LEFT JOIN users u ON u.id = t.user_id
                WHERE $where ORDER BY t.pinned DESC, t.last_post_at DESC, t.id DESC LIMIT " . self::TOPICS . ' OFFSET ' . ($page - 1) * self::TOPICS, $params),
            'total' => $total, 'page' => $page, 'pages' => max(1, (int) ceil($total / self::TOPICS)),
        ];
    }

    private static function find(int $id): array
    {
        $topic = Db::row('SELECT t.*, c.name AS category FROM topics t JOIN forum_categories c ON c.id = t.category_id WHERE t.id = ?', [$id]);
        if (!$topic || ($topic['hidden'] && !self::staff())) {
            throw new ApiError(404, 'We can\'t find that topic. It may have been removed.');
        }
        return $topic;
    }

    public static function topic(): array
    {
        $user = Auth::user();
        $staff = self::staff();
        $topic = self::find((int) Request::query('id'));
        $total = (int) Db::value('SELECT COUNT(*) FROM posts WHERE topic_id = ?', [$topic['id']]);
        $pages = max(1, (int) ceil($total / self::POSTS));
        $page = Request::query('page') === 'last' ? $pages : min($pages, Request::page());
        $offset = ($page - 1) * self::POSTS;
        $posts = Db::all('SELECT p.id, p.user_id, p.body, p.hidden, p.created_at, p.edited_at, u.username, u.role FROM posts p
            LEFT JOIN users u ON u.id = p.user_id WHERE p.topic_id = ? ORDER BY p.id LIMIT ' . self::POSTS . " OFFSET $offset", [$topic['id']]);
        foreach ($posts as &$post) {
            $own = $user && $post['user_id'] === $user['id'];
            $post['can_edit'] = $own && !$post['hidden'] && !$topic['locked'];
            if ($post['hidden'] && !$staff) {
                $post['body'] = '';
            }
            unset($post['user_id']);
        }
        unset($topic['user_id'], $topic['replies']);
        return ['topic' => $topic, 'posts' => $posts, 'page' => $page, 'pages' => $pages, 'first' => $offset === 0];
    }

    public static function create(): array
    {
        $user = Auth::require();
        $title = Request::required('title', 120);
        $body = Request::required('body', 5000);
        $category = Request::int('category_id');
        if (!Db::row('SELECT id FROM forum_categories WHERE id = ?', [$category])) {
            throw new ApiError(422, 'Choose where to post this.', 'category_id');
        }
        WordFilter::check(['title' => $title, 'body' => $body]);
        Auth::isStaff($user) || RateLimit::checkAndHit('topic', (string) $user['id'], 5, 3600);
        $id = Db::transaction(function () use ($user, $title, $body, $category): int {
            Db::run('INSERT INTO topics (category_id, user_id, title, last_post_at, created_at) VALUES (?, ?, ?, ?, ?)', [$category, $user['id'], $title, db_time(), db_time()]);
            $id = (int) Db::pdo()->lastInsertId();
            Db::run('INSERT INTO posts (topic_id, user_id, body, created_at) VALUES (?, ?, ?, ?)', [$id, $user['id'], $body, db_time()]);
            return $id;
        });
        return ['id' => $id];
    }

    public static function reply(): array
    {
        $user = Auth::require();
        $topic = self::find(Request::int('topic_id'));
        if ($topic['locked'] && !Auth::isStaff($user)) {
            throw new ApiError(403, 'This topic is closed to new replies.');
        }
        $body = Request::required('body', 5000);
        WordFilter::check(['body' => $body]);
        Auth::isStaff($user) || RateLimit::checkAndHit('post', (string) $user['id'], 30, 3600);
        Db::run('INSERT INTO posts (topic_id, user_id, body, created_at) VALUES (?, ?, ?, ?)', [$topic['id'], $user['id'], $body, db_time()]);
        self::recount($topic['id']);
        return [];
    }

    /** Keep a topic's reply count and last post time right after posts come and go. */
    private static function recount(int $topic): void
    {
        Db::run('UPDATE topics SET replies = (SELECT COUNT(*) FROM posts WHERE topic_id = ? AND hidden = 0 AND id <> (SELECT MIN(id) FROM posts WHERE topic_id = ?)),
            last_post_at = COALESCE((SELECT MAX(created_at) FROM posts WHERE topic_id = ? AND hidden = 0), created_at) WHERE id = ?', [$topic, $topic, $topic, $topic]);
    }

    private static function post(int $id): array
    {
        return Db::row('SELECT p.*, t.title, t.locked, t.hidden AS topic_hidden, p.id = (SELECT MIN(id) FROM posts WHERE topic_id = p.topic_id) AS is_first
            FROM posts p JOIN topics t ON t.id = p.topic_id WHERE p.id = ?', [$id]) ?? throw new ApiError(404, 'We can\'t find that post.');
    }

    private static function own(array $post, array $user): void
    {
        if ($post['user_id'] !== $user['id'] || $post['hidden'] || $post['topic_hidden']) {
            throw new ApiError(403, 'You can only change your own posts.');
        }
        if ($post['locked'] && !Auth::isStaff($user)) {
            throw new ApiError(403, 'This topic is closed, so its posts can\'t be changed.');
        }
    }

    public static function edit(): array
    {
        $user = Auth::require();
        $post = self::post(Request::int('id'));
        self::own($post, $user);
        $body = Request::required('body', 5000);
        WordFilter::check(['body' => $body]);
        Db::run('UPDATE posts SET body = ?, edited_at = ? WHERE id = ?', [$body, db_time(), $post['id']]);
        return [];
    }

    /** Someone taking down their own post. */
    public static function delete(): array
    {
        $user = Auth::require();
        $post = self::post(Request::int('id'));
        self::own($post, $user);
        $alone = $post['is_first'] && !Db::value('SELECT replies FROM topics WHERE id = ?', [$post['topic_id']]);
        self::setHidden($post, true, $alone);
        return ['topic_gone' => $alone];
    }

    /** Hide or show a post. Hiding the first post can take the whole topic with it. */
    private static function setHidden(array $post, bool $hidden, bool $wholeTopic): void
    {
        Db::run('UPDATE posts SET hidden = ? WHERE id = ?', [(int) $hidden, $post['id']]);
        if ($wholeTopic) {
            Db::run('UPDATE topics SET hidden = ? WHERE id = ?', [(int) $hidden, $post['topic_id']]);
        }
        self::recount($post['topic_id']);
    }

    public static function hide(array $actor, int $id, bool $hidden = true): void
    {
        $post = self::post($id);
        self::setHidden($post, $hidden, (bool) $post['is_first']);
        Admin::log($actor, $hidden ? 'hide' : 'restore', ($post['is_first'] ? 'topic ' : 'a post in ') . $post['title']);
    }

    /** Staff hiding or restoring a post. */
    public static function moderate(): array
    {
        $hidden = Request::bool('hidden');
        self::hide(Auth::require('moderator'), Request::int('id'), $hidden);
        return ['message' => $hidden ? 'Hidden. Only staff can see it now.' : 'Everyone can see it again.'];
    }

    /** Staff closing, pinning or moving a topic. */
    public static function manage(): array
    {
        $user = Auth::require('moderator');
        $topic = self::find(Request::int('id'));
        $category = Request::int('category_id');
        if (!Db::row('SELECT id FROM forum_categories WHERE id = ?', [$category])) {
            throw new ApiError(422, 'Choose a section.', 'category_id');
        }
        Db::run('UPDATE topics SET pinned = ?, locked = ?, category_id = ? WHERE id = ?', [(int) Request::bool('pinned'), (int) Request::bool('locked'), $category, $topic['id']]);
        Admin::log($user, 'topic', $topic['title']);
        return ['message' => 'Saved.'];
    }

    /** Hide everything a member has posted. Their replies and topics stay in the database. */
    public static function hideAllBy(int $userId): void
    {
        $topics = Db::run('SELECT DISTINCT topic_id FROM posts WHERE user_id = ?', [$userId])->fetchAll(\PDO::FETCH_COLUMN);
        Db::run('UPDATE posts SET hidden = 1 WHERE user_id = ?', [$userId]);
        Db::run('UPDATE topics SET hidden = 1 WHERE user_id = ?', [$userId]);
        foreach ($topics as $topic) {
            self::recount((int) $topic);
        }
    }

    /** Erase the words of someone who has asked for their posts to go. */
    public static function eraseAllBy(int $userId): void
    {
        $topics = Db::run('SELECT DISTINCT topic_id FROM posts WHERE user_id = ?', [$userId])->fetchAll(\PDO::FETCH_COLUMN);
        Db::run('DELETE t FROM topics t WHERE t.user_id = ? AND NOT EXISTS (SELECT 1 FROM posts p WHERE p.topic_id = t.id AND NOT p.user_id <=> t.user_id)', [$userId]);
        Db::run("UPDATE topics SET title = 'Removed topic' WHERE user_id = ?", [$userId]);
        Db::run("UPDATE posts SET body = '', hidden = 1 WHERE user_id = ?", [$userId]);
        foreach ($topics as $topic) {
            self::recount((int) $topic);
        }
    }

    public static function saveCategory(): array
    {
        $user = Auth::require('admin');
        $name = Request::required('name', 60);
        $description = Request::text('description', 200);
        $position = max(0, min(999, Request::int('position')));
        if ($id = Request::int('id')) {
            Db::run('UPDATE forum_categories SET name = ?, description = ?, position = ? WHERE id = ?', [$name, $description, $position, $id]);
        } else {
            Db::run('INSERT INTO forum_categories (name, description, position) VALUES (?, ?, ?)', [$name, $description, $position ?: 1 + (int) Db::value('SELECT MAX(position) FROM forum_categories')]);
        }
        Admin::log($user, 'section', "saved $name");
        return ['message' => "Saved $name."];
    }

    public static function deleteCategory(): array
    {
        $user = Auth::require('admin');
        $row = Db::row('SELECT id, name FROM forum_categories WHERE id = ?', [Request::int('id')]) ?? throw new ApiError(404, 'That section has already been deleted.');
        if (Db::value('SELECT COUNT(*) FROM topics WHERE category_id = ?', [$row['id']])) {
            throw new ApiError(422, 'This section has topics in it, some of which may be hidden. Move them first.');
        }
        Db::run('DELETE FROM forum_categories WHERE id = ?', [$row['id']]);
        Admin::log($user, 'section', "deleted {$row['name']}");
        return ['message' => "Deleted {$row['name']}."];
    }
}
