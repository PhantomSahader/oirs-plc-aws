<?php

declare(strict_types=1);

namespace DsmOirs;

class JsonStoreService
{
    private string $baseDir;

    public function __construct(?string $baseDir = null)
    {
        $rawDir = $baseDir ?? (getenv('DSM_JSON_STORAGE_DIR') ?: dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'json');
        $this->baseDir = Database::resolveAppPath($rawDir);
        if (!is_dir($this->baseDir)) {
            mkdir($this->baseDir, 0775, true);
        }
    }

    public function getBaseDir(): string
    {
        return $this->baseDir;
    }

    private function readCollection(string $filename): array
    {
        $path = $this->baseDir . DIRECTORY_SEPARATOR . $filename;
        if (!file_exists($path)) {
            return [];
        }
        $raw = file_get_contents($path);
        $decoded = json_decode($raw ?: '[]', true);
        return is_array($decoded) ? $decoded : [];
    }

    private function writeCollection(string $filename, array $records): void
    {
        $path = $this->baseDir . DIRECTORY_SEPARATOR . $filename;
        $json = json_encode($records, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        file_put_contents($path, $json . "\n", LOCK_EX);
    }

    /**
     * Guarda una evaluación de satisfacción 100% disociada (Ley N° 19.628).
     * Filtra explícitamente cualquier campo nominal o dirección IP.
     */
    public function guardarEncuesta(string $idEstablecimiento, array $evaluacion, string $comentarios, string $jtiHash, string $origen = 'WEB'): array
    {
        $records = $this->readCollection('encuestas_satisfaccion.json');
        $doc = [
            '_id' => bin2hex(random_bytes(12)),
            'id_establecimiento' => $idEstablecimiento,
            'evaluacion' => [
                'trato_personal' => max(1, min(5, (int) ($evaluacion['trato_personal'] ?? 5))),
                'tiempo_espera' => max(1, min(5, (int) ($evaluacion['tiempo_espera'] ?? 5))),
                'infraestructura_limpieza' => max(1, min(5, (int) ($evaluacion['infraestructura_limpieza'] ?? 5))),
                'claridad_indicaciones_medicas' => max(1, min(5, (int) ($evaluacion['claridad_indicaciones_medicas'] ?? 5))),
            ],
            'comentarios' => trim(strip_tags($comentarios)),
            'metadatos_disociados' => [
                'origen' => $origen,
                'jti_hash' => $jtiHash,
                'fecha_evaluacion' => gmdate('Y-m-d\TH:i:s\Z'),
            ],
        ];

        $records[] = $doc;
        $this->writeCollection('encuestas_satisfaccion.json', $records);
        return $doc;
    }

    public function listarEncuestas(?string $idEstablecimiento = null): array
    {
        $records = $this->readCollection('encuestas_satisfaccion.json');
        if ($idEstablecimiento === null) {
            return $records;
        }
        return array_values(array_filter(
            $records,
            fn(array $doc) => ($doc['id_establecimiento'] ?? '') === $idEstablecimiento
        ));
    }

    public function jtiYaUtilizado(string $jtiHash): bool
    {
        $used = $this->readCollection('jti_consumidos.json');
        return in_array($jtiHash, $used, true);
    }

    public function marcarJtiUtilizado(string $jtiHash): void
    {
        $path = $this->baseDir . DIRECTORY_SEPARATOR . 'jti_consumidos.json';
        $fp = fopen($path, 'c+');
        if ($fp === false) {
            throw new \RuntimeException("No se pudo abrir {$path}");
        }
        try {
            flock($fp, LOCK_EX);
            $raw = stream_get_contents($fp);
            $used = json_decode($raw ?: '[]', true);
            if (!is_array($used)) {
                $used = [];
            }
            if (!in_array($jtiHash, $used, true)) {
                $used[] = $jtiHash;
                ftruncate($fp, 0);
                rewind($fp);
                fwrite($fp, json_encode($used, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
                fflush($fp);
            }
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    /**
     * Resume el origen de la petición ("Desde dónde") sin exponer datos sensibles.
     */
    private static function detectarContextoOrigen(string $rol): array
    {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
        $canal = PHP_SAPI === 'cli'
            ? 'CLI / PHPUnit'
            : (str_contains($uri, '/api/admin/') || str_contains($uri, '/api/oirs/bandeja') || str_contains($uri, '/api/oirs/cerrar') || str_contains($uri, '/api/oirs/derivar') || str_contains($uri, '/api/oirs/meson') || str_contains($uri, '/api/oirs/estado') || str_contains($uri, '/api/auditoria') || str_contains($uri, '/api/auth/')
                ? 'INTRANET'
                : 'PORTAL_WEB');

        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? (PHP_SAPI === 'cli' ? '127.0.0.1 (CLI)' : '127.0.0.1'));
        $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
        $nav = 'Sistema / CLI';
        if ($ua !== '') {
            if (str_contains($ua, 'Edg/')) {
                $nav = 'Microsoft Edge';
            } elseif (str_contains($ua, 'Chrome/')) {
                $nav = 'Google Chrome / Brave';
            } elseif (str_contains($ua, 'Firefox/')) {
                $nav = 'Mozilla Firefox';
            } elseif (str_contains($ua, 'Safari/')) {
                $nav = 'Safari';
            } elseif (str_contains($ua, 'node') || str_contains($ua, 'undici')) {
                $nav = 'Node.js QA Runner';
            } else {
                $nav = mb_substr($ua, 0, 40);
            }
        }

        return [
            'canal' => $canal,
            'ip' => $ip,
            'navegador' => $nav,
            'ruta' => $uri !== '' ? parse_url($uri, PHP_URL_PATH) : 'cli',
        ];
    }

    /**
     * Registra un evento en la bitácora inmutable encadenada por hash SHA-256.
     */
    public function registrarAuditoria(int $idUsuario, string $rol, string $evento, ?int $idFolioAfectado, array $detalle): array
    {
        $path = $this->baseDir . DIRECTORY_SEPARATOR . 'bitacora_auditoria.json';
        $fp = fopen($path, 'c+');
        if ($fp === false) {
            throw new \RuntimeException("No se pudo abrir {$path}");
        }
        try {
            flock($fp, LOCK_EX);
            $raw = stream_get_contents($fp);
            $logs = json_decode($raw ?: '[]', true);
            if (!is_array($logs)) {
                $logs = [];
            }

            $hashAnterior = empty($logs)
                ? str_repeat('0', 64)
                : (string) ($logs[count($logs) - 1]['hash_integridad'] ?? str_repeat('0', 64));

            $entry = [
                '_id' => bin2hex(random_bytes(12)),
                'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
                'id_usuario_responsable' => $idUsuario,
                'rol_usuario' => $rol,
                'evento' => $evento,
                'id_folio_afectado' => $idFolioAfectado,
                'contexto_origen' => self::detectarContextoOrigen($rol),
                'detalle_transaccion' => $detalle,
                'hash_anterior' => $hashAnterior,
            ];

            $entry['hash_integridad'] = hash('sha256', json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $logs[] = $entry;

            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, json_encode($logs, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
            fflush($fp);
            return $entry;
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    public function listarAuditoria(): array
    {
        return $this->readCollection('bitacora_auditoria.json');
    }

    public function obtenerConfigGlobal(): array
    {
        $defaults = [
            'plazo_legal_dias_habiles' => 15,
            'umbral_rojo_dias' => 2,
            'umbral_amarillo_dias' => 5,
            'max_intentos_login' => 5,
            'minutos_bloqueo_login' => 15,
            'limite_filas_bandeja' => 100,
        ];
        $path = $this->baseDir . DIRECTORY_SEPARATOR . 'config_global.json';
        if (!file_exists($path)) {
            return $defaults;
        }
        $decoded = json_decode((string) file_get_contents($path), true);
        if (!is_array($decoded)) {
            return $defaults;
        }
        return array_merge($defaults, $decoded);
    }

    public function guardarConfigGlobal(array $input): array
    {
        $actual = $this->obtenerConfigGlobal();
        $nuevo = [
            'plazo_legal_dias_habiles' => max(1, min(60, (int) ($input['plazo_legal_dias_habiles'] ?? $actual['plazo_legal_dias_habiles']))),
            'umbral_rojo_dias' => max(1, min(10, (int) ($input['umbral_rojo_dias'] ?? $actual['umbral_rojo_dias']))),
            'umbral_amarillo_dias' => max(2, min(20, (int) ($input['umbral_amarillo_dias'] ?? $actual['umbral_amarillo_dias']))),
            'max_intentos_login' => max(3, min(10, (int) ($input['max_intentos_login'] ?? $actual['max_intentos_login']))),
            'minutos_bloqueo_login' => max(5, min(120, (int) ($input['minutos_bloqueo_login'] ?? $actual['minutos_bloqueo_login']))),
            'limite_filas_bandeja' => max(10, min(500, (int) ($input['limite_filas_bandeja'] ?? $actual['limite_filas_bandeja']))),
        ];
        if ($nuevo['umbral_amarillo_dias'] <= $nuevo['umbral_rojo_dias']) {
            $nuevo['umbral_amarillo_dias'] = $nuevo['umbral_rojo_dias'] + 1;
        }
        $path = $this->baseDir . DIRECTORY_SEPARATOR . 'config_global.json';
        file_put_contents($path, json_encode($nuevo, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n", LOCK_EX);
        return $nuevo;
    }

    public static function portalConfigDefaults(): array
    {
        return [
            'institucion_nombre' => 'PADRE LAS CASAS',
            'institucion_subtitulo' => 'Departamento de Salud Municipal',
            'portal_subtitulo' => 'Atención Ciudadana OIRS',
            'barra_saludo' => 'Mari mari kom pu che • Atención Primaria de Salud',
            'hero_badge' => 'Red de Salud Municipal • Padre Las Casas',
            'hero_titulo' => '¿En qué te podemos ayudar hoy?',
            'hero_descripcion' => 'Envía tus reclamos, consultas o felicitaciones a tu CESFAM con respuesta garantizada en un máximo de 15 días hábiles, o evalúa la atención recibida de forma 100% anónima.',
            'telefono_contacto' => '452 590400',
            'telefono_urgencias' => '131',
            'email_contacto' => 'oirs@padrelascasas.cl',
            'direccion_institucional' => 'Av. Maquehue N° 1420, Padre Las Casas, La Araucanía.',
            'footer_descripcion' => 'Departamento de Salud Municipal (DSM). Portal oficial de atención ciudadana OIRS y evaluación de satisfacción usuaria.',
            'footer_creditos' => '© 2026 Departamento de Salud Municipal — Ilustre Municipalidad de Padre Las Casas • Analista Programador INACAP',
            'encuesta_titulo' => '¿Cómo fue tu atención hoy?',
            'encuesta_subtitulo' => 'Tu respuesta nos ayuda a mejorar los CESFAM. No guardamos tu nombre, RUT ni dirección IP.',
            'unidades_derivacion' => ['SOME', 'Farmacia', 'Atención Médica', 'Dental', 'Urgencias SAR', 'Dirección Médica'],
            'portal_embed_url' => '',
            'ocultar_chrome_en_embed' => false,
        ];
    }

    public function obtenerPortalConfig(): array
    {
        $defaults = self::portalConfigDefaults();
        $path = $this->baseDir . DIRECTORY_SEPARATOR . 'portal_config.json';
        if (!file_exists($path)) {
            return $defaults;
        }
        $decoded = json_decode((string) file_get_contents($path), true);
        if (!is_array($decoded)) {
            return $defaults;
        }
        return array_merge($defaults, $decoded);
    }

    public function guardarPortalConfig(array $input): array
    {
        $actual = $this->obtenerPortalConfig();
        $cleanStr = static function (string $key, int $maxLen) use ($input, $actual): string {
            if (!array_key_exists($key, $input)) {
                return (string) $actual[$key];
            }
            return mb_substr(trim(strip_tags((string) $input[$key])), 0, $maxLen);
        };

        $unidades = $actual['unidades_derivacion'];
        if (isset($input['unidades_derivacion'])) {
            $rawUnidades = is_array($input['unidades_derivacion'])
                ? $input['unidades_derivacion']
                : explode(',', (string) $input['unidades_derivacion']);
            $parsed = array_values(array_unique(array_filter(array_map(
                static fn($u) => mb_substr(trim(strip_tags((string) $u)), 0, 50),
                $rawUnidades
            ), static fn(string $u) => $u !== '')));
            if (!empty($parsed)) {
                $unidades = $parsed;
            }
        }

        $embedUrl = '';
        if (array_key_exists('portal_embed_url', $input)) {
            $rawUrl = trim((string) $input['portal_embed_url']);
            if ($rawUrl === '' || str_starts_with($rawUrl, '/') || filter_var($rawUrl, FILTER_VALIDATE_URL)) {
                $embedUrl = mb_substr($rawUrl, 0, 255);
            }
        } else {
            $embedUrl = (string) $actual['portal_embed_url'];
        }

        $nuevo = [
            'institucion_nombre' => $cleanStr('institucion_nombre', 80),
            'institucion_subtitulo' => $cleanStr('institucion_subtitulo', 100),
            'portal_subtitulo' => $cleanStr('portal_subtitulo', 100),
            'barra_saludo' => $cleanStr('barra_saludo', 120),
            'hero_badge' => $cleanStr('hero_badge', 100),
            'hero_titulo' => $cleanStr('hero_titulo', 160),
            'hero_descripcion' => $cleanStr('hero_descripcion', 500),
            'telefono_contacto' => $cleanStr('telefono_contacto', 40),
            'telefono_urgencias' => $cleanStr('telefono_urgencias', 30),
            'email_contacto' => $cleanStr('email_contacto', 120),
            'direccion_institucional' => $cleanStr('direccion_institucional', 180),
            'footer_descripcion' => $cleanStr('footer_descripcion', 300),
            'footer_creditos' => $cleanStr('footer_creditos', 180),
            'encuesta_titulo' => $cleanStr('encuesta_titulo', 120),
            'encuesta_subtitulo' => $cleanStr('encuesta_subtitulo', 300),
            'unidades_derivacion' => $unidades,
            'portal_embed_url' => $embedUrl,
            'ocultar_chrome_en_embed' => array_key_exists('ocultar_chrome_en_embed', $input)
                ? (bool) $input['ocultar_chrome_en_embed']
                : (bool) $actual['ocultar_chrome_en_embed'],
        ];

        $path = $this->baseDir . DIRECTORY_SEPARATOR . 'portal_config.json';
        file_put_contents($path, json_encode($nuevo, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", LOCK_EX);
        return $nuevo;
    }

    public function verificarCadenaAuditoria(): bool
    {
        $logs = $this->readCollection('bitacora_auditoria.json');
        $expectedPrev = str_repeat('0', 64);

        foreach ($logs as $entry) {
            if (($entry['hash_anterior'] ?? '') !== $expectedPrev) {
                return false;
            }
            $storedHash = $entry['hash_integridad'] ?? '';
            $copy = $entry;
            unset($copy['hash_integridad']);
            $recalculated = hash('sha256', json_encode($copy, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            if (!hash_equals($storedHash, $recalculated)) {
                return false;
            }
            $expectedPrev = $storedHash;
        }
        return true;
    }
}
