<?php

declare(strict_types=1);

namespace Loung360\Db;

use PDO;
use PDOException;

final class Db
{
    private static ?PDO $pdo = null;

    /**
     * @param array{host:string,port:int,name:string,user:string,pass:string,charset:string} $cfg
     */
    public static function init(array $cfg): void
    {
        if (self::$pdo !== null) {
            return;
        }

        $host = $cfg['host'];
        $port = (int)$cfg['port'];
        $db = $cfg['name'];
        $charset = $cfg['charset'] ?? 'utf8mb4';

        $dsn = "mysql:host={$host};port={$port};dbname={$db};charset={$charset}";

        try {
            self::$pdo = new PDO($dsn, $cfg['user'], $cfg['pass'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        } catch (PDOException $e) {
            http_response_code(500);
            header('Content-Type: application/json');
            echo json_encode([
                'error' => 'DB_CONNECTION_FAILED',
                'message' => $e->getMessage(),
            ]);
            exit;
        }
    }

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            throw new \RuntimeException('DB not initialized.');
        }
        return self::$pdo;
    }
}

