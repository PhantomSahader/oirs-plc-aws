<?php
/**
 * Plugin Name: DSM OIRS Padre Las Casas
 * Plugin URI:  https://salud.padrelascasas.cl/
 * Description: Puente oficial y centro autoadministrable entre el sistema OIRS + Encuestas Anónimas JWT y WordPress para el DSM de Padre Las Casas. Permite autoadministrar casos, centros, feriados, usuarios RBAC, parámetros, colores, tipologías, preguntas de encuesta, plantillas de respuesta, noticias y FAQ desde wp-admin.
 * Version:     2.1.0
 * Author:      Joaquín Soto & Rodrigo Gallardo (INACAP — Proyecto Integrado)
 * Requires PHP: 8.2
 * Text Domain: dsm-oirs-plc
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

define('DSM_OIRS_PLUGIN_DIR', plugin_dir_path(__FILE__));

require_once DSM_OIRS_PLUGIN_DIR . 'includes/helpers.php';
require_once DSM_OIRS_PLUGIN_DIR . 'includes/actions.php';
require_once DSM_OIRS_PLUGIN_DIR . 'includes/admin-views.php';

define('DSM_OIRS_AUDIT_LOG', dsm_oirs_json_path('bitacora_auditoria.json'));

/**
 * 1. ACTIVACIÓN Y SINCRONIZACIÓN DE ROLES:
 *    - local_oirs: solo responde y deriva expedientes OIRS de su CESFAM (sin editar noticias/entradas).
 *    - editor (WP_EDITOR): solo publica noticias/páginas en WordPress, sin acceso a OIRS ni RUTs (Ley 19.628).
 */
function dsm_oirs_ensure_roles_and_caps(): void
{
    add_role('local_oirs', 'Encargado OIRS Local (CESFAM)', [
        'read' => true,
        'dsm_gestionar_oirs_local' => true,
        'dsm_acceder_panel' => true,
    ]);
    if ($rLocal = get_role('local_oirs')) {
        $rLocal->add_cap('read');
        $rLocal->add_cap('dsm_gestionar_oirs_local');
        $rLocal->add_cap('dsm_acceder_panel');
        $rLocal->remove_cap('edit_posts');
        $rLocal->remove_cap('publish_posts');
        $rLocal->remove_cap('edit_pages');
    }

    add_role('comunal_oirs', 'Dirección Comunal DSM OIRS', [
        'read' => true,
        'dsm_gestionar_oirs_comunal' => true,
        'dsm_ver_reportes_comunales' => true,
        'dsm_acceder_panel' => true,
    ]);
    if ($rCom = get_role('comunal_oirs')) {
        $rCom->add_cap('read');
        $rCom->add_cap('dsm_gestionar_oirs_comunal');
        $rCom->add_cap('dsm_ver_reportes_comunales');
        $rCom->add_cap('dsm_acceder_panel');
        $rCom->remove_cap('edit_posts');
        $rCom->remove_cap('publish_posts');
    }

    add_role('direccion_cesfam', 'Dirección de Establecimiento', [
        'read' => true,
        'dsm_ver_reportes_establecimiento' => true,
        'dsm_acceder_panel' => true,
    ]);
    if ($rDir = get_role('direccion_cesfam')) {
        $rDir->add_cap('read');
        $rDir->add_cap('dsm_ver_reportes_establecimiento');
        $rDir->add_cap('dsm_acceder_panel');
    }

    if ($rAdmin = get_role('administrator')) {
        $rAdmin->add_cap('dsm_acceder_panel');
        $rAdmin->add_cap('dsm_editar_comunicaciones');
    }
    if ($rEditor = get_role('editor')) {
        $rEditor->remove_cap('dsm_acceder_panel');
        $rEditor->add_cap('dsm_editar_comunicaciones');
    }
    foreach (['author', 'contributor', 'subscriber'] as $wpEditorialSlug) {
        if ($rEd = get_role($wpEditorialSlug)) {
            $rEd->remove_cap('dsm_acceder_panel');
            $rEd->remove_cap('dsm_editar_comunicaciones');
        }
    }

    update_option('dsm_oirs_roles_version', '2.2.0');
}

register_activation_hook(__FILE__, static function (): void {
    dsm_oirs_ensure_roles_and_caps();

    dsm_oirs_registrar_auditoria_wp(0, 'ADMIN', 'WP_PLUGIN_ACTIVADO', null, [
        'version' => '2.1.0',
        'roles_registrados' => ['local_oirs', 'comunal_oirs', 'direccion_cesfam', 'editor'],
    ]);
});

add_action('admin_init', static function (): void {
    if (get_option('dsm_oirs_roles_version') !== '2.2.0') {
        dsm_oirs_ensure_roles_and_caps();
    }
});

/**
 * 2. SHORTCODES PARA INTEGRAR EL PORTAL EN PÁGINAS DE WORDPRESS (Gutenberg / Elementor)
 */
function dsm_oirs_render_shortcode_iframe(array $atts = [], string $section = ''): string
{
    $pc = dsm_oirs_get_portal_config();
    $defaultUrl = dsm_oirs_resolve_portal_url();
    $atts = shortcode_atts([
        'url' => $defaultUrl,
        'altura' => '940px',
        'embed' => !empty($pc['ocultar_chrome_en_embed']) ? '1' : '0',
    ], $atts);

    $queryArgs = [];
    if ($section !== '') {
        $queryArgs['section'] = $section;
    }
    if ($atts['embed'] === '1') {
        $queryArgs['embed'] = '1';
    }
    $targetUrl = !empty($queryArgs) ? add_query_arg($queryArgs, $atts['url']) : $atts['url'];

    return sprintf(
        '<div class="dsm-oirs-embed" style="width:100%%;border-radius:16px;overflow:hidden;border:1px solid #cbd5e1;box-shadow:0 4px 18px rgba(9,87,156,.12);">
            <iframe src="%s" title="Portal OIRS Salud Padre Las Casas" style="width:100%%;min-height:%s;border:0;" loading="lazy"></iframe>
        </div>',
        esc_url($targetUrl),
        esc_attr($atts['altura'])
    );
}

add_shortcode('dsm_oirs_portal', static fn (array $atts = []): string => dsm_oirs_render_shortcode_iframe($atts));
add_shortcode('dsm_oirs_formulario', static fn (array $atts = []): string => dsm_oirs_render_shortcode_iframe(array_merge(['altura' => '880px'], $atts), 'oirs'));
add_shortcode('dsm_oirs_encuesta', static fn (array $atts = []): string => dsm_oirs_render_shortcode_iframe(array_merge(['altura' => '780px'], $atts), 'encuesta'));
add_shortcode('dsm_oirs_seguimiento', static fn (array $atts = []): string => dsm_oirs_render_shortcode_iframe(array_merge(['altura' => '700px'], $atts), 'consulta'));
add_shortcode('dsm_oirs_intranet', static fn (array $atts = []): string => dsm_oirs_render_shortcode_iframe(array_merge(['altura' => '920px'], $atts), 'intranet'));

function dsm_oirs_render_shortcode_noticias(array $atts = []): string
{
    $atts = shortcode_atts([
        'limite' => '6',
        'titulo' => 'Noticias y Comunicados — Salud Municipal Padre Las Casas',
    ], $atts);
    $limite = max(1, min(12, (int) $atts['limite']));

    $posts = get_posts([
        'post_type' => 'post',
        'post_status' => 'publish',
        'numberposts' => $limite,
        'orderby' => 'date',
        'order' => 'DESC',
    ]);

    ob_start();
    ?>
    <section class="dsm-oirs-noticias" style="margin:28px auto;max-width:1180px;font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;">
        <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:12px;border-bottom:3px solid #09579C;padding-bottom:10px;margin-bottom:18px;">
            <div>
                <span style="display:inline-block;background:#e0f2fe;color:#09579C;font-size:11px;font-weight:700;padding:3px 10px;border-radius:999px;text-transform:uppercase;letter-spacing:.04em;">Portal Autoadministrable WordPress</span>
                <h2 style="margin:6px 0 0;color:#0f172a;font-size:22px;font-weight:800;"><?php echo esc_html((string) $atts['titulo']); ?></h2>
            </div>
        </div>
        <?php if (empty($posts)): ?>
            <div style="background:#f8fafc;border:1px dashed #cbd5e1;border-radius:12px;padding:18px;color:#475569;font-size:14px;">
                Aún no hay comunicados publicados. Un usuario con perfil <strong>Editor de Noticias (WP_EDITOR)</strong> puede publicarlos desde <em>WordPress → Entradas</em>.
            </div>
        <?php else: ?>
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(270px,1fr));gap:16px;">
                <?php foreach ($posts as $p):
                    $rawExcerpt = has_excerpt($p) ? (string) $p->post_excerpt : wp_strip_all_tags((string) $p->post_content);
                    $resumen = wp_trim_words(trim($rawExcerpt), 24, '…');
                    $autor = get_the_author_meta('display_name', (int) $p->post_author) ?: 'Comunicaciones DSM';
                ?>
                    <article style="background:#fff;border:1px solid #e2e8f0;border-top:4px solid #0063B9;border-radius:14px;padding:18px;box-shadow:0 2px 10px rgba(15,23,42,.05);display:flex;flex-direction:column;justify-content:space-between;">
                        <div>
                            <div style="display:flex;justify-content:space-between;align-items:center;font-size:11px;color:#64748b;margin-bottom:8px;">
                                <span style="background:#f1f5f9;color:#09579C;padding:2px 8px;border-radius:6px;font-weight:700;">Comunicado DSM</span>
                                <time datetime="<?php echo esc_attr(get_the_date('c', $p)); ?>"><?php echo esc_html(get_the_date('d/m/Y', $p)); ?></time>
                            </div>
                            <h3 style="margin:0 0 8px;font-size:16px;font-weight:700;color:#0f172a;line-height:1.35;">
                                <a href="<?php echo esc_url(get_permalink($p)); ?>" style="color:inherit;text-decoration:none;"><?php echo esc_html(get_the_title($p)); ?></a>
                            </h3>
                            <p style="margin:0 0 12px;font-size:13px;color:#475569;line-height:1.5;"><?php echo esc_html($resumen); ?></p>
                        </div>
                        <div style="display:flex;justify-content:space-between;align-items:center;border-top:1px solid #f1f5f9;padding-top:10px;font-size:12px;">
                            <span style="color:#64748b;">Por <?php echo esc_html($autor); ?></span>
                            <a href="<?php echo esc_url(get_permalink($p)); ?>" style="color:#0063B9;font-weight:700;text-decoration:none;">Leer comunicado →</a>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>
    <?php
    return (string) ob_get_clean();
}
add_shortcode('dsm_oirs_noticias', 'dsm_oirs_render_shortcode_noticias');

function dsm_oirs_render_shortcode_comunicados(array $atts = []): string
{
    $atts = shortcode_atts(['titulo' => 'Avisos y Comunicados OIRS Salud Comunal'], $atts);
    $pc = dsm_oirs_get_portal_config();
    $items = array_values(array_filter(
        (array) ($pc['comunicados_portal'] ?? []),
        static fn($c) => is_array($c) && !empty($c['activo'])
    ));
    if (empty($items)) {
        return '';
    }
    ob_start();
    ?>
    <section class="dsm-oirs-comunicados-json" style="margin:24px auto;max-width:1180px;font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;">
        <h2 style="margin:0 0 14px;color:#09579C;font-size:20px;font-weight:800;"><?php echo esc_html((string) $atts['titulo']); ?></h2>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:14px;">
            <?php foreach ($items as $c): ?>
                <article style="background:#f8fafc;border:1px solid #cbd5e1;border-left:4px solid #0063B9;border-radius:12px;padding:16px;">
                    <div style="display:flex;justify-content:space-between;font-size:11px;color:#64748b;margin-bottom:6px;">
                        <strong style="color:#09579C;"><?php echo esc_html((string) ($c['categoria'] ?? 'Comunicado DSM')); ?></strong>
                        <span><?php echo esc_html((string) ($c['fecha'] ?? '')); ?></span>
                    </div>
                    <h3 style="margin:0 0 6px;font-size:15px;color:#0f172a;"><?php echo esc_html((string) ($c['titulo'] ?? '')); ?></h3>
                    <p style="margin:0;font-size:13px;color:#475569;line-height:1.45;"><?php echo esc_html((string) ($c['resumen'] ?? '')); ?></p>
                </article>
            <?php endforeach; ?>
        </div>
    </section>
    <?php
    return (string) ob_get_clean();
}
add_shortcode('dsm_oirs_comunicados', 'dsm_oirs_render_shortcode_comunicados');

function dsm_oirs_render_shortcode_faq(array $atts = []): string
{
    $atts = shortcode_atts(['titulo' => 'Preguntas Frecuentes Ciudadanas — OIRS'], $atts);
    $pc = dsm_oirs_get_portal_config();
    $items = array_values(array_filter(
        (array) ($pc['faqs_portal'] ?? []),
        static fn($f) => is_array($f) && !empty($f['activa'])
    ));
    if (empty($items)) {
        return '';
    }
    ob_start();
    ?>
    <section class="dsm-oirs-faq-json" style="margin:24px auto;max-width:960px;font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;">
        <h2 style="margin:0 0 14px;color:#09579C;font-size:20px;font-weight:800;"><?php echo esc_html((string) $atts['titulo']); ?></h2>
        <div style="display:flex;flex-direction:column;gap:10px;">
            <?php foreach ($items as $f): ?>
                <details style="background:#fff;border:1px solid #cbd5e1;border-radius:12px;padding:14px 16px;">
                    <summary style="cursor:pointer;font-weight:700;color:#0f172a;font-size:14px;"><?php echo esc_html((string) ($f['pregunta'] ?? '')); ?></summary>
                    <p style="margin:10px 0 0;font-size:13px;color:#475569;line-height:1.5;"><?php echo esc_html((string) ($f['respuesta'] ?? '')); ?></p>
                </details>
            <?php endforeach; ?>
        </div>
    </section>
    <?php
    return (string) ob_get_clean();
}
add_shortcode('dsm_oirs_faq', 'dsm_oirs_render_shortcode_faq');

/**
 * 3. SINCRONIZACIÓN DE USUARIOS EN WORDPRESS (Alta, Edición y Eliminación)
 */
function dsm_oirs_render_user_centro_field(?int $userId = null): void
{
    global $wpdb;
    $tablaEst = $wpdb->prefix . 'establecimientos';
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $tablaEst)) !== $tablaEst) {
        return;
    }
    $centros = $wpdb->get_results("SELECT id_establecimiento, nombre_centro FROM {$tablaEst} WHERE activo = 1 ORDER BY id_establecimiento ASC");
    $actual = 1;
    if ($userId) {
        $tablaRol = $wpdb->prefix . 'roles_asignacion';
        $val = $wpdb->get_var($wpdb->prepare("SELECT id_establecimiento FROM {$tablaRol} WHERE id_usuario = %d LIMIT 1", $userId));
        if ($val !== null) {
            $actual = (int) $val;
        }
    }
    ?>
    <h3>Asignación Territorial DSM Padre Las Casas</h3>
    <table class="form-table" role="presentation">
        <tr>
            <th><label for="dsm_id_establecimiento">Centro de Salud (CESFAM / SAR)</label></th>
            <td>
                <select name="dsm_id_establecimiento" id="dsm_id_establecimiento">
                    <?php foreach ((array) $centros as $c): ?>
                        <option value="<?php echo esc_attr((string) $c->id_establecimiento); ?>" <?php selected($actual, (int) $c->id_establecimiento); ?>>
                            <?php echo esc_html((string) $c->nombre_centro); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <p class="description">Define el establecimiento asignado en <code>wp_roles_asignacion</code> para este funcionario.</p>
            </td>
        </tr>
    </table>
    <?php
}

function dsm_oirs_sync_user_role_table(int $userId, string $evento): void
{
    global $wpdb;
    $user = get_userdata($userId);
    if (!$user) {
        return;
    }
    $tablaRol = $wpdb->prefix . 'roles_asignacion';
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $tablaRol)) !== $tablaRol) {
        return;
    }

    $idCentro = isset($_POST['dsm_id_establecimiento'])
        ? max(1, (int) $_POST['dsm_id_establecimiento'])
        : (int) ($wpdb->get_var($wpdb->prepare("SELECT id_establecimiento FROM {$tablaRol} WHERE id_usuario = %d LIMIT 1", $userId)) ?: 1);

    $wpRole = $user->roles[0] ?? 'editor';
    $mapaRol = [
        'administrator'    => 'ADMIN',
        'comunal_oirs'     => 'COMUNAL_OIRS',
        'direccion_cesfam' => 'DIRECCION',
        'local_oirs'       => 'LOCAL_OIRS',
        'editor'           => 'WP_EDITOR',
        'author'           => 'WP_EDITOR',
    ];
    $rolSistema = $mapaRol[$wpRole] ?? 'WP_EDITOR';

    $wpdb->delete($tablaRol, ['id_usuario' => $userId]);
    $wpdb->insert($tablaRol, [
        'id_usuario'         => $userId,
        'id_establecimiento' => $idCentro,
        'rol_sistema'        => $rolSistema,
    ], ['%d', '%d', '%s']);

    $actor = wp_get_current_user();
    dsm_oirs_registrar_auditoria_wp((int) ($actor->ID ?? 0), 'ADMIN', $evento, null, [
        'antes' => null,
        'despues' => [
            'wp_user_id'         => $userId,
            'user_login'         => $user->user_login,
            'rol_sistema'        => $rolSistema,
            'id_establecimiento' => $idCentro,
        ],
    ]);
}

add_action('user_new_form', static fn () => dsm_oirs_render_user_centro_field(null));
add_action('show_user_profile', static fn (\WP_User $user) => dsm_oirs_render_user_centro_field((int) $user->ID));
add_action('edit_user_profile', static fn (\WP_User $user) => dsm_oirs_render_user_centro_field((int) $user->ID));
add_action('user_register', static fn (int $userId) => dsm_oirs_sync_user_role_table($userId, 'WP_USUARIO_REGISTRADO'));
add_action('profile_update', static fn (int $userId) => dsm_oirs_sync_user_role_table($userId, 'WP_USUARIO_ACTUALIZADO'));

/**
 * 4. CONTROL Y AUDITORÍA DE CAMBIOS EDITORIALES EN WORDPRESS
 */
add_action('save_post', static function (int $postId, \WP_Post $post, bool $update): void {
    if (wp_is_post_revision($postId) || wp_is_post_autosave($postId)) {
        return;
    }
    if (!in_array($post->post_type, ['post', 'page'], true)) {
        return;
    }

    $actor = wp_get_current_user();
    dsm_oirs_registrar_auditoria_wp(
        (int) ($actor->ID ?? 0),
        'WP_EDITOR',
        $update ? 'WP_CAMBIO_CONTENIDO' : 'WP_CONTENIDO_CREADO',
        null,
        [
            'post_id' => $postId,
            'tipo'    => $post->post_type,
            'despues' => [
                'titulo' => $post->post_title,
                'estado' => $post->post_status,
                'editor' => $actor->user_login ?: 'sistema',
            ],
        ]
    );
}, 10, 3);

/**
 * 5. MENÚ DE ADMINISTRACIÓN EN WP-ADMIN ("OIRS Salud PLC")
 */
add_action('admin_menu', static function (): void {
    $cap = (current_user_can('dsm_acceder_panel') || current_user_can('manage_options'))
        ? 'dsm_acceder_panel'
        : (current_user_can('dsm_editar_comunicaciones') ? 'dsm_editar_comunicaciones' : 'dsm_acceder_panel');
    add_menu_page(
        'OIRS Salud Padre Las Casas',
        'OIRS Salud PLC',
        $cap,
        'dsm-oirs-plc',
        'dsm_oirs_render_admin_page',
        'dashicons-heart',
        26
    );
});
