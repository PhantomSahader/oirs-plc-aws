<?php

declare(strict_types=1);

namespace DsmOirs;

use RuntimeException;

class EncuestaJwtService
{
    private string $secret;
    private JsonStoreService $store;

    public function __construct(JsonStoreService $store, ?string $secret = null)
    {
        $this->store = $store;
        $envSecret = getenv('DSM_JWT_SECRET') ?: '';
        if ($secret !== null && $secret !== '') {
            $this->secret = $secret;
        } elseif ($envSecret !== '') {
            $this->secret = $envSecret;
        } elseif (strtolower((string) (getenv('APP_ENV') ?: 'development')) === 'production') {
            throw new RuntimeException('DSM_JWT_SECRET es obligatorio en entorno de producción.');
        } else {
            $this->secret = 'dsm_plc_dev_secret_key_change_in_production_2026_32bytes';
        }
    }

    private static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $data): string
    {
        $remainder = strlen($data) % 4;
        if ($remainder) {
            $data .= str_repeat('=', 4 - $remainder);
        }
        return base64_decode(strtr($data, '-_', '+/')) ?: '';
    }

    /**
     * Emite un JWT HS256 efímero de un solo uso sin RUN, id_folio ni dirección IP.
     */
    public function emitirToken(string $idEstablecimiento, int $ttlSeconds = 259200): string
    {
        $header = ['alg' => 'HS256', 'typ' => 'JWT'];
        $now = time();
        $payload = [
            'iss' => 'dsm-plc',
            'aud' => 'encuesta-satisfaccion',
            'est' => $idEstablecimiento,
            'jti' => bin2hex(random_bytes(16)),
            'iat' => $now,
            'exp' => $now + $ttlSeconds,
        ];

        $h64 = self::base64UrlEncode(json_encode($header));
        $p64 = self::base64UrlEncode(json_encode($payload));
        $sig = hash_hmac('sha256', "{$h64}.{$p64}", $this->secret, true);
        $s64 = self::base64UrlEncode($sig);

        return "{$h64}.{$p64}.{$s64}";
    }

    /**
     * Valida firma, expiración y quema el jti_hash SHA-256 para impedir reutilización.
     */
    public function validarYConsumir(string $token): array
    {
        $parts = explode('.', trim($token));
        if (count($parts) !== 3) {
            throw new RuntimeException('token_invalido');
        }

        [$h64, $p64, $s64] = $parts;
        $expectedSig = self::base64UrlEncode(hash_hmac('sha256', "{$h64}.{$p64}", $this->secret, true));
        if (!hash_equals($expectedSig, $s64)) {
            throw new RuntimeException('firma_invalida');
        }

        $payload = json_decode(self::base64UrlDecode($p64), true);
        if (!is_array($payload) || empty($payload['jti']) || empty($payload['est'])) {
            throw new RuntimeException('payload_invalido');
        }

        if (($payload['exp'] ?? 0) < time()) {
            throw new RuntimeException('token_expirado');
        }

        $jtiHash = hash('sha256', (string) $payload['jti']);
        if ($this->store->jtiYaUtilizado($jtiHash)) {
            throw new RuntimeException('token_consumido');
        }

        $this->store->marcarJtiUtilizado($jtiHash);

        return [
            'id_establecimiento' => (string) $payload['est'],
            'jti_hash' => $jtiHash,
        ];
    }
}
