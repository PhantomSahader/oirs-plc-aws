<?php

declare(strict_types=1);

namespace DsmOirs\Tests\Unit;

use DsmOirs\AuthService;
use DsmOirs\Database;
use DsmOirs\EncuestaJwtService;
use DsmOirs\JsonStoreService;
use DsmOirs\RbacService;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class SecurityServicesTest extends TestCase
{
    private PDO $pdo;
    private string $tempJsonDir;

    protected function setUp(): void
    {
        $this->pdo = Database::connect(':memory:');
        Database::initSchema($this->pdo);
        $this->pdo->exec("INSERT INTO wp_establecimientos (id_establecimiento, nombre_centro, tipo_centro) VALUES (1, 'CESFAM Padre Las Casas', 'CESFAM'), (2, 'CESFAM Las Colinas', 'CESFAM')");

        $hash = AuthService::hashPassword('DemoLocal2026!');
        $this->pdo->prepare("INSERT INTO wp_users (ID, user_login, user_pass, user_email, display_name) VALUES (1, 'rodrigo.oirs', :h, 'r@dsm.cl', 'Rodrigo')")
            ->execute([':h' => $hash]);
        $this->pdo->exec("INSERT INTO wp_roles_asignacion (id_usuario, rol_sistema, id_establecimiento) VALUES (1, 'LOCAL_OIRS', 2)");

        $this->pdo->exec(
            "INSERT INTO wp_oirs_folios (id_folio, codigo_seguimiento, tipo_solicitud, canal_ingreso, id_establecimiento, run_solicitante, nombres_solicitante, apellidos_solicitante, descripcion_caso, fecha_ingreso, fecha_limite_legal)
             VALUES (10, 'PLC-OIRS-2026-000010', 'RECLAMO', 'WEB', 1, '16204912-7', 'Ana', 'Soto', 'Caso PLC', '2026-10-02 10:00:00', '2026-10-26 23:59:59'),
                    (20, 'PLC-OIRS-2026-000020', 'RECLAMO', 'WEB', 2, '16204912-7', 'Luis', 'Diaz', 'Caso Colinas', '2026-10-02 10:00:00', '2026-10-26 23:59:59')"
        );

        $this->tempJsonDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dsm_json_test_' . uniqid();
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

    public function testHashingBcryptCoste12YBloqueoFuerzaBrutaAlQuintoIntento(): void
    {
        $hash = AuthService::hashPassword('ClaveSegura2026!');
        $info = password_get_info($hash);
        $this->assertSame('bcrypt', $info['algoName']);
        $this->assertSame(12, $info['options']['cost']);

        // 4 intentos fallidos -> HTTP 401
        for ($i = 1; $i <= 4; $i++) {
            $res = AuthService::autenticar($this->pdo, 'rodrigo.oirs', 'clave_erronea_' . $i);
            $this->assertFalse($res['ok']);
            $this->assertSame(401, $res['status']);
        }

        // 5to intento fallido -> HTTP 429 bloqueo temporal
        $res5 = AuthService::autenticar($this->pdo, 'rodrigo.oirs', 'clave_erronea_5');
        $this->assertFalse($res5['ok']);
        $this->assertSame(429, $res5['status']);

        // Incluso con la clave correcta, sigue bloqueada (429)
        $resCorrect = AuthService::autenticar($this->pdo, 'rodrigo.oirs', 'DemoLocal2026!');
        $this->assertFalse($resCorrect['ok']);
        $this->assertSame(429, $resCorrect['status']);
    }

    public function testRbacAislaEstablecimientosParaEncargadoLocal(): void
    {
        $localColinas = ['ID' => 1, 'rol_sistema' => 'LOCAL_OIRS', 'id_establecimiento' => 2];
        $comunal = ['ID' => 2, 'rol_sistema' => 'COMUNAL_OIRS', 'id_establecimiento' => 1];
        $direccion = ['ID' => 3, 'rol_sistema' => 'DIRECCION', 'id_establecimiento' => 1];

        // Local Las Colinas (id=2) puede gestionar folio 20 (Colinas), pero NO folio 10 (PLC)
        $this->assertTrue(RbacService::puedeGestionarFolio($this->pdo, $localColinas, 20));
        $this->assertFalse(RbacService::puedeGestionarFolio($this->pdo, $localColinas, 10));
        $this->assertFalse(RbacService::puedeVerReporteComunal($localColinas));

        // Comunal puede gestionar ambos y ver reporte comunal
        $this->assertTrue(RbacService::puedeGestionarFolio($this->pdo, $comunal, 10));
        $this->assertTrue(RbacService::puedeGestionarFolio($this->pdo, $comunal, 20));
        $this->assertTrue(RbacService::puedeVerReporteComunal($comunal));

        // Dirección es solo consulta, no gestiona cierre operativo
        $this->assertFalse(RbacService::puedeGestionarFolio($this->pdo, $direccion, 10));
    }

    public function testJwtEfimeroDisociadoImpideReutilizacionYNoGuardaDatosNominales(): void
    {
        $store = new JsonStoreService($this->tempJsonDir);
        $jwt = new EncuestaJwtService($store, 'test_secret_key_for_phpunit_32bytes_minimum');

        $token = $jwt->emitirToken('CESFAM_LAS_COLINAS');
        $validado = $jwt->validarYConsumir($token);

        $this->assertSame('CESFAM_LAS_COLINAS', $validado['id_establecimiento']);
        $this->assertSame(64, strlen($validado['jti_hash']));

        $doc = $store->guardarEncuesta(
            $validado['id_establecimiento'],
            ['trato_personal' => 5, 'tiempo_espera' => 3, 'infraestructura_limpieza' => 4, 'claridad_indicaciones_medicas' => 5],
            'Buena atención',
            $validado['jti_hash']
        );

        // Verificar ausencia absoluta de RUN, IP o id_folio (Ley 19.628)
        $jsonText = json_encode($doc);
        $this->assertStringNotContainsString('run', strtolower($jsonText));
        $this->assertStringNotContainsString('ip_origen', strtolower($jsonText));
        $this->assertStringNotContainsString('id_folio', strtolower($jsonText));

        // Reutilización del mismo token debe ser rechazada
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('token_consumido');
        $jwt->validarYConsumir($token);
    }

    public function testBitacoraAuditoriaEncadenadaDetectaIntegridad(): void
    {
        $store = new JsonStoreService($this->tempJsonDir);
        $store->registrarAuditoria(1, 'LOCAL_OIRS', 'CREACION', 10, ['canal' => 'WEB']);
        $store->registrarAuditoria(1, 'LOCAL_OIRS', 'DERIVACION', 10, ['unidad' => 'FARMACIA']);

        $this->assertCount(2, $store->listarAuditoria());
        $this->assertTrue($store->verificarCadenaAuditoria());
    }
}
