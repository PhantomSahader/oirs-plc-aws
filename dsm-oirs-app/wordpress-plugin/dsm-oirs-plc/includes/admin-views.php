<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

function dsm_oirs_render_admin_page(): void
{
    $puedePanelOirs = current_user_can('dsm_acceder_panel') || current_user_can('manage_options');
    $puedeComunicaciones = current_user_can('dsm_editar_comunicaciones') || current_user_can('manage_options');
    if (!$puedePanelOirs && !$puedeComunicaciones) {
        wp_die('Su perfil no cuenta con permisos para acceder al panel OIRS Salud Padre Las Casas.');
    }
    $ctx = dsm_oirs_get_wp_staff_context();
    $rol = $ctx['rol_sistema'];
    $esEditorComunicaciones = ($rol === 'WP_EDITOR');
    $esAdmin = ($rol === 'ADMIN');
    $esComunal = in_array($rol, ['ADMIN', 'COMUNAL_OIRS'], true);
    $esSoloLectura = ($rol === 'DIRECCION');

    $defaultTab = $esEditorComunicaciones ? 'comunicaciones' : 'bandeja';
    $tab = sanitize_key((string) ($_GET['tab'] ?? $defaultTab));

    if ($esEditorComunicaciones) {
        $tabsDisponibles = [
            'comunicaciones' => 'Comunicaciones, Banner y FAQ (Sin PII)',
        ];
    } else {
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
            $tabsDisponibles['portal'] = 'Autoadministración Portal';
            $tabsDisponibles['comunicaciones'] = 'Banner, Noticias y FAQ';
            $tabsDisponibles['config'] = 'Parámetros Globales';
        }
        if ($esComunal) {
            $tabsDisponibles['logs'] = 'Auditoría SHA-256';
        }
    }
    if (!isset($tabsDisponibles[$tab])) {
        $tab = $defaultTab;
    }

    $msg = sanitize_text_field((string) ($_GET['dsm_msg'] ?? ''));
    $err = sanitize_text_field((string) ($_GET['dsm_err'] ?? ''));
    $tablasOk = dsm_oirs_tablas_listado_existe();
    ?>
    <div class="wrap">
        <h1 style="display:flex;align-items:center;gap:10px;">
            <span>OIRS Salud Padre Las Casas — Centro Autoadministrable v2.1</span>
            <span style="font-size:12px;background:#e0f2fe;color:#09579c;padding:3px 10px;border-radius:999px;font-weight:700;">
                <?php echo esc_html($rol . ($rol === 'LOCAL_OIRS' || $rol === 'DIRECCION' ? ' • ' . $ctx['nombre_centro'] : ' • Red Comunal')); ?>
            </span>
        </h1>
        <?php if ($esEditorComunicaciones): ?>
            <p>Perfil <strong>Comunicaciones DSM (WP_EDITOR)</strong>: autoadministra banner sanitario, comunicados ciudadanos y preguntas frecuentes del portal OIRS sin acceso a expedientes nominales ni RUTs (Ley N.° 19.628).</p>
        <?php else: ?>
            <p>Centro de control autoadministrable: gestiona expedientes OIRS, centros, feriados, usuarios RBAC, colores, tipologías, preguntas de encuesta, plantillas de respuesta, noticias, FAQ y bitácora SHA-256 desde WordPress.</p>
        <?php endif; ?>

        <?php if ($msg !== ''): ?>
            <div class="notice notice-success is-dismissible"><p><strong><?php echo esc_html($msg); ?></strong></p></div>
        <?php endif; ?>
        <?php if ($err !== ''): ?>
            <div class="notice notice-error is-dismissible"><p><strong><?php echo esc_html($err); ?></strong></p></div>
        <?php endif; ?>
        <?php if (!$tablasOk && !$esEditorComunicaciones): ?>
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
        if ($tab === 'bandeja' && !$esEditorComunicaciones && $tablasOk) {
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
        } elseif ($tab === 'comunicaciones' && ($esAdmin || $esEditorComunicaciones)) {
            dsm_oirs_render_tab_comunicaciones();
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
    $plantillas = (array) ($pc['plantillas_respuesta'] ?? []);
    $tipologiasActivas = array_values(array_filter(
        (array) ($pc['tipologias_oirs'] ?? []),
        static fn($t) => is_array($t) && !empty($t['activa'])
    ));
    if (empty($tipologiasActivas)) {
        $tipologiasActivas = [['codigo' => 'RECLAMO', 'etiqueta' => 'Reclamo', 'activa' => true]];
    }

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
                    <?php foreach ($tipologiasActivas as $tp): ?>
                        <option value="<?php echo esc_attr((string) $tp['codigo']); ?>"><?php echo esc_html((string) ($tp['etiqueta'] ?? $tp['codigo'])); ?></option>
                    <?php endforeach; ?>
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
                                <?php if (!empty($plantillas)): ?>
                                    <select onchange="if(this.value!==''){this.form.resolucion_formal.value=this.value;}" style="width:100%;font-size:11px;margin-bottom:4px;background:#f0f9ff;color:#09579C;font-weight:600;">
                                        <option value="">⚡ Insertar plantilla oficial...</option>
                                        <?php foreach ($plantillas as $pl): if (!is_array($pl)) continue; ?>
                                            <option value="<?php echo esc_attr((string) ($pl['contenido'] ?? '')); ?>"><?php echo esc_html((string) ($pl['titulo'] ?? 'Plantilla')); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                <?php endif; ?>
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
    $actionUrl = esc_url(admin_url('admin-post.php'));
    ?>
    <h2>Mantenedor de Feriados Legales (<code>wp_feriados</code>)</h2>
    <form method="post" action="<?php echo $actionUrl; ?>" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;background:#fff;padding:12px;border:1px solid #cbd5e1;margin-bottom:16px;">
        <input type="hidden" name="action" value="dsm_oirs_crear_feriado">
        <?php wp_nonce_field('dsm_oirs_wp_action'); ?>
        <input type="date" name="fecha" required>
        <input type="text" name="glosa" required placeholder="Descripción (ej: Año Nuevo 2027)" class="regular-text">
        <label><input type="checkbox" name="irrenunciable" value="1"> Irrenunciable</label>
        <button type="submit" class="button button-primary">+ Agregar Feriado</button>
    </form>
    <?php foreach ($feriados as $f): $fid = 'dsm-fer-edit-' . (int) $f['id_feriado']; ?>
        <form id="<?php echo esc_attr($fid); ?>" method="post" action="<?php echo $actionUrl; ?>">
            <input type="hidden" name="action" value="dsm_oirs_actualizar_feriado">
            <input type="hidden" name="id_feriado" value="<?php echo esc_attr((string) $f['id_feriado']); ?>">
            <?php wp_nonce_field('dsm_oirs_wp_action'); ?>
        </form>
    <?php endforeach; ?>
    <table class="widefat striped">
        <thead><tr><th>Fecha</th><th>Glosa</th><th>Irrenunciable</th><th>Acciones</th></tr></thead>
        <tbody>
        <?php foreach ($feriados as $f): $fid = 'dsm-fer-edit-' . (int) $f['id_feriado']; ?>
            <tr>
                <td><input form="<?php echo esc_attr($fid); ?>" type="date" name="fecha" value="<?php echo esc_attr($f['fecha']); ?>" required></td>
                <td><input form="<?php echo esc_attr($fid); ?>" type="text" name="glosa" value="<?php echo esc_attr($f['glosa']); ?>" class="regular-text" required></td>
                <td><label><input form="<?php echo esc_attr($fid); ?>" type="checkbox" name="irrenunciable" value="1" <?php checked((int) $f['irrenunciable'], 1); ?>> Sí</label></td>
                <td style="display:flex;gap:8px;align-items:center;">
                    <button form="<?php echo esc_attr($fid); ?>" type="submit" class="button button-primary button-small">Guardar</button>
                    <form method="post" action="<?php echo $actionUrl; ?>" style="margin:0;">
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
    global $wpdb;
    $pc = dsm_oirs_get_portal_config();
    $centros = dsm_oirs_tablas_listado_existe()
        ? (array) $wpdb->get_results("SELECT nombre_centro FROM {$wpdb->prefix}establecimientos WHERE activo = 1 ORDER BY id_establecimiento ASC", ARRAY_A)
        : [];
    $tipologias = (array) ($pc['tipologias_oirs'] ?? []);
    $dimensiones = (array) ($pc['dimensiones_encuesta'] ?? []);
    $plantillas = (array) ($pc['plantillas_respuesta'] ?? []);
    $detalleCentros = (array) ($pc['detalle_centros'] ?? []);
    ?>
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:12px;">
        <h2 style="margin:0;">Autoadministración Total del Portal OIRS, Encuestas, Plantillas e Identidad Visual</h2>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" onsubmit="return confirm('¿Restaurar todo el portal OIRS a sus valores institucionales originales?');">
            <input type="hidden" name="action" value="dsm_oirs_reset_portal">
            <?php wp_nonce_field('dsm_oirs_wp_action'); ?>
            <button type="submit" class="button">↺ Restaurar Valores de Fábrica</button>
        </form>
    </div>

    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="background:#fff;padding:18px;border:1px solid #cbd5e1;">
        <input type="hidden" name="action" value="dsm_oirs_guardar_portal">
        <?php wp_nonce_field('dsm_oirs_wp_action'); ?>

        <h3>1. Textos Institucionales, Contacto y Paleta Visual</h3>
        <table class="form-table">
            <tr><th><label>Nombre Institucional</label></th><td><input type="text" name="institucion_nombre" value="<?php echo esc_attr($pc['institucion_nombre']); ?>" class="regular-text" required></td></tr>
            <tr><th><label>Subtítulo Institucional</label></th><td><input type="text" name="institucion_subtitulo" value="<?php echo esc_attr($pc['institucion_subtitulo']); ?>" class="regular-text" required></td></tr>
            <tr><th><label>Subtítulo Portal</label></th><td><input type="text" name="portal_subtitulo" value="<?php echo esc_attr($pc['portal_subtitulo']); ?>" class="regular-text" required></td></tr>
            <tr><th><label>Saludo Barra Superior</label></th><td><input type="text" name="barra_saludo" value="<?php echo esc_attr($pc['barra_saludo']); ?>" class="large-text" required></td></tr>
            <tr><th><label>Etiqueta Hero</label></th><td><input type="text" name="hero_badge" value="<?php echo esc_attr($pc['hero_badge']); ?>" class="regular-text" required></td></tr>
            <tr><th><label>Título Principal (Hero)</label></th><td><input type="text" name="hero_titulo" value="<?php echo esc_attr($pc['hero_titulo']); ?>" class="large-text" required></td></tr>
            <tr><th><label>Descripción Principal (Hero)</label></th><td><textarea name="hero_descripcion" rows="2" class="large-text" required><?php echo esc_textarea($pc['hero_descripcion']); ?></textarea></td></tr>
            <tr><th><label>Título Encuesta</label></th><td><input type="text" name="encuesta_titulo" value="<?php echo esc_attr($pc['encuesta_titulo']); ?>" class="large-text" required></td></tr>
            <tr><th><label>Subtítulo Encuesta</label></th><td><textarea name="encuesta_subtitulo" rows="2" class="large-text" required><?php echo esc_textarea($pc['encuesta_subtitulo']); ?></textarea></td></tr>
            <tr><th><label>Teléfono Salud Municipal</label></th><td><input type="text" name="telefono_contacto" value="<?php echo esc_attr($pc['telefono_contacto']); ?>" class="regular-text" required></td></tr>
            <tr><th><label>Teléfono Urgencias</label></th><td><input type="text" name="telefono_urgencias" value="<?php echo esc_attr($pc['telefono_urgencias']); ?>" class="regular-text" required></td></tr>
            <tr><th><label>Correo OIRS</label></th><td><input type="email" name="email_contacto" value="<?php echo esc_attr($pc['email_contacto']); ?>" class="regular-text" required></td></tr>
            <tr><th><label>Dirección Municipal</label></th><td><input type="text" name="direccion_institucional" value="<?php echo esc_attr($pc['direccion_institucional']); ?>" class="large-text" required></td></tr>
            <tr><th><label>Descripción Footer</label></th><td><textarea name="footer_descripcion" rows="2" class="large-text" required><?php echo esc_textarea($pc['footer_descripcion']); ?></textarea></td></tr>
            <tr><th><label>Créditos Footer</label></th><td><input type="text" name="footer_creditos" value="<?php echo esc_attr($pc['footer_creditos']); ?>" class="large-text" required></td></tr>
            <tr><th><label>Áreas / Unidades de Derivación</label></th><td><input type="text" name="unidades_derivacion" value="<?php echo esc_attr(implode(', ', (array) $pc['unidades_derivacion'])); ?>" class="large-text" required></td></tr>
            <tr>
                <th><label>Paleta Institucional (Hex)</label></th>
                <td style="display:flex;gap:18px;flex-wrap:wrap;align-items:center;">
                    <label>Primario: <input type="color" name="color_primario" value="<?php echo esc_attr((string) ($pc['color_primario'] ?? '#0063B9')); ?>"></label>
                    <label>Secundario: <input type="color" name="color_secundario" value="<?php echo esc_attr((string) ($pc['color_secundario'] ?? '#09579C')); ?>"></label>
                    <label>Acento: <input type="color" name="color_acento" value="<?php echo esc_attr((string) ($pc['color_acento'] ?? '#C41E3A')); ?>"></label>
                </td>
            </tr>
            <tr>
                <th><label>Modo Producción / Embebido</label></th>
                <td>
                    <label style="margin-right:18px;"><input type="checkbox" name="mostrar_accesos_demo" value="1" <?php checked(!empty($pc['mostrar_accesos_demo'])); ?>> Mostrar botones de ejemplo / acceso rápido demo</label>
                    <label><input type="checkbox" name="ocultar_chrome_en_embed" value="1" <?php checked(!empty($pc['ocultar_chrome_en_embed'])); ?>> Ocultar barra superior y footer dentro del iframe</label>
                    <div style="margin-top:8px;">URL Base Portal Embebido: <input type="text" name="portal_embed_url" value="<?php echo esc_attr($pc['portal_embed_url']); ?>" class="regular-text" placeholder="/oirs/"> (Actual: <code><?php echo esc_html(dsm_oirs_resolve_portal_url()); ?></code>)</div>
                </td>
            </tr>
        </table>

        <hr>
        <h3>2. Tipologías de Solicitud OIRS Habilitadas</h3>
        <table class="widefat striped" style="max-width:780px;margin-bottom:16px;">
            <thead><tr><th>Código Interno</th><th>Etiqueta Visible al Ciudadano</th><th>Activa</th></tr></thead>
            <tbody>
            <?php foreach ($tipologias as $tp): if (!is_array($tp)) continue; $cod = (string) ($tp['codigo'] ?? ''); ?>
                <tr>
                    <td><code><?php echo esc_html($cod); ?></code></td>
                    <td><input type="text" name="tip_etiqueta[<?php echo esc_attr($cod); ?>]" value="<?php echo esc_attr((string) ($tp['etiqueta'] ?? $cod)); ?>" class="regular-text"></td>
                    <td><input type="checkbox" name="tip_activa[<?php echo esc_attr($cod); ?>]" value="1" <?php checked(!empty($tp['activa'])); ?>></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>

        <hr>
        <h3>3. Preguntas / Dimensiones de la Encuesta Anónima (1 a 5 ★ — Protegida por Ley N.° 19.628)</h3>
        <p class="description">Puedes editar las preguntas actuales o completar la fila en blanco inferior para agregar una nueva dimensión.</p>
        <table class="widefat striped" style="margin-bottom:16px;">
            <thead><tr><th>Título de la Dimensión</th><th>Pregunta Descriptiva</th><th>Clave JSON</th><th>Activa</th></tr></thead>
            <tbody>
            <?php
            $dimsForm = array_values($dimensiones);
            $dimsForm[] = ['clave' => '', 'titulo' => '', 'pregunta' => '', 'activa' => true];
            foreach ($dimsForm as $idx => $d): if (!is_array($d)) continue;
            ?>
                <tr>
                    <td><input type="text" name="dim_titulo[<?php echo (int) $idx; ?>]" value="<?php echo esc_attr((string) ($d['titulo'] ?? '')); ?>" placeholder="Nueva dimensión (opcional)" style="width:100%;"></td>
                    <td><input type="text" name="dim_pregunta[<?php echo (int) $idx; ?>]" value="<?php echo esc_attr((string) ($d['pregunta'] ?? '')); ?>" placeholder="¿Pregunta breve para el vecino?" style="width:100%;"></td>
                    <td><input type="text" name="dim_clave[<?php echo (int) $idx; ?>]" value="<?php echo esc_attr((string) ($d['clave'] ?? '')); ?>" placeholder="auto_generada" style="width:160px;font-family:monospace;"></td>
                    <td><input type="checkbox" name="dim_activa[<?php echo (int) $idx; ?>]" value="1" <?php checked(!empty($d['activa'])); ?>></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>

        <hr>
        <h3>4. Plantillas Institucionales de Respuesta Rápida OIRS</h3>
        <p class="description">Disponibles con 1 clic al responder folios en <em>Bandeja y Mesón OIRS</em>. Deja título vacío para eliminar o llena la última fila para agregar otra.</p>
        <table class="widefat striped" style="margin-bottom:16px;">
            <thead><tr><th style="width:28%;">Título de la Plantilla</th><th>Texto Formal de Resolución</th></tr></thead>
            <tbody>
            <?php
            $plsForm = array_values($plantillas);
            $plsForm[] = ['titulo' => '', 'contenido' => ''];
            foreach ($plsForm as $idx => $pl): if (!is_array($pl)) continue;
            ?>
                <tr>
                    <td><input type="text" name="pl_titulo[<?php echo (int) $idx; ?>]" value="<?php echo esc_attr((string) ($pl['titulo'] ?? '')); ?>" placeholder="Título nueva plantilla..." style="width:100%;"></td>
                    <td><textarea name="pl_contenido[<?php echo (int) $idx; ?>]" rows="2" placeholder="Texto de respuesta formal..." style="width:100%;"><?php echo esc_textarea((string) ($pl['contenido'] ?? '')); ?></textarea></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>

        <?php if (!empty($centros)): ?>
        <hr>
        <h3>5. Horarios, Direcciones y Teléfonos por Establecimiento</h3>
        <table class="widefat striped" style="margin-bottom:16px;">
            <thead><tr><th>Establecimiento</th><th>Horario de Atención</th><th>Dirección / Sector</th><th>Teléfono</th></tr></thead>
            <tbody>
            <?php foreach ($centros as $c):
                $cNom = (string) $c['nombre_centro'];
                $det = (array) ($detalleCentros[$cNom] ?? []);
            ?>
                <tr>
                    <td><strong><?php echo esc_html($cNom); ?></strong></td>
                    <td><input type="text" name="det_centro[<?php echo esc_attr($cNom); ?>][horario]" value="<?php echo esc_attr((string) ($det['horario'] ?? '')); ?>" style="width:100%;"></td>
                    <td><input type="text" name="det_centro[<?php echo esc_attr($cNom); ?>][direccion]" value="<?php echo esc_attr((string) ($det['direccion'] ?? '')); ?>" style="width:100%;"></td>
                    <td><input type="text" name="det_centro[<?php echo esc_attr($cNom); ?>][telefono]" value="<?php echo esc_attr((string) ($det['telefono'] ?? '')); ?>" style="width:140px;"></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>

        <p><button type="submit" class="button button-primary button-large">💾 Guardar Toda la Autoadministración del Portal</button></p>
    </form>
    <div style="background:#f8fafc;border:1px solid #cbd5e1;padding:12px 16px;margin-top:16px;">
        <strong>Shortcodes disponibles para páginas de WordPress:</strong>
        <code>[dsm_oirs_portal]</code> • <code>[dsm_oirs_noticias]</code> • <code>[dsm_oirs_comunicados]</code> • <code>[dsm_oirs_faq]</code> • <code>[dsm_oirs_formulario]</code> • <code>[dsm_oirs_encuesta]</code> • <code>[dsm_oirs_seguimiento]</code> • <code>[dsm_oirs_intranet]</code>
    </div>
    <?php
}

function dsm_oirs_render_tab_comunicaciones(): void
{
    $pc = dsm_oirs_get_portal_config();
    $comunicados = array_values((array) ($pc['comunicados_portal'] ?? []));
    $comunicados[] = ['titulo' => '', 'fecha' => date('Y-m-d'), 'categoria' => 'Salud Comunal', 'resumen' => '', 'activo' => true];
    $faqs = array_values((array) ($pc['faqs_portal'] ?? []));
    $faqs[] = ['pregunta' => '', 'respuesta' => '', 'activa' => true];
    ?>
    <h2>Comunicaciones Ciudadanas: Banner Sanitario, Noticias y Preguntas Frecuentes (Sin PII)</h2>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="background:#fff;padding:18px;border:1px solid #cbd5e1;">
        <input type="hidden" name="action" value="dsm_oirs_guardar_comunicaciones">
        <?php wp_nonce_field('dsm_oirs_wp_comunicaciones'); ?>

        <h3>1. Banner Superior de Aviso / Campaña en el Portal OIRS</h3>
        <table class="form-table">
            <tr>
                <th><label>Estado y Estilo del Banner</label></th>
                <td>
                    <label style="margin-right:16px;"><input type="checkbox" name="aviso_activo" value="1" <?php checked(!empty($pc['aviso_activo'])); ?>> <strong>Mostrar banner activo en el portal</strong></label>
                    <select name="aviso_tipo">
                        <?php foreach (['info' => 'Informativo (Azul)', 'alerta' => 'Preventivo / Alerta (Ámbar)', 'urgente' => 'Urgencia Sanitaria (Rojo)', 'exito' => 'Campaña Activa (Verde)'] as $k => $lbl): ?>
                            <option value="<?php echo esc_attr($k); ?>" <?php selected((string) ($pc['aviso_tipo'] ?? 'info'), $k); ?>><?php echo esc_html($lbl); ?></option>
                        <?php endforeach; ?>
                    </select>
                </td>
            </tr>
            <tr><th><label>Título del Aviso</label></th><td><input type="text" name="aviso_titulo" value="<?php echo esc_attr((string) ($pc['aviso_titulo'] ?? '')); ?>" class="regular-text"></td></tr>
            <tr><th><label>Mensaje del Banner</label></th><td><textarea name="aviso_texto" rows="2" class="large-text"><?php echo esc_textarea((string) ($pc['aviso_texto'] ?? '')); ?></textarea></td></tr>
        </table>

        <hr>
        <h3>2. Noticias y Comunicados en la Portada OIRS (<code>/oirs/</code> y <code>[dsm_oirs_comunicados]</code>)</h3>
        <p class="description">Edita los comunicados actuales o completa la última fila en blanco para publicar uno nuevo. Deja el título vacío para quitarlo.</p>
        <table class="widefat striped" style="margin-bottom:16px;">
            <thead><tr><th style="width:26%;">Título</th><th style="width:15%;">Categoría</th><th style="width:13%;">Fecha</th><th>Resumen Ciudadano</th><th style="width:7%;">Visible</th></tr></thead>
            <tbody>
            <?php foreach ($comunicados as $i => $cm): if (!is_array($cm)) continue; ?>
                <tr>
                    <td><input type="text" name="com_titulo[<?php echo (int) $i; ?>]" value="<?php echo esc_attr((string) ($cm['titulo'] ?? '')); ?>" placeholder="Nuevo comunicado..." style="width:100%;"></td>
                    <td><input type="text" name="com_categoria[<?php echo (int) $i; ?>]" value="<?php echo esc_attr((string) ($cm['categoria'] ?? 'Comunicado DSM')); ?>" style="width:100%;"></td>
                    <td><input type="date" name="com_fecha[<?php echo (int) $i; ?>]" value="<?php echo esc_attr((string) ($cm['fecha'] ?? date('Y-m-d'))); ?>"></td>
                    <td><textarea name="com_resumen[<?php echo (int) $i; ?>]" rows="2" placeholder="Resumen informativo..." style="width:100%;"><?php echo esc_textarea((string) ($cm['resumen'] ?? '')); ?></textarea></td>
                    <td><input type="checkbox" name="com_activo[<?php echo (int) $i; ?>]" value="1" <?php checked(!empty($cm['activo'])); ?>></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>

        <hr>
        <h3>3. Preguntas Frecuentes Ciudadanas — FAQ (<code>/oirs/</code> y <code>[dsm_oirs_faq]</code>)</h3>
        <table class="widefat striped" style="margin-bottom:16px;">
            <thead><tr><th style="width:36%;">Pregunta Frecuente</th><th>Respuesta Oficial</th><th style="width:7%;">Visible</th></tr></thead>
            <tbody>
            <?php foreach ($faqs as $i => $fq): if (!is_array($fq)) continue; ?>
                <tr>
                    <td><input type="text" name="faq_pregunta[<?php echo (int) $i; ?>]" value="<?php echo esc_attr((string) ($fq['pregunta'] ?? '')); ?>" placeholder="¿Nueva pregunta frecuente?" style="width:100%;"></td>
                    <td><textarea name="faq_respuesta[<?php echo (int) $i; ?>]" rows="2" placeholder="Respuesta clara..." style="width:100%;"><?php echo esc_textarea((string) ($fq['respuesta'] ?? '')); ?></textarea></td>
                    <td><input type="checkbox" name="faq_activa[<?php echo (int) $i; ?>]" value="1" <?php checked(!empty($fq['activa'])); ?>></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>

        <p><button type="submit" class="button button-primary button-large">💾 Guardar Banner, Comunicados y Preguntas Frecuentes</button></p>
    </form>
    <?php
}

function dsm_oirs_render_tab_config(): void
{
    $cfg = dsm_oirs_get_config_global();
    ?>
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:12px;">
        <h2 style="margin:0;">Parámetros Globales de Plazos, Semáforo y Seguridad (<code>config_global.json</code>)</h2>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" onsubmit="return confirm('¿Restaurar parámetros globales a valores legales por defecto (15 días hábiles)?');">
            <input type="hidden" name="action" value="dsm_oirs_reset_config">
            <?php wp_nonce_field('dsm_oirs_wp_action'); ?>
            <button type="submit" class="button">↺ Restaurar Valores de Fábrica</button>
        </form>
    </div>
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
