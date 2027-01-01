<?php
declare(strict_types=1);

namespace App;

use PDO;

/** Creates and updates the database tables. Each file in app/migrations runs once, in order. */
final class Migrator
{
    private static function done(): array
    {
        if (!Db::run("SHOW TABLES LIKE 'migrations'")->fetch()) {
            return [];
        }
        return Db::run('SELECT name FROM migrations')->fetchAll(PDO::FETCH_COLUMN);
    }

    /** Names of the files that have not been run yet. */
    public static function pending(): array
    {
        $all = array_map('basename', glob(__DIR__ . '/../migrations/*.sql'));
        return array_values(array_diff($all, self::done()));
    }

    /** Run everything that is waiting, and return the names of the files that ran. */
    public static function run(): array
    {
        $pending = self::pending();
        Db::run('CREATE TABLE IF NOT EXISTS migrations (name VARCHAR(100) NOT NULL PRIMARY KEY, run_at DATETIME NOT NULL) ENGINE=InnoDB');
        foreach ($pending as $name) {
            // Statements end with a semicolon at the end of a line.
            foreach (preg_split('/;\s*$/m', file_get_contents(__DIR__ . "/../migrations/$name")) as $sql) {
                if (trim($sql) !== '') {
                    Db::pdo()->exec($sql);
                }
            }
            Db::run('INSERT INTO migrations (name, run_at) VALUES (?, ?)', [$name, db_time()]);
        }
        return $pending;
    }
}
