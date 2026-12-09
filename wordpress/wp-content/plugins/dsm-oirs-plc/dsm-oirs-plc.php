<?php
/**
 * Plugin Name: DSM OIRS Padre Las Casas
 * Plugin URI:  https://salud.padrelascasas.cl/
 * Description: Puente oficial y centro de administración total entre el sistema OIRS + Encuestas Anónimas JWT y WordPress para el DSM de Padre Las Casas. Permite editar casos, centros, feriados, usuarios RBAC, parámetros globales y textos del portal directamente desde wp-admin.
 * Version:     2.0.0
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
 * 1. ACTIVACIÓN DEL PLUGIN: Registra roles institucionales en WordPress
 *    y deja traza WP_PLUGIN_ACTIVADO en la cadena SHA-256.
 */
register_activation_hook(__FILE__, static function (): void {
    add_role('local_oirs', 'Encargado OIRS Local (CESFAM)', [
        'read' => true,
        'edit_posts' => true,
        'dsm_gestionar_oirs_local' => true,
    ]);

    add_role('comunal_oirs', 'Dirección Comunal DSM OIRS', [
        'read' => true,
        'edit_posts' => true,
        'publish_posts' => true,
        'dsm_gestionar_oirs_comunal' => true,
        'dsm_ver_reportes_comunales' => true,
    ]);

    add_role('direccion_cesfam', 'Dirección de Establecimiento', [
        'read' => true,
        'dsm_ver_reportes_establecimiento' => true,
    ]);

    dsm_oirs_registrar_auditoria_wp(0, 'ADMIN', 'WP_PLUGIN_ACTIVADO', null, [
        'version' => '2.0.0',
        'roles_registrados' => ['local_oirs', 'comunal_oirs', 'direccion_cesfam'],
    ]);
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

    $wpRole = $user->roles[0] ?? 'local_oirs';
    $mapaRol = [
        'administrator'    => 'ADMIN',
        'comunal_oirs'     => 'COMUNAL_OIRS',
        'direccion_cesfam' => 'DIRECCION',
        'local_oirs'       => 'LOCAL_OIRS',
    ];
    $rolSistema = $mapaRol[$wpRole] ?? 'LOCAL_OIRS';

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
    add_menu_page(
        'OIRS Salud Padre Las Casas',
        'OIRS Salud PLC',
        'read',
        'dsm-oirs-plc',
        'dsm_oirs_render_admin_page',
        'dashicons-heart',
        26
    );
});
