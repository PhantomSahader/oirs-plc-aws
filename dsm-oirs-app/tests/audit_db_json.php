<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use DsmOirs\Database;
use DsmOirs\JsonStoreService;

$pdo = Database::connect();
$store = new JsonStoreService();

$driver = strtoupper((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
$version = $driver === 'MYSQL' ? (string) $pdo->query('SELECT VERSION()')->fetchColumn() : 'SQLite3';

echo "=== AUDITORÍA DIRECTA DE PERSISTENCIA RELACIONAL ({$driver} {$version}) Y DOCUMENTAL (JSON) ===\n";
echo "Fecha: " . date('Y-m-d H:i:s') . "\n\n";

echo "1. Conteo de registros en tablas relacionales:\n";
foreach (['wp_establecimientos', 'wp_feriados', 'wp_users', 'wp_roles_asignacion', 'wp_oirs_folios', 'notificaciones_log'] as $table) {
    $count = $pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
    echo "   - {$table}: {$count} registro(s)\n";
}

echo "\n2. Últimos folios persistidos en wp_oirs_folios:\n";
$folios = $pdo->query("SELECT id_folio, codigo_seguimiento, tipo_solicitud, estado_ticket, fecha_ingreso, fecha_limite_legal FROM wp_oirs_folios ORDER BY id_folio DESC LIMIT 6")->fetchAll();
foreach ($folios as $f) {
    echo "   - [{$f['id_folio']}] {$f['codigo_seguimiento']} | {$f['tipo_solicitud']} | {$f['estado_ticket']} | Ing: {$f['fecha_ingreso']} | Lim: {$f['fecha_limite_legal']}\n";
}

echo "\n3. Últimas notificaciones en notificaciones_log:\n";
$notifs = $pdo->query("SELECT id_notificacion, id_folio, destinatario, estado_envio, fecha_envio FROM notificaciones_log ORDER BY id_notificacion DESC LIMIT 5")->fetchAll();
foreach ($notifs as $n) {
    echo "   - [{$n['id_notificacion']}] Folio #{$n['id_folio']} -> {$n['destinatario']} ({$n['estado_envio']}) @ {$n['fecha_envio']}\n";
}

$encuestas = $store->listarEncuestas();
echo "\n4. Colección documental encuestas_satisfaccion.json (" . count($encuestas) . " documento(s)):\n";
if (!empty($encuestas)) {
    echo json_encode(end($encuestas), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
}

$logs = $store->listarAuditoria();
echo "\n5. Bitácora inmutable bitacora_auditoria.json (" . count($logs) . " evento(s)):\n";
echo "   - Verificación criptográfica cadena SHA-256: " . ($store->verificarCadenaAuditoria() ? 'ÍNTEGRA (VALIDA)' : 'ALTERADA') . "\n";
if (!empty($logs)) {
    echo json_encode(end($logs), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
}
