<?php
declare(strict_types=1);

if (!defined('PONTO_BOOT')) { http_response_code(403); exit; }

/** Conexão PDO única (lazy). Todas as consultas do sistema usam prepared statements. */
function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
        (string) env('DB_HOST', 'localhost'),
        (int) env('DB_PORT', '3306'),
        (string) env('DB_NAME', '')
    );
    $pdo = new PDO($dsn, (string) env('DB_USER', ''), (string) env('DB_PASS', ''), [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::ATTR_TIMEOUT            => 5,
    ]);
    // Mantém NOW()/CURRENT_TIMESTAMP do MySQL no mesmo fuso do PHP.
    $offset = (new DateTimeImmutable('now', new DateTimeZone((string) config('timezone'))))->format('P');
    $pdo->exec("SET time_zone = '" . $offset . "'");
    return $pdo;
}
