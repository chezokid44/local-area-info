<?php
declare(strict_types=1);

namespace App;

/** The contact page. Anyone can write in, including people who have been banned. Only admins read messages. */
final class Messages
{
    public const TOPICS = [
        'general' => 'A question or suggestion',
        'decision' => 'Something of mine was removed, or I was banned',
        'safety' => 'A complaint about harmful content or how we dealt with it',
        'privacy' => 'My personal information',
        'listing' => 'A mistake in a business listing or event',
    ];

    public static function count(): int
    {
        return (int) Db::value("SELECT COUNT(*) FROM messages WHERE status = 'open'");
    }

    public static function create(): array
    {
        $name = Request::required('name', 100);
        $email = mb_strtolower(Request::required('email', 190));
        $topic = Request::text('topic');
        $body = Request::required('body', 3000);
        Account::validEmail($email);
        if (!isset(self::TOPICS[$topic])) {
            throw new ApiError(422, 'Choose what this is about.', 'topic');
        }
        $done = ['message' => 'Thank you. We have your message and will reply by email.'];
        if (Request::text('website') !== '') {
            return $done; // A hidden field only bots fill in.
        }
        RateLimit::checkAndHit('contact', Request::ip(), 5, 3600);
        Db::run('INSERT INTO messages (name, email, topic, body, created_at) VALUES (?, ?, ?, ?, ?)', [$name, $email, $topic, $body, db_time()]);
        if ($to = Settings::get('contact_email')) {
            try {
                Mailer::send($to, 'New message: ' . self::TOPICS[$topic], "From: $name <$email>\n\n$body\n\nTo reply, write to $email. Mark it as done in Admin, under Messages.");
            } catch (ApiError) {
                // The message is saved and shows in Admin, so a failed email doesn't lose it.
            }
        }
        return $done;
    }

    public static function index(): array
    {
        Auth::require('admin');
        return ['messages' => array_map(fn (array $m): array => ['about' => self::TOPICS[$m['topic']]] + $m,
            Db::all("SELECT id, name, email, topic, body, status, created_at FROM messages ORDER BY status = 'closed', IF(status = 'open', id, -id) LIMIT 100"))];
    }

    public static function close(): array
    {
        Auth::require('admin');
        Db::run("UPDATE messages SET status = 'closed' WHERE id = ?", [Request::int('id')]);
        return ['message' => 'Marked as done.'];
    }
}
