<?php

declare(strict_types=1);

namespace DsmOirs;

use PDO;

class NotificacionService
{
    public static function despacharResolucion(
        PDO $pdo,
        int $idFolio,
        ?string $email,
        bool $autorizaEmail,
        string $codigoSeguimiento
    ): array {
        $asunto = "Resolución Formal Expediente {$codigoSeguimiento} — DSM Padre Las Casas";
        if ($autorizaEmail && !empty($email) && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $estado = 'ENVIADO';
            $destinatario = $email;
        } else {
            $estado = 'RETIRO_PRESENCIAL';
            $destinatario = 'MESON_ESTABLECIMIENTO';
        }

        $stmt = $pdo->prepare(
            'INSERT INTO notificaciones_log (id_folio, destinatario, asunto, estado_envio)
             VALUES (:folio, :dest, :asunto, :estado)'
        );
        $stmt->execute([
            ':folio' => $idFolio,
            ':dest' => $destinatario,
            ':asunto' => $asunto,
            ':estado' => $estado,
        ]);

        return [
            'id_notificacion' => (int) $pdo->lastInsertId(),
            'destinatario' => $destinatario,
            'asunto' => $asunto,
            'estado_envio' => $estado,
        ];
    }
}
