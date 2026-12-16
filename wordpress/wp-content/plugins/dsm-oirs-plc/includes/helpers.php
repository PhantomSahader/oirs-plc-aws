<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

function dsm_oirs_json_dir(): string
{
    if (defined('DSM_OIRS_JSON_DIR') && DSM_OIRS_JSON_DIR !== '') {
        return rtrim((string) DSM_OIRS_JSON_DIR, '/\\');
    }
    $appDir = defined('DSM_OIRS_APP_DIR')
        ? rtrim((string) DSM_OIRS_APP_DIR, '/\\')
        : (dirname(rtrim(ABSPATH, '/\\')) . DIRECTORY_SEPARATOR . 'dsm-oirs-app');
    $sharedDir = $appDir . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'json';
    if (is_dir($appDir)) {
        if (!is_dir($sharedDir)) {
            @mkdir($sharedDir, 0775, true);
        }
        return $sharedDir;
    }
    $fallback = WP_CONTENT_DIR . DIRECTORY_SEPARATOR . 'dsm-oirs-storage';
    if (!is_dir($fallback)) {
        @mkdir($fallback, 0775, true);
    }
    return $fallback;
}

function dsm_oirs_json_path(string $filename): string
{
    return dsm_oirs_json_dir() . DIRECTORY_SEPARATOR . $filename;
}

function dsm_oirs_read_json(string $filename, array $default = []): array
{
    $path = dsm_oirs_json_path($filename);
    if (!file_exists($path)) {
        return $default;
    }
    $decoded = json_decode((string) file_get_contents($path), true);
    return is_array($decoded) ? $decoded : $default;
}

function dsm_oirs_write_json(string $filename, array $data): bool
{
    $dir = dsm_oirs_json_dir();
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $path = dsm_oirs_json_path($filename);
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    return @file_put_contents($path, $json, LOCK_EX) !== false;
}

function dsm_oirs_get_config_global(): array
{
    $defaults = [
        'plazo_legal_dias_habiles' => 15,
        'umbral_rojo_dias' => 2,
        'umbral_amarillo_dias' => 5,
        'max_intentos_login' => 5,
        'minutos_bloqueo_login' => 15,
        'limite_filas_bandeja' => 100,
    ];
    return array_merge($defaults, dsm_oirs_read_json('config_global.json', []));
}

function dsm_oirs_portal_config_defaults(): array
{
    return [
        'institucion_nombre' => 'PADRE LAS CASAS',
        'institucion_subtitulo' => 'Departamento de Salud Municipal',
        'portal_subtitulo' => 'Atención Ciudadana OIRS',
        'barra_saludo' => 'Mari mari kom pu che • Atención Primaria de Salud',
        'hero_badge' => 'Red de Salud Municipal • Padre Las Casas',
        'hero_titulo' => '¿En qué te podemos ayudar hoy?',
        'hero_descripcion' => 'Envía tus reclamos, consultas o felicitaciones a tu CESFAM con respuesta garantizada en un máximo de 15 días hábiles, o evalúa la atención recibida de forma 100% anónima.',
        'telefono_contacto' => '452 590400',
        'telefono_urgencias' => '131',
        'email_contacto' => 'oirs@padrelascasas.cl',
        'direccion_institucional' => 'Av. Maquehue N° 1420, Padre Las Casas, La Araucanía.',
        'footer_descripcion' => 'Departamento de Salud Municipal (DSM). Portal oficial de atención ciudadana OIRS y evaluación de satisfacción usuaria.',
        'footer_creditos' => '© 2026 Departamento de Salud Municipal — Ilustre Municipalidad de Padre Las Casas • Analista Programador INACAP',
        'encuesta_titulo' => '¿Cómo fue tu atención hoy?',
        'encuesta_subtitulo' => 'Tu respuesta nos ayuda a mejorar los CESFAM. No guardamos tu nombre, RUT ni dirección IP.',
        'unidades_derivacion' => ['SOME', 'Farmacia', 'Atención Médica', 'Dental', 'Urgencias SAR', 'Dirección Médica'],
        'portal_embed_url' => '',
        'ocultar_chrome_en_embed' => false,
        'aviso_activo' => true,
        'aviso_tipo' => 'info',
        'aviso_titulo' => 'Atención Presencial y Red de Urgencias',
        'aviso_texto' => 'Mesón OIRS en CESFAM de lunes a viernes (08:00 a 16:30 hrs). Urgencias SAR Padre Las Casas operativo 24 horas.',
        'color_primario' => '#0063B9',
        'color_secundario' => '#09579C',
        'color_acento' => '#C41E3A',
        'mostrar_accesos_demo' => true,
        'tipologias_oirs' => [
            ['codigo' => 'RECLAMO', 'etiqueta' => 'Reclamo', 'activa' => true],
            ['codigo' => 'CONSULTA', 'etiqueta' => 'Consulta', 'activa' => true],
            ['codigo' => 'SUGERENCIA', 'etiqueta' => 'Sugerencia', 'activa' => true],
            ['codigo' => 'SOLICITUD', 'etiqueta' => 'Solicitud', 'activa' => true],
            ['codigo' => 'FELICITACION', 'etiqueta' => 'Felicitación', 'activa' => true],
        ],
        'dimensiones_encuesta' => [
            ['clave' => 'trato_personal', 'titulo' => 'Trato y Amabilidad del Personal', 'pregunta' => '¿Fueron respetuosos y claros al atenderte?', 'activa' => true],
            ['clave' => 'tiempo_espera', 'titulo' => 'Tiempos de Espera', 'pregunta' => '¿Esperaste un tiempo razonable en atención o farmacia?', 'activa' => true],
            ['clave' => 'infraestructura_limpieza', 'titulo' => 'Limpieza y Comodidad del Recinto', 'pregunta' => '¿Estaban limpias las salas de espera y boxes?', 'activa' => true],
            ['clave' => 'claridad_indicaciones_medicas', 'titulo' => 'Claridad de Indicaciones Médicas', 'pregunta' => '¿El profesional explicó con palabras sencillas tu tratamiento?', 'activa' => true],
        ],
        'plantillas_respuesta' => [
            [
                'titulo' => 'Acoge reclamo y asigna atención prioritaria',
                'contenido' => 'Se revisó su solicitud junto a la jefatura del establecimiento, instruyendo medidas correctivas en la unidad correspondiente y coordinando atención prioritaria conforme a la Ley N.° 20.584.',
            ],
            [
                'titulo' => 'Respuesta informativa a consulta ciudadana',
                'contenido' => 'En atención a su consulta ingresada en OIRS Salud Padre Las Casas, informamos los horarios, requisitos y canales vigentes del establecimiento para acceder a la prestación consultada.',
            ],
            [
                'titulo' => 'Agradecimiento y derivación de sugerencia',
                'contenido' => 'Agradecemos su sugerencia ciudadana. Fue incorporada en la revisión del equipo de calidad del establecimiento para fortalecer la mejora continua de nuestra atención primaria.',
            ],
            [
                'titulo' => 'Reconocimiento institucional por felicitación',
                'contenido' => 'Agradecemos sinceramente su felicitación. Su mensaje fue compartido con la dirección y el equipo de salud del establecimiento como reconocimiento a su compromiso con la comunidad.',
            ],
        ],
        'comunicados_portal' => [
            [
                'titulo' => 'Campaña de Vacunación y Atención Preventiva 2026',
                'fecha' => '2026-12-12',
                'categoria' => 'Salud Preventiva',
                'resumen' => 'Acércate a tu CESFAM o Posta Rural de lunes a viernes con tu cédula de identidad para actualizar tus controles preventivos anuales.',
                'activo' => true,
            ],
            [
                'titulo' => 'Atención de Urgencia 24/7 en SAR Padre Las Casas',
                'fecha' => '2026-12-10',
                'categoria' => 'Red de Urgencias',
                'resumen' => 'El Servicio de Atención Primaria de Urgencia de Alta Resolutividad (SAR) atiende las 24 horas ante urgencias respiratorias y generales.',
                'activo' => true,
            ],
        ],
        'faqs_portal' => [
            [
                'pregunta' => '¿En cuántos días recibiré respuesta oficial a mi solicitud OIRS?',
                'respuesta' => 'Por Ley N.° 20.584, el plazo máximo legal es de 15 días hábiles, descontando automáticamente sábados, domingos y feriados legales.',
                'activa' => true,
            ],
            [
                'pregunta' => '¿La encuesta de satisfacción guarda mi RUT, nombre o dirección IP?',
                'respuesta' => 'No. Cumpliendo la Ley N.° 19.628, la encuesta utiliza un token efímero anónimo y jamás almacena RUT, nombre, correo ni dirección IP.',
                'activa' => true,
            ],
            [
                'pregunta' => '¿Puedo ingresar un reclamo o solicitud en nombre de un adulto mayor o hijo?',
                'respuesta' => 'Sí. En el Paso 3 del formulario marca la opción "Estoy escribiendo en nombre de otra persona" para indicar los datos del paciente representado.',
                'activa' => true,
            ],
        ],
        'detalle_centros' => [
            'CESFAM Padre Las Casas' => ['horario' => 'Lun a Vie 08:00 - 20:00 hrs', 'direccion' => 'Av. Pleiteado N° 682, Padre Las Casas', 'telefono' => '452 590410'],
            'CESFAM Las Colinas' => ['horario' => 'Lun a Vie 08:00 - 20:00 hrs', 'direccion' => 'Villa Las Colinas, Padre Las Casas', 'telefono' => '452 590420'],
            'CESFAM Pulmahue' => ['horario' => 'Lun a Vie 08:00 - 20:00 hrs', 'direccion' => 'Av. Pulmahue N° 1350, Padre Las Casas', 'telefono' => '452 590430'],
            'CESFAM Conunhuenu' => ['horario' => 'Lun a Vie 08:00 - 20:00 hrs', 'direccion' => 'Sector Conunhuenu, Padre Las Casas', 'telefono' => '452 590440'],
            'SAR Padre Las Casas' => ['horario' => 'Atención Urgencia 24/7 (Todos los días)', 'direccion' => 'Acceso Sur Padre Las Casas', 'telefono' => '452 590450'],
            'Posta Rural San Ramón' => ['horario' => 'Lun a Vie 08:30 - 16:30 hrs • Ronda Médica', 'direccion' => 'Sector Rural San Ramón Km 18', 'telefono' => '452 590460'],
        ],
    ];
}

function dsm_oirs_get_portal_config(): array
{
    return array_merge(dsm_oirs_portal_config_defaults(), dsm_oirs_read_json('portal_config.json', []));
}

function dsm_oirs_resolve_portal_url(): string
{
    $pc = dsm_oirs_get_portal_config();
    $custom = trim((string) ($pc['portal_embed_url'] ?? ''));
    if ($custom !== '') {
        if (str_starts_with($custom, '/')) {
            return home_url($custom);
        }
        return $custom;
    }
    $opt = trim((string) get_option('dsm_oirs_portal_embed_url', ''));
    if ($opt !== '') {
        return $opt;
    }
    $home = home_url('/');
    if (str_contains($home, ':8081')) {
        return 'http://127.0.0.1:8080/';
    }
    return home_url('/oirs/');
}

function dsm_oirs_registrar_auditoria_wp(int $idUsuario, string $rol, string $evento, ?int $idFolioAfectado, array $detalle): void
{
    $dir = dsm_oirs_json_dir();
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $path = dsm_oirs_json_path('bitacora_auditoria.json');
    $fp = @fopen($path, 'c+');
    if ($fp === false) {
        return;
    }

    try {
        flock($fp, LOCK_EX);
        $raw = stream_get_contents($fp);
        $logs = json_decode($raw ?: '[]', true);
        if (!is_array($logs)) {
            $logs = [];
        }

        $hashAnterior = empty($logs)
            ? str_repeat('0', 64)
            : (string) ($logs[count($logs) - 1]['hash_integridad'] ?? str_repeat('0', 64));

        $entry = [
            '_id' => bin2hex(random_bytes(12)),
            'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
            'id_usuario_responsable' => $idUsuario,
            'rol_usuario' => $rol,
            'evento' => $evento,
            'id_folio_afectado' => $idFolioAfectado,
            'contexto_origen' => [
                'canal' => 'WORDPRESS',
                'ip' => (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'),
                'navegador' => mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? 'WordPress Admin'), 0, 40),
                'ruta' => (string) ($_SERVER['REQUEST_URI'] ?? '/wp-admin/'),
            ],
            'detalle_transaccion' => $detalle,
            'hash_anterior' => $hashAnterior,
        ];
        $entry['hash_integridad'] = hash('sha256', json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $logs[] = $entry;

        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($logs, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
        fflush($fp);
    } finally {
        flock($fp, LOCK_UN);
        fclose($fp);
    }
}

function dsm_oirs_verificar_cadena_sha256(): bool
{
    $logs = dsm_oirs_read_json('bitacora_auditoria.json', []);
    $expectedPrev = str_repeat('0', 64);
    foreach ($logs as $entry) {
        if (($entry['hash_anterior'] ?? '') !== $expectedPrev) {
            return false;
        }
        $storedHash = (string) ($entry['hash_integridad'] ?? '');
        $copy = $entry;
        unset($copy['hash_integridad']);
        $recalc = hash('sha256', json_encode($copy, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        if (!hash_equals($storedHash, $recalc)) {
            return false;
        }
        $expectedPrev = $storedHash;
    }
    return true;
}

function dsm_oirs_normalizar_clave_centro(string $nombre): string
{
    $sinAcentos = strtr($nombre, [
        'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ñ' => 'N',
        'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n',
    ]);
    $upper = strtoupper(trim($sinAcentos));
    return preg_replace('/[^A-Z0-9]+/', '_', $upper) ?: 'OTRO';
}

function dsm_oirs_normalizar_run(string $run): string
{
    $limpio = strtoupper(preg_replace('/[^0-9kK]/', '', trim($run)) ?? '');
    if (strlen($limpio) < 2) {
        return $limpio;
    }
    return substr($limpio, 0, -1) . '-' . substr($limpio, -1);
}

function dsm_oirs_validar_run(string $run): bool
{
    $limpio = strtoupper(preg_replace('/[^0-9kK]/', '', trim($run)) ?? '');
    if (strlen($limpio) < 8 || strlen($limpio) > 9) {
        return false;
    }
    $cuerpo = substr($limpio, 0, -1);
    $dv = substr($limpio, -1);
    if (!ctype_digit($cuerpo)) {
        return false;
    }
    $suma = 0;
    $mult = 2;
    for ($i = strlen($cuerpo) - 1; $i >= 0; $i--) {
        $suma += ((int) $cuerpo[$i]) * $mult;
        $mult = $mult < 7 ? $mult + 1 : 2;
    }
    $resto = 11 - ($suma % 11);
    $esp = $resto === 11 ? '0' : ($resto === 10 ? 'K' : (string) $resto);
    return $dv === $esp;
}

function dsm_oirs_obtener_feriados_wp(): array
{
    global $wpdb;
    $tabla = $wpdb->prefix . 'feriados';
    $rows = $wpdb->get_col("SELECT fecha FROM {$tabla}");
    return is_array($rows) ? array_map('strval', $rows) : [];
}

function dsm_oirs_calcular_fecha_limite_wp(string $fechaInicio, int $diasHabiles = 15): string
{
    $feriados = dsm_oirs_obtener_feriados_wp();
    $zona = new DateTimeZone('America/Santiago');
    $fecha = new DateTimeImmutable($fechaInicio, $zona);
    $contados = 0;
    while ($contados < $diasHabiles) {
        $fecha = $fecha->modify('+1 day');
        $esFinde = (int) $fecha->format('N') >= 6;
        $esFeriado = in_array($fecha->format('Y-m-d'), $feriados, true);
        if (!$esFinde && !$esFeriado) {
            $contados++;
        }
    }
    return $fecha->format('Y-m-d 23:59:59');
}

function dsm_oirs_dias_habiles_restantes_wp(string $desde, string $hasta): int
{
    $feriados = dsm_oirs_obtener_feriados_wp();
    $zona = new DateTimeZone('America/Santiago');
    $inicio = new DateTimeImmutable(substr($desde, 0, 10), $zona);
    $fin = new DateTimeImmutable(substr($hasta, 0, 10), $zona);
    if ($fin < $inicio) {
        $mora = 0;
        $cursor = $fin;
        while ($cursor < $inicio) {
            $cursor = $cursor->modify('+1 day');
            if ((int) $cursor->format('N') < 6 && !in_array($cursor->format('Y-m-d'), $feriados, true)) {
                $mora++;
            }
        }
        return -$mora;
    }
    $dias = 0;
    $cursor = $inicio;
    while ($cursor < $fin) {
        $cursor = $cursor->modify('+1 day');
        if ((int) $cursor->format('N') < 6 && !in_array($cursor->format('Y-m-d'), $feriados, true)) {
            $dias++;
        }
    }
    return $dias;
}

function dsm_oirs_get_wp_staff_context(): array
{
    global $wpdb;
    $user = wp_get_current_user();
    $uid = (int) ($user->ID ?? 0);
    $tablaRol = $wpdb->prefix . 'roles_asignacion';
    $tablaEst = $wpdb->prefix . 'establecimientos';

    $row = null;
    if ($uid > 0) {
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT r.rol_sistema, r.id_establecimiento, e.nombre_centro
             FROM {$tablaRol} r
             LEFT JOIN {$tablaEst} e ON e.id_establecimiento = r.id_establecimiento
             WHERE r.id_usuario = %d LIMIT 1",
            $uid
        ), ARRAY_A);
    }

    $wpRole = $user->roles[0] ?? '';
    $mapa = [
        'administrator' => 'ADMIN',
        'comunal_oirs' => 'COMUNAL_OIRS',
        'direccion_cesfam' => 'DIRECCION',
        'local_oirs' => 'LOCAL_OIRS',
        'editor' => 'WP_EDITOR',
        'author' => 'WP_EDITOR',
    ];
    $rol = current_user_can('manage_options')
        ? 'ADMIN'
        : (string) ($row['rol_sistema'] ?? ($mapa[$wpRole] ?? 'WP_EDITOR'));

    return [
        'ID' => $uid,
        'user_login' => (string) ($user->user_login ?? ''),
        'display_name' => (string) ($user->display_name ?? ''),
        'rol_sistema' => $rol,
        'id_establecimiento' => (int) ($row['id_establecimiento'] ?? 1),
        'nombre_centro' => (string) ($row['nombre_centro'] ?? 'Red Comunal'),
    ];
}

function dsm_oirs_wp_can_manage_folio(array $ctx, int $idFolio): bool
{
    global $wpdb;
    if (in_array($ctx['rol_sistema'], ['ADMIN', 'COMUNAL_OIRS'], true)) {
        return true;
    }
    if ($ctx['rol_sistema'] !== 'LOCAL_OIRS') {
        return false;
    }
    $tabla = $wpdb->prefix . 'oirs_folios';
    $est = $wpdb->get_var($wpdb->prepare("SELECT id_establecimiento FROM {$tabla} WHERE id_folio = %d", $idFolio));
    return $est !== null && (int) $est === (int) $ctx['id_establecimiento'];
}

function dsm_oirs_tablas_listado_existe(): bool
{
    global $wpdb;
    $tabla = $wpdb->prefix . 'oirs_folios';
    return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $tabla)) === $tabla;
}

function dsm_oirs_wp_redirect_tab(string $tab, string $msg = '', string $err = ''): void
{
    $args = ['page' => 'dsm-oirs-plc', 'tab' => $tab];
    if ($msg !== '') {
        $args['dsm_msg'] = $msg;
    }
    if ($err !== '') {
        $args['dsm_err'] = $err;
    }
    wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
    exit;
}
