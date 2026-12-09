<?php

declare(strict_types=1);

date_default_timezone_set('America/Santiago');

require_once dirname(__DIR__) . '/vendor/autoload.php';
\DsmOirs\Database::loadEnv();

// Cabeceras de seguridad HTTP (permite embebido en WordPress bajo mismo origen en AWS o puerto 8081 local)
header('X-Content-Type-Options: nosniff');
$extraAncestors = trim((string) (getenv('APP_ALLOWED_FRAME_ANCESTORS') ?: 'http://127.0.0.1:8081 http://localhost:8081'));
header("Content-Security-Policy: frame-ancestors 'self' {$extraAncestors};");
header('Referrer-Policy: no-referrer');

$rawUri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$basePath = rtrim((string) (getenv('APP_BASE_PATH') ?: ''), '/');
if ($basePath !== '' && ($rawUri === $basePath || str_starts_with($rawUri, $basePath . '/'))) {
    $uri = substr($rawUri, strlen($basePath)) ?: '/';
} elseif ($rawUri === '/oirs' || str_starts_with($rawUri, '/oirs/')) {
    $uri = substr($rawUri, strlen('/oirs')) ?: '/';
} else {
    $uri = $rawUri;
}

// Servir archivos estáticos en servidor integrado de desarrollo PHP
if (PHP_SAPI === 'cli-server' && $uri !== '/' && !str_starts_with($uri, '/api/')) {
    $staticFile = __DIR__ . $uri;
    if (is_file($staticFile)) {
        return false;
    }
}

// Servir la interfaz web principal en /
if ($uri === '/' || $uri === '/index.html') {
    header('Content-Type: text/html; charset=UTF-8');
    readfile(__DIR__ . '/app.html');
    exit;
}

// Configuración de sesión segura (HttpOnly, SameSite=Lax para compatibilidad iframe mismo sitio, Secure automático si hay HTTPS)
ini_set('display_errors', '0');
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
    || ((int) ($_SERVER['SERVER_PORT'] ?? 80) === 443);
session_set_cookie_params([
    'lifetime' => 900,
    'path' => '/',
    'secure' => $isHttps,
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

// Expiración por inactividad de 15 minutos
if (isset($_SESSION['dsm_last_activity']) && (time() - (int) $_SESSION['dsm_last_activity']) > 900) {
    unset($_SESSION['dsm_user']);
}
$_SESSION['dsm_last_activity'] = time();

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: no-cache');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$rawBody = file_get_contents('php://input') ?: '';
$body = json_decode($rawBody, true);
if (!is_array($body)) {
    $body = $_POST;
}

$csrfHeader = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_SERVER['HTTP_X_WP_NONCE'] ?? null);

try {
    $controller = new \DsmOirs\OirsController();
    $response = $controller->handleRequest($method, $uri, $body, $_GET, $csrfHeader);
    http_response_code($response['status']);
    echo json_encode($response['data'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (\PDOException $e) {
    error_log('[DSM-OIRS DB_UNAVAILABLE] ' . $e->getMessage());
    http_response_code(503);
    echo json_encode([
        'error' => 'No pudimos conectar con la base de datos en este momento. El servicio volverá en unos minutos.',
        'codigo_error' => 'DB_UNAVAILABLE',
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (\Throwable $e) {
    error_log('[DSM-OIRS FATAL] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'error' => 'Ocurrió un problema inesperado al procesar tu solicitud.',
        'codigo_error' => 'INTERNAL_ERROR',
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
