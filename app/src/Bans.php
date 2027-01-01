<?php
declare(strict_types=1);

namespace App;

final class Bans
{
    /** Tidy an address; null if it isn't one. IPv4 written as IPv6 becomes plain IPv4. */
    public static function normaliseIp(string $ip): ?string
    {
        $bin = @inet_pton(trim($ip));
        if ($bin === false) {
            return null;
        }
        if (strlen($bin) === 16 && str_starts_with($bin, str_repeat("\0", 10) . "\xff\xff")) {
            $bin = substr($bin, 12);
        }
        return inet_ntop($bin);
    }

    /**
     * Tidy a ban value, or throw if it makes no sense.
     * ip: an address, or a range such as 203.0.113.0/24. A single IPv6 address is widened to
     * its /64, because one household or phone holds that whole block and changes within it.
     * email: an address, or @example.com for everyone at that domain.
     */
    public static function normalise(string $type, string $value): string
    {
        $value = mb_strtolower(trim($value));
        if ($type === 'ip') {
            [$ip, $bits] = array_pad(explode('/', $value, 2), 2, null);
            $ip = self::normaliseIp($ip);
            if ($ip === null || ($bits !== null && !ctype_digit($bits))) {
                throw new ApiError(422, 'Enter a valid IP address, or a range such as 203.0.113.0/24.', 'value');
            }
            $v6 = str_contains($ip, ':');
            $max = $v6 ? 128 : 32;
            $bits = $bits === null ? ($v6 ? 64 : 32) : (int) $bits;
            if ($bits > $max || $bits < ($v6 ? 32 : 16)) {
                throw new ApiError(422, 'That range is too wide or not valid. It would ban a huge number of people.', 'value');
            }
            return $bits === $max ? $ip : inet_ntop(self::mask(inet_pton($ip), $bits)) . "/$bits";
        }
        if ($type === 'email') {
            if (str_starts_with($value, '@')) {
                if (!filter_var('a' . $value, FILTER_VALIDATE_EMAIL)) {
                    throw new ApiError(422, 'Enter a valid email domain, such as @example.com.', 'value');
                }
                return $value;
            }
            if (!filter_var($value, FILTER_VALIDATE_EMAIL)) {
                throw new ApiError(422, 'Enter a valid email address.', 'value');
            }
            return self::canonicalEmail($value);
        }
        if ($type === 'username') {
            if (!preg_match('/^[a-z0-9_]{3,20}$/', $value)) {
                throw new ApiError(422, 'Enter a valid username.', 'value');
            }
            return $value;
        }
        throw new ApiError(422, 'Choose email, username or IP address.', 'type');
    }

    /** Remove the parts of an address people change to sign up again with the same mailbox. */
    public static function canonicalEmail(string $email): string
    {
        $email = mb_strtolower(trim($email));
        $at = strrpos($email, '@');
        $local = substr($email, 0, $at);
        $domain = substr($email, $at + 1);
        $local = explode('+', $local, 2)[0] ?: $local;
        if ($domain === 'gmail.com' || $domain === 'googlemail.com') {
            $local = str_replace('.', '', $local);
            $domain = 'gmail.com';
        }
        return "$local@$domain";
    }

    /** The active ban on this person, if any. Pass null for $ip to skip the address check. */
    public static function find(?string $username, ?string $email, ?string $ip): ?array
    {
        $where = [];
        $params = [db_time()];
        if ($username !== null) {
            $where[] = "(type = 'username' AND value = ?)";
            $params[] = mb_strtolower($username);
        }
        if ($email !== null) {
            $canonical = self::canonicalEmail($email);
            $where[] = "(type = 'email' AND value IN (?, ?))";
            array_push($params, $canonical, strrchr($canonical, '@'));
        }
        if ($where) {
            $ban = Db::row('SELECT * FROM bans WHERE (expires_at IS NULL OR expires_at > ?) AND ('
                . implode(' OR ', $where) . ') LIMIT 1', $params);
            if ($ban) {
                return $ban;
            }
        }
        if ($ip !== null) {
            $bans = Db::all("SELECT * FROM bans WHERE type = 'ip' AND (expires_at IS NULL OR expires_at > ?)", [db_time()]);
            foreach ($bans as $ban) {
                if (self::ipMatches($ip, $ban['value'])) {
                    return $ban;
                }
            }
        }
        return null;
    }

    public static function ipMatches(string $ip, string $range): bool
    {
        [$net, $bits] = array_pad(explode('/', $range, 2), 2, null);
        $a = inet_pton($ip);
        $b = inet_pton($net);
        if (strlen($a) !== strlen($b)) {
            return false;
        }
        $bits = $bits === null ? strlen($b) * 8 : (int) $bits;
        return self::mask($a, $bits) === self::mask($b, $bits);
    }

    private static function mask(string $bin, int $bits): string
    {
        $out = '';
        foreach (str_split($bin) as $i => $byte) {
            $keep = max(0, min(8, $bits - $i * 8));
            $out .= chr(ord($byte) & (0xff << (8 - $keep)) & 0xff);
        }
        return $out;
    }

    /** What a banned visitor is told. The reason is for staff and is not shown. */
    public static function error(array $ban): ApiError
    {
        $until = $ban['expires_at'] ? ' until ' . gmdate('j F Y', strtotime($ban['expires_at'] . ' UTC')) : '';
        return new ApiError(403, "You have been banned from this site$until.");
    }
}
