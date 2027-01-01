<?php
declare(strict_types=1);

namespace App;

/** Admin > Site check: does the hosting do everything the site needs? */
final class Checks
{
    public static function index(): array
    {
        Auth::require('admin');
        $checks = [];
        $add = function (string $name, string $result, string $detail) use (&$checks): void {
            $checks[] = ['name' => $name, 'result' => $result, 'detail' => $detail];
        };

        $add('PHP version', PHP_VERSION_ID >= 80300 ? 'good' : 'bad', 'This is PHP ' . PHP_VERSION . (PHP_VERSION_ID >= 80300 ? '.' : '. Choose 8.4 in your hosting panel.'));

        $missing = array_values(array_filter(['pdo_mysql', 'mbstring', 'curl', 'gd'], fn (string $e): bool => !extension_loaded($e)));
        $add('PHP extensions', $missing ? 'bad' : 'good', $missing ? 'Turn on: ' . implode(', ', $missing) . '.' : 'Everything needed is turned on.');
        if (extension_loaded('gd')) {
            $gd = gd_info();
            $formats = array_keys(array_filter(['JPEG' => $gd['JPEG Support'] ?? false, 'PNG' => $gd['PNG Support'] ?? false, 'WebP' => $gd['WebP Support'] ?? false]));
            $add('Picture formats', count($formats) === 3 ? 'good' : (in_array('JPEG', $formats, true) ? 'warn' : 'bad'), 'Can read: ' . implode(', ', $formats) . '.');
        }

        $waiting = count(Migrator::pending());
        $add('Database', $waiting ? 'bad' : 'good', $waiting ? 'The database needs updating. Open /install.php.' : 'Up to date, version ' . Db::value('SELECT VERSION()') . '.');

        $base = (string) config('base_url');
        $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
        $sameHost = strtolower((string) preg_replace('#^https?://#', '', $base)) === $host;
        $secure = str_starts_with($base, 'https://');
        $add('Site address', $sameHost && $secure ? 'good' : 'warn', match (true) {
            !$sameHost => "Links in emails go to $base, but you are visiting $host. If that is not right, change base_url in app/config.php.",
            !$secure => "$base does not use https. Turn on the free SSL certificate, then change base_url in app/config.php.",
            default => "$base is right, and secure.",
        });

        $root = realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? '')) ?: '';
        $app = (string) realpath(__DIR__ . '/..');
        $inside = $root !== '' && str_starts_with("$app/", "$root/");
        $add('Private files', $inside ? 'bad' : 'good', $inside ? 'The app folder is inside the public folder. Move it beside public_html, not inside it.' : 'The app folder is outside the public folder.');

        $folder = Photos::folder();
        $file = $folder . 'check-' . bin2hex(random_bytes(6));
        $saved = (is_dir($folder) || @mkdir($folder, 0700, true)) && @file_put_contents($file, 'ok') === 2;
        @unlink($file);
        $add('Saving photos', $saved ? 'good' : 'bad', $saved ? 'The photos folder can be written to.' : 'The site cannot write to app/storage/photos. Set the permissions of app/storage to 755.');

        $post = ini_parse_quantity((string) ini_get('post_max_size'));
        $memory = ini_parse_quantity((string) ini_get('memory_limit'));
        $room = ($post <= 0 || $post >= 8 << 20) && ($memory < 0 || $memory >= 128 << 20);
        $add('Upload limits', $room ? 'good' : 'warn', 'Uploads up to ' . ini_get('post_max_size') . ', memory ' . ini_get('memory_limit') . '.' . ($room ? '' : ' Set post_max_size to at least 8M and memory_limit to at least 128M.'));

        try {
            Places::test();
            $add('Postcode lookup', 'good', 'Working.');
        } catch (\Throwable) {
            $add('Postcode lookup', 'bad', 'We could not reach api.postcodes.io, so businesses cannot be added. Ask your host if outgoing connections are blocked.');
        }

        $hops = array_filter(['HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP'], fn (string $key): bool => !empty($_SERVER[$key]));
        $ip = Request::ip();
        $private = !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        $add('Visitor addresses', $private || ($hops && !config('client_ip_key')) ? 'warn' : 'good',
            "You appear as $ip. Compare this with a \"what is my IP\" website. If they differ, IP bans would hit the wrong people."
            . ($hops ? ' Your host also sends: ' . implode(', ', array_map(fn (string $key): string => "$key = " . mb_substr((string) $_SERVER[$key], 0, 100), $hops)) . '.' : ''));

        $mail = config('mail');
        $domain = strtolower(substr((string) strrchr($mail['from'], '@'), 1));
        $site = (string) preg_replace(['#^https?://(www\.)?#', '#[:/].*$#'], '', strtolower($base));
        $add('Email settings', $mail['transport'] === 'mail' && $domain === $site ? 'good' : 'warn', match (true) {
            $mail['transport'] !== 'mail' => 'Email is only being written to a file, not sent.',
            $domain !== $site => "Email comes from {$mail['from']}, which does not match $site. It is more likely to be treated as spam.",
            default => "Email comes from {$mail['from']}. Send yourself a test below.",
        });

        $who = Settings::get('operator_name') !== '';
        $contact = Settings::get('contact_email') !== '';
        $add('Who runs the site', $who && $contact ? 'good' : 'bad', $who && $contact ? 'Your name and contact email are filled in.' : 'Fill in who runs the site and the contact email in Settings. The privacy page needs both.');
        return ['checks' => $checks];
    }

    public static function email(): array
    {
        $user = Auth::require('admin');
        RateLimit::checkAndHit('test-email', (string) $user['id'], 10, 3600);
        Mailer::send($user['email'], 'Test email', "Hello {$user['username']},\n\nIf you are reading this, your site can send email.\n\nIf it landed in spam, check the SPF and DKIM settings for your domain in your hosting panel.");
        return ['message' => "Sent to {$user['email']}. Check that it arrives, and look in spam too."];
    }
}
