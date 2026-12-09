<?php

declare(strict_types=1);

namespace DsmOirs\Tests\Unit;

use DsmOirs\Database;
use DsmOirs\HelperPlazos;
use DsmOirs\ValidadorRun;
use PDO;
use PHPUnit\Framework\TestCase;

class DomainCoreTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = Database::connect(':memory:');
        Database::initSchema($this->pdo);
        $this->pdo->exec("INSERT INTO wp_feriados (fecha, glosa, irrenunciable) VALUES ('2026-10-12', 'Encuentro de Dos Mundos', 0)");
        $this->pdo->exec("INSERT INTO wp_feriados (fecha, glosa, irrenunciable) VALUES ('2026-09-18', 'Independencia Nacional', 1)");
        $this->pdo->exec("INSERT INTO wp_feriados (fecha, glosa, irrenunciable) VALUES ('2026-09-19', 'Glorias del Ejército', 1)");
    }

    public function testValidaRunChilenoModulo11Validos(): void
    {
        $this->assertTrue(ValidadorRun::validar('16.204.912-7'));
        $this->assertTrue(ValidadorRun::validar('12345678-5'));
        $this->assertTrue(ValidadorRun::validar('15326483-K'));
        $this->assertTrue(ValidadorRun::validar('15.326.488-0'));
        $this->assertSame('15326483-K', ValidadorRun::normalizar('15.326.483-k'));
    }

    public function testRechazaRunChilenoInvalido(): void
    {
        $this->assertFalse(ValidadorRun::validar('17.842.123-0'));
        $this->assertFalse(ValidadorRun::validar('12345678-9'));
        $this->assertFalse(ValidadorRun::validar(''));
        $this->assertFalse(ValidadorRun::validar('ABC-1'));
    }

    public function testCalcula15DiasHabilesSaltandoFinesDeSemanaYFeriado12Octubre(): void
    {
        // CP-02 del Informe 2: Viernes 2 de octubre 2026 + 15 días hábiles (saltando lunes 12 oct) = Lunes 26 de octubre 2026
        $limite = HelperPlazos::calcularFechaLimite($this->pdo, '2026-10-02 10:00:00', 15);
        $this->assertSame('2026-10-26 23:59:59', $limite);
    }

    public function testCalcula15DiasHabilesSaltandoFiestasPatrias(): void
    {
        // Jueves 17 de septiembre 2026 + 15 días hábiles (saltando 18 sep, 19 sep y fines de semana) = Viernes 9 de octubre 2026
        $limite = HelperPlazos::calcularFechaLimite($this->pdo, '2026-09-17 15:00:00', 15);
        $this->assertSame('2026-10-09 23:59:59', $limite);
    }

    public function testClasificacionSemaforoEnValoresDeFrontera(): void
    {
        $this->assertSame('VERDE', HelperPlazos::clasificarSemaforo(15));
        $this->assertSame('VERDE', HelperPlazos::clasificarSemaforo(6));
        $this->assertSame('AMARILLO', HelperPlazos::clasificarSemaforo(5));
        $this->assertSame('AMARILLO', HelperPlazos::clasificarSemaforo(3));
        $this->assertSame('ROJO', HelperPlazos::clasificarSemaforo(2));
        $this->assertSame('ROJO', HelperPlazos::clasificarSemaforo(0));
        $this->assertSame('ROJO', HelperPlazos::clasificarSemaforo(-2));
        $this->assertSame('CERRADO', HelperPlazos::clasificarSemaforo(1, 'CERRADO'));
    }
}
