<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

function dsm_oirs_render_admin_page(): void
{
    if (!current_user_can('dsm_acceder_panel') && !current_user_can('manage_options')) {
        wp_die('Su perfil (Editor de Noticias WordPress) administra únicamente Entradas y Páginas, sin acceso a expedientes OIRS (Ley N.° 19.628).');
    }
    $ctx = dsm_oirs_get_wp_staff_context();
    $rol = $ctx['rol_sistema'];
    if ($rol === 'WP_EDITOR') {
        wp_die('Su perfil (Editor de Noticias WordPress) administra únicamente Entradas y Páginas, sin acceso a expedientes OIRS (Ley N.° 19.628).');
    }
    $esAdmin = ($rol === 'ADMIN');
    $esComunal = in_array($rol, ['ADMIN', 'COMUNAL_OIRS'], true);
    $esSoloLectura = ($rol === 'DIRECCION');

    $tab = sanitize_key((string) ($_GET['tab'] ?? 'bandeja'));
    $tabsDisponibles = [
        'bandeja' => 'Bandeja y Mesón OIRS',
    ];
    if ($esComunal) {
        $tabsDisponibles['reportes'] = 'Reportes y Encuestas';
    }
    if ($esAdmin) {
        $tabsDisponibles['centros'] = 'Establecimientos';
        $tabsDisponibles['feriados'] = 'Feriados Legales';
        $tabsDisponibles['usuarios'] = 'Usuarios y Roles';
        $tabsDisponibles['portal'] = 'Personalización Portal';
        $tabsDisponibles['config'] = 'Parámetros Globales';
    }
    if ($esComunal) {
        $tabsDisponibles['logs'] = 'Auditoría SHA-256';
    }
    if (!isset($tabsDisponibles[$tab])) {
        $tab = 'bandeja';
    }

    $msg = sanitize_text_field((string) ($_GET['dsm_msg'] ?? ''));
    $err = sanitize_text_field((string) ($_GET['dsm_err'] ?? ''));
    $tablasOk = dsm_oirs_tablas_listado_existe();
    ?>
    <div class="wrap">
        <h1 style="display:flex;align-items:center;gap:10px;">
            <span>OIRS Salud Padre Las Casas — Centro de Control Total</span>
            <span style="font-size:12px;background:#e0f2fe;color:#09579c;padding:3px 10px;border-radius:999px;font-weight:700;">
                <?php echo esc_html($rol . ($rol === 'LOCAL_OIRS' || $rol === 'DIRECCION' ? ' • ' . $ctx['nombre_centro'] : ' • Red Comunal')); ?>
            </span>
        </h1>
        <p>Administra expedientes OIRS, centros de salud, feriados, usuarios RBAC, textos del portal ciudadano y bitácora SHA-256 directamente desde WordPress.</p>

        <?php if ($msg !== ''): ?>
            <div class="notice notice-success is-dismissible"><p><strong><?php echo esc_html($msg); ?></strong></p></div>
        <?php endif; ?>
        <?php if ($err !== ''): ?>
            <div class="notice notice-error is-dismissible"><p><strong><?php echo esc_html($err); ?></strong></p></div>
        <?php endif; ?>
        <?php if (!$tablasOk): ?>
            <div class="notice notice-warning"><p><strong>Atención:</strong> Aún no se han creado las tablas OIRS (<code>wp_oirs_folios</code>, <code>wp_establecimientos</code>, etc.) en esta base de datos. Ejecuta <code>php database/seed.php</code> dentro de <code>dsm-oirs-app/</code>.</p></div>
        <?php endif; ?>

        <nav class="nav-tab-wrapper" style="margin-bottom:18px;">
            <?php foreach ($tabsDisponibles as $slug => $label): ?>
                <a href="<?php echo esc_url(admin_url('admin.php?page=dsm-oirs-plc&tab=' . $slug)); ?>"
                   class="nav-tab <?php echo $tab === $slug ? 'nav-tab-active' : ''; ?>">
                    <?php echo esc_html($label); ?>
                </a>
            <?php endforeach; ?>
        </nav>

        <?php
        if ($tab === 'bandeja' && $tablasOk) {
            dsm_oirs_render_tab_bandeja($ctx, $esComunal, $esSoloLectura);
        } elseif ($tab === 'reportes' && $esComunal && $tablasOk) {
            dsm_oirs_render_tab_reportes();
        } elseif ($tab === 'centros' && $esAdmin && $tablasOk) {
            dsm_oirs_render_tab_centros();
        } elseif ($tab === 'feriados' && $esAdmin && $tablasOk) {
            dsm_oirs_render_tab_feriados();
        } elseif ($tab === 'usuarios' && $esAdmin && $tablasOk) {
            dsm_oirs_render_tab_usuarios();
        } elseif ($tab === 'portal' && $esAdmin) {
            dsm_oirs_render_tab_portal();
        } elseif ($tab === 'config' && $esAdmin) {
            dsm_oirs_render_tab_config();
        } elseif ($tab === 'logs' && $esComunal) {
            dsm_oirs_render_tab_logs();
        }
        ?>
    </div>
    <?php
}

function dsm_oirs_render_tab_bandeja(array $ctx, bool $esComunal, bool $esSoloLectura): void
{
    global $wpdb;
    $tFol = $wpdb->prefix . 'oirs_folios';
    $tEst = $wpdb->prefix . 'establecimientos';
    $centros = $wpdb->get_results("SELECT id_establecimiento, nombre_centro FROM {$tEst} WHERE activo = 1 ORDER BY id_establecimiento ASC", ARRAY_A);
    $cfg = dsm_oirs_get_config_global();
    $pc = dsm_oirs_get_portal_config();
    $unidades = (array) ($pc['unidades_derivacion'] ?? ['SOME', 'Farmacia', 'Dirección Médica']);

    $sql = "SELECT f.*, e.nombre_centro FROM {$tFol} f INNER JOIN {$tEst} e ON e.id_establecimiento = f.id_establecimiento";
    if (!$esComunal) {
        $sql .= $wpdb->prepare(' WHERE f.id_establecimiento = %d', $ctx['id_establecimiento']);
    }
    $sql .= " ORDER BY CASE WHEN f.estado_ticket IN ('CERRADO','RESPONDIDO') THEN 1 ELSE 0 END, f.fecha_limite_legal ASC LIMIT 120";
    $rows = $wpdb->get_results($sql, ARRAY_A);

    $tz = new DateTimeZone('America/Santiago');
    $hoy = (new DateTimeImmutable('now', $tz))->format('Y-m-d');
    $kpi = ['total' => count($rows), 'vencidas' => 0, 'rojo' => 0, 'amarillo' => 0, 'cerrado' => 0];
    foreach ($rows as &$r) {
        $dias = dsm_oirs_dias_habiles_restantes_wp($hoy, (string) $r['fecha_limite_legal']);
        $cerr = in_array($r['estado_ticket'], ['CERRADO', 'RESPONDIDO'], true);
        $r['_dias'] = $dias;
        $r['_vencida'] = !$cerr && $dias < 0;
        if ($cerr) {
            $r['_sem'] = 'CERRADO';
            $kpi['cerrado']++;
        } elseif ($dias < 0) {
            $r['_sem'] = 'VENCIDA';
            $kpi['vencidas']++;
        } elseif ($dias <= (int) $cfg['umbral_rojo_dias']) {
            $r['_sem'] = 'ROJO';
            $kpi['rojo']++;
        } elseif ($dias <= (int) $cfg['umbral_amarillo_dias']) {
            $r['_sem'] = 'AMARILLO';
            $kpi['amarillo']++;
        } else {
            $r['_sem'] = 'VERDE';
        }
    }
    unset($r);

    $qFilter = strtolower(trim(sanitize_text_field((string) ($_GET['q'] ?? ''))));
    $estFilter = (string) ($_GET['est'] ?? '');
    $cFilter = (int) ($_GET['centro'] ?? 0);
    $filtrados = array_values(array_filter($rows, static function (array $r) use ($qFilter, $estFilter, $cFilter): bool {
        if ($cFilter > 0 && (int) $r['id_establecimiento'] !== $cFilter) {
            return false;
        }
        if ($estFilter !== '' && $r['estado_ticket'] !== $estFilter) {
            return false;
        }
        if ($qFilter !== '') {
            $haystack = strtolower($r['codigo_seguimiento'] . ' ' . $r['nombres_solicitante'] . ' ' . $r['apellidos_solicitante'] . ' ' . $r['run_solicitante'] . ' ' . $r['descripcion_caso']);
            return str_contains($haystack, $qFilter);
        }
        return true;
    }));
    ?>
    <div style="display:flex;gap:12px;flex-wrap:wrap;margin-bottom:16px;">
        <div style="background:#fff;padding:12px 18px;border-left:4px solid #0063B9;min-width:130px;box-shadow:0 1px 3px rgba(0,0,0,.08);"><strong>Total</strong><div style="font-size:24px;font-weight:700;"><?php echo esc_html((string) $kpi['total']); ?></div></div>
        <div style="background:#fff;padding:12px 18px;border-left:4px solid #8E1428;min-width:130px;box-shadow:0 1px 3px rgba(0,0,0,.08);"><strong>Vencidas</strong><div style="font-size:24px;font-weight:700;color:#8E1428;"><?php echo esc_html((string) $kpi['vencidas']); ?></div></div>
        <div style="background:#fff;padding:12px 18px;border-left:4px solid #C41E3A;min-width:130px;box-shadow:0 1px 3px rgba(0,0,0,.08);"><strong>Urgentes (Rojo)</strong><div style="font-size:24px;font-weight:700;color:#C41E3A;"><?php echo esc_html((string) $kpi['rojo']); ?></div></div>
        <div style="background:#fff;padding:12px 18px;border-left:4px solid #B45309;min-width:130px;box-shadow:0 1px 3px rgba(0,0,0,.08);"><strong>Por Vencer</strong><div style="font-size:24px;font-weight:700;color:#B45309;"><?php echo esc_html((string) $kpi['amarillo']); ?></div></div>
        <div style="background:#fff;padding:12px 18px;border-left:4px solid #047857;min-width:130px;box-shadow:0 1px 3px rgba(0,0,0,.08);"><strong>Cerradas</strong><div style="font-size:24px;font-weight:700;color:#047857;"><?php echo esc_html((string) $kpi['cerrado']); ?></div></div>
    </div>

    <?php if (!$esSoloLectura): ?>
    <details style="background:#fff;border:1px solid #cbd5e1;padding:12px 16px;margin-bottom:16px;border-radius:6px;">
        <summary style="cursor:pointer;font-weight:700;color:#C41E3A;">+ Ingresar Formulario en Papel (Mesón OIRS)</summary>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-top:12px;display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:10px;">
            <input type="hidden" name="action" value="dsm_oirs_meson">
            <?php wp_nonce_field('dsm_oirs_wp_action'); ?>
            <div><label><strong>RUT Solicitante *</strong></label><br><input type="text" name="run_solicitante" required placeholder="15326483-K" class="regular-text" style="width:100%;"></div>
            <div><label><strong>Nombre Completo *</strong></label><br><input type="text" name="nombres_solicitante" required placeholder="Rosa Millapán" class="regular-text" style="width:100%;"></div>
            <div><label><strong>Tipo *</strong></label><br>
                <select name="tipo_solicitud" style="width:100%;">
                    <option value="RECLAMO">RECLAMO</option><option value="CONSULTA">CONSULTA</option>
                    <option value="SUGERENCIA">SUGERENCIA</option><option value="SOLICITUD">SOLICITUD</option><option value="FELICITACION">FELICITACION</option>
                </select>
            </div>
            <?php if ($esComunal): ?>
            <div><label><strong>Establecimiento *</strong></label><br>
                <select name="id_establecimiento" style="width:100%;">
                    <?php foreach ($centros as $c): ?>
                        <option value="<?php echo esc_attr((string) $c['id_establecimiento']); ?>"><?php echo esc_html($c['nombre_centro']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>
            <div style="grid-column:1 / -1;"><label><strong>Descripción del requerimiento *</strong></label><br><textarea name="descripcion_caso" rows="2" required style="width:100%;"></textarea></div>
            <div><button type="submit" class="button button-primary">Guardar Folio Mesón</button></div>
        </form>
    </details>
    <?php endif; ?>

    <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:12px;">
        <input type="hidden" name="page" value="dsm-oirs-plc">
        <input type="hidden" name="tab" value="bandeja">
        <input type="text" name="q" value="<?php echo esc_attr($qFilter); ?>" placeholder="Buscar folio, RUT o nombre..." class="regular-text">
        <?php if ($esComunal): ?>
            <select name="centro">
                <option value="0">Todos los centros</option>
                <?php foreach ($centros as $c): ?>
                    <option value="<?php echo esc_attr((string) $c['id_establecimiento']); ?>" <?php selected($cFilter, (int) $c['id_establecimiento']); ?>><?php echo esc_html($c['nombre_centro']); ?></option>
                <?php endforeach; ?>
            </select>
        <?php endif; ?>
        <select name="est">
            <option value="">Todos los estados</option>
            <?php foreach (['PENDIENTE', 'EN_PROCESO', 'DERIVADO', 'CERRADO'] as $st): ?>
                <option value="<?php echo esc_attr($st); ?>" <?php selected($estFilter, $st); ?>><?php echo esc_html($st); ?></option>
            <?php endforeach; ?>
        </select>
        <button type="submit" class="button">Filtrar</button>
        <a href="<?php echo esc_url(admin_url('admin.php?page=dsm-oirs-plc&tab=bandeja')); ?>" class="button">Limpiar</a>
    </form>

    <table class="widefat striped">
        <thead>
            <tr>
                <th>Semáforo</th><th>Código</th><th>Centro / Tipo</th><th>Solicitante</th><th>Límite Legal</th><th>Estado</th><th>Acciones desde WordPress</th>
            </tr>
        </thead>
        <tbody>
        <?php if (empty($filtrados)): ?>
            <tr><td colspan="7">No hay expedientes que coincidan con el filtro.</td></tr>
        <?php endif; ?>
        <?php foreach ($filtrados as $r):
            $cerrado = $r['_sem'] === 'CERRADO';
            $bgSem = $r['_sem'] === 'VENCIDA' ? '#8E1428;color:#fff' : ($r['_sem'] === 'ROJO' ? '#FEE2E2;color:#B91C1C' : ($r['_sem'] === 'AMARILLO' ? '#FEF3C7;color:#B45309' : ($cerrado ? '#E0F2FE;color:#09579C' : '#D1FAE5;color:#047857')));
        ?>
            <tr>
                <td><span style="padding:3px 8px;border-radius:999px;font-weight:700;font-size:11px;background:<?php echo esc_attr($bgSem); ?>;"><?php echo esc_html($r['_sem'] . ($cerrado ? '' : " ({$r['_dias']} d.)")); ?></span></td>
                <td><strong><code><?php echo esc_html($r['codigo_seguimiento']); ?></code></strong></td>
                <td><strong><?php echo esc_html($r['tipo_solicitud']); ?></strong><br><?php echo esc_html($r['nombre_centro']); ?></td>
                <td><?php echo esc_html($r['nombres_solicitante'] . ' ' . $r['apellidos_solicitante']); ?><br><code><?php echo esc_html($r['run_solicitante']); ?></code></td>
                <td><code><?php echo esc_html(substr((string) $r['fecha_limite_legal'], 0, 10)); ?></code></td>
                <td>
                    <?php if ($cerrado || $esSoloLectura): ?>
                        <strong><?php echo esc_html($r['estado_ticket']); ?></strong>
                    <?php else: ?>
                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:flex;gap:4px;align-items:center;">
                            <input type="hidden" name="action" value="dsm_oirs_estado">
                            <input type="hidden" name="id_folio" value="<?php echo esc_attr((string) $r['id_folio']); ?>">
                            <?php wp_nonce_field('dsm_oirs_wp_action'); ?>
                            <select name="estado_ticket" style="font-size:11px;">
                                <option value="PENDIENTE" <?php selected($r['estado_ticket'], 'PENDIENTE'); ?>>PENDIENTE</option>
                                <option value="EN_PROCESO" <?php selected($r['estado_ticket'], 'EN_PROCESO'); ?>>EN_PROCESO</option>
                                <option value="DERIVADO" <?php selected($r['estado_ticket'], 'DERIVADO'); ?>>DERIVADO</option>
                            </select>
                            <button type="submit" class="button button-small">OK</button>
                        </form>
                    <?php endif; ?>
                </td>
                <td>
                    <div style="font-size:12px;margin-bottom:4px;"><?php echo esc_html(mb_substr((string) $r['descripcion_caso'], 0, 120)); ?></div>
                    <?php if ($cerrado): ?>
                        <div style="background:#ecfdf5;padding:4px 8px;border-radius:4px;font-size:11px;"><strong>Resolución:</strong> <?php echo esc_html((string) $r['resolucion_formal']); ?></div>
                    <?php elseif (!$esSoloLectura): ?>
                        <details>
                            <summary style="cursor:pointer;color:#0063B9;font-weight:600;">Derivar o Responder / Cerrar</summary>
                            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin:6px 0;display:flex;gap:4px;">
                                <input type="hidden" name="action" value="dsm_oirs_derivar">
                                <input type="hidden" name="id_folio" value="<?php echo esc_attr((string) $r['id_folio']); ?>">
                                <?php wp_nonce_field('dsm_oirs_wp_action'); ?>
                                <select name="unidad_derivada" style="font-size:11px;">
                                    <?php foreach ($unidades as $u): ?>
                                        <option value="<?php echo esc_attr((string) $u); ?>" <?php selected((string) $r['unidad_derivada'], (string) $u); ?>><?php echo esc_html((string) $u); ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <button type="submit" class="button button-small">Derivar</button>
                            </form>
                            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-top:6px;">
                                <input type="hidden" name="action" value="dsm_oirs_cerrar">
                                <input type="hidden" name="id_folio" value="<?php echo esc_attr((string) $r['id_folio']); ?>">
                                <?php wp_nonce_field('dsm_oirs_wp_action'); ?>
                                <textarea name="resolucion_formal" rows="2" required placeholder="Respuesta formal institucional..." style="width:100%;font-size:11px;"></textarea>
                                <button type="submit" class="button button-primary button-small" style="margin-top:4px;">Enviar Respuesta y Cerrar</button>
                            </form>
                        </details>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php
}

function dsm_oirs_render_tab_reportes(): void
{
    global $wpdb;
    $centros = $wpdb->get_results("SELECT id_establecimiento, nombre_centro FROM {$wpdb->prefix}establecimientos ORDER BY id_establecimiento ASC", ARRAY_A);
    $folios = $wpdb->get_results("SELECT id_establecimiento, estado_ticket, fecha_limite_legal FROM {$wpdb->prefix}oirs_folios", ARRAY_A);
    $encuestas = dsm_oirs_read_json('encuestas_satisfaccion.json', []);
    $cfg = dsm_oirs_get_config_global();
    $tz = new DateTimeZone('America/Santiago');
    $hoy = (new DateTimeImmutable('now', $tz))->format('Y-m-d');

    $resEnc = [];
    foreach ($encuestas as $e) {
        $k = dsm_oirs_normalizar_clave_centro((string) ($e['id_establecimiento'] ?? 'OTRO'));
        $vals = array_values((array) ($e['evaluacion'] ?? [5]));
        $prom = count($vals) > 0 ? array_sum($vals) / count($vals) : 5;
        $resEnc[$k] = $resEnc[$k] ?? ['votos' => 0, 'suma' => 0.0];
        $resEnc[$k]['votos']++;
        $resEnc[$k]['suma'] += $prom;
    }

    $porCentro = [];
    foreach ($centros as $c) {
        $porCentro[(int) $c['id_establecimiento']] = [
            'nombre' => $c['nombre_centro'], 'total' => 0, 'activas' => 0, 'vencidas' => 0, 'urgentes' => 0, 'por_vencer' => 0, 'cerradas' => 0,
        ];
    }
    foreach ($folios as $f) {
        $cid = (int) $f['id_establecimiento'];
        if (!isset($porCentro[$cid])) {
            continue;
        }
        $porCentro[$cid]['total']++;
        if (in_array($f['estado_ticket'], ['CERRADO', 'RESPONDIDO'], true)) {
            $porCentro[$cid]['cerradas']++;
        } else {
            $porCentro[$cid]['activas']++;
            $dias = dsm_oirs_dias_habiles_restantes_wp($hoy, (string) $f['fecha_limite_legal']);
            if ($dias < 0) {
                $porCentro[$cid]['vencidas']++;
            } elseif ($dias <= (int) $cfg['umbral_rojo_dias']) {
                $porCentro[$cid]['urgentes']++;
            } elseif ($dias <= (int) $cfg['umbral_amarillo_dias']) {
                $porCentro[$cid]['por_vencer']++;
            }
        }
    }
    ?>
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;">
        <h2>Reporte Comunal de Causas y Encuestas Anónimas (Total encuestas: <?php echo esc_html((string) count($encuestas)); ?>)</h2>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="dsm_oirs_export_csv">
            <?php wp_nonce_field('dsm_oirs_wp_export_csv'); ?>
            <button type="submit" class="button button-primary">Exportar Reporte CSV</button>
        </form>
    </div>
    <table class="widefat striped">
        <thead><tr><th>Establecimiento</th><th>Total</th><th>Activas</th><th>Vencidas</th><th>Urgentes</th><th>Por Vencer</th><th>Cerradas</th><th>Cumplimiento</th><th>Encuestas JSON</th></tr></thead>
        <tbody>
        <?php foreach ($porCentro as $s):
            $pct = $s['total'] > 0 ? round((($s['total'] - $s['vencidas']) / $s['total']) * 100, 1) : 100;
            $k = dsm_oirs_normalizar_clave_centro((string) $s['nombre']);
            $votos = $resEnc[$k]['votos'] ?? 0;
            $prom = $votos > 0 ? round($resEnc[$k]['suma'] / $votos, 2) . ' ★' : 'Sin votos';
        ?>
            <tr>
                <td><strong><?php echo esc_html($s['nombre']); ?></strong></td>
                <td><?php echo esc_html((string) $s['total']); ?></td>
                <td><?php echo esc_html((string) $s['activas']); ?></td>
                <td style="color:#8E1428;font-weight:700;"><?php echo esc_html((string) $s['vencidas']); ?></td>
                <td><?php echo esc_html((string) $s['urgentes']); ?></td>
                <td><?php echo esc_html((string) $s['por_vencer']); ?></td>
                <td style="color:#047857;font-weight:700;"><?php echo esc_html((string) $s['cerradas']); ?></td>
                <td><strong><?php echo esc_html((string) $pct); ?>%</strong></td>
                <td><?php echo esc_html("{$votos} ({$prom})"); ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php
}

function dsm_oirs_render_tab_centros(): void
{
    global $wpdb;
    $centros = $wpdb->get_results("SELECT * FROM {$wpdb->prefix}establecimientos ORDER BY id_establecimiento ASC", ARRAY_A);
    $tipos = ['CESFAM', 'CECOSF', 'SAR', 'POSTA_RURAL', 'DSM'];
    $actionUrl = esc_url(admin_url('admin-post.php'));
    ?>
    <h2>Editar Establecimientos de la Red Municipal</h2>
    <?php foreach ($centros as $c): $fid = 'dsm-centro-form-' . (int) $c['id_establecimiento']; ?>
        <form id="<?php echo esc_attr($fid); ?>" method="post" action="<?php echo $actionUrl; ?>">
            <input type="hidden" name="action" value="dsm_oirs_guardar_centro">
            <input type="hidden" name="id_establecimiento" value="<?php echo esc_attr((string) $c['id_establecimiento']); ?>">
            <?php wp_nonce_field('dsm_oirs_wp_action'); ?>
        </form>
    <?php endforeach; ?>
    <table class="widefat striped" style="margin-bottom:20px;">
        <thead><tr><th>ID</th><th>Nombre del Centro</th><th>Tipo</th><th>Comuna</th><th>Estado</th><th>Acción</th></tr></thead>
        <tbody>
        <?php foreach ($centros as $c): $fid = 'dsm-centro-form-' . (int) $c['id_establecimiento']; ?>
            <tr>
                <td><code>#<?php echo esc_html((string) $c['id_establecimiento']); ?></code></td>
                <td><input form="<?php echo esc_attr($fid); ?>" type="text" name="nombre_centro" value="<?php echo esc_attr($c['nombre_centro']); ?>" required class="regular-text"></td>
                <td>
                    <select form="<?php echo esc_attr($fid); ?>" name="tipo_centro">
                        <?php foreach ($tipos as $t): ?><option value="<?php echo esc_attr($t); ?>" <?php selected($c['tipo_centro'], $t); ?>><?php echo esc_html($t); ?></option><?php endforeach; ?>
                    </select>
                </td>
                <td><input form="<?php echo esc_attr($fid); ?>" type="text" name="comuna" value="<?php echo esc_attr($c['comuna']); ?>" required></td>
                <td>
                    <select form="<?php echo esc_attr($fid); ?>" name="activo">
                        <option value="1" <?php selected((int) $c['activo'], 1); ?>>Activo</option>
                        <option value="0" <?php selected((int) $c['activo'], 0); ?>>Inactivo</option>
                    </select>
                </td>
                <td><button form="<?php echo esc_attr($fid); ?>" type="submit" class="button button-primary">Guardar</button></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <h3>Agregar Nuevo Establecimiento</h3>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;background:#fff;padding:12px;border:1px solid #cbd5e1;">
        <input type="hidden" name="action" value="dsm_oirs_guardar_centro">
        <?php wp_nonce_field('dsm_oirs_wp_action'); ?>
        <input type="text" name="nombre_centro" required placeholder="Ej: Posta Rural Metrenco" class="regular-text">
        <select name="tipo_centro"><?php foreach ($tipos as $t): ?><option value="<?php echo esc_attr($t); ?>"><?php echo esc_html($t); ?></option><?php endforeach; ?></select>
        <input type="text" name="comuna" value="Padre Las Casas" required>
        <button type="submit" class="button button-primary">+ Agregar Establecimiento</button>
    </form>
    <?php
}

function dsm_oirs_render_tab_feriados(): void
{
    global $wpdb;
    $feriados = $wpdb->get_results("SELECT * FROM {$wpdb->prefix}feriados ORDER BY fecha ASC", ARRAY_A);
    ?>
    <h2>Mantenedor de Feriados Legales (<code>wp_feriados</code>)</h2>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;background:#fff;padding:12px;border:1px solid #cbd5e1;margin-bottom:16px;">
        <input type="hidden" name="action" value="dsm_oirs_crear_feriado">
        <?php wp_nonce_field('dsm_oirs_wp_action'); ?>
        <input type="date" name="fecha" required>
        <input type="text" name="glosa" required placeholder="Descripción (ej: Año Nuevo 2027)" class="regular-text">
        <label><input type="checkbox" name="irrenunciable" value="1"> Irrenunciable</label>
        <button type="submit" class="button button-primary">+ Agregar Feriado</button>
    </form>
    <table class="widefat striped">
        <thead><tr><th>Fecha</th><th>Glosa</th><th>Tipo</th><th>Acción</th></tr></thead>
        <tbody>
        <?php foreach ($feriados as $f): ?>
            <tr>
                <td><code><?php echo esc_html($f['fecha']); ?></code></td>
                <td><?php echo esc_html($f['glosa']); ?></td>
                <td><?php echo (int) $f['irrenunciable'] === 1 ? 'Irrenunciable' : 'Legal'; ?></td>
                <td>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                        <input type="hidden" name="action" value="dsm_oirs_eliminar_feriado">
                        <input type="hidden" name="id_feriado" value="<?php echo esc_attr((string) $f['id_feriado']); ?>">
                        <?php wp_nonce_field('dsm_oirs_wp_action'); ?>
                        <button type="submit" class="button button-link-delete">Eliminar</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php
}

function dsm_oirs_render_tab_usuarios(): void
{
    global $wpdb;
    $centros = $wpdb->get_results("SELECT id_establecimiento, nombre_centro FROM {$wpdb->prefix}establecimientos ORDER BY id_establecimiento ASC", ARRAY_A);
    $users = $wpdb->get_results(
        "SELECT u.ID, u.user_login, u.user_email, u.display_name, u.activo, r.rol_sistema, r.id_establecimiento
         FROM {$wpdb->users} u
         LEFT JOIN {$wpdb->prefix}roles_asignacion r ON r.id_usuario = u.ID
         ORDER BY u.ID ASC",
        ARRAY_A
    );
    $roles = ['ADMIN', 'COMUNAL_OIRS', 'LOCAL_OIRS', 'DIRECCION', 'WP_EDITOR'];
    $actionUrl = esc_url(admin_url('admin-post.php'));
    ?>
    <h2>Gestión de Funcionarios, Roles RBAC y Contraseñas</h2>
    <p class="description" style="margin-bottom:12px;">
        <strong>LOCAL_OIRS:</strong> solo responde/deriva casos de su CESFAM (sin editar noticias) &bull;
        <strong>WP_EDITOR:</strong> solo publica noticias y páginas en WordPress (sin acceso a casos OIRS ni RUTs por Ley 19.628).
    </p>
    <?php foreach ($users as $u): $fid = 'dsm-user-form-' . (int) $u['ID']; ?>
        <form id="<?php echo esc_attr($fid); ?>" method="post" action="<?php echo $actionUrl; ?>">
            <input type="hidden" name="action" value="dsm_oirs_actualizar_usuario">
            <input type="hidden" name="id_usuario" value="<?php echo esc_attr((string) $u['ID']); ?>">
            <?php wp_nonce_field('dsm_oirs_wp_action'); ?>
        </form>
    <?php endforeach; ?>
    <table class="widefat striped" style="margin-bottom:20px;">
        <thead><tr><th>Usuario</th><th>Nombre / Correo</th><th>Rol</th><th>Establecimiento</th><th>Estado</th><th>Nueva Clave (opcional)</th><th>Guardar</th></tr></thead>
        <tbody>
        <?php foreach ($users as $u): $fid = 'dsm-user-form-' . (int) $u['ID']; ?>
            <tr>
                <td><code><?php echo esc_html($u['user_login']); ?></code></td>
                <td><strong><?php echo esc_html($u['display_name']); ?></strong><br><small><?php echo esc_html($u['user_email']); ?></small></td>
                <td>
                    <select form="<?php echo esc_attr($fid); ?>" name="rol_sistema">
                        <?php foreach ($roles as $r): ?><option value="<?php echo esc_attr($r); ?>" <?php selected((string) ($u['rol_sistema'] ?? 'LOCAL_OIRS'), $r); ?>><?php echo esc_html($r); ?></option><?php endforeach; ?>
                    </select>
                </td>
                <td>
                    <select form="<?php echo esc_attr($fid); ?>" name="id_establecimiento">
                        <?php foreach ($centros as $c): ?><option value="<?php echo esc_attr((string) $c['id_establecimiento']); ?>" <?php selected((int) ($u['id_establecimiento'] ?? 1), (int) $c['id_establecimiento']); ?>><?php echo esc_html($c['nombre_centro']); ?></option><?php endforeach; ?>
                    </select>
                </td>
                <td>
                    <select form="<?php echo esc_attr($fid); ?>" name="activo">
                        <option value="1" <?php selected((int) ($u['activo'] ?? 1), 1); ?>>Activo</option>
                        <option value="0" <?php selected((int) ($u['activo'] ?? 1), 0); ?>>Inactivo</option>
                    </select>
                </td>
                <td><input form="<?php echo esc_attr($fid); ?>" type="password" name="nueva_password" minlength="8" placeholder="Dejar vacío para mantener" style="width:170px;"></td>
                <td><button form="<?php echo esc_attr($fid); ?>" type="submit" class="button button-primary">Guardar</button></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <h3>Crear Nuevo Funcionario (WordPress + OIRS)</h3>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="background:#fff;padding:16px;border:1px solid #cbd5e1;display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:10px;">
        <input type="hidden" name="action" value="dsm_oirs_crear_usuario">
        <?php wp_nonce_field('dsm_oirs_wp_action'); ?>
        <input type="text" name="user_login" required placeholder="Usuario (ej: ana.pulmahue)">
        <input type="text" name="display_name" required placeholder="Nombre Completo">
        <input type="email" name="user_email" required placeholder="correo@dsmplc.cl">
        <input type="password" name="password" required minlength="8" placeholder="Contraseña (mín. 8 car.)">
        <select name="rol_sistema"><?php foreach ($roles as $r): ?><option value="<?php echo esc_attr($r); ?>"><?php echo esc_html($r); ?></option><?php endforeach; ?></select>
        <select name="id_establecimiento"><?php foreach ($centros as $c): ?><option value="<?php echo esc_attr((string) $c['id_establecimiento']); ?>"><?php echo esc_html($c['nombre_centro']); ?></option><?php endforeach; ?></select>
        <div><button type="submit" class="button button-primary">+ Crear Funcionario</button></div>
    </form>
    <?php
}

function dsm_oirs_render_tab_portal(): void
{
    $pc = dsm_oirs_get_portal_config();
    ?>
    <h2>Editar Textos, Identidad, Contacto y Shortcodes del Portal Ciudadano</h2>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="background:#fff;padding:18px;border:1px solid #cbd5e1;">
        <input type="hidden" name="action" value="dsm_oirs_guardar_portal">
        <?php wp_nonce_field('dsm_oirs_wp_action'); ?>
        <table class="form-table">
            <tr><th><label>Nombre Institucional</label></th><td><input type="text" name="institucion_nombre" value="<?php echo esc_attr($pc['institucion_nombre']); ?>" class="regular-text" required></td></tr>
            <tr><th><label>Subtítulo Institucional</label></th><td><input type="text" name="institucion_subtitulo" value="<?php echo esc_attr($pc['institucion_subtitulo']); ?>" class="regular-text" required></td></tr>
            <tr><th><label>Subtítulo Portal</label></th><td><input type="text" name="portal_subtitulo" value="<?php echo esc_attr($pc['portal_subtitulo']); ?>" class="regular-text" required></td></tr>
            <tr><th><label>Saludo Barra Superior</label></th><td><input type="text" name="barra_saludo" value="<?php echo esc_attr($pc['barra_saludo']); ?>" class="large-text" required></td></tr>
            <tr><th><label>Etiqueta Hero</label></th><td><input type="text" name="hero_badge" value="<?php echo esc_attr($pc['hero_badge']); ?>" class="regular-text" required></td></tr>
            <tr><th><label>Título Principal (Hero)</label></th><td><input type="text" name="hero_titulo" value="<?php echo esc_attr($pc['hero_titulo']); ?>" class="large-text" required></td></tr>
            <tr><th><label>Descripción Principal (Hero)</label></th><td><textarea name="hero_descripcion" rows="3" class="large-text" required><?php echo esc_textarea($pc['hero_descripcion']); ?></textarea></td></tr>
            <tr><th><label>Título Encuesta</label></th><td><input type="text" name="encuesta_titulo" value="<?php echo esc_attr($pc['encuesta_titulo']); ?>" class="large-text" required></td></tr>
            <tr><th><label>Subtítulo Encuesta</label></th><td><textarea name="encuesta_subtitulo" rows="2" class="large-text" required><?php echo esc_textarea($pc['encuesta_subtitulo']); ?></textarea></td></tr>
            <tr><th><label>Teléfono Salud Municipal</label></th><td><input type="text" name="telefono_contacto" value="<?php echo esc_attr($pc['telefono_contacto']); ?>" class="regular-text" required></td></tr>
            <tr><th><label>Teléfono Urgencias</label></th><td><input type="text" name="telefono_urgencias" value="<?php echo esc_attr($pc['telefono_urgencias']); ?>" class="regular-text" required></td></tr>
            <tr><th><label>Correo OIRS</label></th><td><input type="email" name="email_contacto" value="<?php echo esc_attr($pc['email_contacto']); ?>" class="regular-text" required></td></tr>
            <tr><th><label>Dirección Municipal</label></th><td><input type="text" name="direccion_institucional" value="<?php echo esc_attr($pc['direccion_institucional']); ?>" class="large-text" required></td></tr>
            <tr><th><label>Descripción Footer</label></th><td><textarea name="footer_descripcion" rows="2" class="large-text" required><?php echo esc_textarea($pc['footer_descripcion']); ?></textarea></td></tr>
            <tr><th><label>Créditos Footer</label></th><td><input type="text" name="footer_creditos" value="<?php echo esc_attr($pc['footer_creditos']); ?>" class="large-text" required></td></tr>
            <tr><th><label>Áreas / Unidades de Derivación</label></th><td><input type="text" name="unidades_derivacion" value="<?php echo esc_attr(implode(', ', (array) $pc['unidades_derivacion'])); ?>" class="large-text" required><p class="description">Separadas por coma (ej: SOME, Farmacia, Atención Médica, Dental, Urgencias SAR, Dirección Médica).</p></td></tr>
            <tr><th><label>URL Base Portal Embebido</label></th><td><input type="text" name="portal_embed_url" value="<?php echo esc_attr($pc['portal_embed_url']); ?>" class="regular-text" placeholder="Vacío = automático (/oirs/ en AWS o :8080 local)"><p class="description">URL resuelta actualmente: <code><?php echo esc_html(dsm_oirs_resolve_portal_url()); ?></code></p></td></tr>
            <tr><th><label>Modo Embebido Limpio</label></th><td><label><input type="checkbox" name="ocultar_chrome_en_embed" value="1" <?php checked(!empty($pc['ocultar_chrome_en_embed'])); ?>> Ocultar barra superior y footer dentro del iframe de WordPress</label></td></tr>
        </table>
        <p><button type="submit" class="button button-primary">Guardar Personalización del Portal</button></p>
    </form>
    <div style="background:#f8fafc;border:1px solid #cbd5e1;padding:12px 16px;margin-top:16px;">
        <strong>Shortcodes disponibles para páginas de WordPress:</strong>
        <code>[dsm_oirs_portal]</code> • <code>[dsm_oirs_noticias]</code> • <code>[dsm_oirs_formulario]</code> • <code>[dsm_oirs_encuesta]</code> • <code>[dsm_oirs_seguimiento]</code> • <code>[dsm_oirs_intranet]</code>
    </div>
    <?php
}

function dsm_oirs_render_tab_config(): void
{
    $cfg = dsm_oirs_get_config_global();
    ?>
    <h2>Parámetros Globales de Plazos, Semáforo y Seguridad (<code>config_global.json</code>)</h2>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="background:#fff;padding:18px;border:1px solid #cbd5e1;">
        <input type="hidden" name="action" value="dsm_oirs_guardar_config">
        <?php wp_nonce_field('dsm_oirs_wp_action'); ?>
        <table class="form-table">
            <tr><th><label>Plazo Legal (días hábiles)</label></th><td><input type="number" name="plazo_legal_dias_habiles" min="1" max="60" value="<?php echo esc_attr((string) $cfg['plazo_legal_dias_habiles']); ?>" required></td></tr>
            <tr><th><label>Umbral Semáforo Rojo (≤ días)</label></th><td><input type="number" name="umbral_rojo_dias" min="1" max="10" value="<?php echo esc_attr((string) $cfg['umbral_rojo_dias']); ?>" required></td></tr>
            <tr><th><label>Umbral Semáforo Amarillo (≤ días)</label></th><td><input type="number" name="umbral_amarillo_dias" min="2" max="20" value="<?php echo esc_attr((string) $cfg['umbral_amarillo_dias']); ?>" required></td></tr>
            <tr><th><label>Máximo Intentos Login</label></th><td><input type="number" name="max_intentos_login" min="3" max="10" value="<?php echo esc_attr((string) $cfg['max_intentos_login']); ?>" required></td></tr>
            <tr><th><label>Minutos de Bloqueo Fuerza Bruta</label></th><td><input type="number" name="minutos_bloqueo_login" min="5" max="120" value="<?php echo esc_attr((string) $cfg['minutos_bloqueo_login']); ?>" required></td></tr>
            <tr><th><label>Límite de Filas en Bandeja</label></th><td><input type="number" name="limite_filas_bandeja" min="10" max="500" value="<?php echo esc_attr((string) $cfg['limite_filas_bandeja']); ?>" required></td></tr>
        </table>
        <p><button type="submit" class="button button-primary">Guardar Parámetros Globales</button></p>
    </form>
    <?php
}

function dsm_oirs_render_tab_logs(): void
{
    $logs = array_reverse(dsm_oirs_read_json('bitacora_auditoria.json', []));
    $integra = dsm_oirs_verificar_cadena_sha256();
    ?>
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;">
        <h2>Bitácora Forense Compartida (WordPress + Intranet OIRS)</h2>
        <span style="padding:5px 12px;border-radius:999px;font-weight:700;background:<?php echo $integra ? '#D1FAE5;color:#047857' : '#FEE2E2;color:#B91C1C'; ?>;">
            <?php echo $integra ? '✓ Cadena SHA-256 Íntegra (' . count($logs) . ' eventos)' : '⚠ Alerta Integridad SHA-256'; ?>
        </span>
    </div>
    <table class="widefat striped">
        <thead><tr><th>Fecha (UTC)</th><th>Rol / Usuario</th><th>Desde Dónde</th><th>Evento</th><th>Detalle / Cambios</th><th>Hash SHA-256</th></tr></thead>
        <tbody>
        <?php foreach (array_slice($logs, 0, 100) as $ev):
            $ctx = (array) ($ev['contexto_origen'] ?? []);
        ?>
            <tr>
                <td><code><?php echo esc_html((string) ($ev['timestamp'] ?? '')); ?></code></td>
                <td><code><?php echo esc_html((string) ($ev['rol_usuario'] ?? '')); ?></code><br><small>ID: <?php echo esc_html((string) ($ev['id_usuario_responsable'] ?? 0)); ?></small></td>
                <td><strong><?php echo esc_html((string) ($ctx['canal'] ?? 'HISTÓRICO')); ?></strong><br><small><?php echo esc_html((string) ($ctx['ip'] ?? '')); ?></small></td>
                <td><strong><?php echo esc_html((string) ($ev['evento'] ?? '')); ?></strong></td>
                <td><code style="word-break:break-all;"><?php echo esc_html((string) wp_json_encode($ev['detalle_transaccion'] ?? [])); ?></code></td>
                <td><code><?php echo esc_html(substr((string) ($ev['hash_integridad'] ?? ''), 0, 18)); ?>…</code></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php
}
