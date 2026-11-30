<?php
declare(strict_types=1);

final class Db
{
    /** DB_DRIVER=sqlite (default, file based) or mysql (XAMPP / MariaDB / MySQL). */
    public static function connect(?string $path = null): PDO
    {
        if (Env::get('DB_DRIVER', 'sqlite') === 'mysql') {
            $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
                Env::get('DB_HOST', '127.0.0.1'), Env::get('DB_PORT', '3306'), Env::get('DB_NAME', 'loyalty'));
            $pdo = new PDO($dsn, Env::get('DB_USER', 'root'), Env::get('DB_PASS', ''), [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
            $pdo->exec("SET time_zone = '+00:00'");
            self::migrateMysql($pdo);
            return $pdo; // MySQL schema is created by importing database/database.sql
        }
        $path ??= Env::get('DB_PATH', 'storage/loyalty.sqlite');
        // Resolve relative paths against the project root, not the current working directory
        // (Apache/XAMPP and `php -S` each use a different cwd).
        $isAbsolute = str_starts_with($path, '/') || (strlen($path) > 2 && ctype_alpha($path[0]) && $path[1] === ':');
        if (!$isAbsolute) $path = dirname(__DIR__) . '/' . $path;
        $dir = dirname($path);
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        $pdo = new PDO('sqlite:' . $path);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA busy_timeout = 5000');
        $pdo->exec(file_get_contents(__DIR__ . '/schema.sql'));
        self::migrateSqlite($pdo);
        return $pdo;
    }

    private static function migrateSqlite(PDO $pdo): void
    {
        $cols = array_column($pdo->query('PRAGMA table_info(reward_claims)')->fetchAll(), 'name');
        if (!in_array('note', $cols, true)) $pdo->exec('ALTER TABLE reward_claims ADD COLUMN note TEXT');
        if (!in_array('updated_at', $cols, true)) $pdo->exec('ALTER TABLE reward_claims ADD COLUMN updated_at TEXT');
    }

    private static function migrateMysql(PDO $pdo): void
    {
        $cols = array_column($pdo->query('SHOW COLUMNS FROM reward_claims')->fetchAll(), 'Field');
        if (!in_array('note', $cols, true)) $pdo->exec('ALTER TABLE reward_claims ADD COLUMN note VARCHAR(255) NULL AFTER status');
        if (!in_array('updated_at', $cols, true)) $pdo->exec('ALTER TABLE reward_claims ADD COLUMN updated_at VARCHAR(19) NULL AFTER note');
    }
}
