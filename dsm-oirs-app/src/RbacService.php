<?php

declare(strict_types=1);

namespace DsmOirs;

use PDO;

class RbacService
{
    public static function puedeVerBandeja(?array $user): bool
    {
        if (!$user) {
            return false;
        }
        return in_array($user['rol_sistema'] ?? '', ['LOCAL_OIRS', 'COMUNAL_OIRS', 'DIRECCION', 'ADMIN'], true);
    }

    public static function puedeVerReporteComunal(?array $user): bool
    {
        if (!$user) {
            return false;
        }
        return in_array($user['rol_sistema'] ?? '', ['COMUNAL_OIRS', 'ADMIN'], true);
    }

    public static function esAdmin(?array $user): bool
    {
        return $user !== null && ($user['rol_sistema'] ?? '') === 'ADMIN';
    }

    public static function puedeVerAuditoria(?array $user): bool
    {
        if (!$user) {
            return false;
        }
        return in_array($user['rol_sistema'] ?? '', ['COMUNAL_OIRS', 'ADMIN'], true);
    }

    public static function puedeDigitalizarMeson(?array $user): bool
    {
        if (!$user) {
            return false;
        }
        return in_array($user['rol_sistema'] ?? '', ['LOCAL_OIRS', 'COMUNAL_OIRS', 'ADMIN'], true);
    }

    /**
     * Verifica en servidor si el funcionario tiene autorización sobre un folio específico,
     * aplicando el principio de aislamiento por establecimiento (Sección 7.3 y 7.6).
     */
    public static function puedeGestionarFolio(PDO $pdo, ?array $user, int $idFolio): bool
    {
        if (!$user) {
            return false;
        }

        $rol = (string) ($user['rol_sistema'] ?? '');
        if (in_array($rol, ['COMUNAL_OIRS', 'ADMIN'], true)) {
            return true;
        }

        if ($rol !== 'LOCAL_OIRS') {
            // DIRECCION es estrictamente de consulta gerencial
            return false;
        }

        $stmt = $pdo->prepare('SELECT id_establecimiento FROM wp_oirs_folios WHERE id_folio = :id');
        $stmt->execute([':id' => $idFolio]);
        $centroFolio = $stmt->fetchColumn();

        if ($centroFolio === false) {
            return false;
        }

        return (int) $centroFolio === (int) ($user['id_establecimiento'] ?? 0);
    }
}
