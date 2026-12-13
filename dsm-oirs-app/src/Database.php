<?php

declare(strict_types=1);

namespace DsmOirs;

use PDO;

class Database
{
    private static bool $envLoaded = false;

    public static function loadEnv(): void
    {
        if (self::$envLoaded) {
            return;
        }
        self::$envLoaded = true;
        $envFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . '.env';
        if (!is_file($envFile)) {
            return;
        }
        $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#') || !str_contains($trimmed, '=')) {
                continue;
            }
            [$k, $v] = explode('=', $trimmed, 2);
            $k = trim($k);
            $v = trim($v, " \t\n\r\0\x0B\"'");
            if (getenv($k) === false) {
                putenv("{$k}={$v}");
                $_ENV[$k] = $v;
            }
        }
    }

    public static function resolveAppPath(string $path): string
    {
        if ($path === ':memory:' || str_starts_with($path, '/') || str_starts_with($path, '\\') || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1) {
            return $path;
        }
        return dirname(__DIR__) . DIRECTORY_SEPARATOR . ltrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path), DIRECTORY_SEPARATOR);
    }

    public static function defaultSqlitePath(): string
    {
        return dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'dsm_oirs.sqlite';
    }

    public static function connect(?string $sqlitePath = null): PDO
    {
        self::loadEnv();
        $driver = getenv('DB_DRIVER') ?: 'sqlite';

        if ($driver === 'mysql' && $sqlitePath === null) {
            $host = getenv('DB_HOST') ?: '127.0.0.1';
            $port = getenv('DB_PORT') ?: '3306';
            $name = getenv('DB_NAME') ?: 'dsm_oirs_db';
            $user = getenv('DB_USER') ?: 'root';
            $pass = getenv('DB_PASS') ?: '';

            $dsn = "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4";
            $options = [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_TIMEOUT => 3,
            ];
            $sslEnabled = strtolower((string) (getenv('DB_SSL') ?: '')) === 'true'
                || str_contains($host, '.rds.amazonaws.com');
            if ($sslEnabled && defined('PDO::MYSQL_ATTR_SSL_CA')) {
                $caBundle = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'rds-global-bundle.pem';
                $caEnv = trim((string) (getenv('DB_SSL_CA') ?: ''));
                $caEnvResolved = $caEnv !== '' ? self::resolveAppPath($caEnv) : '';
                if ($caEnvResolved !== '' && is_file($caEnvResolved)) {
                    $options[PDO::MYSQL_ATTR_SSL_CA] = $caEnvResolved;
                } elseif (is_file($caBundle)) {
                    $options[PDO::MYSQL_ATTR_SSL_CA] = $caBundle;
                } else {
                    $options[PDO::MYSQL_ATTR_SSL_CA] = '/etc/ssl/certs/ca-certificates.crt';
                    if (defined('PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT')) {
                        $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = false;
                    }
                }
            }
            $pdo = new PDO($dsn, $user, $pass, $options);
            return $pdo;
        }

        $rawPath = $sqlitePath ?? (getenv('DB_SQLITE_PATH') ?: self::defaultSqlitePath());
        $path = self::resolveAppPath($rawPath);
        if ($path !== ':memory:') {
            $dir = dirname($path);
            if (!is_dir($dir)) {
                mkdir($dir, 0775, true);
            }
        }

        $pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $pdo->exec('PRAGMA foreign_keys = ON;');
        $pdo->exec('PRAGMA busy_timeout = 5000;');
        return $pdo;
    }

    public static function initSchema(PDO $pdo): void
    {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $schemaFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR
            . ($driver === 'mysql' ? 'schema_mariadb.sql' : 'schema_sqlite.sql');

        $sql = file_get_contents($schemaFile);
        if ($sql === false) {
            throw new \RuntimeException("No se pudo leer el archivo de esquema: {$schemaFile}");
        }

        if ($driver === 'mysql') {
            self::execSqlStatements($pdo, $sql);
            self::ensureMysqlWpUsersColumns($pdo);
            self::ensureMysqlRoleEnum($pdo);

            // En MariaDB crear además la función SQL fn_dias_habiles del Informe 2 (Sección 6.3).
            // En Amazon RDS sin log_bin_trust_function_creators=1 se registra advertencia sin abortar el arranque.
            try {
                $pdo->exec('DROP FUNCTION IF EXISTS fn_dias_habiles');
                $pdo->exec("
                    CREATE FUNCTION fn_dias_habiles(p_desde DATE, p_hasta DATE)
                    RETURNS INT DETERMINISTIC READS SQL DATA
                    BEGIN
                        DECLARE v_dias INT DEFAULT 0;
                        DECLARE v_cursor DATE;
                        IF p_hasta <= p_desde THEN RETURN 0; END IF;
                        SET v_cursor = p_desde;
                        WHILE v_cursor < p_hasta DO
                            SET v_cursor = DATE_ADD(v_cursor, INTERVAL 1 DAY);
                            IF DAYOFWEEK(v_cursor) NOT IN (1, 7)
                               AND NOT EXISTS (SELECT 1 FROM wp_feriados WHERE fecha = v_cursor) THEN
                                SET v_dias = v_dias + 1;
                            END IF;
                        END WHILE;
                        RETURN v_dias;
                    END
                ");
            } catch (\PDOException $e) {
                error_log('[DSM-OIRS RDS_ROUTINE_WARN] No se pudo crear fn_dias_habiles (active log_bin_trust_function_creators=1 en RDS): ' . $e->getMessage());
            }
            return;
        }

        $pdo->exec($sql);
    }

    private static function execSqlStatements(PDO $pdo, string $sql): void
    {
        $clean = preg_replace('/^\s*--.*$/m', '', $sql) ?? $sql;
        $statements = array_filter(array_map('trim', explode(';', $clean)));
        foreach ($statements as $stmt) {
            if ($stmt !== '') {
                $pdo->exec($stmt);
            }
        }
    }

    private static function ensureMysqlWpUsersColumns(PDO $pdo): void
    {
        $cols = $pdo->query('SHOW COLUMNS FROM wp_users')->fetchAll(PDO::FETCH_COLUMN);
        $missing = [
            'failed_attempts' => 'ALTER TABLE wp_users ADD COLUMN failed_attempts INT(11) NOT NULL DEFAULT 0',
            'locked_until' => 'ALTER TABLE wp_users ADD COLUMN locked_until DATETIME NULL',
            'activo' => 'ALTER TABLE wp_users ADD COLUMN activo TINYINT(1) NOT NULL DEFAULT 1',
            'user_nicename' => "ALTER TABLE wp_users ADD COLUMN user_nicename VARCHAR(50) NOT NULL DEFAULT ''",
            'user_url' => "ALTER TABLE wp_users ADD COLUMN user_url VARCHAR(100) NOT NULL DEFAULT ''",
            'user_registered' => 'ALTER TABLE wp_users ADD COLUMN user_registered DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP',
            'user_activation_key' => "ALTER TABLE wp_users ADD COLUMN user_activation_key VARCHAR(255) NOT NULL DEFAULT ''",
            'user_status' => 'ALTER TABLE wp_users ADD COLUMN user_status INT(11) NOT NULL DEFAULT 0',
        ];
        foreach ($missing as $col => $alterSql) {
            if (!in_array($col, $cols, true)) {
                $pdo->exec($alterSql);
            }
        }
    }

    private static function ensureMysqlRoleEnum(PDO $pdo): void
    {
        $row = $pdo->query("SHOW COLUMNS FROM wp_roles_asignacion LIKE 'rol_sistema'")->fetch();
        $type = strtoupper((string) ($row['Type'] ?? ''));
        if ($type !== '' && !str_contains($type, 'WP_EDITOR')) {
            $pdo->exec(
                "ALTER TABLE wp_roles_asignacion MODIFY COLUMN rol_sistema ENUM('ADMIN','COMUNAL_OIRS','LOCAL_OIRS','DIRECCION','WP_EDITOR') NOT NULL"
            );
        }
    }
}
