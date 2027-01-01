<?php
declare(strict_types=1);

// Creates or updates the database tables. Safe to run again: each file runs only once.
// Usage: php app/bin/migrate.php
if (PHP_SAPI !== 'cli') {
    exit;
}
require __DIR__ . '/../bootstrap.php';

use App\Db;

Db::run('CREATE TABLE IF NOT EXISTS migrations (name VARCHAR(100) NOT NULL PRIMARY KEY, run_at DATETIME NOT NULL) ENGINE=InnoDB');
$done = Db::run('SELECT name FROM migrations')->fetchAll(PDO::FETCH_COLUMN);
foreach (glob(__DIR__ . '/../migrations/*.sql') as $file) {
    $name = basename($file);
    if (in_array($name, $done, true)) {
        continue;
    }
    // Statements end with a semicolon at the end of a line.
    foreach (preg_split('/;\s*$/m', file_get_contents($file)) as $sql) {
        if (trim($sql) !== '') {
            Db::pdo()->exec($sql);
        }
    }
    Db::run('INSERT INTO migrations (name, run_at) VALUES (?, ?)', [$name, db_time()]);
    echo "Ran $name\n";
}
echo "Database is up to date.\n";
