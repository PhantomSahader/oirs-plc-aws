<?php

declare(strict_types=1);

namespace DsmOirs;

class ValidadorRun
{
    public static function normalizar(string $run): string
    {
        $limpio = strtoupper(preg_replace('/[^0-9kK]/', '', trim($run)) ?? '');
        if (strlen($limpio) < 2) {
            return $limpio;
        }
        return substr($limpio, 0, -1) . '-' . substr($limpio, -1);
    }

    public static function validar(string $run): bool
    {
        $limpio = strtoupper(preg_replace('/[^0-9kK]/', '', trim($run)) ?? '');
        if (strlen($limpio) < 8 || strlen($limpio) > 9) {
            return false;
        }

        $cuerpo = substr($limpio, 0, -1);
        $dvIngresado = substr($limpio, -1);

        if (!ctype_digit($cuerpo)) {
            return false;
        }

        $suma = 0;
        $multiplo = 2;
        for ($i = strlen($cuerpo) - 1; $i >= 0; $i--) {
            $suma += ((int) $cuerpo[$i]) * $multiplo;
            $multiplo = $multiplo < 7 ? $multiplo + 1 : 2;
        }

        $resto = 11 - ($suma % 11);
        $dvCalculado = match ($resto) {
            11 => '0',
            10 => 'K',
            default => (string) $resto,
        };

        return $dvIngresado === $dvCalculado;
    }
}
