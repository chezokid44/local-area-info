<?php
declare(strict_types=1);

// Creates an admin account, or makes an existing account an admin.
// Usage: php app/bin/create-admin.php <username> <email>
// It asks for the password, so the password never lands in your command history.
if (PHP_SAPI !== 'cli') {
    exit;
}
require __DIR__ . '/../bootstrap.php';

use App\{Account, ApiError, Db};

[, $username, $email] = array_pad($argv, 3, '');
$email = mb_strtolower($email);
try {
    Account::validUsername($username);
    Account::validEmail($email);
    $existing = Db::row('SELECT id FROM users WHERE username = ? AND email = ?', [$username, $email]);
    if ($existing) {
        Db::run("UPDATE users SET role = 'admin', email_verified_at = COALESCE(email_verified_at, ?) WHERE id = ?", [db_time(), $existing['id']]);
        exit("$username is now an admin.\n");
    }
    $tty = stream_isatty(STDIN);
    echo 'Password (at least 10 characters): ';
    $tty && shell_exec('stty -echo');
    $password = rtrim((string) fgets(STDIN), "\r\n");
    $tty && shell_exec('stty echo');
    echo "\n";
    Account::validPassword($password);
    Account::create($username, $email, password_hash($password, PASSWORD_DEFAULT), null, 'admin', true);
    echo "Created admin $username.\n";
} catch (ApiError $e) {
    fwrite(STDERR, ($e->field ? "$e->field: " : '') . $e->getMessage() . "\n");
    exit(1);
} catch (PDOException $e) {
    fwrite(STDERR, Db::isDuplicate($e) ? "That username or email is already used by another account.\n" : $e->getMessage() . "\n");
    exit(1);
}
