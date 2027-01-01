<?php
declare(strict_types=1);

// The page behind public_html/install.php.
require_once __DIR__ . '/bootstrap.php';

use App\{Account, ApiError, Db, Mailer, Migrator};

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex');

$codeFile = __DIR__ . '/storage/install-code.txt';
$errors = [];

function h(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function posted(string $name, bool $trim = true): string
{
    $value = $_POST[$name] ?? '';
    $value = is_string($value) && mb_check_encoding($value, 'UTF-8') ? mb_substr($value, 0, 300) : '';
    return $trim ? trim($value) : $value;
}

function page(string $title, string $body): never
{
    echo '<!DOCTYPE html><html lang="en-GB"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="color-scheme" content="light dark">'
        . '<meta name="robots" content="noindex"><title>' . h($title) . '</title><link rel="icon" href="/assets/icon.svg"><link rel="stylesheet" href="/assets/site.css"></head>'
        . '<body><main class="panel-page"><div class="panel wide"><h1>' . h($title) . "</h1>$body</div></main></body></html>";
    exit;
}

function field(string $name, string $label, string $hint = '', string $type = 'text', string $default = '', string $more = ''): string
{
    global $errors;
    $value = $type === 'password' ? '' : ($_POST ? posted($name) : $default);
    $error = $errors[$name] ?? '';
    return '<label>' . h($label) . ($hint !== '' ? ' <small>' . h($hint) . '</small>' : '')
        . "<input id=\"$name\" name=\"$name\" type=\"$type\" value=\"" . h($value) . '" required ' . $more
        . ($error !== '' ? " aria-invalid=\"true\" aria-describedby=\"error-$name\"" : '') . '>'
        . ($error !== '' ? "<span class=\"error\" id=\"error-$name\">" . h($error) . '</span>' : '') . '</label>';
}

/** Make the code file if it isn't there, and return the code. */
function install_code(string $file): string
{
    $dir = dirname($file);
    if (!is_file($file)) {
        $code = bin2hex(random_bytes(12));
        if ((!is_dir($dir) && !@mkdir($dir, 0700, true)) || @file_put_contents($file, "$code\n", LOCK_EX) === false) {
            page('One thing to fix first', '<p class="notice bad">The site cannot write to its own <strong>app</strong> folder. In your File Manager, set the permissions of the <strong>app</strong> folder to 755, then reload this page.</p>');
        }
        @chmod($file, 0600);
    }
    $code = trim((string) file_get_contents($file));
    // An emptied file must never mean "no code needed".
    if (strlen($code) < 20) {
        unlink($file);
        return install_code($file);
    }
    return $code;
}

function code_ok(string $file): bool
{
    global $errors;
    if (hash_equals(install_code($file), posted('code'))) {
        return true;
    }
    usleep(500000);
    $errors['code'] = 'That code does not match. Copy the whole line from the file.';
    return false;
}

function code_field(): string
{
    return field('code', 'Installer code', 'This proves you own the site. In your File Manager, open app, then storage, then install-code.txt, and copy the code from it.', 'text', '', 'autocomplete="off"');
}

function summary(): string
{
    global $errors;
    if (!$errors) {
        return '';
    }
    return '<p class="notice bad" role="alert">' . h($errors['page'] ?? 'Please check the answers marked below. You will need to type the passwords again.') . '</p>';
}

function database_problem(PDOException $e): string
{
    return match ((int) ($e->errorInfo[1] ?? $e->getCode())) {
        1045 => 'The database refused that username or password.',
        1044, 1049 => 'The database name is not right, or that user is not allowed to use it.',
        2002, 2005, 2006 => 'We could not reach a database server at that address. Check the hostname in your control panel.',
        default => 'The database reported a problem: ' . $e->getMessage(),
    };
}

$missing = array_filter(['pdo_mysql', 'mbstring', 'curl', 'gd'], fn (string $name): bool => !extension_loaded($name));
if ($missing) {
    page('One thing to fix first', '<p class="notice bad">PHP is missing something this site needs: ' . h(implode(', ', $missing)) . '. Turn it on in your hosting control panel, then reload this page.</p>');
}

// ---------------------------------------------------------------- Already installed: updates only
if (is_file(config_file())) {
    try {
        $pending = Migrator::pending();
    } catch (Throwable $e) {
        error_log((string) $e);
        page('The site cannot reach its database', '<p class="notice bad">Check the database details in <strong>app/config.php</strong> using your File Manager.</p>');
    }
    if (!$pending) {
        if (is_file($codeFile)) {
            unlink($codeFile);
        }
        page('Nothing to do', '<p class="notice good">The site is installed and its database is up to date.</p><p><a class="button" href="/">Go to the site</a></p>');
    }
    if ($_POST && code_ok($codeFile)) {
        try {
            Migrator::run();
            unlink($codeFile);
            page('Update finished', '<p class="notice good">The database is up to date.</p><p><a class="button" href="/">Go to the site</a></p>');
        } catch (PDOException $e) {
            error_log((string) $e);
            $errors['page'] = 'The update stopped part way. ' . database_problem($e);
        }
    }
    install_code($codeFile);
    page('Update the database', summary() . '<p>A new version of the site has been uploaded, and its database needs updating to match. Make a backup in your hosting control panel first.</p>'
        . '<form method="post">' . code_field() . '<button type="submit">Update now</button></form>');
}

// ---------------------------------------------------------------- First install
/** @return array{0: array, 1: array} config and admin details, filling $errors with anything wrong */
function read_answers(): array
{
    global $errors;
    $url = rtrim(posted('base_url'), '/');
    if (!preg_match('~^https?://[a-z0-9.-]+(:\d+)?$~i', $url)) {
        $errors['base_url'] = 'Enter the full address, such as https://www.example.co.uk, with nothing after the domain.';
    }
    $host = posted('db_host');
    $port = 3306;
    if (preg_match('/^(.+):(\d{1,5})$/', $host, $m)) {
        [$host, $port] = [$m[1], (int) $m[2]];
    }
    foreach (['db_host' => $host, 'db_name' => posted('db_name')] as $name => $value) {
        if (!preg_match('/^[A-Za-z0-9._-]+$/', $value)) {
            $errors[$name] = 'Copy this exactly as your control panel shows it.';
        }
    }
    if (posted('db_user') === '') {
        $errors['db_user'] = 'Enter the database username.';
    }
    $from = mb_strtolower(posted('mail_from'));
    if (!filter_var($from, FILTER_VALIDATE_EMAIL)) {
        $errors['mail_from'] = 'Enter a valid email address.';
    }
    $email = mb_strtolower(posted('email'));
    foreach ([
        fn () => Account::validUsername(posted('username')),
        fn () => Account::validEmail($email),
        fn () => Account::validPassword(posted('password', false)),
    ] as $rule) {
        try {
            $rule();
        } catch (ApiError $e) {
            $errors[$e->field] = $e->getMessage();
        }
    }
    return [
        [
            'base_url' => $url,
            'db' => ['host' => $host, 'port' => $port, 'name' => posted('db_name'), 'user' => posted('db_user'), 'password' => posted('db_password', false)],
            'mail' => ['transport' => 'mail', 'from' => $from],
            'client_ip_key' => null,
        ],
        ['username' => posted('username'), 'email' => $email, 'hash' => $errors ? '' : password_hash(posted('password', false), PASSWORD_DEFAULT)],
    ];
}

function install(array $config, array $admin): void
{
    global $errors;
    try {
        Db::connect($config['db']);
    } catch (PDOException $e) {
        $message = database_problem($e);
        $errors[match ((int) $e->getCode()) { 1045 => 'db_password', 1044, 1049 => 'db_name', default => 'db_host' }] = $message;
        return;
    }
    try {
        $tables = Db::run('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        if ($tables && !in_array('migrations', $tables, true)) {
            $errors['db_name'] = 'This database already has something else in it. Create a new, empty database for the site.';
            return;
        }
        Migrator::run();
        // After an earlier attempt that stopped late, the admin may already be there.
        $same = Db::row('SELECT id FROM users WHERE username = ? AND email = ?', [$admin['username'], $admin['email']]);
        if ($same) {
            Db::run("UPDATE users SET password_hash = ?, role = 'admin', email_verified_at = COALESCE(email_verified_at, ?) WHERE id = ?",
                [$admin['hash'], db_time(), $same['id']]);
        } else {
            Account::create($admin['username'], $admin['email'], $admin['hash'], null, 'admin', true);
        }
    } catch (PDOException $e) {
        error_log((string) $e);
        if (Db::isDuplicate($e)) {
            $errors['username'] = 'This database already has an account with that username or email. Use both exactly as before, or choose new ones.';
        } else {
            $errors['page'] = database_problem($e);
        }
        return;
    }
    // Written last, because this file is what marks the site as installed.
    $php = "<?php\n// Made by the installer. Keep this file private: it holds the database password.\n"
        . "// See config.example.php for what each line does.\nreturn " . var_export($config, true) . ";\n";
    $temp = config_file() . '.new';
    if (@file_put_contents($temp, $php, LOCK_EX) === false || !@chmod($temp, 0600) || !@rename($temp, config_file())) {
        $errors['page'] = 'The site could not save app/config.php. Set the permissions of the app folder to 755 and try again.';
    }
}

if ($_POST && code_ok($codeFile)) {
    [$config, $admin] = read_answers();
    if (!$errors) {
        install($config, $admin);
    }
    if (!$errors) {
        unlink($codeFile);
        try {
            Mailer::send($admin['email'], 'Your website is set up', "Hello {$admin['username']},\n\nThis is a test message from the installer. If you can read it, the site can send email.");
            $mail = '<p>We have sent a test email to <strong>' . h($admin['email']) . '</strong>. If it does not arrive in a few minutes, check your junk folder. Nobody can sign up until email works.</p>';
        } catch (Throwable $e) {
            error_log((string) $e);
            $mail = '<p class="notice bad">The test email could not be sent. Nobody can sign up until email works, so check that <strong>' . h($config['mail']['from']) . '</strong> is a real mailbox on this hosting package.</p>';
        }
        page('The site is ready', '<p class="notice good">The database is set up and your admin account is made.</p>' . $mail
            . '<p><a class="button" href="/login.html">Log in</a></p>');
    }
}

install_code($codeFile);
$https = ($_SERVER['HTTPS'] ?? 'off') !== 'off' && ($_SERVER['HTTPS'] ?? '') !== '' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
$host = preg_replace('/[^a-z0-9.:-]/i', '', $_SERVER['HTTP_HOST'] ?? '');
$secure = $https || str_starts_with($host, 'localhost') ? ''
    : '<p class="notice bad">This page is not on a secure connection. Reload it with https:// at the start of the address before typing any passwords.</p>';

page('Set up your website', summary() . $secure
    . '<form method="post">' . code_field()
    . '<h2>Your site</h2>'
    . field('base_url', 'Site address', 'The temporary address is fine until you have your own domain.', 'url', ($https ? 'https' : 'http') . "://$host")
    . field('mail_from', 'Send emails from', 'A mailbox on this hosting package, such as noreply@your-domain.', 'email')
    . '<h2>Database</h2><p class="hint">Create a MySQL database in your hosting control panel first. It shows these details under MySQL Databases.</p>'
    . field('db_host', 'Hostname', 'On 20i this is not "localhost". It looks like shareddb1b.hosting.stackcp.net.')
    . field('db_name', 'Database name')
    . field('db_user', 'Database username', '', 'text', '', 'autocomplete="off"')
    . field('db_password', 'Database password', '', 'password', '', 'autocomplete="off"')
    . '<h2>Your admin account</h2>'
    . field('username', 'Username', 'Everyone will see this. Use 3 to 20 letters, numbers or underscores.', 'text', '', 'autocomplete="username"')
    . field('email', 'Your email address', '', 'email', '', 'autocomplete="email"')
    . field('password', 'Choose a password', 'At least 10 characters. Three random words work well.', 'password', '', 'minlength="10" maxlength="72" autocomplete="new-password"')
    . '<button type="submit">Set up the site</button></form>');
