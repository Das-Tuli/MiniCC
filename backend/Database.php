<?php
/** Database - lazily created PDO connection (MySQL / MariaDB). */
class Database
{
    private static ?PDO $pdo = null;
    private static ?string $lastError = null;

    /** @return PDO|null null when the database is unreachable (the compiler still works for guests). */
    public static function connection(): ?PDO
    {
        if (self::$pdo !== null) return self::$pdo;
        $c = (require __DIR__ . '/config.php')['db'];
        try {
            $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $c['host'], $c['port'], $c['name'], $c['charset']);
            self::$pdo = new PDO($dsn, $c['user'], $c['pass'], [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
                PDO::ATTR_TIMEOUT            => 3,
            ]);
        } catch (Throwable $e) {
            self::$lastError = $e->getMessage();
            error_log('[online-compiler] database connection failed: ' . $e->getMessage());
            return null;
        }
        return self::$pdo;
    }

    public static function available(): bool { return self::connection() !== null; }
}
