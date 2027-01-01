<?php
declare(strict_types=1);

// Tests the real API over HTTP. It EMPTIES the database it uses, so it insists on one whose
// name ends in _test. Usage: APP_CONFIG=/path/to/test-config.php php app/tests/api_test.php
// The test config needs: mail transport 'log' and client_ip_key 'HTTP_X_TEST_IP'.
require __DIR__ . '/../bootstrap.php';

use App\{Account, Bans, Db};

if (!str_ends_with(config('db')['name'], '_test') || config('mail')['transport'] !== 'log' || config('client_ip_key') !== 'HTTP_X_TEST_IP') {
    exit("This is not a test config. Stopping so no real data is lost.\n");
}
foreach (['sessions', 'email_tokens', 'bans', 'rate_hits', 'admin_log', 'users'] as $table) {
    Db::run("DELETE FROM $table");
}
$mailLog = __DIR__ . '/../storage/mail.log';
@unlink($mailLog);

$port = 8099;
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', __DIR__ . '/../../public_html'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
register_shutdown_function(fn () => proc_terminate($server));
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
    $v->call('register', ['username' => $name, 'email' => $email, 'password' => 'three random words']);
    $v->call('verify', ['token' => mail_token('verify')]);
    return $v;
}
function user_id(string $name): int
{
    return (int) Db::value('SELECT id FROM users WHERE username = ?', [$name]);
}

// --- Sign-up and email confirmation
$a = new Visitor('198.51.100.1');
$good = ['username' => 'Alice', 'email' => 'alice@example.com', 'password' => 'three random words'];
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
check('login by email works', $a->call('login', ['login' => 'ALICE@example.com', 'password' => 'three random words'])['status'] === 200);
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
check('banned email with +tag cannot sign up', $guest->call('register', ['username' => 'Fresh', 'email' => 'alice+2@example.com', 'password' => 'three random words'])['status'] === 403);
Db::run('UPDATE bans SET expires_at = ?', [db_time(-1)]);
check('an expired ban stops applying', $a->call('login', ['login' => 'alice', 'password' => 'brand new password'])['status'] === 200);

$carol = join_site('Carol', 'carol@example.com', '203.0.113.50');
check('ban by IP range', $mod->call('admin/bans', ['type' => 'ip', 'value' => '203.0.113.0/24'])['status'] === 200);
check('IP ban logs out people on it', $carol->user() === null);
check('IP ban blocks sign-up', (new Visitor('203.0.113.9'))->call('register', ['username' => 'Dave', 'email' => 'd@example.com', 'password' => 'three random words'])['status'] === 403);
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
check('domain ban blocks sign-up', $guest->call('register', ['username' => 'Spammer', 'email' => 'x@spam.test', 'password' => 'three random words'])['status'] === 403);

check('IPv6 ban covers the household', Bans::normalise('ip', '2001:db8:1:2:aaaa::1') === '2001:db8:1:2::/64'
    && Bans::ipMatches('2001:db8:1:2:bbbb::9', '2001:db8:1:2::/64') && !Bans::ipMatches('2001:db8:1:3::1', '2001:db8:1:2::/64'));
check('IPv4 written as IPv6 is the same address', Bans::normaliseIp('::ffff:203.0.113.5') === '203.0.113.5');
check('gmail dots and tags ignored', Bans::canonicalEmail('J.Smith+x@googlemail.com') === 'jsmith@gmail.com');

// --- Settings
$settings = ['site_name' => 'Cheslyn Hay & Great Wyrley', 'tagline' => 'News, events and local businesses for our two villages, and a place to talk about them.', 'contact_email' => ''];
check('admin can close sign-ups', $boss->call('admin/settings', $settings + ['registration_open' => false])['status'] === 200
    && $guest->call('register', $good)['status'] === 403);
check('bad contact email refused', $boss->call('admin/settings', ['contact_email' => 'x'] + $settings)['field'] === 'contact_email');
check('admin can open sign-ups again', $boss->call('admin/settings', $settings + ['registration_open' => true])['status'] === 200);
check('admin actions are recorded', count($boss->call('admin/overview')['log']) >= 5);
check('unknown address gives 404', $guest->call('nothing')['status'] === 404);

echo "$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
