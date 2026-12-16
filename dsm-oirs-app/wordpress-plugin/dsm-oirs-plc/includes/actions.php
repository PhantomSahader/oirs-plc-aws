<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

function dsm_oirs_require_wp_staff(string $tab = 'bandeja'): array
{
    if (!is_user_logged_in() || (!current_user_can('dsm_acceder_panel') && !current_user_can('manage_options'))) {
        wp_die('Acceso denegado: su perfil no opera expedientes OIRS.');
    }
    check_admin_referer('dsm_oirs_wp_action');
    $ctx = dsm_oirs_get_wp_staff_context();
    if ($ctx['rol_sistema'] === 'WP_EDITOR') {
        wp_die('Acceso denegado: el perfil Editor de Noticias WordPress no tiene acceso a expedientes OIRS (Ley N.° 19.628).');
    }
    return $ctx;
}

add_action('admin_post_dsm_oirs_meson', static function (): void {
    global $wpdb;
    $ctx = dsm_oirs_require_wp_staff('bandeja');
    if (!in_array($ctx['rol_sistema'], ['ADMIN', 'COMUNAL_OIRS', 'LOCAL_OIRS'], true)) {
        dsm_oirs_wp_redirect_tab('bandeja', '', 'Su perfil no puede digitalizar solicitudes.');
    }

    $runRaw = sanitize_text_field((string) ($_POST['run_solicitante'] ?? ''));
    if (!dsm_oirs_validar_run($runRaw)) {
        dsm_oirs_wp_redirect_tab('bandeja', '', 'RUN inválido según Módulo 11.');
    }
    $run = dsm_oirs_normalizar_run($runRaw);
    $tipo = strtoupper(sanitize_text_field((string) ($_POST['tipo_solicitud'] ?? 'RECLAMO')));
    if (!in_array($tipo, ['RECLAMO', 'CONSULTA', 'SUGERENCIA', 'SOLICITUD', 'FELICITACION'], true)) {
        $tipo = 'RECLAMO';
    }
    $nombres = sanitize_text_field((string) ($_POST['nombres_solicitante'] ?? 'Usuario Mesón'));
    $desc = sanitize_textarea_field((string) ($_POST['descripcion_caso'] ?? ''));
    if (trim($desc) === '') {
        dsm_oirs_wp_redirect_tab('bandeja', '', 'Debe ingresar la descripción del requerimiento.');
    }

    $centroId = in_array($ctx['rol_sistema'], ['ADMIN', 'COMUNAL_OIRS'], true)
        ? max(1, (int) ($_POST['id_establecimiento'] ?? $ctx['id_establecimiento']))
        : (int) $ctx['id_establecimiento'];

    $cfg = dsm_oirs_get_config_global();
    $plazoDias = (int) ($cfg['plazo_legal_dias_habiles'] ?? 15);
    $tz = new DateTimeZone('America/Santiago');
    $fechaIngreso = (new DateTimeImmutable('now', $tz))->format('Y-m-d H:i:s');
    $fechaLimite = dsm_oirs_calcular_fecha_limite_wp($fechaIngreso, $plazoDias);

    $tabla = $wpdb->prefix . 'oirs_folios';
    $wpdb->insert($tabla, [
        'tipo_solicitud' => $tipo,
        'canal_ingreso' => 'MESON_PAPEL',
        'id_establecimiento' => $centroId,
        'run_solicitante' => $run,
        'nombres_solicitante' => $nombres ?: 'Usuario Mesón',
        'apellidos_solicitante' => '(Mesón WP)',
        'autoriza_email' => 0,
        'descripcion_caso' => $desc,
        'fecha_ingreso' => $fechaIngreso,
        'fecha_limite_legal' => $fechaLimite,
        'estado_ticket' => 'PENDIENTE',
        'unidad_derivada' => 'Mesón OIRS',
        'id_usuario_gestor' => $ctx['ID'],
    ]);
    $idFolio = (int) $wpdb->insert_id;
    $codigo = sprintf('PLC-OIRS-%s-%06d', substr($fechaIngreso, 0, 4), $idFolio);
    $wpdb->update($tabla, ['codigo_seguimiento' => $codigo], ['id_folio' => $idFolio]);

    dsm_oirs_registrar_auditoria_wp($ctx['ID'], $ctx['rol_sistema'], 'WP_DIGITALIZACION_PAPEL', $idFolio, [
        'codigo' => $codigo,
        'establecimiento' => $centroId,
    ]);
    dsm_oirs_wp_redirect_tab('bandeja', "Folio {$codigo} ingresado desde WordPress.");
});

add_action('admin_post_dsm_oirs_estado', static function (): void {
    global $wpdb;
    $ctx = dsm_oirs_require_wp_staff('bandeja');
    $idFolio = (int) ($_POST['id_folio'] ?? 0);
    $nuevoEstado = strtoupper(sanitize_text_field((string) ($_POST['estado_ticket'] ?? '')));

    if (!dsm_oirs_wp_can_manage_folio($ctx, $idFolio)) {
        dsm_oirs_wp_redirect_tab('bandeja', '', 'Acceso denegado sobre este expediente.');
    }
    if (!in_array($nuevoEstado, ['PENDIENTE', 'EN_PROCESO', 'DERIVADO'], true)) {
        dsm_oirs_wp_redirect_tab('bandeja', '', 'Estado inválido.');
    }

    $tabla = $wpdb->prefix . 'oirs_folios';
    $prev = $wpdb->get_row($wpdb->prepare("SELECT estado_ticket, codigo_seguimiento FROM {$tabla} WHERE id_folio = %d", $idFolio), ARRAY_A);
    if (!$prev) {
        dsm_oirs_wp_redirect_tab('bandeja', '', 'Folio no encontrado.');
    }

    $wpdb->update($tabla, ['estado_ticket' => $nuevoEstado, 'id_usuario_gestor' => $ctx['ID']], ['id_folio' => $idFolio]);
    dsm_oirs_registrar_auditoria_wp($ctx['ID'], $ctx['rol_sistema'], 'WP_CAMBIO_ESTADO_TICKET', $idFolio, [
        'codigo' => $prev['codigo_seguimiento'],
        'antes' => ['estado' => $prev['estado_ticket']],
        'despues' => ['estado' => $nuevoEstado],
    ]);
    dsm_oirs_wp_redirect_tab('bandeja', "Estado de {$prev['codigo_seguimiento']} actualizado a {$nuevoEstado}.");
});

add_action('admin_post_dsm_oirs_derivar', static function (): void {
    global $wpdb;
    $ctx = dsm_oirs_require_wp_staff('bandeja');
    $idFolio = (int) ($_POST['id_folio'] ?? 0);
    $unidad = sanitize_text_field((string) ($_POST['unidad_derivada'] ?? ''));

    if (!dsm_oirs_wp_can_manage_folio($ctx, $idFolio) || $unidad === '') {
        dsm_oirs_wp_redirect_tab('bandeja', '', 'No autorizado o unidad inválida.');
    }

    $tabla = $wpdb->prefix . 'oirs_folios';
    $prev = $wpdb->get_row($wpdb->prepare("SELECT estado_ticket, unidad_derivada, codigo_seguimiento FROM {$tabla} WHERE id_folio = %d", $idFolio), ARRAY_A);
    if (!$prev) {
        dsm_oirs_wp_redirect_tab('bandeja', '', 'Folio no encontrado.');
    }

    $wpdb->update($tabla, [
        'estado_ticket' => 'DERIVADO',
        'unidad_derivada' => $unidad,
        'id_usuario_gestor' => $ctx['ID'],
    ], ['id_folio' => $idFolio]);

    dsm_oirs_registrar_auditoria_wp($ctx['ID'], $ctx['rol_sistema'], 'WP_DERIVACION_TICKET', $idFolio, [
        'codigo' => $prev['codigo_seguimiento'],
        'antes' => ['estado' => $prev['estado_ticket'], 'unidad' => $prev['unidad_derivada']],
        'despues' => ['estado' => 'DERIVADO', 'unidad' => $unidad],
    ]);
    dsm_oirs_wp_redirect_tab('bandeja', "Folio {$prev['codigo_seguimiento']} derivado a {$unidad}.");
});

add_action('admin_post_dsm_oirs_cerrar', static function (): void {
    global $wpdb;
    $ctx = dsm_oirs_require_wp_staff('bandeja');
    $idFolio = (int) ($_POST['id_folio'] ?? 0);
    $resolucion = sanitize_textarea_field((string) ($_POST['resolucion_formal'] ?? ''));

    if (!dsm_oirs_wp_can_manage_folio($ctx, $idFolio) || trim($resolucion) === '') {
        dsm_oirs_wp_redirect_tab('bandeja', '', 'No autorizado o falta redactar la resolución formal.');
    }

    $tabla = $wpdb->prefix . 'oirs_folios';
    $folio = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$tabla} WHERE id_folio = %d", $idFolio), ARRAY_A);
    if (!$folio) {
        dsm_oirs_wp_redirect_tab('bandeja', '', 'Folio no encontrado.');
    }

    $tz = new DateTimeZone('America/Santiago');
    $hoy = (new DateTimeImmutable('now', $tz))->format('Y-m-d');
    $diasConsumidos = max(1, dsm_oirs_dias_habiles_restantes_wp((string) $folio['fecha_ingreso'], $hoy));

    $wpdb->update($tabla, [
        'estado_ticket' => 'CERRADO',
        'resolucion_formal' => $resolucion,
        'dias_consumidos_cierre' => $diasConsumidos,
        'id_usuario_gestor' => $ctx['ID'],
    ], ['id_folio' => $idFolio]);

    $autoriza = ((int) ($folio['autoriza_email'] ?? 0)) === 1;
    $email = (string) ($folio['email_solicitante'] ?? '');
    $estadoNotif = ($autoriza && is_email($email)) ? 'ENVIADO' : 'RETIRO_PRESENCIAL';
    $destNotif = $estadoNotif === 'ENVIADO' ? $email : 'MESON_ESTABLECIMIENTO';
    $wpdb->insert('notificaciones_log', [
        'id_folio' => $idFolio,
        'destinatario' => $destNotif,
        'asunto' => "Resolución Formal Expediente {$folio['codigo_seguimiento']} — DSM Padre Las Casas",
        'estado_envio' => $estadoNotif,
    ]);

    dsm_oirs_registrar_auditoria_wp($ctx['ID'], $ctx['rol_sistema'], 'WP_CIERRE_RESOLUCION', $idFolio, [
        'codigo' => $folio['codigo_seguimiento'],
        'antes' => ['estado' => $folio['estado_ticket']],
        'despues' => ['estado' => 'CERRADO', 'dias_consumidos' => $diasConsumidos],
        'notificacion' => $estadoNotif,
    ]);
    dsm_oirs_wp_redirect_tab('bandeja', "Folio {$folio['codigo_seguimiento']} cerrado y notificado ({$estadoNotif}).");
});

add_action('admin_post_dsm_oirs_guardar_centro', static function (): void {
    global $wpdb;
    $ctx = dsm_oirs_require_wp_staff('centros');
    if ($ctx['rol_sistema'] !== 'ADMIN') {
        dsm_oirs_wp_redirect_tab('centros', '', 'Solo Administrador puede modificar establecimientos.');
    }

    $id = (int) ($_POST['id_establecimiento'] ?? 0);
    $nombre = sanitize_text_field((string) ($_POST['nombre_centro'] ?? ''));
    $tipo = strtoupper(sanitize_text_field((string) ($_POST['tipo_centro'] ?? 'CESFAM')));
    $comuna = sanitize_text_field((string) ($_POST['comuna'] ?? 'Padre Las Casas'));
    $activo = isset($_POST['activo']) ? ((int) $_POST['activo'] ? 1 : 0) : 1;

    if ($nombre === '' || !in_array($tipo, ['CESFAM', 'CECOSF', 'SAR', 'POSTA_RURAL', 'DSM'], true)) {
        dsm_oirs_wp_redirect_tab('centros', '', 'Datos del establecimiento inválidos.');
    }

    $tabla = $wpdb->prefix . 'establecimientos';
    if ($id > 0) {
        $antes = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$tabla} WHERE id_establecimiento = %d", $id), ARRAY_A);
        $wpdb->update($tabla, ['nombre_centro' => $nombre, 'tipo_centro' => $tipo, 'comuna' => $comuna, 'activo' => $activo], ['id_establecimiento' => $id]);
        dsm_oirs_registrar_auditoria_wp($ctx['ID'], 'ADMIN', 'WP_EDITAR_ESTABLECIMIENTO', null, [
            'antes' => $antes,
            'despues' => compact('id', 'nombre', 'tipo', 'comuna', 'activo'),
        ]);
        dsm_oirs_wp_redirect_tab('centros', "Establecimiento {$nombre} actualizado.");
    } else {
        $wpdb->insert($tabla, ['nombre_centro' => $nombre, 'tipo_centro' => $tipo, 'comuna' => $comuna, 'activo' => $activo]);
        $newId = (int) $wpdb->insert_id;
        dsm_oirs_registrar_auditoria_wp($ctx['ID'], 'ADMIN', 'WP_CREAR_ESTABLECIMIENTO', null, [
            'antes' => null,
            'despues' => ['id' => $newId, 'nombre_centro' => $nombre, 'tipo_centro' => $tipo, 'comuna' => $comuna],
        ]);
        dsm_oirs_wp_redirect_tab('centros', "Establecimiento {$nombre} creado.");
    }
});

add_action('admin_post_dsm_oirs_crear_feriado', static function (): void {
    global $wpdb;
    $ctx = dsm_oirs_require_wp_staff('feriados');
    if ($ctx['rol_sistema'] !== 'ADMIN') {
        dsm_oirs_wp_redirect_tab('feriados', '', 'Solo Administrador puede modificar feriados.');
    }

    $fecha = sanitize_text_field((string) ($_POST['fecha'] ?? ''));
    $glosa = sanitize_text_field((string) ($_POST['glosa'] ?? ''));
    $irr = !empty($_POST['irrenunciable']) ? 1 : 0;
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $fecha, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || $glosa === '') {
        dsm_oirs_wp_redirect_tab('feriados', '', 'Ingrese fecha calendario válida y descripción.');
    }

    $tabla = $wpdb->prefix . 'feriados';
    $existe = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$tabla} WHERE fecha = %s", $fecha));
    if ($existe > 0) {
        dsm_oirs_wp_redirect_tab('feriados', '', 'Ya existe un feriado para esa fecha.');
    }
    $wpdb->insert($tabla, ['fecha' => $fecha, 'glosa' => $glosa, 'irrenunciable' => $irr]);
    dsm_oirs_registrar_auditoria_wp($ctx['ID'], 'ADMIN', 'WP_CREAR_FERIADO', null, [
        'antes' => null,
        'despues' => ['fecha' => $fecha, 'glosa' => $glosa, 'irrenunciable' => $irr],
    ]);
    dsm_oirs_wp_redirect_tab('feriados', "Feriado {$fecha} agregado.");
});

add_action('admin_post_dsm_oirs_actualizar_feriado', static function (): void {
    global $wpdb;
    $ctx = dsm_oirs_require_wp_staff('feriados');
    if ($ctx['rol_sistema'] !== 'ADMIN') {
        dsm_oirs_wp_redirect_tab('feriados', '', 'Solo Administrador puede editar feriados.');
    }
    $id = (int) ($_POST['id_feriado'] ?? 0);
    $fecha = sanitize_text_field((string) ($_POST['fecha'] ?? ''));
    $glosa = sanitize_text_field((string) ($_POST['glosa'] ?? ''));
    $irr = !empty($_POST['irrenunciable']) ? 1 : 0;
    if ($id <= 0 || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $fecha, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || $glosa === '') {
        dsm_oirs_wp_redirect_tab('feriados', '', 'Datos de feriado inválidos.');
    }
    $tabla = $wpdb->prefix . 'feriados';
    $antes = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$tabla} WHERE id_feriado = %d", $id), ARRAY_A);
    if (!$antes) {
        dsm_oirs_wp_redirect_tab('feriados', '', 'Feriado no encontrado.');
    }
    $dup = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$tabla} WHERE fecha = %s AND id_feriado <> %d", $fecha, $id));
    if ($dup > 0) {
        dsm_oirs_wp_redirect_tab('feriados', '', 'Ya existe otro feriado en esa fecha.');
    }
    $wpdb->update($tabla, ['fecha' => $fecha, 'glosa' => $glosa, 'irrenunciable' => $irr], ['id_feriado' => $id]);
    dsm_oirs_registrar_auditoria_wp($ctx['ID'], 'ADMIN', 'WP_EDITAR_FERIADO', null, [
        'antes' => $antes,
        'despues' => ['id_feriado' => $id, 'fecha' => $fecha, 'glosa' => $glosa, 'irrenunciable' => $irr],
    ]);
    dsm_oirs_wp_redirect_tab('feriados', "Feriado {$fecha} actualizado.");
});

add_action('admin_post_dsm_oirs_eliminar_feriado', static function (): void {
    global $wpdb;
    $ctx = dsm_oirs_require_wp_staff('feriados');
    if ($ctx['rol_sistema'] !== 'ADMIN') {
        dsm_oirs_wp_redirect_tab('feriados', '', 'Solo Administrador puede eliminar feriados.');
    }
    $id = (int) ($_POST['id_feriado'] ?? 0);
    $tabla = $wpdb->prefix . 'feriados';
    $antes = $wpdb->get_row($wpdb->prepare("SELECT fecha, glosa FROM {$tabla} WHERE id_feriado = %d", $id), ARRAY_A);
    if ($antes) {
        $wpdb->delete($tabla, ['id_feriado' => $id]);
        dsm_oirs_registrar_auditoria_wp($ctx['ID'], 'ADMIN', 'WP_ELIMINAR_FERIADO', null, ['antes' => $antes, 'despues' => null]);
    }
    dsm_oirs_wp_redirect_tab('feriados', 'Feriado eliminado.');
});

add_action('admin_post_dsm_oirs_guardar_config', static function (): void {
    $ctx = dsm_oirs_require_wp_staff('config');
    if ($ctx['rol_sistema'] !== 'ADMIN') {
        dsm_oirs_wp_redirect_tab('config', '', 'Solo Administrador.');
    }
    $antes = dsm_oirs_get_config_global();
    $nuevo = [
        'plazo_legal_dias_habiles' => max(1, min(60, (int) ($_POST['plazo_legal_dias_habiles'] ?? 15))),
        'umbral_rojo_dias' => max(1, min(10, (int) ($_POST['umbral_rojo_dias'] ?? 2))),
        'umbral_amarillo_dias' => max(2, min(20, (int) ($_POST['umbral_amarillo_dias'] ?? 5))),
        'max_intentos_login' => max(3, min(10, (int) ($_POST['max_intentos_login'] ?? 5))),
        'minutos_bloqueo_login' => max(5, min(120, (int) ($_POST['minutos_bloqueo_login'] ?? 15))),
        'limite_filas_bandeja' => max(10, min(500, (int) ($_POST['limite_filas_bandeja'] ?? 100))),
    ];
    if ($nuevo['umbral_amarillo_dias'] <= $nuevo['umbral_rojo_dias']) {
        $nuevo['umbral_amarillo_dias'] = $nuevo['umbral_rojo_dias'] + 1;
    }
    dsm_oirs_write_json('config_global.json', $nuevo);
    dsm_oirs_registrar_auditoria_wp($ctx['ID'], 'ADMIN', 'WP_CAMBIO_CONFIG_GLOBAL', null, ['antes' => $antes, 'despues' => $nuevo]);
    dsm_oirs_wp_redirect_tab('config', 'Parámetros globales actualizados.');
});

add_action('admin_post_dsm_oirs_reset_config', static function (): void {
    $ctx = dsm_oirs_require_wp_staff('config');
    if ($ctx['rol_sistema'] !== 'ADMIN') {
        dsm_oirs_wp_redirect_tab('config', '', 'Solo Administrador.');
    }
    $antes = dsm_oirs_get_config_global();
    $defaults = [
        'plazo_legal_dias_habiles' => 15,
        'umbral_rojo_dias' => 2,
        'umbral_amarillo_dias' => 5,
        'max_intentos_login' => 5,
        'minutos_bloqueo_login' => 15,
        'limite_filas_bandeja' => 100,
    ];
    dsm_oirs_write_json('config_global.json', $defaults);
    dsm_oirs_registrar_auditoria_wp($ctx['ID'], 'ADMIN', 'WP_RESET_CONFIG_GLOBAL', null, ['antes' => $antes, 'despues' => $defaults]);
    dsm_oirs_wp_redirect_tab('config', 'Parámetros globales restaurados a valores legales de fábrica.');
});

add_action('admin_post_dsm_oirs_guardar_portal', static function (): void {
    $ctx = dsm_oirs_require_wp_staff('portal');
    if ($ctx['rol_sistema'] !== 'ADMIN') {
        dsm_oirs_wp_redirect_tab('portal', '', 'Solo Administrador.');
    }
    $antes = dsm_oirs_get_portal_config();
    $rawUnidades = explode(',', (string) ($_POST['unidades_derivacion'] ?? ''));
    $unidades = array_values(array_unique(array_filter(array_map(
        static fn($u) => mb_substr(sanitize_text_field((string) $u), 0, 50),
        $rawUnidades
    ), static fn(string $u) => $u !== '')));
    if (empty($unidades)) {
        $unidades = $antes['unidades_derivacion'];
    }
    $embedUrl = trim((string) ($_POST['portal_embed_url'] ?? ''));
    if ($embedUrl !== '' && !str_starts_with($embedUrl, '/') && !filter_var($embedUrl, FILTER_VALIDATE_URL)) {
        $embedUrl = '';
    }

    $cleanHex = static function (string $field, string $fallback) use ($antes): string {
        $raw = trim((string) ($_POST[$field] ?? ($antes[$field] ?? $fallback)));
        return preg_match('/^#[0-9A-Fa-f]{6}$/', $raw) ? strtoupper($raw) : (string) ($antes[$field] ?? $fallback);
    };

    // Tipologías OIRS
    $allowedCodes = ['RECLAMO', 'CONSULTA', 'SUGERENCIA', 'SOLICITUD', 'FELICITACION'];
    $tipActivasPost = isset($_POST['tip_activa']) && is_array($_POST['tip_activa']) ? $_POST['tip_activa'] : [];
    $tipEtiqPost = isset($_POST['tip_etiqueta']) && is_array($_POST['tip_etiqueta']) ? $_POST['tip_etiqueta'] : [];
    $tipologias = [];
    $hasTipActiva = false;
    foreach ($allowedCodes as $cod) {
        $etq = mb_substr(sanitize_text_field((string) ($tipEtiqPost[$cod] ?? $cod)), 0, 40);
        $act = !empty($tipActivasPost[$cod]);
        if ($act) {
            $hasTipActiva = true;
        }
        $tipologias[] = [
            'codigo' => $cod,
            'etiqueta' => $etq !== '' ? $etq : ucfirst(strtolower($cod)),
            'activa' => $act,
        ];
    }
    if (!$hasTipActiva) {
        $tipologias[0]['activa'] = true;
    }

    // Dimensiones de Encuesta (resguardo Ley 19.628 contra claves PII)
    $dimTitulos = isset($_POST['dim_titulo']) && is_array($_POST['dim_titulo']) ? $_POST['dim_titulo'] : [];
    $dimPreguntas = isset($_POST['dim_pregunta']) && is_array($_POST['dim_pregunta']) ? $_POST['dim_pregunta'] : [];
    $dimClaves = isset($_POST['dim_clave']) && is_array($_POST['dim_clave']) ? $_POST['dim_clave'] : [];
    $dimActivas = isset($_POST['dim_activa']) && is_array($_POST['dim_activa']) ? $_POST['dim_activa'] : [];
    $forbiddenTokens = ['run', 'rut', 'ip_origen', 'id_folio', 'email', 'correo', 'nombre_solicitante'];
    $dimensiones = [];
    $seenDimKeys = [];
    foreach ($dimTitulos as $i => $rawTit) {
        if (count($dimensiones) >= 8) {
            break;
        }
        $tit = mb_substr(sanitize_text_field((string) $rawTit), 0, 80);
        if ($tit === '') {
            continue;
        }
        $preg = mb_substr(sanitize_text_field((string) ($dimPreguntas[$i] ?? '')), 0, 160);
        $rawKey = strtolower(trim(sanitize_text_field((string) ($dimClaves[$i] ?? ''))));
        if ($rawKey === '') {
            $rawKey = sanitize_title($tit);
        }
        $clave = substr(trim((string) preg_replace('/[^a-z0-9_]+/', '_', $rawKey), '_') ?: ('dimension_' . ($i + 1)), 0, 40);
        $hasPii = false;
        foreach ($forbiddenTokens as $tok) {
            if (str_contains($clave, $tok)) {
                $hasPii = true;
                break;
            }
        }
        if ($hasPii || isset($seenDimKeys[$clave])) {
            continue;
        }
        $seenDimKeys[$clave] = true;
        $dimensiones[] = [
            'clave' => $clave,
            'titulo' => $tit,
            'pregunta' => $preg !== '' ? $preg : 'Califica de 1 a 5 estrellas.',
            'activa' => !empty($dimActivas[$i]),
        ];
    }
    if (empty($dimensiones)) {
        $dimensiones = $antes['dimensiones_encuesta'];
    } elseif (!array_filter($dimensiones, static fn($d) => $d['activa'])) {
        $dimensiones[0]['activa'] = true;
    }

    // Plantillas de respuesta rápida
    $plTitulos = isset($_POST['pl_titulo']) && is_array($_POST['pl_titulo']) ? $_POST['pl_titulo'] : [];
    $plContenidos = isset($_POST['pl_contenido']) && is_array($_POST['pl_contenido']) ? $_POST['pl_contenido'] : [];
    $plantillas = [];
    foreach ($plTitulos as $i => $rawPt) {
        if (count($plantillas) >= 12) {
            break;
        }
        $pt = mb_substr(sanitize_text_field((string) $rawPt), 0, 90);
        $pcnt = mb_substr(sanitize_textarea_field((string) ($plContenidos[$i] ?? '')), 0, 800);
        if ($pt !== '' && $pcnt !== '') {
            $plantillas[] = ['titulo' => $pt, 'contenido' => $pcnt];
        }
    }

    // Detalle informativo por centro
    $detCentrosPost = isset($_POST['det_centro']) && is_array($_POST['det_centro']) ? $_POST['det_centro'] : [];
    $detalleCentros = (array) ($antes['detalle_centros'] ?? []);
    foreach ($detCentrosPost as $cNombre => $info) {
        if (!is_string($cNombre) || !is_array($info)) {
            continue;
        }
        $k = mb_substr(sanitize_text_field($cNombre), 0, 100);
        if ($k === '') {
            continue;
        }
        $detalleCentros[$k] = [
            'horario' => mb_substr(sanitize_text_field((string) ($info['horario'] ?? '')), 0, 100),
            'direccion' => mb_substr(sanitize_text_field((string) ($info['direccion'] ?? '')), 0, 140),
            'telefono' => mb_substr(sanitize_text_field((string) ($info['telefono'] ?? '')), 0, 40),
        ];
    }

    $nuevo = array_merge($antes, [
        'institucion_nombre' => mb_substr(sanitize_text_field((string) ($_POST['institucion_nombre'] ?? $antes['institucion_nombre'])), 0, 80),
        'institucion_subtitulo' => mb_substr(sanitize_text_field((string) ($_POST['institucion_subtitulo'] ?? $antes['institucion_subtitulo'])), 0, 100),
        'portal_subtitulo' => mb_substr(sanitize_text_field((string) ($_POST['portal_subtitulo'] ?? $antes['portal_subtitulo'])), 0, 100),
        'barra_saludo' => mb_substr(sanitize_text_field((string) ($_POST['barra_saludo'] ?? $antes['barra_saludo'])), 0, 120),
        'hero_badge' => mb_substr(sanitize_text_field((string) ($_POST['hero_badge'] ?? $antes['hero_badge'])), 0, 100),
        'hero_titulo' => mb_substr(sanitize_text_field((string) ($_POST['hero_titulo'] ?? $antes['hero_titulo'])), 0, 160),
        'hero_descripcion' => mb_substr(sanitize_textarea_field((string) ($_POST['hero_descripcion'] ?? $antes['hero_descripcion'])), 0, 500),
        'telefono_contacto' => mb_substr(sanitize_text_field((string) ($_POST['telefono_contacto'] ?? $antes['telefono_contacto'])), 0, 40),
        'telefono_urgencias' => mb_substr(sanitize_text_field((string) ($_POST['telefono_urgencias'] ?? $antes['telefono_urgencias'])), 0, 30),
        'email_contacto' => mb_substr(sanitize_email((string) ($_POST['email_contacto'] ?? $antes['email_contacto'])), 0, 120),
        'direccion_institucional' => mb_substr(sanitize_text_field((string) ($_POST['direccion_institucional'] ?? $antes['direccion_institucional'])), 0, 180),
        'footer_descripcion' => mb_substr(sanitize_textarea_field((string) ($_POST['footer_descripcion'] ?? $antes['footer_descripcion'])), 0, 300),
        'footer_creditos' => mb_substr(sanitize_text_field((string) ($_POST['footer_creditos'] ?? $antes['footer_creditos'])), 0, 180),
        'encuesta_titulo' => mb_substr(sanitize_text_field((string) ($_POST['encuesta_titulo'] ?? $antes['encuesta_titulo'])), 0, 120),
        'encuesta_subtitulo' => mb_substr(sanitize_textarea_field((string) ($_POST['encuesta_subtitulo'] ?? $antes['encuesta_subtitulo'])), 0, 300),
        'unidades_derivacion' => $unidades,
        'portal_embed_url' => mb_substr($embedUrl, 0, 255),
        'ocultar_chrome_en_embed' => !empty($_POST['ocultar_chrome_en_embed']),
        'color_primario' => $cleanHex('color_primario', '#0063B9'),
        'color_secundario' => $cleanHex('color_secundario', '#09579C'),
        'color_acento' => $cleanHex('color_acento', '#C41E3A'),
        'mostrar_accesos_demo' => !empty($_POST['mostrar_accesos_demo']),
        'tipologias_oirs' => $tipologias,
        'dimensiones_encuesta' => $dimensiones,
        'plantillas_respuesta' => $plantillas,
        'detalle_centros' => $detalleCentros,
    ]);

    dsm_oirs_write_json('portal_config.json', $nuevo);
    update_option('dsm_oirs_portal_embed_url', $nuevo['portal_embed_url']);
    dsm_oirs_registrar_auditoria_wp($ctx['ID'], 'ADMIN', 'WP_CAMBIO_PORTAL_CONFIG', null, ['antes' => $antes, 'despues' => $nuevo]);
    dsm_oirs_wp_redirect_tab('portal', 'Autoadministración del portal guardada y sincronizada con /oirs/.');
});

add_action('admin_post_dsm_oirs_reset_portal', static function (): void {
    $ctx = dsm_oirs_require_wp_staff('portal');
    if ($ctx['rol_sistema'] !== 'ADMIN') {
        dsm_oirs_wp_redirect_tab('portal', '', 'Solo Administrador.');
    }
    $antes = dsm_oirs_get_portal_config();
    $defaults = dsm_oirs_portal_config_defaults();
    dsm_oirs_write_json('portal_config.json', $defaults);
    update_option('dsm_oirs_portal_embed_url', $defaults['portal_embed_url']);
    dsm_oirs_registrar_auditoria_wp($ctx['ID'], 'ADMIN', 'WP_RESET_PORTAL_CONFIG', null, ['antes' => $antes, 'despues' => $defaults]);
    dsm_oirs_wp_redirect_tab('portal', 'Portal restaurado a sus valores institucionales de fábrica.');
});

add_action('admin_post_dsm_oirs_guardar_comunicaciones', static function (): void {
    if (!is_user_logged_in() || (!current_user_can('dsm_editar_comunicaciones') && !current_user_can('manage_options'))) {
        wp_die('Acceso denegado: no cuenta con permisos de edición de comunicaciones.');
    }
    check_admin_referer('dsm_oirs_wp_comunicaciones');
    $ctx = dsm_oirs_get_wp_staff_context();
    if (!in_array($ctx['rol_sistema'], ['ADMIN', 'WP_EDITOR'], true)) {
        wp_die('Acceso denegado.');
    }

    $antes = dsm_oirs_get_portal_config();
    $avisoTipo = strtolower(sanitize_text_field((string) ($_POST['aviso_tipo'] ?? 'info')));
    if (!in_array($avisoTipo, ['info', 'alerta', 'urgente', 'exito'], true)) {
        $avisoTipo = 'info';
    }

    $comTitulos = isset($_POST['com_titulo']) && is_array($_POST['com_titulo']) ? $_POST['com_titulo'] : [];
    $comCats = isset($_POST['com_categoria']) && is_array($_POST['com_categoria']) ? $_POST['com_categoria'] : [];
    $comFechas = isset($_POST['com_fecha']) && is_array($_POST['com_fecha']) ? $_POST['com_fecha'] : [];
    $comResumenes = isset($_POST['com_resumen']) && is_array($_POST['com_resumen']) ? $_POST['com_resumen'] : [];
    $comActivos = isset($_POST['com_activo']) && is_array($_POST['com_activo']) ? $_POST['com_activo'] : [];
    $comunicados = [];
    foreach ($comTitulos as $i => $rawCt) {
        if (count($comunicados) >= 10) {
            break;
        }
        $tit = mb_substr(sanitize_text_field((string) $rawCt), 0, 120);
        $res = mb_substr(sanitize_textarea_field((string) ($comResumenes[$i] ?? '')), 0, 400);
        if ($tit === '' || $res === '') {
            continue;
        }
        $cat = mb_substr(sanitize_text_field((string) ($comCats[$i] ?? 'Comunicado DSM')), 0, 50);
        $fec = sanitize_text_field((string) ($comFechas[$i] ?? date('Y-m-d')));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fec)) {
            $fec = date('Y-m-d');
        }
        $comunicados[] = [
            'titulo' => $tit,
            'fecha' => $fec,
            'categoria' => $cat !== '' ? $cat : 'Comunicado DSM',
            'resumen' => $res,
            'activo' => !empty($comActivos[$i]),
        ];
    }

    $faqPregs = isset($_POST['faq_pregunta']) && is_array($_POST['faq_pregunta']) ? $_POST['faq_pregunta'] : [];
    $faqResps = isset($_POST['faq_respuesta']) && is_array($_POST['faq_respuesta']) ? $_POST['faq_respuesta'] : [];
    $faqActivas = isset($_POST['faq_activa']) && is_array($_POST['faq_activa']) ? $_POST['faq_activa'] : [];
    $faqs = [];
    foreach ($faqPregs as $i => $rawFp) {
        if (count($faqs) >= 12) {
            break;
        }
        $fp = mb_substr(sanitize_text_field((string) $rawFp), 0, 180);
        $fr = mb_substr(sanitize_textarea_field((string) ($faqResps[$i] ?? '')), 0, 600);
        if ($fp === '' || $fr === '') {
            continue;
        }
        $faqs[] = [
            'pregunta' => $fp,
            'respuesta' => $fr,
            'activa' => !empty($faqActivas[$i]),
        ];
    }

    $nuevo = array_merge($antes, [
        'aviso_activo' => !empty($_POST['aviso_activo']),
        'aviso_tipo' => $avisoTipo,
        'aviso_titulo' => mb_substr(sanitize_text_field((string) ($_POST['aviso_titulo'] ?? '')), 0, 100),
        'aviso_texto' => mb_substr(sanitize_textarea_field((string) ($_POST['aviso_texto'] ?? '')), 0, 320),
        'comunicados_portal' => $comunicados,
        'faqs_portal' => $faqs,
    ]);

    dsm_oirs_write_json('portal_config.json', $nuevo);
    dsm_oirs_registrar_auditoria_wp($ctx['ID'], $ctx['rol_sistema'], 'WP_CAMBIO_COMUNICACIONES_PORTAL', null, [
        'antes' => [
            'aviso_activo' => $antes['aviso_activo'] ?? true,
            'aviso_titulo' => $antes['aviso_titulo'] ?? '',
            'comunicados' => count((array) ($antes['comunicados_portal'] ?? [])),
            'faqs' => count((array) ($antes['faqs_portal'] ?? [])),
        ],
        'despues' => [
            'aviso_activo' => $nuevo['aviso_activo'],
            'aviso_titulo' => $nuevo['aviso_titulo'],
            'comunicados' => count($comunicados),
            'faqs' => count($faqs),
        ],
    ]);
    dsm_oirs_wp_redirect_tab('comunicaciones', 'Banner sanitario, comunicados y preguntas frecuentes actualizados.');
});

add_action('admin_post_dsm_oirs_crear_usuario', static function (): void {
    global $wpdb;
    $ctx = dsm_oirs_require_wp_staff('usuarios');
    if ($ctx['rol_sistema'] !== 'ADMIN') {
        dsm_oirs_wp_redirect_tab('usuarios', '', 'Solo Administrador.');
    }

    $login = sanitize_user((string) ($_POST['user_login'] ?? ''), true);
    $nombre = sanitize_text_field((string) ($_POST['display_name'] ?? ''));
    $email = sanitize_email((string) ($_POST['user_email'] ?? ''));
    $pass = (string) ($_POST['password'] ?? '');
    $rol = strtoupper(sanitize_text_field((string) ($_POST['rol_sistema'] ?? 'LOCAL_OIRS')));
    $centroId = max(1, (int) ($_POST['id_establecimiento'] ?? 1));

    $wpMapa = [
        'ADMIN' => 'administrator',
        'COMUNAL_OIRS' => 'comunal_oirs',
        'DIRECCION' => 'direccion_cesfam',
        'LOCAL_OIRS' => 'local_oirs',
        'WP_EDITOR' => 'editor',
    ];
    if ($login === '' || $nombre === '' || !is_email($email) || strlen($pass) < 8 || !isset($wpMapa[$rol])) {
        dsm_oirs_wp_redirect_tab('usuarios', '', 'Complete usuario, nombre, correo válido, rol y contraseña (mín. 8 caracteres).');
    }

    $_POST['dsm_id_establecimiento'] = $centroId;
    $newId = wp_insert_user([
        'user_login' => $login,
        'user_pass' => $pass,
        'user_email' => $email,
        'display_name' => $nombre,
        'role' => $wpMapa[$rol],
    ]);
    if (is_wp_error($newId)) {
        dsm_oirs_wp_redirect_tab('usuarios', '', $newId->get_error_message());
    }

    $hash = password_hash($pass, PASSWORD_BCRYPT, ['cost' => 12]);
    $wpdb->update($wpdb->users, ['user_pass' => $hash, 'activo' => 1], ['ID' => (int) $newId]);
    $wpdb->replace($wpdb->prefix . 'roles_asignacion', [
        'id_usuario' => (int) $newId,
        'rol_sistema' => $rol,
        'id_establecimiento' => $centroId,
    ], ['%d', '%s', '%d']);

    dsm_oirs_wp_redirect_tab('usuarios', "Usuario {$login} creado y sincronizado en WordPress + OIRS.");
});

add_action('admin_post_dsm_oirs_actualizar_usuario', static function (): void {
    global $wpdb;
    $ctx = dsm_oirs_require_wp_staff('usuarios');
    if ($ctx['rol_sistema'] !== 'ADMIN') {
        dsm_oirs_wp_redirect_tab('usuarios', '', 'Solo Administrador.');
    }

    $uid = (int) ($_POST['id_usuario'] ?? 0);
    $rol = strtoupper(sanitize_text_field((string) ($_POST['rol_sistema'] ?? '')));
    $centroId = max(1, (int) ($_POST['id_establecimiento'] ?? 1));
    $activo = isset($_POST['activo']) ? ((int) $_POST['activo'] ? 1 : 0) : 1;
    $wpMapa = [
        'ADMIN' => 'administrator',
        'COMUNAL_OIRS' => 'comunal_oirs',
        'DIRECCION' => 'direccion_cesfam',
        'LOCAL_OIRS' => 'local_oirs',
        'WP_EDITOR' => 'editor',
    ];
    if ($uid <= 0 || !isset($wpMapa[$rol])) {
        dsm_oirs_wp_redirect_tab('usuarios', '', 'Datos de usuario inválidos.');
    }

    $user = get_userdata($uid);
    if (!$user) {
        dsm_oirs_wp_redirect_tab('usuarios', '', 'Usuario no encontrado.');
    }

    $tablaRol = $wpdb->prefix . 'roles_asignacion';
    $antes = $wpdb->get_row($wpdb->prepare("SELECT rol_sistema, id_establecimiento FROM {$tablaRol} WHERE id_usuario = %d", $uid), ARRAY_A);

    $user->set_role($wpMapa[$rol]);
    $wpdb->update($wpdb->users, ['activo' => $activo], ['ID' => $uid]);
    $wpdb->delete($tablaRol, ['id_usuario' => $uid]);
    $wpdb->insert($tablaRol, ['id_usuario' => $uid, 'rol_sistema' => $rol, 'id_establecimiento' => $centroId]);

    $nuevaClave = (string) ($_POST['nueva_password'] ?? '');
    if ($nuevaClave !== '' && strlen($nuevaClave) >= 8) {
        $hash = password_hash($nuevaClave, PASSWORD_BCRYPT, ['cost' => 12]);
        $wpdb->update($wpdb->users, ['user_pass' => $hash, 'failed_attempts' => 0, 'locked_until' => null], ['ID' => $uid]);
    }

    dsm_oirs_registrar_auditoria_wp($ctx['ID'], 'ADMIN', 'WP_ADMIN_CAMBIO_USUARIO', null, [
        'usuario_afectado' => $user->user_login,
        'antes' => $antes,
        'despues' => ['rol_sistema' => $rol, 'id_establecimiento' => $centroId, 'activo' => $activo, 'clave_cambiada' => strlen($nuevaClave) >= 8],
    ]);
    dsm_oirs_wp_redirect_tab('usuarios', "Usuario {$user->user_login} actualizado correctamente.");
});

add_action('admin_post_dsm_oirs_export_csv', static function (): void {
    global $wpdb;
    if (!is_user_logged_in()) {
        wp_die('Acceso denegado.');
    }
    check_admin_referer('dsm_oirs_wp_export_csv');
    $ctx = dsm_oirs_get_wp_staff_context();
    if (!in_array($ctx['rol_sistema'], ['ADMIN', 'COMUNAL_OIRS'], true)) {
        wp_die('Solo Dirección Comunal o Administrador.');
    }

    $centros = $wpdb->get_results("SELECT id_establecimiento, nombre_centro FROM {$wpdb->prefix}establecimientos ORDER BY id_establecimiento ASC", ARRAY_A);
    $folios = $wpdb->get_results("SELECT id_establecimiento, estado_ticket, fecha_limite_legal FROM {$wpdb->prefix}oirs_folios", ARRAY_A);
    $tz = new DateTimeZone('America/Santiago');
    $hoy = (new DateTimeImmutable('now', $tz))->format('Y-m-d');
    $cfg = dsm_oirs_get_config_global();

    $stats = [];
    foreach ($centros as $c) {
        $stats[(int) $c['id_establecimiento']] = [
            'nombre' => $c['nombre_centro'], 'total' => 0, 'activas' => 0, 'vencidas' => 0, 'urgentes' => 0, 'por_vencer' => 0, 'cerradas' => 0,
        ];
    }
    foreach ($folios as $f) {
        $cid = (int) $f['id_establecimiento'];
        if (!isset($stats[$cid])) {
            continue;
        }
        $stats[$cid]['total']++;
        if (in_array($f['estado_ticket'], ['CERRADO', 'RESPONDIDO'], true)) {
            $stats[$cid]['cerradas']++;
        } else {
            $stats[$cid]['activas']++;
            $dias = dsm_oirs_dias_habiles_restantes_wp($hoy, (string) $f['fecha_limite_legal']);
            if ($dias < 0) {
                $stats[$cid]['vencidas']++;
            } elseif ($dias <= (int) ($cfg['umbral_rojo_dias'] ?? 2)) {
                $stats[$cid]['urgentes']++;
            } elseif ($dias <= (int) ($cfg['umbral_amarillo_dias'] ?? 5)) {
                $stats[$cid]['por_vencer']++;
            }
        }
    }

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="reporte_oirs_wp_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Establecimiento', 'Total', 'Activas', 'Vencidas', 'Urgentes', 'Por_Vencer', 'Cerradas', 'Cumplimiento_%']);
    foreach ($stats as $s) {
        $pct = $s['total'] > 0 ? round((($s['total'] - $s['vencidas']) / $s['total']) * 100, 1) : 100;
        fputcsv($out, [$s['nombre'], $s['total'], $s['activas'], $s['vencidas'], $s['urgentes'], $s['por_vencer'], $s['cerradas'], $pct]);
    }
    fclose($out);
    exit;
});
