<?php

declare(strict_types=1);

namespace DsmOirs;

use PDO;

class AuthService
{
    public const MAX_FAILED_ATTEMPTS = 5;
    public const LOCKOUT_MINUTES = 10;

    public static function hashPassword(string $plain): string
    {
        return password_hash($plain, PASSWORD_BCRYPT, ['cost' => 12]);
    }

    /**
     * Verifica contraseñas tanto en formato Bcrypt estándar ($2y$) como en formato WordPress 6.8+/7.x ($wp).
     */
    public static function verifyPassword(string $plain, string $hash): bool
    {
        if (str_starts_with($hash, '$wp')) {
            $prehash = base64_encode(hash_hmac('sha384', $plain, 'wp-sha384', true));
            return password_verify($prehash, substr($hash, 3));
        }
        return password_verify($plain, $hash);
    }

    /**
     * Autentica contra wp_users con Bcrypt coste 12 y bloqueo temporal tras 5 intentos fallidos.
     * Retorna ['ok' => bool, 'status' => int, 'error' => ?string, 'user' => ?array]
     */
    public static function autenticar(PDO $pdo, string $username, string $password, ?int $maxAttempts = null, ?int $lockoutMinutes = null): array
    {
        $limiteIntentos = max(3, $maxAttempts ?? self::MAX_FAILED_ATTEMPTS);
        $minutosBloqueo = max(5, $lockoutMinutes ?? self::LOCKOUT_MINUTES);

        $stmt = $pdo->prepare(
            'SELECT u.ID, u.user_login, u.user_pass, u.user_email, u.display_name, u.failed_attempts, u.locked_until,
                    r.rol_sistema, r.id_establecimiento, e.nombre_centro
             FROM wp_users u
             LEFT JOIN wp_roles_asignacion r ON r.id_usuario = u.ID
             LEFT JOIN wp_establecimientos e ON e.id_establecimiento = r.id_establecimiento
             WHERE u.user_login = :login AND u.activo = 1
             LIMIT 1'
        );
        $stmt->execute([':login' => trim($username)]);
        $user = $stmt->fetch();

        if (!$user) {
            return ['ok' => false, 'status' => 401, 'error' => 'Credenciales inválidas.', 'user' => null];
        }

        if (!empty($user['locked_until']) && strtotime((string) $user['locked_until']) > time()) {
            return [
                'ok' => false,
                'status' => 429,
                'error' => "Cuenta bloqueada temporalmente por superar {$limiteIntentos} intentos fallidos consecutivos.",
                'user' => null,
            ];
        }

        if (!self::verifyPassword($password, (string) $user['user_pass'])) {
            $attempts = ((int) $user['failed_attempts']) + 1;
            if ($attempts >= $limiteIntentos) {
                $lockedUntil = date('Y-m-d H:i:s', time() + ($minutosBloqueo * 60));
                $pdo->prepare('UPDATE wp_users SET failed_attempts = :att, locked_until = :lock WHERE ID = :id')
                    ->execute([':att' => $attempts, ':lock' => $lockedUntil, ':id' => $user['ID']]);
                return [
                    'ok' => false,
                    'status' => 429,
                    'error' => "Cuenta bloqueada temporalmente por {$minutosBloqueo} minutos tras {$limiteIntentos} intentos fallidos (protección anti-fuerza bruta).",
                    'user' => null,
                ];
            }

            $pdo->prepare('UPDATE wp_users SET failed_attempts = :att WHERE ID = :id')
                ->execute([':att' => $attempts, ':id' => $user['ID']]);
            return ['ok' => false, 'status' => 401, 'error' => 'Credenciales inválidas.', 'user' => null];
        }

        // Reiniciar intentos fallidos tras éxito
        $pdo->prepare('UPDATE wp_users SET failed_attempts = 0, locked_until = NULL WHERE ID = :id')
            ->execute([':id' => $user['ID']]);

        unset($user['user_pass']);
        return ['ok' => true, 'status' => 200, 'error' => null, 'user' => $user];
    }

    public static function cambiarPassword(PDO $pdo, int $userId, string $actual, string $nueva): array
    {
        if (strlen($nueva) < 8) {
            return ['ok' => false, 'status' => 400, 'error' => 'La nueva contraseña debe tener al menos 8 caracteres.'];
        }
        $stmt = $pdo->prepare('SELECT user_pass FROM wp_users WHERE ID = :id AND activo = 1');
        $stmt->execute([':id' => $userId]);
        $hashActual = $stmt->fetchColumn();
        if ($hashActual === false || !self::verifyPassword($actual, (string) $hashActual)) {
            return ['ok' => false, 'status' => 401, 'error' => 'La contraseña actual no es correcta.'];
        }
        $nuevoHash = self::hashPassword($nueva);
        $pdo->prepare('UPDATE wp_users SET user_pass = :pass, failed_attempts = 0, locked_until = NULL WHERE ID = :id')
            ->execute([':pass' => $nuevoHash, ':id' => $userId]);
        return ['ok' => true, 'status' => 200, 'error' => null];
    }

    public static function restablecerPasswordAdmin(PDO $pdo, int $targetId, string $nueva): array
    {
        if (strlen($nueva) < 8) {
            return ['ok' => false, 'status' => 400, 'error' => 'La nueva contraseña debe tener al menos 8 caracteres.'];
        }
        $stmt = $pdo->prepare('SELECT user_login FROM wp_users WHERE ID = :id');
        $stmt->execute([':id' => $targetId]);
        $login = $stmt->fetchColumn();
        if ($login === false) {
            return ['ok' => false, 'status' => 404, 'error' => 'Usuario no encontrado.'];
        }
        $nuevoHash = self::hashPassword($nueva);
        $pdo->prepare('UPDATE wp_users SET user_pass = :pass, failed_attempts = 0, locked_until = NULL WHERE ID = :id')
            ->execute([':pass' => $nuevoHash, ':id' => $targetId]);
        return ['ok' => true, 'status' => 200, 'user_login' => (string) $login];
    }

    public static function generarCsrfToken(): string
    {
        if (empty($_SESSION['dsm_csrf_token'])) {
            $_SESSION['dsm_csrf_token'] = bin2hex(random_bytes(32));
        }
        return (string) $_SESSION['dsm_csrf_token'];
    }

    public static function validarCsrfToken(?string $token): bool
    {
        if (empty($token) || empty($_SESSION['dsm_csrf_token'])) {
            return false;
        }
        return hash_equals((string) $_SESSION['dsm_csrf_token'], $token);
    }
}
