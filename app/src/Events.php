<?php
declare(strict_types=1);

namespace App;

use DateTimeImmutable;
use DateTimeZone;

/** The events calendar. Anyone with an account can suggest an event; staff approve it. */
final class Events
{
    private const FIELDS = 'id, title, description, venue, village, starts_at, ends_at, repeats, repeat_until';

    /** The time now in the villages, in the form events are stored. */
    public static function localNow(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('Europe/London')))->format('Y-m-d H:i:s');
    }

    /**
     * The start of each time an event happens, between two local times.
     * Monthly means the same weekday of the month, such as every first Tuesday.
     */
    public static function occurrences(array $event, string $from, string $to): array
    {
        $start = new DateTimeImmutable($event['starts_at']);
        $length = (new DateTimeImmutable($event['ends_at']))->getTimestamp() - $start->getTimestamp();
        $last = $event['repeats'] === 'no' ? $event['starts_at'] : $event['repeat_until'] . ' 23:59:59';
        $nth = intdiv((int) $start->format('j') - 1, 7) + 1;
        $names = [1 => 'first', 'second', 'third', 'fourth', 'fifth'];
        $found = [];
        for ($i = 0; $i < 500; $i++) {
            $at = match ($event['repeats']) {
                'no' => $start,
                'weekly' => $start->modify("+$i weeks"),
                'fortnightly' => $start->modify('+' . $i * 2 . ' weeks'),
                'monthly' => $start->modify('first day of this month')->modify("+$i months")
                    ->modify("{$names[$nth]} {$start->format('l')} of this month")->setTime((int) $start->format('H'), (int) $start->format('i')),
            };
            $begins = $at->format('Y-m-d H:i:s');
            if ($begins > $last || $begins >= $to) {
                break;
            }
            // Months without a fifth Friday, say, roll into the next month: leave those out.
            $skipped = $event['repeats'] === 'monthly' && intdiv((int) $at->format('j') - 1, 7) + 1 !== $nth;
            $ends = $at->modify("+$length seconds")->format('Y-m-d H:i:s');
            if (!$skipped && $ends > $from) {
                $found[] = ['starts_at' => $begins, 'ends_at' => $ends] + $event;
            }
            if ($event['repeats'] === 'no') {
                break;
            }
        }
        return $found;
    }

    /** Approved events between two local times, in order, with repeats filled in. */
    public static function between(string $from, string $to, string $village = ''): array
    {
        $sql = 'SELECT ' . self::FIELDS . " FROM events WHERE status = 'approved' AND starts_at < ? AND (ends_at > ? OR repeat_until >= ?)";
        $params = [$to, $from, substr($from, 0, 10)];
        if (in_array($village, ['cheslyn_hay', 'great_wyrley'], true)) {
            $sql .= " AND village IN ('both', ?)";
            $params[] = $village;
        }
        $all = [];
        foreach (Db::all($sql, $params) as $event) {
            unset($event['description']);
            array_push($all, ...self::occurrences($event, $from, $to));
        }
        usort($all, fn (array $a, array $b): int => [$a['starts_at'], $a['title']] <=> [$b['starts_at'], $b['title']]);
        return $all;
    }

    /** The next events, each listed once however often it repeats. */
    public static function upcoming(int $limit): array
    {
        $now = self::localNow();
        $once = [];
        foreach (self::between($now, date('Y-m-d H:i:s', strtotime("$now +90 days"))) as $event) {
            $once[$event['id']] ??= $event;
        }
        return array_slice(array_values($once), 0, $limit);
    }

    /** One month of events, for the calendar. */
    public static function month(): array
    {
        $month = Request::query('month') ?: substr(self::localNow(), 0, 7);
        if (!preg_match('/^20\d\d-(0[1-9]|1[0-2])$/', $month)) {
            throw new ApiError(422, 'That is not a month.');
        }
        $next = (new DateTimeImmutable("$month-01"))->modify('+1 month')->format('Y-m-d 00:00:00');
        return ['month' => $month, 'today' => substr(self::localNow(), 0, 10), 'events' => self::between("$month-01 00:00:00", $next, Request::query('village'))];
    }

    private static function find(int $id): array
    {
        return Db::row('SELECT * FROM events WHERE id = ?', [$id]) ?? throw new ApiError(404, 'We can\'t find that event.');
    }

    private static function canEdit(array $event, ?array $user): bool
    {
        return $user && (Auth::isStaff($user) || $event['user_id'] === $user['id']);
    }

    public static function item(): array
    {
        $event = self::find((int) Request::query('id'));
        $canEdit = self::canEdit($event, Auth::user());
        if ($event['status'] !== 'approved' && !$canEdit) {
            throw new ApiError(404, 'We can\'t find that event.');
        }
        $now = self::localNow();
        $dates = self::occurrences($event, $now, date('Y-m-d H:i:s', strtotime("$now +1 year")));
        unset($event['user_id']);
        return ['item' => $event, 'can_edit' => $canEdit,
            'next' => array_map(fn (array $d): array => ['starts_at' => $d['starts_at'], 'ends_at' => $d['ends_at']], array_slice($dates, 0, 6))];
    }

    public static function mine(): array
    {
        $user = Auth::require();
        return ['events' => Db::all('SELECT id, title, starts_at, repeats, status FROM events WHERE user_id = ? ORDER BY id DESC LIMIT 100', [$user['id']])];
    }

    private static function dateTime(string $field): DateTimeImmutable
    {
        $value = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', Request::text($field));
        if (!$value || $value->format('Y-m-d\TH:i') !== Request::text($field)) {
            throw new ApiError(422, 'Enter a date and time.', $field);
        }
        return $value;
    }

    public static function save(): array
    {
        $user = Auth::require();
        $staff = Auth::isStaff($user);
        $id = Request::int('id');
        $old = $id ? self::find($id) : null;
        if ($old && !self::canEdit($old, $user)) {
            throw new ApiError(403, 'You can only change your own events.');
        }
        $title = Request::required('title', 120);
        $description = Request::required('description', 5000);
        $venue = Request::required('venue', 190);
        $village = Places::village(Request::text('village'));
        $start = self::dateTime('starts_at');
        $end = self::dateTime('ends_at');
        $days = ($end->getTimestamp() - $start->getTimestamp()) / 86400;
        if ($days <= 0 || $days > 31) {
            throw new ApiError(422, $days <= 0 ? 'This needs to be after the start.' : 'An event can last up to 31 days.', 'ends_at');
        }
        $repeats = Request::text('repeats') ?: 'no';
        $until = null;
        if ($repeats !== 'no') {
            if (!in_array($repeats, ['weekly', 'fortnightly', 'monthly'], true)) {
                throw new ApiError(422, 'Choose how often it repeats.', 'repeats');
            }
            if ($days > 6) {
                throw new ApiError(422, 'An event this long can\'t repeat.', 'repeats');
            }
            $until = DateTimeImmutable::createFromFormat('!Y-m-d', Request::text('repeat_until'));
            if (!$until || $until < $start->setTime(0, 0) || $until > $start->modify('+1 year')) {
                throw new ApiError(422, 'Choose the last date, up to a year after the first.', 'repeat_until');
            }
        }
        if (($until ? $until->format('Y-m-d 23:59:59') : $end->format('Y-m-d H:i:s')) < self::localNow()) {
            throw new ApiError(422, 'This is in the past.', $until ? 'repeat_until' : 'ends_at');
        }
        WordFilter::check(['title' => $title, 'description' => $description, 'venue' => $venue]);

        $status = $staff ? ($old && $old['status'] === 'pending' ? 'pending' : 'approved') : 'pending';
        $values = [$title, $description, $venue, $village, $start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s'), $repeats, $until?->format('Y-m-d'), $status, db_time()];
        if ($old) {
            Db::run('UPDATE events SET title = ?, description = ?, venue = ?, village = ?, starts_at = ?, ends_at = ?, repeats = ?, repeat_until = ?, status = ?, updated_at = ? WHERE id = ?', [...$values, $id]);
        } else {
            $staff || RateLimit::checkAndHit('submit', (string) $user['id'], 20, 3600);
            Db::run('INSERT INTO events (title, description, venue, village, starts_at, ends_at, repeats, repeat_until, status, updated_at, user_id, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [...$values, $user['id'], db_time()]);
            $id = (int) Db::pdo()->lastInsertId();
        }
        $staff && Admin::log($user, 'event', $title);
        return ['id' => $id, 'message' => $status === 'approved' ? 'Saved. It is on the calendar now.' : 'Thank you. It will appear on the calendar once it has been approved.'];
    }

    public static function delete(): array
    {
        $user = Auth::require();
        $event = self::find(Request::int('id'));
        if (!self::canEdit($event, $user)) {
            throw new ApiError(403, 'You can only delete your own events.');
        }
        Db::run('DELETE FROM events WHERE id = ?', [$event['id']]);
        Auth::isStaff($user) && Admin::log($user, 'delete', "event {$event['title']}");
        return ['message' => 'Event deleted.'];
    }
}
