<?php

declare(strict_types=1);

namespace DsmOirs;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

class HelperPlazos
{
    /** @return string[] */
    public static function obtenerFeriados(PDO $pdo): array
    {
        $stmt = $pdo->query('SELECT fecha FROM wp_feriados');
        return $stmt ? array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)) : [];
    }

    public static function calcularFechaLimite(PDO $pdo, string $fechaInicio, int $diasHabiles = 15, ?array $feriadosCache = null): string
    {
        $feriados = $feriadosCache ?? self::obtenerFeriados($pdo);
        $zona = new DateTimeZone('America/Santiago');
        $fecha = new DateTimeImmutable($fechaInicio, $zona);
        $contados = 0;

        while ($contados < $diasHabiles) {
            $fecha = $fecha->modify('+1 day');
            $esFinDeSemana = (int) $fecha->format('N') >= 6; // 6 = Sábado, 7 = Domingo
            $esFeriado = in_array($fecha->format('Y-m-d'), $feriados, true);
            if (!$esFinDeSemana && !$esFeriado) {
                $contados++;
            }
        }

        return $fecha->format('Y-m-d 23:59:59');
    }

    public static function diasHabilesRestantes(PDO $pdo, string $desde, string $hasta, ?array $feriadosCache = null): int
    {
        $feriados = $feriadosCache ?? self::obtenerFeriados($pdo);
        $zona = new DateTimeZone('America/Santiago');
        $inicio = new DateTimeImmutable(substr($desde, 0, 10), $zona);
        $fin = new DateTimeImmutable(substr($hasta, 0, 10), $zona);

        if ($fin < $inicio) {
            // Retorna negativo indicando mora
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

    public static function clasificarSemaforo(int $diasRestantes, string $estadoTicket = 'PENDIENTE'): string
    {
        if (in_array($estadoTicket, ['RESPONDIDO', 'CERRADO'], true)) {
            return 'CERRADO';
        }
        if ($diasRestantes <= 2) {
            return 'ROJO';
        }
        if ($diasRestantes <= 5) {
            return 'AMARILLO';
        }
        return 'VERDE';
    }
}
