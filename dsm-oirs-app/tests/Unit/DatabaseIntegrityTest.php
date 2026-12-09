<?php

declare(strict_types=1);

namespace DsmOirs\Tests\Unit;

use DsmOirs\Database;
use PDOException;
use PHPUnit\Framework\TestCase;

class DatabaseIntegrityTest extends TestCase
{
    private string $tempDb;

    protected function setUp(): void
    {
        $this->tempDb = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dsm_oirs_test_' . uniqid() . '.sqlite';
        $pdo = Database::connect($this->tempDb);
        Database::initSchema($pdo);
        $pdo->exec("INSERT INTO wp_establecimientos (nombre_centro, tipo_centro) VALUES ('CESFAM Las Colinas', 'CESFAM')");
    }

    protected function tearDown(): void
    {
        if (file_exists($this->tempDb)) {
            @unlink($this->tempDb);
        }
    }

    public function testRechazaInsercionConCampoObligatorioNull(): void
    {
        $pdo = Database::connect($this->tempDb);
        $this->expectException(PDOException::class);

        $stmt = $pdo->prepare(
            "INSERT INTO wp_oirs_folios (tipo_solicitud, canal_ingreso, id_establecimiento, run_solicitante, nombres_solicitante, apellidos_solicitante, descripcion_caso, fecha_ingreso, fecha_limite_legal)
             VALUES ('RECLAMO', 'WEB', 1, '16204912-3', NULL, 'Perez', 'Test', '2026-10-02 10:00:00', '2026-10-26 23:59:59')"
        );
        $stmt->execute();
    }

    public function testRechazaClaveForaneaEstablecimientoInexistente(): void
    {
        $pdo = Database::connect($this->tempDb);
        $this->expectException(PDOException::class);

        $stmt = $pdo->prepare(
            "INSERT INTO wp_oirs_folios (tipo_solicitud, canal_ingreso, id_establecimiento, run_solicitante, nombres_solicitante, apellidos_solicitante, descripcion_caso, fecha_ingreso, fecha_limite_legal)
             VALUES ('RECLAMO', 'WEB', 9999, '16204912-3', 'Ana', 'Perez', 'Test FK', '2026-10-02 10:00:00', '2026-10-26 23:59:59')"
        );
        $stmt->execute();
    }

    public function testRechazaCheckEmailConsentidoSinCorreo(): void
    {
        $pdo = Database::connect($this->tempDb);
        $this->expectException(PDOException::class);

        $stmt = $pdo->prepare(
            "INSERT INTO wp_oirs_folios (tipo_solicitud, canal_ingreso, id_establecimiento, run_solicitante, nombres_solicitante, apellidos_solicitante, email_solicitante, autoriza_email, descripcion_caso, fecha_ingreso, fecha_limite_legal)
             VALUES ('RECLAMO', 'WEB', 1, '16204912-3', 'Ana', 'Perez', NULL, 1, 'Test CHECK', '2026-10-02 10:00:00', '2026-10-26 23:59:59')"
        );
        $stmt->execute();
    }

    public function testPersistenciaRealTrasCerrarYReabrirConexion(): void
    {
        $pdo1 = Database::connect($this->tempDb);
        $pdo1->prepare(
            "INSERT INTO wp_oirs_folios (codigo_seguimiento, tipo_solicitud, canal_ingreso, id_establecimiento, run_solicitante, nombres_solicitante, apellidos_solicitante, email_solicitante, autoriza_email, descripcion_caso, fecha_ingreso, fecha_limite_legal)
             VALUES ('PLC-OIRS-2026-DEMO01', 'RECLAMO', 'WEB', 1, '16204912-3', 'Ana', 'Perez', 'ana@ejemplo.cl', 1, 'Registro persistente DEMO-01', '2026-10-02 10:00:00', '2026-10-26 23:59:59')"
        )->execute();
        $pdo1 = null; // Cierre explícito de conexión

        $pdo2 = Database::connect($this->tempDb);
        $row = $pdo2->query("SELECT codigo_seguimiento, descripcion_caso FROM wp_oirs_folios WHERE codigo_seguimiento = 'PLC-OIRS-2026-DEMO01'")->fetch();

        $this->assertNotFalse($row);
        $this->assertSame('PLC-OIRS-2026-DEMO01', $row['codigo_seguimiento']);
        $this->assertSame('Registro persistente DEMO-01', $row['descripcion_caso']);
    }

    public function testRechazaDuplicadoConMismaIdempotencyKey(): void
    {
        $pdo = Database::connect($this->tempDb);
        $sql = "INSERT INTO wp_oirs_folios (tipo_solicitud, canal_ingreso, id_establecimiento, run_solicitante, nombres_solicitante, apellidos_solicitante, descripcion_caso, fecha_ingreso, fecha_limite_legal, idempotency_key)
                VALUES ('RECLAMO', 'WEB', 1, '16204912-7', 'Ana', 'Perez', 'Envío único', '2026-10-02 10:00:00', '2026-10-26 23:59:59', 'uuid-anti-duplicado-001')";
        $pdo->exec($sql);

        $this->expectException(PDOException::class);
        $pdo->exec($sql);
    }
}
