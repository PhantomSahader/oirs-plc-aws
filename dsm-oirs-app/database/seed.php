<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use DsmOirs\Database;

function runSeed(?PDO $pdo = null): void
{
    $pdo = $pdo ?? Database::connect();
    Database::initSchema($pdo);
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $insertIgnore = $driver === 'mysql' ? 'INSERT IGNORE INTO' : 'INSERT OR IGNORE INTO';

    // 1. Establecimientos de la Red de Salud Municipal de Padre Las Casas
    $centros = [
        ['CESFAM Padre Las Casas', 'CESFAM'],
        ['CESFAM Las Colinas', 'CESFAM'],
        ['CESFAM Pulmahue', 'CESFAM'],
        ['CESFAM Conunhuenu', 'CESFAM'],
        ['SAR Padre Las Casas', 'SAR'],
        ['Posta Rural San Ramón', 'POSTA_RURAL'],
    ];

    $stmtCentro = $pdo->prepare(
        "{$insertIgnore} wp_establecimientos (nombre_centro, tipo_centro) VALUES (:nombre, :tipo)"
    );
    foreach ($centros as [$nombre, $tipo]) {
        $stmtCentro->execute([':nombre' => $nombre, ':tipo' => $tipo]);
    }

    // 2. Calendario oficial de feriados nacionales de Chile 2026
    $feriados = [
        ['2026-01-01', 'Año Nuevo', 1],
        ['2026-04-03', 'Viernes Santo', 0],
        ['2026-04-04', 'Sábado Santo', 0],
        ['2026-05-01', 'Día Nacional del Trabajo', 1],
        ['2026-05-21', 'Día de las Glorias Navales', 0],
        ['2026-06-29', 'San Pedro y San Pablo', 0],
        ['2026-07-16', 'Día de la Virgen del Carmen', 0],
        ['2026-08-15', 'Asunción de la Virgen', 0],
        ['2026-09-18', 'Independencia Nacional', 1],
        ['2026-09-19', 'Día de las Glorias del Ejército', 1],
        ['2026-10-12', 'Encuentro de Dos Mundos', 0],
        ['2026-10-31', 'Día de las Iglesias Evangélicas y Protestantes', 0],
        ['2026-11-01', 'Día de Todos los Santos', 0],
        ['2026-12-08', 'Inmaculada Concepción', 0],
        ['2026-12-25', 'Navidad', 1],
    ];

    $stmtFer = $pdo->prepare(
        "{$insertIgnore} wp_feriados (fecha, glosa, irrenunciable) VALUES (:fecha, :glosa, :irr)"
    );
    foreach ($feriados as [$fecha, $glosa, $irr]) {
        $stmtFer->execute([':fecha' => $fecha, ':glosa' => $glosa, ':irr' => $irr]);
    }

    // 3. Cuentas de demostración cubriendo los 6 establecimientos + roles institucionales (Bcrypt coste 12)
    $usuarios = [
        ['rodrigo.oirs', 'DemoLocal2026!', 'rodrigo.gallardo@dsmplc.cl', 'Rodrigo Gallardo (OIRS Las Colinas)', 'LOCAL_OIRS', 'CESFAM Las Colinas'],
        ['liset.comunal', 'DemoComunal2026!', 'liset.crisostomo@dsmplc.cl', 'Liset Crisóstomo (Dirección Comunal DSM)', 'COMUNAL_OIRS', 'CESFAM Padre Las Casas'],
        ['direccion.plc', 'DemoDir2026!', 'direccion@dsmplc.cl', 'Dirección CESFAM Padre Las Casas', 'DIRECCION', 'CESFAM Padre Las Casas'],
        ['admin.dsm', 'DemoAdmin2026!', 'admin@dsmplc.cl', 'Joaquín Soto (Administrador General)', 'ADMIN', 'CESFAM Padre Las Casas'],
        ['carlos.plc', 'DemoPlc2026!', 'carlos.munoz@dsmplc.cl', 'Carlos Muñoz (OIRS CESFAM Padre Las Casas)', 'LOCAL_OIRS', 'CESFAM Padre Las Casas'],
        ['paula.pulmahue', 'DemoPulmahue2026!', 'paula.riquelme@dsmplc.cl', 'Paula Riquelme (OIRS CESFAM Pulmahue)', 'LOCAL_OIRS', 'CESFAM Pulmahue'],
        ['diego.conunhuenu', 'DemoConun2026!', 'diego.neculman@dsmplc.cl', 'Diego Neculmán (OIRS CESFAM Conunhuenu)', 'LOCAL_OIRS', 'CESFAM Conunhuenu'],
        ['sofia.sar', 'DemoSar2026!', 'sofia.paine@dsmplc.cl', 'Sofía Paine (OIRS SAR Padre Las Casas)', 'LOCAL_OIRS', 'SAR Padre Las Casas'],
        ['mateo.sanramon', 'DemoRural2026!', 'mateo.catril@dsmplc.cl', 'Mateo Catril (OIRS Posta Rural San Ramón)', 'LOCAL_OIRS', 'Posta Rural San Ramón'],
        ['prensa.dsm', 'DemoPrensa2026!', 'prensa@dsmplc.cl', 'Comunicaciones DSM (Editor Noticias WordPress)', 'WP_EDITOR', 'CESFAM Padre Las Casas'],
    ];

    $stmtUser = $driver === 'mysql'
        ? $pdo->prepare(
            "{$insertIgnore} wp_users (user_login, user_pass, user_nicename, user_email, display_name, user_registered)
             VALUES (:login, :pass, :nicename, :email, :name, :reg)"
        )
        : $pdo->prepare(
            "{$insertIgnore} wp_users (user_login, user_pass, user_email, display_name) VALUES (:login, :pass, :email, :name)"
        );
    $stmtGetUser = $pdo->prepare('SELECT ID FROM wp_users WHERE user_login = :login');
    $stmtGetCentro = $pdo->prepare('SELECT id_establecimiento FROM wp_establecimientos WHERE nombre_centro = :nombre');
    $stmtRol = $pdo->prepare(
        "{$insertIgnore} wp_roles_asignacion (id_usuario, rol_sistema, id_establecimiento) VALUES (:uid, :rol, :cid)"
    );

    $hasWpUsermeta = false;
    if ($driver === 'mysql') {
        $hasWpUsermeta = (bool) $pdo->query("SHOW TABLES LIKE 'wp_usermeta'")->fetchColumn();
    }
    $wpRoleMap = [
        'ADMIN' => ['administrator', 10],
        'COMUNAL_OIRS' => ['comunal_oirs', 7],
        'DIRECCION' => ['direccion_cesfam', 2],
        'LOCAL_OIRS' => ['local_oirs', 5],
        'WP_EDITOR' => ['editor', 7],
    ];

    $pdo->exec('DELETE FROM wp_roles_asignacion WHERE id_usuario NOT IN (SELECT ID FROM wp_users)');

    $stmtChkRol = $pdo->prepare('SELECT rol_sistema FROM wp_roles_asignacion WHERE id_usuario = :uid LIMIT 1');
    $stmtDelRolUser = $pdo->prepare('DELETE FROM wp_roles_asignacion WHERE id_usuario = :uid');

    foreach ($usuarios as [$login, $plainPass, $email, $displayName, $rol, $centroNombre]) {
        $hash = password_hash($plainPass, PASSWORD_BCRYPT, ['cost' => 12]);
        $params = [
            ':login' => $login,
            ':pass' => $hash,
            ':email' => $email,
            ':name' => $displayName,
        ];
        if ($driver === 'mysql') {
            $params[':nicename'] = strtolower(str_replace('.', '-', $login));
            $params[':reg'] = date('Y-m-d H:i:s');
        }
        $stmtUser->execute($params);
        $stmtGetUser->execute([':login' => $login]);
        $uid = (int) $stmtGetUser->fetchColumn();

        $stmtGetCentro->execute([':nombre' => $centroNombre]);
        $cid = (int) $stmtGetCentro->fetchColumn();

        $stmtChkRol->execute([':uid' => $uid]);
        $rolExistente = $stmtChkRol->fetchColumn();
        if ($rolExistente === false) {
            $stmtRol->execute([':uid' => $uid, ':rol' => $rol, ':cid' => $cid]);
        } elseif ($login === 'admin.dsm' && $rolExistente !== 'ADMIN') {
            $stmtDelRolUser->execute([':uid' => $uid]);
            $stmtRol->execute([':uid' => $uid, ':rol' => 'ADMIN', ':cid' => $cid]);
        }

        if ($hasWpUsermeta && isset($wpRoleMap[$rol])) {
            [$wpSlug, $wpLevel] = $wpRoleMap[$rol];
            $capsSerialized = serialize([$wpSlug => true]);
            $stmtChk = $pdo->prepare("SELECT umeta_id FROM wp_usermeta WHERE user_id = :uid AND meta_key = :mk LIMIT 1");
            foreach (['wp_capabilities' => $capsSerialized, 'wp_user_level' => (string) $wpLevel] as $mKey => $mVal) {
                $stmtChk->execute([':uid' => $uid, ':mk' => $mKey]);
                if ($stmtChk->fetchColumn() === false) {
                    $pdo->prepare("INSERT INTO wp_usermeta (user_id, meta_key, meta_value) VALUES (:uid, :mk, :mv)")
                        ->execute([':uid' => $uid, ':mk' => $mKey, ':mv' => $mVal]);
                }
            }
        }
    }

    // 4. Folios de demostración distribuidos en los 6 establecimientos (idempotentes por codigo_seguimiento)
    $getCentroId = static function (string $nombre) use ($stmtGetCentro): int {
        $stmtGetCentro->execute([':nombre' => $nombre]);
        return (int) $stmtGetCentro->fetchColumn();
    };

    $idPlc = $getCentroId('CESFAM Padre Las Casas');
    $idColinas = $getCentroId('CESFAM Las Colinas');
    $idPulmahue = $getCentroId('CESFAM Pulmahue');
    $idConun = $getCentroId('CESFAM Conunhuenu');
    $idSar = $getCentroId('SAR Padre Las Casas');
    $idSanRamon = $getCentroId('Posta Rural San Ramón');

    $stmtFolio = $pdo->prepare(
        "{$insertIgnore} wp_oirs_folios
        (codigo_seguimiento, tipo_solicitud, canal_ingreso, id_establecimiento, run_solicitante,
         nombres_solicitante, apellidos_solicitante, email_solicitante, autoriza_email,
         descripcion_caso, fecha_ingreso, fecha_limite_legal, estado_ticket, unidad_derivada, resolucion_formal, dias_consumidos_cierre)
        VALUES (:cod, :tipo, :canal, :est, :run, :nom, :ape, :email, :aut, :desc, :fing, :flim, :estado, :uni, :res, :dias)"
    );

    $ejemplos = [
        [
            ':cod' => 'PLC-OIRS-2026-000101', ':tipo' => 'RECLAMO', ':canal' => 'WEB', ':est' => $idColinas,
            ':run' => '14552120-8', ':nom' => 'Carlos', ':ape' => 'Marileo', ':email' => 'c.marileo@ejemplo.cl', ':aut' => 1,
            ':desc' => 'Extensa fila matinal y falta de números de atención para tercera edad en ventanilla SOME.',
            ':fing' => '2026-11-05 09:15:00', ':flim' => '2026-11-26 23:59:59', ':estado' => 'DERIVADO', ':uni' => 'SOME',
            ':res' => null, ':dias' => null
        ],
        [
            ':cod' => 'PLC-OIRS-2026-000102', ':tipo' => 'RECLAMO', ':canal' => 'WEB', ':est' => $idColinas,
            ':run' => '16204912-3', ':nom' => 'María', ':ape' => 'Huenchumil', ':email' => 'm.huenchumil@ejemplo.cl', ':aut' => 1,
            ':desc' => 'Demora en la entrega de medicamentos de hipertensión para adulto mayor en Farmacia Las Colinas.',
            ':fing' => '2026-11-10 11:20:00', ':flim' => '2026-12-01 23:59:59', ':estado' => 'EN_PROCESO', ':uni' => 'Farmacia',
            ':res' => null, ':dias' => null
        ],
        [
            ':cod' => 'PLC-OIRS-2026-000103', ':tipo' => 'CONSULTA', ':canal' => 'MESON_PAPEL', ':est' => $idSanRamon,
            ':run' => '9120443-1', ':nom' => 'Segundo', ':ape' => 'Catrileo', ':email' => null, ':aut' => 0,
            ':desc' => 'Consulta sobre fechas de ronda dental e inmunización en sector Huichahue Km 22.',
            ':fing' => '2026-11-20 10:00:00', ':flim' => '2026-12-14 23:59:59', ':estado' => 'PENDIENTE', ':uni' => 'Ronda Médica',
            ':res' => null, ':dias' => null
        ],
        [
            ':cod' => 'PLC-OIRS-2026-000104', ':tipo' => 'RECLAMO', ':canal' => 'WEB', ':est' => $idPlc,
            ':run' => '10456789-2', ':nom' => 'Pedro', ':ape' => 'Calfuqueo', ':email' => 'p.calfuqueo@ejemplo.cl', ':aut' => 1,
            ':desc' => 'Reclamo por demora en ventanilla de asignación de horas médicas en CESFAM Padre Las Casas.',
            ':fing' => '2026-10-01 08:30:00', ':flim' => '2026-10-23 23:59:59', ':estado' => 'CERRADO', ':uni' => 'SOME',
            ':res' => 'Se instruyó revisión interna en SOME, se capacitó al personal y se asignó hora prioritaria.', ':dias' => 9
        ],
        [
            ':cod' => 'PLC-OIRS-2026-000105', ':tipo' => 'RECLAMO', ':canal' => 'WEB', ':est' => $idPulmahue,
            ':run' => '15326483-K', ':nom' => 'Elena', ':ape' => 'Cayul', ':email' => 'e.cayul@ejemplo.cl', ':aut' => 1,
            ':desc' => 'Solicitud de reprogramación de control dental pediátrico pendiente sin respuesta oportuna.',
            ':fing' => '2026-10-28 09:40:00', ':flim' => '2026-11-18 23:59:59', ':estado' => 'PENDIENTE', ':uni' => 'Dental',
            ':res' => null, ':dias' => null
        ],
        [
            ':cod' => 'PLC-OIRS-2026-000106', ':tipo' => 'SUGERENCIA', ':canal' => 'WEB', ':est' => $idConun,
            ':run' => '12345678-5', ':nom' => 'Luis', ':ape' => 'Paillalef', ':email' => 'l.paillalef@ejemplo.cl', ':aut' => 1,
            ':desc' => 'Sugerencia para habilitar fila preferencial de embarazadas y adultos mayores en toma de muestras.',
            ':fing' => '2026-11-12 14:15:00', ':flim' => '2026-12-03 23:59:59', ':estado' => 'EN_PROCESO', ':uni' => 'Atención Médica',
            ':res' => null, ':dias' => null
        ],
        [
            ':cod' => 'PLC-OIRS-2026-000107', ':tipo' => 'FELICITACION', ':canal' => 'WEB', ':est' => $idSar,
            ':run' => '16204912-7', ':nom' => 'Patricia', ':ape' => 'Nahuelpán', ':email' => 'p.nahuelpan@ejemplo.cl', ':aut' => 1,
            ':desc' => 'Felicitación al equipo de turno nocturno del SAR por rápida categorización y trato humano.',
            ':fing' => '2026-11-24 21:10:00', ':flim' => '2026-12-16 23:59:59', ':estado' => 'DERIVADO', ':uni' => 'Urgencias SAR',
            ':res' => null, ':dias' => null
        ],
    ];

    foreach ($ejemplos as $row) {
        $stmtFolio->execute($row);
    }

    // 5. Inicializar almacén JSON documental y configuración global si no existen
    $jsonDir = dirname(__DIR__) . '/storage/json';
    if (!is_dir($jsonDir)) {
        mkdir($jsonDir, 0775, true);
    }
    foreach (['encuestas_satisfaccion.json', 'bitacora_auditoria.json', 'jti_consumidos.json'] as $file) {
        $full = $jsonDir . '/' . $file;
        if (!file_exists($full)) {
            file_put_contents($full, "[]\n");
        }
    }

    $configPath = $jsonDir . '/config_global.json';
    if (!file_exists($configPath)) {
        file_put_contents($configPath, json_encode([
            'plazo_legal_dias_habiles' => 15,
            'umbral_rojo_dias' => 2,
            'umbral_amarillo_dias' => 5,
            'max_intentos_login' => 5,
            'minutos_bloqueo_login' => 15,
            'limite_filas_bandeja' => 100,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n");
    }

    $portalConfigPath = $jsonDir . '/portal_config.json';
    if (!file_exists($portalConfigPath)) {
        file_put_contents(
            $portalConfigPath,
            json_encode(\DsmOirs\JsonStoreService::portalConfigDefaults(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n"
        );
    }
}

if (PHP_SAPI === 'cli' && realpath($argv[0] ?? '') === __FILE__) {
    $pdo = Database::connect();
    runSeed($pdo);
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    echo "Seed ejecutado correctamente en driver={$driver} y storage/json/.\n";
}
