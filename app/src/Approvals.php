<?php
declare(strict_types=1);

namespace App;

/** Events, listings and claims waiting for a moderator or admin. */
final class Approvals
{
    public static function count(): int
    {
        return (int) Db::value("SELECT (SELECT COUNT(*) FROM events WHERE status = 'pending')
            + (SELECT COUNT(*) FROM businesses WHERE status = 'pending') + (SELECT COUNT(*) FROM business_claims WHERE status = 'pending') + (SELECT COUNT(*) FROM photos WHERE status = 'pending')");
    }

    public static function index(): array
    {
        Auth::require('moderator');
        return [
            'events' => Db::all("SELECT e.id, e.title, e.description, e.venue, e.starts_at, e.ends_at, e.repeats, e.repeat_until, u.username
                FROM events e LEFT JOIN users u ON u.id = e.user_id WHERE e.status = 'pending' ORDER BY e.id LIMIT 100"),
            'businesses' => Db::all("SELECT b.id, b.name, b.category, b.description, b.address, b.town, b.postcode, b.miles, b.phone, b.email, b.website, u.username
                FROM businesses b LEFT JOIN users u ON u.id = b.owner_id WHERE b.status = 'pending' ORDER BY b.id LIMIT 100"),
            'photos' => Db::all("SELECT p.id, p.title, p.description, p.year, u.username FROM photos p LEFT JOIN users u ON u.id = p.user_id WHERE p.status = 'pending' ORDER BY p.id LIMIT 100"),
            'claims' => Db::all("SELECT c.id, c.proof, b.id AS business_id, b.name, b.phone, b.email AS business_email, b.website, u.username, u.email
                FROM business_claims c JOIN businesses b ON b.id = c.business_id JOIN users u ON u.id = c.user_id WHERE c.status = 'pending' ORDER BY c.id LIMIT 100"),
        ];
    }

    public static function decide(): array
    {
        $actor = Auth::require('moderator');
        $yes = Request::bool('approve');
        $status = $yes ? 'approved' : 'rejected';
        $id = Request::int('id');
        $type = Request::text('type');

        if ($type === 'claim') {
            $item = self::decideClaim($id, $yes);
            $what = "Your claim on {$item['name']}";
            $page = "/businesses.html?id={$item['business_id']}";
        } elseif (in_array($type, ['event', 'business', 'photo'], true)) {
            [$table, $name, $person, $page, $yours] = match ($type) {
                'event' => ['events', 'title', 'user_id', "/events.html?id=$id", 'Your event '],
                'business' => ['businesses', 'name', 'owner_id', "/businesses.html?id=$id", 'Your listing for '],
                'photo' => ['photos', 'title', 'user_id', "/gallery.html?id=$id", 'Your photo '],
            };
            $item = Db::row("SELECT t.$name AS name, u.email, u.username FROM $table t LEFT JOIN users u ON u.id = t.$person WHERE t.id = ?", [$id]);
            if (!$item || Db::run("UPDATE $table SET status = ? WHERE id = ? AND status = 'pending'", [$status, $id])->rowCount() !== 1) {
                throw new ApiError(409, 'Someone has already dealt with this one.');
            }
            $what = $yours . $item['name'];
        } else {
            throw new ApiError(422, 'Choose what to approve.');
        }
        Admin::log($actor, $yes ? 'approve' : 'reject', "$type: {$item['name']}");

        $note = Request::text('note', 500);
        $told = self::tell($item, "$what has been " . ($yes ? 'approved' : 'turned down'),
            "$what has been " . ($yes ? "approved.\n\nSee it here: " . config('base_url') . $page : 'turned down.') . ($note !== '' ? "\n\n$note" : ''));
        return ['message' => ($yes ? 'Approved.' : 'Turned down.') . ($told ? '' : ' We could not email them, so you may want to let them know.')];
    }

    private static function decideClaim(int $id, bool $yes): array
    {
        return Db::transaction(function () use ($id, $yes): array {
            $claim = Db::row("SELECT c.business_id, c.user_id, b.name, b.owner_id, u.email, u.username FROM business_claims c
                JOIN businesses b ON b.id = c.business_id JOIN users u ON u.id = c.user_id WHERE c.id = ? AND c.status = 'pending' FOR UPDATE", [$id]);
            if (!$claim) {
                throw new ApiError(409, 'Someone has already dealt with this one.');
            }
            if ($yes && $claim['owner_id'] !== null) {
                throw new ApiError(409, 'This listing already has an owner. Remove them from the listing first.');
            }
            Db::run('UPDATE business_claims SET status = ? WHERE id = ?', [$yes ? 'approved' : 'rejected', $id]);
            if ($yes) {
                Db::run('UPDATE businesses SET owner_id = ? WHERE id = ?', [$claim['user_id'], $claim['business_id']]);
            }
            return $claim;
        });
    }

    private static function tell(array $item, string $subject, string $text): bool
    {
        if (!$item['email']) {
            return true;
        }
        try {
            Mailer::send($item['email'], $subject, "Hello {$item['username']},\n\n$text");
            return true;
        } catch (ApiError) {
            return false;
        }
    }

    public static function words(): array
    {
        Auth::require('moderator');
        return ['words' => Db::all('SELECT id, word, inside FROM blocked_words ORDER BY word')];
    }

    public static function addWord(): array
    {
        $actor = Auth::require('moderator');
        $word = mb_strtolower(Request::required('word', 50));
        if (mb_strlen($word) < 3 || !preg_match('/^[\p{L}\p{N}]+$/u', $word)) {
            throw new ApiError(422, 'Enter one word of at least 3 letters.', 'word');
        }
        Db::run('INSERT INTO blocked_words (word, inside) VALUES (?, ?) ON DUPLICATE KEY UPDATE inside = VALUES(inside)', [$word, (int) Request::bool('inside')]);
        Admin::log($actor, 'word', "added $word");
        return ['message' => "Added $word."];
    }

    public static function removeWord(): array
    {
        $actor = Auth::require('moderator');
        $word = Db::row('SELECT * FROM blocked_words WHERE id = ?', [Request::int('id')]) ?? throw new ApiError(404, 'That word has already been removed.');
        Db::run('DELETE FROM blocked_words WHERE id = ?', [$word['id']]);
        Admin::log($actor, 'word', "removed {$word['word']}");
        return ['message' => "Removed {$word['word']}."];
    }
}
