<?php
// Carga variables de entorno desde el sistema o desde ../dsm-oirs-app/.env para compartir BD MariaDB/RDS
$dsmAppRoot = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'dsm-oirs-app';
$dsmEnvFile = $dsmAppRoot . DIRECTORY_SEPARATOR . '.env';
if (is_file($dsmEnvFile)) {
    $lines = file($dsmEnvFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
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

$dsmEnv = static function (string $key, string $default = ''): string {
    $val = getenv($key);
    return ($val !== false && $val !== '') ? $val : $default;
};

$dbHost = $dsmEnv('DB_HOST', '127.0.0.1');
$dbPort = $dsmEnv('DB_PORT', '3306');
$dbHostWithPort = ($dbPort !== '' && $dbPort !== '3306' && !str_contains($dbHost, ':'))
    ? "{$dbHost}:{$dbPort}"
    : $dbHost;

define( 'DB_NAME',     $dsmEnv('WP_DB_NAME', $dsmEnv('DB_NAME', 'dsm_oirs_db')) );
define( 'DB_USER',     $dsmEnv('WP_DB_USER', $dsmEnv('DB_USER', 'dsm_oirs_app')) );
define( 'DB_PASSWORD', $dsmEnv('WP_DB_PASS', $dsmEnv('DB_PASS', 'Superadmin')) );
define( 'DB_HOST',     $dbHostWithPort );
define( 'DB_CHARSET',  'utf8mb4' );
define( 'DB_COLLATE',  '' );

// Habilita cifrado TLS automático hacia Amazon RDS cuando require_secure_transport=ON
$dbSsl = strtolower($dsmEnv('DB_SSL', 'false')) === 'true' || str_contains($dbHost, '.rds.amazonaws.com');
if ( $dbSsl && ! defined( 'MYSQL_CLIENT_FLAGS' ) && defined( 'MYSQLI_CLIENT_SSL' ) ) {
    $sslFlags = MYSQLI_CLIENT_SSL;
    if ( defined( 'MYSQLI_CLIENT_SSL_DONT_VERIFY_SERVER_CERT' ) ) {
        $sslFlags |= MYSQLI_CLIENT_SSL_DONT_VERIFY_SERVER_CERT;
    }
    define( 'MYSQL_CLIENT_FLAGS', $sslFlags );
}

// Ruta compartida hacia el núcleo OIRS (para bitácora SHA-256 y configuración del portal)
if ( ! defined( 'DSM_OIRS_APP_DIR' ) ) {
    define( 'DSM_OIRS_APP_DIR', $dsmEnv('DSM_OIRS_APP_DIR', $dsmAppRoot) );
}

// URL pública dinámica o definida en .env (soporta Elastic IP o dominio en AWS sin redirecciones a localhost)
if ( isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https' ) {
    $_SERVER['HTTPS'] = 'on';
}
$wpPublicUrl = $dsmEnv('WP_PUBLIC_URL', '');
if ( $wpPublicUrl !== '' ) {
    if ( $wpPublicUrl === 'auto' && ! empty($_SERVER['HTTP_HOST']) ) {
        $scheme = ( ! empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ) ? 'https' : 'http';
        $wpPublicUrl = $scheme . '://' . $_SERVER['HTTP_HOST'];
    }
    if ( $wpPublicUrl !== 'auto' ) {
        define( 'WP_HOME', rtrim($wpPublicUrl, '/') );
        define( 'WP_SITEURL', rtrim($wpPublicUrl, '/') );
    }
}

define( 'AUTH_KEY',         $dsmEnv('WP_AUTH_KEY', 'dsm-plc-key-1-2026-segura') );
define( 'SECURE_AUTH_KEY',  $dsmEnv('WP_SECURE_AUTH_KEY', 'dsm-plc-key-2-2026-segura') );
define( 'LOGGED_IN_KEY',    $dsmEnv('WP_LOGGED_IN_KEY', 'dsm-plc-key-3-2026-segura') );
define( 'NONCE_KEY',        $dsmEnv('WP_NONCE_KEY', 'dsm-plc-key-4-2026-segura') );
define( 'AUTH_SALT',        $dsmEnv('WP_AUTH_SALT', 'dsm-plc-salt-1-2026-segura') );
define( 'SECURE_AUTH_SALT', $dsmEnv('WP_SECURE_AUTH_SALT', 'dsm-plc-salt-2-2026-segura') );
define( 'LOGGED_IN_SALT',   $dsmEnv('WP_LOGGED_IN_SALT', 'dsm-plc-salt-3-2026-segura') );
define( 'NONCE_SALT',       $dsmEnv('WP_NONCE_SALT', 'dsm-plc-salt-4-2026-segura') );

$table_prefix = 'wp_';
define( 'WP_DEBUG', $dsmEnv('WP_DEBUG', 'false') === 'true' );
define( 'AUTOMATIC_UPDATER_DISABLED', true );
define( 'WP_AUTO_UPDATE_CORE', false );
if ( ! defined( 'DISALLOW_FILE_EDIT' ) ) {
    define( 'DISALLOW_FILE_EDIT', true );
}

if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', __DIR__ . '/' );
}
require_once ABSPATH . 'wp-settings.php';
