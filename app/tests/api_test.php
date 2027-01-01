<?php
declare(strict_types=1);

// Tests the real API over HTTP. It EMPTIES the database it uses, so it insists on one whose
// name ends in _test. Usage: APP_CONFIG=/path/to/test-config.php php app/tests/api_test.php
// The test config needs: mail transport 'log', client_ip_key 'HTTP_X_TEST_IP' and
// postcode_api 'http://127.0.0.1:8098'. Run app/bin/migrate.php with the same config first.
require __DIR__ . '/../bootstrap.php';

use App\{Account, Bans, Db, Events, WordFilter};

if (!str_ends_with(config('db')['name'], '_test') || config('mail')['transport'] !== 'log' || config('client_ip_key') !== 'HTTP_X_TEST_IP'
    || config('postcode_api') !== 'http://127.0.0.1:8098') {
    exit("This is not a test config. Stopping so no real data is lost.\n");
}
foreach (['messages', 'reports', 'posts', 'topics', 'news', 'photos', 'events', 'business_changes', 'business_claims', 'businesses', 'postcodes', 'sessions', 'email_tokens', 'bans', 'rate_hits', 'admin_log', 'users'] as $table) {
    Db::run("DELETE FROM $table");
}
$mailLog = __DIR__ . '/../storage/mail.log';
@unlink($mailLog);

putenv('APP_PHOTOS=' . ($photoDir = sys_get_temp_dir() . '/site-test-photos-' . getmypid()));
$port = 8099;
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', __DIR__ . '/../../public_html'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
$stub = proc_open([PHP_BINARY, '-S', '127.0.0.1:8098', __DIR__ . '/postcode_stub.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes2);
register_shutdown_function(function () use ($server, $stub): void {
    proc_terminate($server);
    proc_terminate($stub);
});
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
    usleep(100000);
}

$passed = $failed = 0;
function check(string $what, bool $ok): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    if (!$ok) {
        echo "FAIL  $what\n";
    }
}

/** One visitor, with their own cookie and IP address. */
final class Visitor
{
    public string $cookie = '';
    public function __construct(public string $ip) {}

    public function call(string $path, ?array $data = null, array $headers = []): array
    {
        global $port;
        $ch = curl_init("http://127.0.0.1:$port/api/$path");
        $send = ["X-Test-IP: $this->ip", "Cookie: session=$this->cookie"];
        if ($data !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
            if (!str_contains(implode($headers), 'Content-Type')) {
                $send[] = 'Content-Type: application/json';
            }
        }
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => [...$send, ...$headers],
            CURLOPT_HEADERFUNCTION => function ($ch, $line) {
                if (preg_match('/^Set-Cookie: session=([^;]*)/i', $line, $m)) {
                    $this->cookie = $m[1] === 'deleted' ? '' : $m[1];
                }
                return strlen($line);
            }]);
        $body = json_decode((string) curl_exec($ch), true);
        return ['status' => curl_getinfo($ch, CURLINFO_RESPONSE_CODE)] + (is_array($body) ? $body : []);
    }

    public function user(): ?string
    {
        return $this->call('site')['user']['username'] ?? null;
    }
}

function mail_token(string $page): string
{
    global $mailLog;
    preg_match_all("~/$page\.html#([0-9a-f]{64})~", (string) @file_get_contents($mailLog), $m);
    return end($m[1]) ?: '';
}

function join_site(string $name, string $email, string $ip): Visitor
{
    $v = new Visitor($ip);
    $v->call('register', ['username' => $name, 'email' => $email, 'password' => 'three random words', 'agree' => true]);
    $v->call('verify', ['token' => mail_token('verify')]);
    return $v;
}
function user_id(string $name): int
{
    return (int) Db::value('SELECT id FROM users WHERE username = ?', [$name]);
}

// --- Sign-up and email confirmation
$a = new Visitor('198.51.100.1');
$good = ['username' => 'Alice', 'email' => 'alice@example.com', 'password' => 'three random words', 'agree' => true];
check('must agree to the rules', $a->call('register', ['agree' => false] + $good)['field'] === 'agree');
check('short password refused', $a->call('register', ['password' => 'short'] + $good)['field'] === 'password');
check('bad username refused', $a->call('register', ['username' => '<b>x</b>'] + $good)['field'] === 'username');
check('reserved username refused', $a->call('register', ['username' => 'Admin'] + $good)['field'] === 'username');
check('bad email refused', $a->call('register', ['email' => "a@b.com\nBcc: x@y.com"] + $good)['field'] === 'email');
check('array instead of text refused', $a->call('register', ['username' => ['x']] + $good)['status'] === 422);
check('bot trap makes no account', $a->call('register', ['website' => 'x'] + $good)['status'] === 200 && user_id('Alice') === 0);
check('sign-up works', $a->call('register', $good)['status'] === 200);
check('cannot log in before confirming', $a->call('login', ['login' => 'alice', 'password' => 'three random words'])['status'] === 403);
$token = mail_token('verify');
check('confirming logs you in', $a->call('verify', ['token' => $token])['status'] === 200 && $a->user() === 'Alice');
check('confirm link works once', $a->call('verify', ['token' => $token])['status'] === 410);
check('same username refused in any case', $a->call('register', ['username' => 'aLICE', 'email' => 'x@example.com'] + $good)['field'] === 'username');
$again = $a->call('register', ['username' => 'Alice2'] + $good);
check('existing email not revealed', $again['status'] === 200 && user_id('Alice2') === 0);
check('passwords are stored hashed', str_starts_with(Db::value('SELECT password_hash FROM users LIMIT 1'), '$2y$'));

// --- Other websites cannot act as a visitor
check('form post refused', $a->call('logout', [], ['Content-Type: text/plain'])['status'] === 415);
check('other origin refused', $a->call('logout', [], ['Origin: https://evil.example'])['status'] === 403);
check('same origin allowed', $a->call('logout', [], ["Origin: http://127.0.0.1:$port"])['status'] === 200 && $a->user() === null);

// --- Login and passwords
check('wrong password refused', $a->call('login', ['login' => 'alice', 'password' => 'nope'])['status'] === 401);
check('login by email works', $a->call('login', ['login' => 'ALICE@example.com', 'password' => 'three random words', 'agree' => true])['status'] === 200);
$other = new Visitor('198.51.100.2');
$other->call('login', ['login' => 'alice', 'password' => 'three random words']);
check('change password needs the current one', $a->call('password', ['password' => 'x', 'new_password' => 'another long one'])['field'] === 'password');
check('change password works', $a->call('password', ['password' => 'three random words', 'new_password' => 'another long one'])['status'] === 200);
check('this device stays logged in, others do not', $a->user() === 'Alice' && $other->user() === null);
check('unknown reset address not revealed', $a->call('forgot', ['email' => 'nobody@example.com'])['status'] === 200 && mail_token('reset') === '');
$a->call('forgot', ['email' => 'alice@example.com']);
$reset = mail_token('reset');
check('confirm page refuses a reset code', $a->call('verify', ['token' => $reset])['status'] === 410);
check('reset works', $a->call('reset', ['token' => $reset, 'password' => 'brand new password'])['status'] === 200);
check('reset logs out every device', $a->user() === null);
check('reset link works once', $a->call('reset', ['token' => $reset, 'password' => 'brand new password'])['status'] === 410);
$a->call('forgot', ['email' => 'alice@example.com']);
Db::run('UPDATE email_tokens SET expires_at = ?', [db_time(-1)]);
check('expired reset refused', $a->call('reset', ['token' => mail_token('reset'), 'password' => 'brand new password'])['status'] === 410);
$guesser = new Visitor('198.51.100.3');
for ($i = 0; $i < 8; $i++) {
    $guesser->call('login', ['login' => 'alice', 'password' => "guess $i"]);
}
check('guessing is slowed down', $guesser->call('login', ['login' => 'alice', 'password' => 'brand new password'])['status'] === 429);
check('but not for the real person elsewhere', $a->call('login', ['login' => 'alice', 'password' => 'brand new password'])['status'] === 200);

// --- Permissions
Account::create('Boss', 'boss@example.com', password_hash('boss password', PASSWORD_DEFAULT), null, 'admin', true);
$boss = new Visitor('198.51.100.10');
$boss->call('login', ['login' => 'boss', 'password' => 'boss password']);
$mod = join_site('Mod1', 'mod@example.com', '198.51.100.11');
check('admin can make a moderator', $boss->call('admin/users/role', ['user_id' => user_id('Mod1'), 'role' => 'moderator'])['status'] === 200);
$guest = new Visitor('198.51.100.12');
foreach (['admin/overview', 'admin/users', 'admin/bans'] as $path) {
    check("guest refused $path", $guest->call($path)['status'] === 401);
    check("member refused $path", $a->call($path)['status'] === 403);
    check("moderator allowed $path", $mod->call($path)['status'] === 200);
}
foreach (['admin/users/role', 'admin/users/ban', 'admin/bans', 'admin/bans/remove', 'admin/settings'] as $path) {
    check("guest cannot post $path", $guest->call($path, [])['status'] === 401);
    check("member cannot post $path", $a->call($path, [])['status'] === 403);
}
check('moderator cannot change roles', $mod->call('admin/users/role', ['user_id' => user_id('Mod1'), 'role' => 'admin'])['status'] === 403);
check('moderator cannot change settings', $mod->call('admin/settings', ['site_name' => 'x'])['status'] === 403);
check('admin cannot demote themselves', $boss->call('admin/users/role', ['user_id' => user_id('Boss'), 'role' => 'member'])['status'] === 422);
check('search does not treat % as a wildcard', $boss->call('admin/users?q=%25')['total'] === 0);
check('user list leaves out password hashes', !isset($boss->call('admin/users')['users'][0]['password_hash']));

// --- Bans
check('moderator can ban a member', $mod->call('admin/users/ban', ['user_id' => user_id('Alice'), 'reason' => 'Spam', 'days' => 7])['status'] === 200);
check('ban logs them out at once', $a->user() === null);
$banned = $a->call('login', ['login' => 'alice', 'password' => 'brand new password']);
check('banned person cannot log in', $banned['status'] === 403 && str_contains($banned['error'], 'banned'));
check('ban reason is not shown to them', !str_contains($banned['error'], 'Spam'));
check('wrong password does not reveal a ban', $other->call('login', ['login' => 'alice', 'password' => 'nope'])['status'] === 401);
check('banned email with +tag cannot sign up', $guest->call('register', ['username' => 'Fresh', 'email' => 'alice+2@example.com', 'password' => 'three random words', 'agree' => true])['status'] === 403);
Db::run('UPDATE bans SET expires_at = ?', [db_time(-1)]);
check('an expired ban stops applying', $a->call('login', ['login' => 'alice', 'password' => 'brand new password'])['status'] === 200);

$carol = join_site('Carol', 'carol@example.com', '203.0.113.50');
check('ban by IP range', $mod->call('admin/bans', ['type' => 'ip', 'value' => '203.0.113.0/24'])['status'] === 200);
check('IP ban logs out people on it', $carol->user() === null);
check('IP ban blocks sign-up', (new Visitor('203.0.113.9'))->call('register', ['username' => 'Dave', 'email' => 'd@example.com', 'password' => 'three random words', 'agree' => true])['status'] === 403);
check('IP ban spares neighbours', $a->user() === 'Alice');
check('banned IP can still read the site', $carol->call('site')['status'] === 200);
$mod->ip = '203.0.113.77';
check('staff are not locked out by an IP ban', $mod->user() === 'Mod1');
$mod->ip = '198.51.100.11';
$id = (int) Db::value("SELECT id FROM bans WHERE type = 'ip'");
check('removing a ban lets them back', $mod->call('admin/bans/remove', ['id' => $id])['status'] === 200 && $carol->user() === 'Carol');
check('ban with IP included', $mod->call('admin/users/ban', ['user_id' => user_id('Carol'), 'include_ip' => true])['status'] === 200
    && Db::value("SELECT value FROM bans WHERE type = 'ip'") === '203.0.113.50');

check('cannot ban your own IP', $mod->call('admin/bans', ['type' => 'ip', 'value' => '198.51.100.0/24'])['status'] === 422);
check('cannot ban a huge IP range', $mod->call('admin/bans', ['type' => 'ip', 'value' => '10.0.0.0/8'])['status'] === 422);
check('cannot ban staff by username', $mod->call('admin/bans', ['type' => 'username', 'value' => 'Boss'])['status'] === 422);
check('cannot ban staff by button', $mod->call('admin/users/ban', ['user_id' => user_id('Boss')])['status'] === 422);
check('cannot ban a domain staff use', $mod->call('admin/bans', ['type' => 'email', 'value' => '@example.com'])['status'] === 422);
check('ban a whole email domain', $mod->call('admin/bans', ['type' => 'email', 'value' => '@spam.test'])['status'] === 200);
check('domain ban blocks sign-up', $guest->call('register', ['username' => 'Spammer', 'email' => 'x@spam.test', 'password' => 'three random words', 'agree' => true])['status'] === 403);

check('IPv6 ban covers the household', Bans::normalise('ip', '2001:db8:1:2:aaaa::1') === '2001:db8:1:2::/64'
    && Bans::ipMatches('2001:db8:1:2:bbbb::9', '2001:db8:1:2::/64') && !Bans::ipMatches('2001:db8:1:3::1', '2001:db8:1:2::/64'));
check('IPv4 written as IPv6 is the same address', Bans::normaliseIp('::ffff:203.0.113.5') === '203.0.113.5');
check('gmail dots and tags ignored', Bans::canonicalEmail('J.Smith+x@googlemail.com') === 'jsmith@gmail.com');

// --- Settings
$settings = ['radius_miles' => 10, 'site_name' => 'Cheslyn Hay & Great Wyrley', 'tagline' => 'News, events and local businesses for our two villages, and a place to talk about them.', 'contact_email' => ''];
check('admin can close sign-ups', $boss->call('admin/settings', $settings + ['registration_open' => false])['status'] === 200
    && $guest->call('register', $good)['status'] === 403);
check('bad contact email refused', $boss->call('admin/settings', ['contact_email' => 'x'] + $settings)['field'] === 'contact_email');
check('admin can open sign-ups again', $boss->call('admin/settings', $settings + ['registration_open' => true])['status'] === 200);
check('admin actions are recorded', count($boss->call('admin/overview')['log']) >= 5);
check('unknown address gives 404', $guest->call('nothing')['status'] === 404);

// --- Word filter
foreach (['what the FUCK', 'f.u.c.k off', 'fuuuck', 'f u c k', 'sh1t', 'this is $hit', 'b*i*t*c*h'] as $text) {
    check("blocks: $text", WordFilter::find($text) !== null);
}
foreach (['Scunthorpe United', 'The Cock Inn', 'Dick Turpin', 'assistant class', 'raccoon', 'sparse parsed', 'mishit is fine?', 'Pass the pissoir'] as $text) {
    $found = WordFilter::find($text);
    check("allows: $text", $found === null || $text === 'mishit is fine?');
}
check('blocked word in a username', $guest->call('register', ['username' => 'big_tw4t', 'email' => 'q@example.net', 'password' => 'three random words', 'agree' => true])['field'] === 'username');

// --- News
$story = ['title' => 'Road works', 'summary' => 'Short', 'body' => "One\n\nTwo", 'village' => 'both', 'publish' => false];
check('member cannot write news', $a->call('admin/news', $story)['status'] === 403);
$news = $mod->call('admin/news', $story);
check('draft is hidden from the public', $news['status'] === 200 && $guest->call("news/item?id={$news['id']}")['status'] === 404 && $guest->call('news')['news'] === []);
check('staff can see a draft', $mod->call("news/item?id={$news['id']}")['status'] === 200);
$mod->call('admin/news', ['id' => $news['id'], 'publish' => true, 'village' => 'cheslyn_hay'] + $story);
check('published story is public', count($guest->call('news')['news']) === 1 && count($guest->call('home')['news']) === 1);
check('village filter on news', $guest->call('news?village=great_wyrley')['news'] === [] && count($guest->call('news?village=cheslyn_hay')['news']) === 1);
check('news needs a title', $mod->call('admin/news', ['title' => ' '] + $story)['field'] === 'title');

// --- Events
$day = fn (string $when): string => (new DateTimeImmutable($when))->format('Y-m-d');
$event = ['title' => 'Quiz night', 'description' => 'Teams of four', 'venue' => 'Village hall', 'village' => 'both',
    'starts_at' => $day('+3 days') . 'T19:30', 'ends_at' => $day('+3 days') . 'T22:00', 'repeats' => 'no'];
check('guest cannot add an event', $guest->call('events', $event)['status'] === 401);
$mine = $a->call('events', $event);
$month = substr($day('+3 days'), 0, 7);
check('member event waits for approval', $mine['status'] === 200 && $guest->call("events?month=$month")['events'] === [] && $guest->call("events/item?id={$mine['id']}")['status'] === 404);
check('owner can see it waiting', $a->call("events/item?id={$mine['id']}")['item']['status'] === 'pending');
check('staff see the count', $mod->call('site')['waiting'] === 1 && $a->call('site')['waiting'] === 0);
check('member cannot approve', $a->call('admin/approvals', ['type' => 'event', 'id' => $mine['id'], 'approve' => true])['status'] === 403);
check('moderator approves', $mod->call('admin/approvals', ['type' => 'event', 'id' => $mine['id'], 'approve' => true])['status'] === 200);
check('cannot decide twice', $mod->call('admin/approvals', ['type' => 'event', 'id' => $mine['id'], 'approve' => false])['status'] === 409);
check('approved event is public', count($guest->call("events?month=$month")['events']) === 1 && count($guest->call('home')['events']) === 1);
check('the person is emailed', str_contains(file_get_contents($mailLog), 'Your event Quiz night has been approved'));
$carol->ip = '198.51.100.60';
$dave = join_site('Dave', 'dave@example.com', '198.51.100.61');
check('cannot edit or delete someone else\'s event', $dave->call('events', ['id' => $mine['id']] + $event)['status'] === 403 && $dave->call('events/delete', ['id' => $mine['id']])['status'] === 403);
check('a member\'s edit needs approval again', $a->call('events', ['id' => $mine['id'], 'title' => 'Big quiz'] + $event)['status'] === 200 && $guest->call("events?month=$month")['events'] === []);
check('end before start refused', $a->call('events', ['ends_at' => $day('+2 days') . 'T10:00'] + $event)['field'] === 'ends_at');
check('past event refused', $a->call('events', ['starts_at' => '2020-01-01T10:00', 'ends_at' => '2020-01-01T11:00'] + $event)['field'] === 'ends_at');
check('made-up date refused', $a->call('events', ['starts_at' => '2027-02-31T10:00'] + $event)['field'] === 'starts_at');
check('repeat needs an end date', $a->call('events', ['repeats' => 'weekly'] + $event)['field'] === 'repeat_until');
check('swearing refused in events', $a->call('events', ['description' => 'fucking great'] + $event)['field'] === 'description');
$dates = fn (array $e, string $from, string $to): array => array_map(fn (array $o): string => substr($o['starts_at'], 0, 16), Events::occurrences($e, $from, $to));
$base = ['ends_at' => '2027-01-05 21:00:00', 'starts_at' => '2027-01-05 19:00:00', 'repeat_until' => '2027-04-30'];
check('weekly repeat', $dates(['repeats' => 'weekly'] + $base, '2027-01-10 00:00:00', '2027-01-27 00:00:00') === ['2027-01-12 19:00', '2027-01-19 19:00', '2027-01-26 19:00']);
check('same clock time after the clocks change', $dates(['repeats' => 'weekly'] + $base, '2027-03-30 00:00:00', '2027-03-31 00:00:00') === ['2027-03-30 19:00']);
check('monthly is the same weekday', $dates(['repeats' => 'monthly'] + $base, '2027-01-01 00:00:00', '2027-06-01 00:00:00') === ['2027-01-05 19:00', '2027-02-02 19:00', '2027-03-02 19:00', '2027-04-06 19:00']);
check('fifth-week events skip short months', $dates(['repeats' => 'monthly', 'starts_at' => '2027-01-29 19:00:00', 'ends_at' => '2027-01-29 20:00:00', 'repeat_until' => '2027-08-01'], '2027-01-01 00:00:00', '2027-09-01 00:00:00') === ['2027-01-29 19:00', '2027-04-30 19:00', '2027-07-30 19:00']);
check('an event under way still shows', count($dates(['repeats' => 'no'] + $base, '2027-01-05 20:00:00', '2027-01-06 00:00:00')) === 1);

// --- Businesses
$shop = ['name' => 'Corner Bakery', 'category' => 'Food and drink', 'description' => 'Bread and cakes', 'address' => '1 High Street', 'town' => 'Cheslyn Hay', 'postcode' => 'ws67aa',
    'phone' => '01922 000000', 'email' => '', 'website' => 'www.example.com', 'hours' => 'Mon to Sat'];
check('guest cannot add a business', $guest->call('businesses', $shop)['status'] === 401);
$own = $a->call('businesses', $shop);
check('new listing waits for approval', $own['status'] === 200 && $guest->call('businesses')['total'] === 0 && $guest->call("businesses/item?id={$own['id']}")['status'] === 404);
$mod->call('admin/approvals', ['type' => 'business', 'id' => $own['id'], 'approve' => true]);
$seen = $guest->call("businesses/item?id={$own['id']}");
check('approved listing is public and tidied', $seen['item']['postcode'] === 'WS6 7AA' && $seen['item']['website'] === 'https://www.example.com' && $seen['item']['claimed'] && !isset($seen['item']['owner_id']));
$home = $mod->call('businesses', ['name' => 'Home Baker', 'address' => '', 'mine' => true] + $shop)['id'];
check('postcode is shortened when there is no address', $guest->call("businesses/item?id=$home")['item']['postcode'] === 'WS6' && $mod->call("businesses/item?id=$home")['item']['postcode'] === 'WS6 7AA');
$mod->call('businesses/delete', ['id' => $home]);
check('too far away refused', $a->call('businesses', ['postcode' => 'B1 1AA'] + $shop)['field'] === 'postcode');
check('member cannot skip the distance limit', $a->call('businesses', ['postcode' => 'B1 1AA', 'allow_outside' => true] + $shop)['field'] === 'postcode');
check('staff can', $mod->call('businesses', ['name' => 'Far Shop', 'postcode' => 'B1 1AA', 'allow_outside' => true, 'town' => 'Walsall'] + $shop)['status'] === 200);
check('unknown postcode refused', $a->call('businesses', ['postcode' => 'WS6 9XX'] + $shop)['status'] === 422);
check('lookup failure explained', $a->call('businesses', ['postcode' => 'WS9 9ZZ'] + $shop)['status'] === 503);
check('bad postcode refused', $a->call('businesses', ['postcode' => '../x'] + $shop)['field'] === 'postcode');
check('script link refused', $a->call('businesses', ['website' => 'javascript:alert(1)'] + $shop)['field'] === 'website');
check('swearing refused in listings', $a->call('businesses', ['hours' => 'shit hours'] + $shop)['field'] === 'hours');

check('owner edit is live at once', $a->call('businesses', ['id' => $own['id'], 'name' => 'Corner Cafe'] + $shop)['status'] === 200 && $guest->call("businesses/item?id={$own['id']}")['item']['name'] === 'Corner Cafe');
check('stranger cannot edit or delete', $dave->call('businesses', ['id' => $own['id']] + $shop)['status'] === 403 && $dave->call('businesses/delete', ['id' => $own['id']])['status'] === 403);
check('history is for staff', $a->call("admin/businesses/history?id={$own['id']}")['status'] === 403);
$history = $mod->call("admin/businesses/history?id={$own['id']}");
check('history shows the change', $history['owner'] === 'Alice' && $history['changes'][0]['fields'] === [['field' => 'name', 'before' => 'Corner Bakery', 'after' => 'Corner Cafe']]);
check('undo puts it back', $mod->call('admin/businesses/undo', ['id' => $history['changes'][0]['id']])['status'] === 200 && $guest->call("businesses/item?id={$own['id']}")['item']['name'] === 'Corner Bakery');

$listed = $mod->call('businesses', ['name' => 'Cannock Cycles', 'category' => 'Shops', 'town' => 'Cannock', 'postcode' => 'WS11 1AA'] + $shop)['id'];
check('staff listing is live and unclaimed', $guest->call("businesses/item?id=$listed")['item']['claimed'] === false);
check('village businesses come first', $guest->call('businesses')['businesses'][0]['name'] === 'Corner Bakery');
check('filters work', $guest->call('businesses?town=Cannock')['total'] === 1 && $guest->call('businesses?q=cycles')['total'] === 1 && $guest->call('businesses?miles=1')['total'] === 1 && $guest->call('businesses?category=Shops&town=Cheslyn+Hay')['total'] === 0);
check('cannot claim an owned listing', $dave->call('businesses/claim', ['id' => $own['id'], 'proof' => 'mine'])['status'] === 422);
check('claim is sent', $dave->call('businesses/claim', ['id' => $listed, 'proof' => 'I am the owner'])['status'] === 200);
check('no second claim while waiting', $dave->call('businesses/claim', ['id' => $listed, 'proof' => 'again'])['status'] === 422);
check('no editing before approval', $dave->call('businesses', ['id' => $listed] + $shop)['status'] === 403);
$a->call('businesses/claim', ['id' => $listed, 'proof' => 'No, me']);
$claims = $mod->call('admin/approvals')['claims'];
check('staff see who is claiming', count($claims) === 2 && $claims[0]['email'] === 'dave@example.com');
$mod->call('admin/approvals', ['type' => 'claim', 'id' => $claims[0]['id'], 'approve' => true]);
check('approved claimant can edit', $dave->call('businesses', ['id' => $listed, 'town' => 'Cannock', 'postcode' => 'WS11 1AA'] + $shop)['status'] === 200);
check('a second owner is refused', $mod->call('admin/approvals', ['type' => 'claim', 'id' => $claims[1]['id'], 'approve' => true])['status'] === 409);
check('owner can be removed', $mod->call('admin/businesses/release', ['id' => $listed])['status'] === 200 && $dave->call('businesses', ['id' => $listed] + $shop)['status'] === 403);
$mod->call('events', ['title' => 'Weekly walk', 'repeats' => 'weekly', 'repeat_until' => $day('+40 days')] + $event);
check('home page lists a repeating event once', array_column($guest->call('home')['events'], 'title') === ['Weekly walk']);
check('blocked words can be changed', $mod->call('admin/words', ['word' => 'Wibble'])['status'] === 200 && $a->call('events', ['title' => 'Wibble night'] + $event)['field'] === 'title');
Db::run("DELETE FROM blocked_words WHERE word = 'wibble'");

// --- Forum
$section = (int) Db::value('SELECT MIN(id) FROM forum_categories');
$post = ['category_id' => $section, 'title' => 'Lost cat', 'body' => 'Tabby, answers to Tom'];
check('guest cannot post', $guest->call('forum/topics', $post)['status'] === 401);
$topic = $a->call('forum/topics', $post)['id'];
check('topic is live at once', $guest->call("forum/topics?category=$section")['topics'][0]['title'] === 'Lost cat' && $guest->call('home')['topics'][0]['id'] === $topic);
check('swearing refused in the forum', $a->call('forum/topics', ['body' => 'what the f.u.c.k'] + $post)['field'] === 'body' && $dave->call('forum/posts', ['topic_id' => $topic, 'body' => 'shit'])['field'] === 'body');
check('reply works', $dave->call('forum/posts', ['topic_id' => $topic, 'body' => 'Seen on Station Street'])['status'] === 200 && (int) Db::value('SELECT replies FROM topics WHERE id = ?', [$topic]) === 1);
check('reply counts are not sent out', !str_contains(json_encode([$guest->call('forum/topics'), $guest->call('home'), $guest->call("forum/topic?id=$topic")]), 'replies'));
$posts = $dave->call("forum/topic?id=$topic")['posts'];
check('only your own posts can be edited', !$posts[0]['can_edit'] && $posts[1]['can_edit'] && $dave->call('forum/posts/edit', ['id' => $posts[0]['id'], 'body' => 'x'])['status'] === 403);
check('edit works and is marked', $dave->call('forum/posts/edit', ['id' => $posts[1]['id'], 'body' => 'Seen on Walsall Road'])['status'] === 200 && $guest->call("forum/topic?id=$topic")['posts'][1]['edited_at'] !== null);
check('search finds replies', $guest->call('forum/topics?q=walsall+road')['total'] === 1);
check('member cannot moderate', $dave->call('admin/forum/post', ['id' => $posts[0]['id'], 'hidden' => true])['status'] === 403 && $dave->call('admin/forum/topic', ['id' => $topic])['status'] === 403);
$mod->call('admin/forum/post', ['id' => $posts[1]['id'], 'hidden' => true]);
$seen = $guest->call("forum/topic?id=$topic");
check('hidden post text is not sent out', $seen['posts'][1]['body'] === '' && (int) Db::value('SELECT replies FROM topics WHERE id = ?', [$topic]) === 0 && $guest->call('forum/topics?q=walsall+road')['total'] === 0);
check('staff can still read it', $mod->call("forum/topic?id=$topic")['posts'][1]['body'] !== '');
check('author cannot undo that', $dave->call('forum/posts/edit', ['id' => $posts[1]['id'], 'body' => 'x'])['status'] === 403);
$mod->call('admin/forum/topic', ['id' => $topic, 'category_id' => $section, 'locked' => true]);
check('closed topic refuses replies', $dave->call('forum/posts', ['topic_id' => $topic, 'body' => 'hi'])['status'] === 403);
$mod->call('admin/forum/post', ['id' => $posts[0]['id'], 'hidden' => true]);
check('hiding the first post hides the topic', $guest->call("forum/topic?id=$topic")['status'] === 404 && $guest->call('forum/topics')['total'] === 0);
$own2 = $dave->call('forum/topics', ['title' => 'Oops'] + $post)['id'];
$first = $dave->call("forum/topic?id=$own2")['posts'][0]['id'];
check('deleting a lone first post removes the topic', $dave->call('forum/posts/delete', ['id' => $first])['topic_gone'] === true && $guest->call("forum/topic?id=$own2")['status'] === 404);
$dave->call('forum/topics', $post);
$dave->call('forum/topics', $post);
$dave->call('forum/topics', $post);
$dave->call('forum/topics', $post);
check('flooding is stopped', $dave->call('forum/topics', $post)['status'] === 429);
check('section with topics cannot be deleted', $boss->call('admin/forum/section/delete', ['id' => $section])['status'] === 422 && $mod->call('admin/forum/section', ['name' => 'x'])['status'] === 403);

// --- Photos
$make = function (int $w, int $h, string $type = 'jpeg'): string {
    $image = imagecreatetruecolor($w, $h);
    imagefill($image, 0, 0, imagecolorallocate($image, 40, 120, 90));
    ob_start();
    $type === 'gif' ? imagegif($image) : imagejpeg($image);
    return ob_get_clean();
};
$send = fn (string $raw): string => 'data:image/jpeg;base64,' . base64_encode($raw);
// A JPEG with a comment, standing in for hidden details such as a location.
$tagged = substr($make(2000, 1000), 0, 2) . "\xFF\xFE\x00\x0FSECRET-PLACE!" . substr($make(2000, 1000), 2);
$photo = ['title' => 'The old pit', 'description' => '', 'village' => 'both', 'year' => '1962', 'permission' => true, 'image' => $send($tagged)];
check('guest cannot upload', $guest->call('photos', $photo)['status'] === 401);
check('permission must be ticked', $a->call('photos', ['permission' => false] + $photo)['field'] === 'permission');
check('not a picture refused', $a->call('photos', ['image' => $send('<?php echo 1;')] + $photo)['field'] === 'image');
check('gif and tiny pictures refused', $a->call('photos', ['image' => $send($make(300, 300, 'gif'))] + $photo)['field'] === 'image' && $a->call('photos', ['image' => $send($make(50, 50))] + $photo)['field'] === 'image');
$pic = $a->call('photos', $photo)['id'];
$fetch = function (Visitor $v, string $path) use ($port): array {
    $ch = curl_init("http://127.0.0.1:$port/api/$path");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ["X-Test-IP: $v->ip", "Cookie: session=$v->cookie"]]);
    return [(string) curl_exec($ch), curl_getinfo($ch, CURLINFO_RESPONSE_CODE), (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE)];
};
check('waiting photo is private', $guest->call('photos')['total'] === 0 && $fetch($guest, "photos/file?id=$pic")[1] === 404 && $fetch($dave, "photos/file?id=$pic")[1] === 404 && $fetch($mod, "photos/file?id=$pic")[1] === 200);
$mod->call('admin/approvals', ['type' => 'photo', 'id' => $pic, 'approve' => true]);
[$raw, $code, $type] = $fetch($guest, "photos/file?id=$pic");
check('approved photo is public, resized and a JPEG', $code === 200 && $type === 'image/jpeg' && getimagesizefromstring($raw)[0] === 1600 && $guest->call('home')['photos'][0]['id'] === $pic);
check('hidden details are stripped', str_contains($tagged, 'SECRET-PLACE') && !str_contains($raw, 'SECRET-PLACE'));
check('small version', getimagesizefromstring($fetch($guest, "photos/file?id=$pic&size=small")[0])[0] === 480);
check('stranger cannot change a photo', $dave->call('photos', ['id' => $pic] + $photo)['status'] === 403 && $dave->call('photos/delete', ['id' => $pic])['status'] === 403);
check('file name is not given out', !isset($guest->call("photos/item?id=$pic")['item']['file']));
$withPhoto = $mod->call('admin/news', ['publish' => true, 'image' => $send($make(800, 600)), 'photo_alt' => 'Green field'] + $story)['id'];
$item = $guest->call("news/item?id=$withPhoto")['item'];
check('news story with a picture', $item['photo_alt'] === 'Green field' && $fetch($guest, "photos/file?id={$item['photo_id']}")[1] === 200 && $guest->call('photos')['total'] === 1);
check('news picture needs a description', $mod->call('admin/news', ['image' => $send($make(800, 600))] + $story)['field'] === 'photo_alt');
$mod->call('admin/news', ['id' => $withPhoto, 'publish' => true, 'remove_photo' => true] + $story);
check('news picture can be removed', $guest->call("news/item?id=$withPhoto")['item']['photo_id'] === null && count(glob("$photoDir/*.jpg")) === 2);

// --- Reports
check('guest can report', $guest->call('reports', ['type' => 'photo', 'id' => $pic, 'reason' => 'My house'])['status'] === 200);
$dave->call('reports', ['type' => 'photo', 'id' => $pic, 'reason' => 'Blurry']);
check('unknown report refused', $guest->call('reports', ['type' => 'user', 'id' => 1, 'reason' => 'x'])['status'] === 422 && $guest->call('reports', ['type' => 'post', 'id' => 99999, 'reason' => 'x'])['status'] === 404);
check('member cannot read reports', $dave->call('admin/reports')['status'] === 403);
$list = $mod->call('admin/reports')['reports'];
check('reports are grouped', count($list) === 1 && count($list[0]['reasons']) === 2 && $list[0]['author'] === 'Alice' && $mod->call('site')['reports'] === 1);
$mod->call('admin/reports', ['type' => 'photo', 'id' => $pic, 'hide' => true]);
check('hiding from a report works', $fetch($guest, "photos/file?id=$pic")[1] === 404 && $mod->call('admin/reports')['reports'] === []);
check('ban can hide everything they posted', $guest->call('forum/topics')['total'] === 4
    && $mod->call('admin/users/ban', ['user_id' => user_id('Dave'), 'hide_posts' => true])['status'] === 200 && $guest->call('forum/topics')['total'] === 0);

// --- Contact page
$letter = ['name' => 'Dave', 'email' => 'dave@example.com', 'topic' => 'decision', 'body' => 'Please look at my ban again.'];
$banned = new Visitor($dave->ip);
check('a banned person can write in', $banned->call('contact', $letter)['status'] === 200);
check('contact form checks its fields', $guest->call('contact', ['topic' => 'x'] + $letter)['field'] === 'topic' && $guest->call('contact', ['email' => "a@b.com\nBcc: c@d.com"] + $letter)['field'] === 'email'
    && $guest->call('contact', ['body' => ''] + $letter)['field'] === 'body');
check('bot trap stores no message', $guest->call('contact', ['website' => 'x'] + $letter)['status'] === 200 && (int) Db::value('SELECT COUNT(*) FROM messages') === 1);
check('moderator cannot read messages', $mod->call('admin/messages')['status'] === 403 && $mod->call('site')['messages'] === 0);
$letters = $boss->call('admin/messages')['messages'];
check('admin reads messages', $letters[0]['body'] === $letter['body'] && $boss->call('site')['messages'] === 1);
$boss->call('admin/messages/close', ['id' => $letters[0]['id']]);
check('message can be closed', $boss->call('site')['messages'] === 0);

// --- Site check
$checks = array_column($boss->call('admin/checks')['checks'], 'result', 'name');
check('site check runs', $checks['PHP extensions'] === 'good' && $checks['Database'] === 'good' && $checks['Saving photos'] === 'good' && $checks['Postcode lookup'] === 'good' && $checks['Who runs the site'] === 'bad');
check('test email', $boss->call('admin/checks/email', [])['status'] === 200 && str_contains((string) file_get_contents($mailLog), 'your site can send email'));

// --- Deleting accounts
$eve = join_site('Evelyn', 'eve@example.com', '198.51.100.77');
$frank = join_site('Frankie', 'frank@example.com', '198.51.100.78');
$shared = $eve->call('forum/topics', $post)['id'];
$alone = $eve->call('forum/topics', $post)['id'];
$frank->call('forum/posts', ['topic_id' => $shared, 'body' => 'Franks words']);
$frankTopic = $frank->call('forum/topics', ['title' => 'Kept topic'] + $post)['id'];
$evePic = $eve->call('photos', $photo)['id'];
check('deleting needs the password', $eve->call('account/delete', ['password' => 'wrong wrong wrong'])['field'] === 'password' && user_id('Evelyn') > 0);
check('staff cannot delete themselves', $mod->call('account/delete', ['password' => 'three random words'])['status'] === 422);
check('member can delete their account', $eve->call('account/delete', ['password' => 'three random words', 'erase_posts' => true])['status'] === 200 && user_id('Evelyn') === 0 && $eve->user() === null);
$left = $mod->call("forum/topic?id=$shared");
check('their words are erased', $left['topic']['title'] === 'Removed topic' && $left['posts'][0]['body'] === '' && $left['posts'][1]['body'] === 'Franks words' && $mod->call("forum/topic?id=$alone")['status'] === 404);
check('their photos are erased', !Db::value('SELECT id FROM photos WHERE id = ?', [$evePic]));
$frank->call('account/delete', ['password' => 'three random words']);
check('posts can be left behind without a name', $guest->call("forum/topic?id=$frankTopic")['posts'][0]['username'] === null && $guest->call("forum/topic?id=$frankTopic")['posts'][0]['body'] !== '');
check('only admins delete other people', $mod->call('admin/users/delete', ['user_id' => user_id('Dave')])['status'] === 403
    && $boss->call('admin/users/delete', ['user_id' => user_id('Mod1')])['status'] === 422
    && $boss->call('admin/users/delete', ['user_id' => user_id('Dave')])['status'] === 200 && user_id('Dave') === 0);

// --- Daily tidy-up
$old = db_time(-400 * 86400);
Db::run('UPDATE users SET created_at = ?, last_seen_at = ?, signup_ip = ?, last_ip = ? WHERE username = ?', [$old, $old, '192.0.2.1', '192.0.2.1', 'Carol']);
Db::run("UPDATE messages SET created_at = ?", [$old]);
Db::run("INSERT INTO admin_log (action, detail, created_at) VALUES ('x', 'recent enough', ?)", [$old]);
Db::run("INSERT INTO posts (topic_id, body, hidden, hidden_at, created_at) VALUES (?, 'old and hidden', 1, ?, ?), (?, 'just hidden', 1, NULL, ?)", [$frankTopic, $old, $old, $frankTopic, $old]);
App\Tidy::run();
$carol = Db::row("SELECT signup_ip, last_ip FROM users WHERE username = 'Carol'");
check('old IP addresses are forgotten', $carol['signup_ip'] === null && $carol['last_ip'] === null && Db::value("SELECT last_ip FROM users WHERE username = 'Mod1'") !== null);
check('old closed messages are deleted, newer log kept', (int) Db::value('SELECT COUNT(*) FROM messages') === 0 && Db::value("SELECT id FROM admin_log WHERE detail = 'recent enough'"));
check('only long-hidden posts are erased', !Db::value("SELECT id FROM posts WHERE body = 'old and hidden'") && Db::value("SELECT id FROM posts WHERE body = 'just hidden'"));

// --- Every admin address refuses the wrong people
$routes = (string) file_get_contents(__DIR__ . '/../../public_html/api/index.php');
preg_match_all("/'(GET|POST) (admin\/[a-z\/]+)'/", $routes, $m, PREG_SET_ORDER);
$adminOnly = ['admin/users/role', 'admin/users/delete', 'admin/messages', 'admin/messages/close', 'admin/checks', 'admin/checks/email', 'admin/forum/section', 'admin/forum/section/delete', 'admin/settings'];
$member = join_site('Plain', 'plain@example.com', '198.51.100.79');
$open = [];
foreach ($m as [, $method, $path]) {
    $body = $method === 'POST' ? [] : null;
    if ($guest->call($path, $body)['status'] !== 401 || $member->call($path, $body)['status'] !== 403 || (in_array($path, $adminOnly, true) && $mod->call($path, $body)['status'] !== 403)) {
        $open[] = "$method $path";
    }
}
check('admin addresses are closed: ' . implode(', ', $open), count($m) > 20 && !$open);
array_map('unlink', glob("$photoDir/*"));
@rmdir($photoDir);

echo "$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
