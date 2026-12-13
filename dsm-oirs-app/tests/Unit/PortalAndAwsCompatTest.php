<?php

declare(strict_types=1);

namespace DsmOirs\Tests\Unit;

use DsmOirs\AuthService;
use DsmOirs\Database;
use DsmOirs\EncuestaJwtService;
use DsmOirs\JsonStoreService;
use DsmOirs\OirsController;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class PortalAndAwsCompatTest extends TestCase
{
    private PDO $pdo;
    private string $tempJsonDir;

    protected function setUp(): void
    {
        $this->pdo = Database::connect(':memory:');
        Database::initSchema($this->pdo);
        $this->pdo->exec("INSERT INTO wp_establecimientos (id_establecimiento, nombre_centro, tipo_centro, comuna) VALUES (1, 'CESFAM Padre Las Casas', 'CESFAM', 'Padre Las Casas'), (2, 'Posta Rural San Ramón', 'POSTA_RURAL', 'Padre Las Casas')");

        $hash = AuthService::hashPassword('DemoAdmin2026!');
        $this->pdo->prepare("INSERT INTO wp_users (ID, user_login, user_pass, user_email, display_name) VALUES (1, 'admin.dsm', :h, 'admin@dsmplc.cl', 'Admin')")
            ->execute([':h' => $hash]);
        $this->pdo->exec("INSERT INTO wp_roles_asignacion (id_usuario, rol_sistema, id_establecimiento) VALUES (1, 'ADMIN', 1)");

        $this->tempJsonDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dsm_portal_test_' . uniqid();
        mkdir($this->tempJsonDir, 0775, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempJsonDir)) {
            foreach (glob($this->tempJsonDir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($this->tempJsonDir);
        }
    }

    public function testVerificaHashWordPressModernoConPrefijoWp(): void
    {
        $plain = 'ClaveWordPress2026!';
        $prehash = base64_encode(hash_hmac('sha384', $plain, 'wp-sha384', true));
        $wpHash = '$wp' . password_hash($prehash, PASSWORD_BCRYPT, ['cost' => 10]);

        $this->assertTrue(AuthService::verifyPassword($plain, $wpHash));
        $this->assertFalse(AuthService::verifyPassword('ClaveIncorrecta', $wpHash));
        $this->assertTrue(AuthService::verifyPassword('DemoBcrypt123', AuthService::hashPassword('DemoBcrypt123')));
    }

    public function testEndpointHealthYPortalConfigPublico(): void
    {
        $store = new JsonStoreService($this->tempJsonDir);
        $ctrl = new OirsController($this->pdo, $store);

        $health = $ctrl->handleRequest('GET', '/api/health', [], [], null);
        $this->assertSame(200, $health['status']);
        $this->assertSame('ok', $health['data']['status']);
        $this->assertSame('connected', $health['data']['database']);

        $portal = $ctrl->handleRequest('GET', '/api/portal/config', [], [], null);
        $this->assertSame(200, $portal['status']);
        $this->assertCount(2, $portal['data']['establecimientos']);
        $this->assertSame('PADRE LAS CASAS', $portal['data']['portal_config']['institucion_nombre']);
    }

    public function testAdminPuedeEditarPortalYEstablecimientosConRbac(): void
    {
        $store = new JsonStoreService($this->tempJsonDir);
        $ctrl = new OirsController($this->pdo, $store);

        $_SESSION['dsm_csrf_token'] = 'csrf-test-token';
        $_SESSION['dsm_user'] = ['ID' => 99, 'user_login' => 'rodrigo.oirs', 'rol_sistema' => 'LOCAL_OIRS', 'id_establecimiento' => 2];

        // Encargado local NO puede crear centros ni cambiar textos globales
        $forbEst = $ctrl->handleRequest('POST', '/api/admin/establecimientos', ['nombre_centro' => 'No Autorizado'], [], 'csrf-test-token');
        $this->assertSame(403, $forbEst['status']);

        $forbPortal = $ctrl->handleRequest('POST', '/api/admin/portal-config', ['hero_titulo' => 'Hack'], [], 'csrf-test-token');
        $this->assertSame(403, $forbPortal['status']);

        // Administrador SÍ puede crear y actualizar centros y portal_config
        $_SESSION['dsm_user'] = ['ID' => 1, 'user_login' => 'admin.dsm', 'rol_sistema' => 'ADMIN', 'id_establecimiento' => 1];

        $crearCentro = $ctrl->handleRequest('POST', '/api/admin/establecimientos', [
            'nombre_centro' => 'Posta Rural Metrenco',
            'tipo_centro' => 'POSTA_RURAL',
            'comuna' => 'Padre Las Casas',
        ], [], 'csrf-test-token');
        $this->assertSame(201, $crearCentro['status']);

        $editarCentro = $ctrl->handleRequest('POST', '/api/admin/establecimientos/actualizar', [
            'id_establecimiento' => $crearCentro['data']['id'],
            'nombre_centro' => 'CECOSF Metrenco',
            'tipo_centro' => 'CECOSF',
            'comuna' => 'Padre Las Casas',
            'activo' => 1,
        ], [], 'csrf-test-token');
        $this->assertSame(200, $editarCentro['status']);

        $editPortal = $ctrl->handleRequest('POST', '/api/admin/portal-config', [
            'hero_titulo' => '<b>Portal Actualizado desde Admin</b>',
            'unidades_derivacion' => 'SOME, Farmacia, Dental',
            'portal_embed_url' => '/oirs/',
        ], [], 'csrf-test-token');
        $this->assertSame(200, $editPortal['status']);
        $this->assertSame('Portal Actualizado desde Admin', $editPortal['data']['portal_config']['hero_titulo']);
        $this->assertSame(['SOME', 'Farmacia', 'Dental'], $editPortal['data']['portal_config']['unidades_derivacion']);
        $this->assertTrue($store->verificarCadenaAuditoria());
    }

    public function testNormalizaClaveCentroConTildesEnReporteComunal(): void
    {
        $store = new JsonStoreService($this->tempJsonDir);
        $store->guardarEncuesta('POSTA_RURAL_SAN_RAMÓN', ['trato_personal' => 5], 'Excelente', hash('sha256', 'jti1'));
        $ctrl = new OirsController($this->pdo, $store);

        $_SESSION['dsm_user'] = ['ID' => 1, 'user_login' => 'admin.dsm', 'rol_sistema' => 'ADMIN', 'id_establecimiento' => 1];
        $rep = $ctrl->handleRequest('GET', '/api/reportes/comunal', [], [], null);
        $this->assertSame(200, $rep['status']);

        $sanRamon = array_values(array_filter(
            $rep['data']['indicadores_centros'],
            static fn(array $c) => $c['nombre_centro'] === 'Posta Rural San Ramón'
        ));
        $this->assertCount(1, $sanRamon);
        $this->assertSame(1, $sanRamon[0]['votos_encuesta']);
        $this->assertSame(5.0, $sanRamon[0]['promedio_satisfaccion']);
    }

    public function testProduccionExigeJwtSecretYBloqueaFechaSimulada(): void
    {
        $store = new JsonStoreService($this->tempJsonDir);
        $prevAppEnv = getenv('APP_ENV');
        $prevJwt = getenv('DSM_JWT_SECRET');

        try {
            putenv('APP_ENV=production');
            putenv('DSM_JWT_SECRET=');

            $lanzo = false;
            try {
                new EncuestaJwtService($store);
            } catch (RuntimeException $e) {
                $lanzo = str_contains($e->getMessage(), 'DSM_JWT_SECRET');
            }
            $this->assertTrue($lanzo);

            // Con secreto configurado en producción, debe bloquear fecha_ingreso_simulada
            putenv('DSM_JWT_SECRET=prod_test_secret_key_32bytes_minimum_2026');
            $ctrl = new OirsController($this->pdo, $store);
            $_SESSION['dsm_csrf_token'] = 'csrf-prod-test';
            $res = $ctrl->handleRequest('POST', '/api/oirs/solicitud', [
                'tipo_solicitud' => 'RECLAMO',
                'run_solicitante' => '16.204.912-7',
                'nombres_solicitante' => 'Ana',
                'apellidos_solicitante' => 'Soto',
                'id_establecimiento' => 1,
                'descripcion_caso' => 'Prueba bloqueo fecha simulada en producción',
                'fecha_ingreso_simulada' => '2020-01-01 10:00:00',
            ], [], 'csrf-prod-test');

            $this->assertSame(201, $res['status']);
            $this->assertStringStartsNotWith('2020-', $res['data']['fecha_ingreso']);
        } finally {
            putenv($prevAppEnv === false ? 'APP_ENV' : "APP_ENV={$prevAppEnv}");
            putenv($prevJwt === false ? 'DSM_JWT_SECRET' : "DSM_JWT_SECRET={$prevJwt}");
        }
    }

    public function testConsultaPublicaEnmascaraPiiYValidaCentrosYFeriados(): void
    {
        $store = new JsonStoreService($this->tempJsonDir);
        $ctrl = new OirsController($this->pdo, $store);
        $_SESSION['dsm_csrf_token'] = 'csrf-sec-test';

        // 1. Centro inexistente/inactivo en solicitud web -> HTTP 400
        $badCentro = $ctrl->handleRequest('POST', '/api/oirs/solicitud', [
            'tipo_solicitud' => 'CONSULTA',
            'run_solicitante' => '16204912-7',
            'nombres_solicitante' => 'Carlos',
            'apellidos_solicitante' => 'Ríos',
            'id_establecimiento' => 999,
            'descripcion_caso' => 'Centro inactivo',
        ], [], 'csrf-sec-test');
        $this->assertSame(400, $badCentro['status']);

        // 2. Registro válido + idempotencia + consulta pública sin PII nominal
        $payload = [
            'tipo_solicitud' => 'RECLAMO',
            'run_solicitante' => '16204912-7',
            'nombres_solicitante' => 'Carlos',
            'apellidos_solicitante' => 'Ríos',
            'id_establecimiento' => 1,
            'autoriza_email' => true,
            'email_solicitante' => 'carlos.privado@ejemplo.cl',
            'tiene_afectado' => true,
            'run_afectado' => '12345678-5',
            'nombres_afectado' => 'Paciente Reservado',
            'descripcion_caso' => 'Demora en atención farmacia',
            'idempotency_key' => 'idem-key-test-001',
        ];
        $creado = $ctrl->handleRequest('POST', '/api/oirs/solicitud', $payload, [], 'csrf-sec-test');
        $this->assertSame(201, $creado['status']);

        $dup = $ctrl->handleRequest('POST', '/api/oirs/solicitud', $payload, [], 'csrf-sec-test');
        $this->assertSame(200, $dup['status']);
        $this->assertTrue($dup['data']['duplicado_evitado']);
        $this->assertSame($creado['data']['folio'], $dup['data']['folio']);

        $consulta = $ctrl->handleRequest('GET', '/api/oirs/consulta', [], ['q' => $creado['data']['folio']], null);
        $this->assertSame(200, $consulta['status']);
        $ticket = $consulta['data']['ticket'];
        $this->assertArrayNotHasKey('email_solicitante', $ticket);
        $this->assertArrayNotHasKey('run_afectado', $ticket);
        $this->assertArrayNotHasKey('nombres_afectado', $ticket);
        $this->assertArrayNotHasKey('idempotency_key', $ticket);
        $this->assertSame('162****-7', $ticket['run_solicitante']);

        // 3. Admin: fecha calendario inválida (31 feb) y usuario con centro inactivo -> HTTP 400
        $_SESSION['dsm_user'] = ['ID' => 1, 'user_login' => 'admin.dsm', 'rol_sistema' => 'ADMIN', 'id_establecimiento' => 1];
        $feriadoBad = $ctrl->handleRequest('POST', '/api/admin/feriados', [
            'fecha' => '2026-02-31',
            'glosa' => 'Fecha imposible',
        ], [], 'csrf-sec-test');
        $this->assertSame(400, $feriadoBad['status']);

        $userBad = $ctrl->handleRequest('POST', '/api/admin/usuarios', [
            'user_login' => 'nuevo.test',
            'user_email' => 'nuevo@dsm.cl',
            'display_name' => 'Nuevo Test',
            'password' => 'ClaveSegura2026!',
            'rol_sistema' => 'LOCAL_OIRS',
            'id_establecimiento' => 999,
        ], [], 'csrf-sec-test');
        $this->assertSame(400, $userBad['status']);
    }

    public function testSeparaRolEditorNoticiasDeExpedientesOirsPorPrivacidad(): void
    {
        $store = new JsonStoreService($this->tempJsonDir);
        $ctrl = new OirsController($this->pdo, $store);
        $_SESSION['dsm_csrf_token'] = 'csrf-editor-test';

        // 1. Admin puede registrar al Editor de Noticias WordPress (WP_EDITOR)
        $_SESSION['dsm_user'] = ['ID' => 1, 'user_login' => 'admin.dsm', 'rol_sistema' => 'ADMIN', 'id_establecimiento' => 1];
        $crearEditor = $ctrl->handleRequest('POST', '/api/admin/usuarios', [
            'user_login' => 'prensa.dsm',
            'user_email' => 'prensa@dsmplc.cl',
            'display_name' => 'Comunicaciones DSM (Editor Noticias)',
            'password' => 'DemoPrensa2026!',
            'rol_sistema' => 'WP_EDITOR',
            'id_establecimiento' => 1,
        ], [], 'csrf-editor-test');
        $this->assertSame(201, $crearEditor['status']);

        // 2. WP_EDITOR NO puede iniciar sesión en la Intranet OIRS ni consultar bandeja/reportes/auditoría (HTTP 403)
        unset($_SESSION['dsm_user']);
        $loginEditor = $ctrl->handleRequest('POST', '/api/auth/login', [
            'username' => 'prensa.dsm',
            'password' => 'DemoPrensa2026!',
        ], [], null);
        $this->assertSame(403, $loginEditor['status']);
        $this->assertArrayNotHasKey('dsm_user', $_SESSION);

        $editorSession = ['ID' => $crearEditor['data']['id'], 'user_login' => 'prensa.dsm', 'rol_sistema' => 'WP_EDITOR', 'id_establecimiento' => 1];
        $this->assertFalse(\DsmOirs\RbacService::puedeVerBandeja($editorSession));
        $this->assertFalse(\DsmOirs\RbacService::puedeDigitalizarMeson($editorSession));
        $this->assertFalse(\DsmOirs\RbacService::puedeVerReporteComunal($editorSession));
        $this->assertFalse(\DsmOirs\RbacService::puedeVerAuditoria($editorSession));
        $this->assertFalse(\DsmOirs\RbacService::esAdmin($editorSession));

        $_SESSION['dsm_user'] = $editorSession;
        $bandeja = $ctrl->handleRequest('GET', '/api/oirs/bandeja', [], [], null);
        $this->assertSame(403, $bandeja['status']);
    }
}
