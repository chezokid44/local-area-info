<?php
declare(strict_types=1);

namespace App;

final class Request
{
    private static ?array $body = null;

    public static function method(): string
    {
        return $_SERVER['REQUEST_METHOD'] ?? 'GET';
    }

    /** The visitor's address in one normal form, so the same address always compares equal. */
    public static function ip(): string
    {
        $key = config('client_ip_key') ?: 'REMOTE_ADDR';
        return Bans::normaliseIp((string) ($_SERVER[$key] ?? '')) ?? '0.0.0.0';
    }

    /**
     * Stop other websites from submitting changes as a signed-in visitor. Browsers only let
     * another site send a JSON content type after a CORS check, which this API never allows.
     */
    public static function assertSameSite(): void
    {
        $type = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0]));
        if ($type !== 'application/json') {
            throw new ApiError(415, 'Requests must be sent as JSON.');
        }
        $site = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'same-origin';
        $origin = $_SERVER['HTTP_ORIGIN'] ?? null;
        $sameHost = $origin === null
            || preg_replace('#^https?://#', '', $origin) === ($_SERVER['HTTP_HOST'] ?? '');
        if ($site !== 'same-origin' || !$sameHost) {
            throw new ApiError(403, 'This request came from another website.');
        }
    }

    private static function body(): array
    {
        if (self::$body === null) {
            $data = json_decode((string) file_get_contents('php://input'), true);
            self::$body = is_array($data) ? $data : [];
        }
        return self::$body;
    }

    /** A text field from the JSON body, trimmed. Anything that isn't text counts as empty. */
    public static function text(string $name, int $max = 255, bool $trim = true): string
    {
        $value = self::body()[$name] ?? '';
        $value = is_string($value) ? $value : '';
        if (!mb_check_encoding($value, 'UTF-8')) {
            throw new ApiError(422, 'That contains characters we cannot read.', $name);
        }
        $value = $trim ? trim($value) : $value;
        if (mb_strlen($value) > $max) {
            throw new ApiError(422, "Please keep this under $max characters.", $name);
        }
        return $value;
    }

    /** A text field that has to be filled in. */
    public static function required(string $name, int $max = 255): string
    {
        $value = self::text($name, $max);
        return $value !== '' ? $value : throw new ApiError(422, 'Please fill this in.', $name);
    }

    public static function page(): int
    {
        return min(100000, max(1, (int) self::query('page')));
    }

    public static function int(string $name): int
    {
        $value = self::body()[$name] ?? 0;
        return is_numeric($value) ? (int) $value : 0;
    }

    public static function bool(string $name): bool
    {
        return (self::body()[$name] ?? false) === true;
    }

    public static function query(string $name): string
    {
        $value = $_GET[$name] ?? '';
        return is_string($value) && mb_check_encoding($value, 'UTF-8') ? trim(mb_substr($value, 0, 190)) : '';
    }
}
