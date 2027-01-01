<?php
declare(strict_types=1);

// Creates or updates the database tables. Safe to run again: each file runs only once.
// Usage: php app/bin/migrate.php   (without SSH, open /install.php in a browser instead)
if (PHP_SAPI !== 'cli') {
    exit;
}
require __DIR__ . '/../bootstrap.php';

foreach (App\Migrator::run() as $name) {
    echo "Ran $name\n";
}
echo "Database is up to date.\n";
