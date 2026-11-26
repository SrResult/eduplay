<?php
declare(strict_types=1);

namespace EduPlay;

use PDO;
use PDOException;

final class Database
{
    private static ?PDO $pdo = null;
    private static string $driver = 'mysql';

    public static function connect(?PDO $customPdo = null, string $driver = ''): PDO
    {
        if ($customPdo !== null) {
            self::$pdo = $customPdo;
            self::$driver = $driver !== '' ? $driver : (string)$customPdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            return self::$pdo;
        }
        if (self::$pdo !== null) {
            return self::$pdo;
        }

        $driver = strtolower(Env::get('DB_DRIVER', 'mysql'));
        self::$driver = $driver;

        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];

        if ($driver === 'sqlite') {
            $dbPath = Env::get('DB_SQLITE_PATH', ':memory:');
            self::$pdo = new PDO('sqlite:' . $dbPath, null, null, $options);
            self::$pdo->exec('PRAGMA foreign_keys = ON;');
            return self::$pdo;
        }

        $host = Env::get('DB_HOST', '127.0.0.1');
        $port = Env::get('DB_PORT', '3306');
        $db   = Env::get('DB_DATABASE', 'eduplay');
        $user = Env::get('DB_USERNAME', 'root');
        $pass = Env::get('DB_PASSWORD', '');
        $charset = Env::get('DB_CHARSET', 'utf8mb4');

        $dsn = "mysql:host={$host};port={$port};dbname={$db};charset={$charset}";
        try {
            self::$pdo = new PDO($dsn, $user, $pass, $options);
            self::$pdo->exec("SET time_zone = '+00:00'");
        } catch (PDOException $e) {
            throw new \RuntimeException('Database connection failed.', 500, $e);
        }

        return self::$pdo;
    }

    public static function pdo(): PDO
    {
        return self::$pdo ?? self::connect();
    }

    public static function driver(): string
    {
        return self::$driver;
    }

    public static function isSqlite(): bool
    {
        return self::$driver === 'sqlite';
    }

    public static function forUpdateClause(): string
    {
        return self::isSqlite() ? '' : ' FOR UPDATE';
    }

    public static function nowSql(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    /**
     * Execute a callback inside an atomic transaction.
     * @template T
     * @param callable(PDO): T $fn
     * @return T
     */
    public static function transaction(callable $fn): mixed
    {
        $pdo = self::pdo();
        $started = !$pdo->inTransaction();
        if ($started) {
            $pdo->beginTransaction();
        }
        try {
            $result = $fn($pdo);
            if ($started && $pdo->inTransaction()) {
                $pdo->commit();
            }
            return $result;
        } catch (\Throwable $e) {
            if ($started && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}
