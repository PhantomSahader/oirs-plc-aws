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
        $portalCfg = $this->obtenerPortalConfig();
        $dims = is_array($portalCfg['dimensiones_encuesta'] ?? null) ? $portalCfg['dimensiones_encuesta'] : [];

        $evalSanitizada = [];
        foreach ($dims as $dim) {
            if (!is_array($dim) || empty($dim['activa'])) {
                continue;
            }
            $clave = (string) ($dim['clave'] ?? '');
            if ($clave === '') {
                continue;
            }
            $evalSanitizada[$clave] = max(1, min(5, (int) ($evaluacion[$clave] ?? 5)));
        }

        if (empty($evalSanitizada)) {
            $evalSanitizada = [
                'trato_personal' => max(1, min(5, (int) ($evaluacion['trato_personal'] ?? 5))),
                'tiempo_espera' => max(1, min(5, (int) ($evaluacion['tiempo_espera'] ?? 5))),
                'infraestructura_limpieza' => max(1, min(5, (int) ($evaluacion['infraestructura_limpieza'] ?? 5))),
                'claridad_indicaciones_medicas' => max(1, min(5, (int) ($evaluacion['claridad_indicaciones_medicas'] ?? 5))),
            ];
        }

        $doc = [
            '_id' => bin2hex(random_bytes(12)),
            'id_establecimiento' => $idEstablecimiento,
            'evaluacion' => $evalSanitizada,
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

    public static function configGlobalDefaults(): array
    {
        return [
            'plazo_legal_dias_habiles' => 15,
            'umbral_rojo_dias' => 2,
            'umbral_amarillo_dias' => 5,
            'max_intentos_login' => 5,
            'minutos_bloqueo_login' => 15,
            'limite_filas_bandeja' => 100,
        ];
    }

    public function obtenerConfigGlobal(): array
    {
        $defaults = self::configGlobalDefaults();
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

    public function restaurarConfigGlobalDefaults(): array
    {
        $defaults = self::configGlobalDefaults();
        $path = $this->baseDir . DIRECTORY_SEPARATOR . 'config_global.json';
        file_put_contents($path, json_encode($defaults, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n", LOCK_EX);
        return $defaults;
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
            'aviso_activo' => true,
            'aviso_tipo' => 'info',
            'aviso_titulo' => 'Atención Presencial y Red de Urgencias',
            'aviso_texto' => 'Mesón OIRS en CESFAM de lunes a viernes (08:00 a 16:30 hrs). Urgencias SAR Padre Las Casas operativo 24 horas.',
            'color_primario' => '#0063B9',
            'color_secundario' => '#09579C',
            'color_acento' => '#C41E3A',
            'mostrar_accesos_demo' => true,
            'tipologias_oirs' => [
                ['codigo' => 'RECLAMO', 'etiqueta' => 'Reclamo', 'activa' => true],
                ['codigo' => 'CONSULTA', 'etiqueta' => 'Consulta', 'activa' => true],
                ['codigo' => 'SUGERENCIA', 'etiqueta' => 'Sugerencia', 'activa' => true],
                ['codigo' => 'SOLICITUD', 'etiqueta' => 'Solicitud', 'activa' => true],
                ['codigo' => 'FELICITACION', 'etiqueta' => 'Felicitación', 'activa' => true],
            ],
            'dimensiones_encuesta' => [
                ['clave' => 'trato_personal', 'titulo' => 'Trato y Amabilidad del Personal', 'pregunta' => '¿Fueron respetuosos y claros al atenderte?', 'activa' => true],
                ['clave' => 'tiempo_espera', 'titulo' => 'Tiempos de Espera', 'pregunta' => '¿Esperaste un tiempo razonable en atención o farmacia?', 'activa' => true],
                ['clave' => 'infraestructura_limpieza', 'titulo' => 'Limpieza y Comodidad del Recinto', 'pregunta' => '¿Estaban limpias las salas de espera y boxes?', 'activa' => true],
                ['clave' => 'claridad_indicaciones_medicas', 'titulo' => 'Claridad de Indicaciones Médicas', 'pregunta' => '¿El profesional explicó con palabras sencillas tu tratamiento?', 'activa' => true],
            ],
            'plantillas_respuesta' => [
                [
                    'titulo' => 'Acoge reclamo y asigna atención prioritaria',
                    'contenido' => 'Se revisó su solicitud junto a la jefatura del establecimiento, instruyendo medidas correctivas en la unidad correspondiente y coordinando atención prioritaria conforme a la Ley N.° 20.584.',
                ],
                [
                    'titulo' => 'Respuesta informativa a consulta ciudadana',
                    'contenido' => 'En atención a su consulta ingresada en OIRS Salud Padre Las Casas, informamos los horarios, requisitos y canales vigentes del establecimiento para acceder a la prestación consultada.',
                ],
                [
                    'titulo' => 'Agradecimiento y derivación de sugerencia',
                    'contenido' => 'Agradecemos su sugerencia ciudadana. Fue incorporada en la revisión del equipo de calidad del establecimiento para fortalecer la mejora continua de nuestra atención primaria.',
                ],
                [
                    'titulo' => 'Reconocimiento institucional por felicitación',
                    'contenido' => 'Agradecemos sinceramente su felicitación. Su mensaje fue compartido con la dirección y el equipo de salud del establecimiento como reconocimiento a su compromiso con la comunidad.',
                ],
            ],
            'comunicados_portal' => [
                [
                    'titulo' => 'Campaña de Vacunación y Atención Preventiva 2026',
                    'fecha' => '2026-12-12',
                    'categoria' => 'Salud Preventiva',
                    'resumen' => 'Acércate a tu CESFAM o Posta Rural de lunes a viernes con tu cédula de identidad para actualizar tus controles preventivos anuales.',
                    'activo' => true,
                ],
                [
                    'titulo' => 'Atención de Urgencia 24/7 en SAR Padre Las Casas',
                    'fecha' => '2026-12-10',
                    'categoria' => 'Red de Urgencias',
                    'resumen' => 'El Servicio de Atención Primaria de Urgencia de Alta Resolutividad (SAR) atiende las 24 horas ante urgencias respiratorias y generales.',
                    'activo' => true,
                ],
            ],
            'faqs_portal' => [
                [
                    'pregunta' => '¿En cuántos días recibiré respuesta oficial a mi solicitud OIRS?',
                    'respuesta' => 'Por Ley N.° 20.584, el plazo máximo legal es de 15 días hábiles, descontando automáticamente sábados, domingos y feriados legales.',
                    'activa' => true,
                ],
                [
                    'pregunta' => '¿La encuesta de satisfacción guarda mi RUT, nombre o dirección IP?',
                    'respuesta' => 'No. Cumpliendo la Ley N.° 19.628, la encuesta utiliza un token efímero anónimo y jamás almacena RUT, nombre, correo ni dirección IP.',
                    'activa' => true,
                ],
                [
                    'pregunta' => '¿Puedo ingresar un reclamo o solicitud en nombre de un adulto mayor o hijo?',
                    'respuesta' => 'Sí. En el Paso 3 del formulario marca la opción "Estoy escribiendo en nombre de otra persona" para indicar los datos del paciente representado.',
                    'activa' => true,
                ],
            ],
            'detalle_centros' => [
                'CESFAM Padre Las Casas' => ['horario' => 'Lun a Vie 08:00 - 20:00 hrs', 'direccion' => 'Av. Pleiteado N° 682, Padre Las Casas', 'telefono' => '452 590410'],
                'CESFAM Las Colinas' => ['horario' => 'Lun a Vie 08:00 - 20:00 hrs', 'direccion' => 'Villa Las Colinas, Padre Las Casas', 'telefono' => '452 590420'],
                'CESFAM Pulmahue' => ['horario' => 'Lun a Vie 08:00 - 20:00 hrs', 'direccion' => 'Av. Pulmahue N° 1350, Padre Las Casas', 'telefono' => '452 590430'],
                'CESFAM Conunhuenu' => ['horario' => 'Lun a Vie 08:00 - 20:00 hrs', 'direccion' => 'Sector Conunhuenu, Padre Las Casas', 'telefono' => '452 590440'],
                'SAR Padre Las Casas' => ['horario' => 'Atención Urgencia 24/7 (Todos los días)', 'direccion' => 'Acceso Sur Padre Las Casas', 'telefono' => '452 590450'],
                'Posta Rural San Ramón' => ['horario' => 'Lun a Vie 08:30 - 16:30 hrs • Ronda Médica', 'direccion' => 'Sector Rural San Ramón Km 18', 'telefono' => '452 590460'],
            ],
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

    private static function decodeJsonOrArray(mixed $val): ?array
    {
        if (is_array($val)) {
            return $val;
        }
        if (is_string($val) && trim($val) !== '') {
            $parsed = json_decode($val, true);
            return is_array($parsed) ? $parsed : null;
        }
        return null;
    }

    public function guardarPortalConfig(array $input): array
    {
        $actual = $this->obtenerPortalConfig();
        $cleanStr = static function (string $key, int $maxLen) use ($input, $actual): string {
            if (!array_key_exists($key, $input)) {
                return (string) ($actual[$key] ?? '');
            }
            return mb_substr(trim(strip_tags((string) $input[$key])), 0, $maxLen);
        };

        $cleanHex = static function (string $key, string $fallback) use ($input, $actual): string {
            if (!array_key_exists($key, $input)) {
                $cur = (string) ($actual[$key] ?? $fallback);
                return preg_match('/^#[0-9A-Fa-f]{6}$/', $cur) ? strtoupper($cur) : $fallback;
            }
            $val = trim((string) $input[$key]);
            return preg_match('/^#[0-9A-Fa-f]{6}$/', $val) ? strtoupper($val) : (string) ($actual[$key] ?? $fallback);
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

        $avisoTipo = (string) ($actual['aviso_tipo'] ?? 'info');
        if (array_key_exists('aviso_tipo', $input)) {
            $cand = strtolower(trim((string) $input['aviso_tipo']));
            if (in_array($cand, ['info', 'alerta', 'urgente', 'exito'], true)) {
                $avisoTipo = $cand;
            }
        }

        // 1. Tipologías OIRS autoadministrables (ajustadas al ENUM relacional)
        $tipologias = $actual['tipologias_oirs'];
        if (array_key_exists('tipologias_oirs', $input)) {
            $rawTip = self::decodeJsonOrArray($input['tipologias_oirs']);
            if ($rawTip !== null) {
                $allowedCodes = ['RECLAMO', 'CONSULTA', 'SUGERENCIA', 'SOLICITUD', 'FELICITACION'];
                $defaultMap = [];
                foreach (self::portalConfigDefaults()['tipologias_oirs'] as $dt) {
                    $defaultMap[$dt['codigo']] = $dt;
                }
                $byCode = [];
                foreach ($rawTip as $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    $cod = strtoupper(trim((string) ($item['codigo'] ?? '')));
                    if (!in_array($cod, $allowedCodes, true)) {
                        continue;
                    }
                    $etq = mb_substr(trim(strip_tags((string) ($item['etiqueta'] ?? $defaultMap[$cod]['etiqueta']))), 0, 40);
                    $byCode[$cod] = [
                        'codigo' => $cod,
                        'etiqueta' => $etq !== '' ? $etq : $defaultMap[$cod]['etiqueta'],
                        'activa' => (bool) ($item['activa'] ?? true),
                    ];
                }
                if (!empty($byCode)) {
                    $mergedTip = [];
                    $hasActive = false;
                    foreach ($allowedCodes as $cod) {
                        $entry = $byCode[$cod] ?? ($defaultMap[$cod]);
                        if ($entry['activa']) {
                            $hasActive = true;
                        }
                        $mergedTip[] = $entry;
                    }
                    if (!$hasActive) {
                        $mergedTip[0]['activa'] = true;
                    }
                    $tipologias = $mergedTip;
                }
            }
        }

        // 2. Dimensiones dinámicas de encuesta anónima (con resguardo Ley 19.628 contra claves PII)
        $dimensiones = $actual['dimensiones_encuesta'];
        if (array_key_exists('dimensiones_encuesta', $input)) {
            $rawDim = self::decodeJsonOrArray($input['dimensiones_encuesta']);
            if ($rawDim !== null) {
                $forbiddenTokens = ['run', 'rut', 'ip_origen', 'id_folio', 'email', 'correo', 'nombre_solicitante'];
                $parsedDims = [];
                $seenKeys = [];
                foreach ($rawDim as $idx => $d) {
                    if (!is_array($d) || count($parsedDims) >= 8) {
                        continue;
                    }
                    $titulo = mb_substr(trim(strip_tags((string) ($d['titulo'] ?? ''))), 0, 80);
                    $pregunta = mb_substr(trim(strip_tags((string) ($d['pregunta'] ?? ''))), 0, 160);
                    if ($titulo === '') {
                        continue;
                    }
                    $rawKey = strtolower(trim((string) ($d['clave'] ?? '')));
                    if ($rawKey === '') {
                        $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $titulo);
                        $rawKey = strtolower((string) ($ascii !== false ? $ascii : $titulo));
                    }
                    $clave = trim((string) preg_replace('/[^a-z0-9_]+/', '_', $rawKey), '_');
                    $clave = substr($clave !== '' ? $clave : ('dimension_' . ($idx + 1)), 0, 40);

                    $contienePii = false;
                    foreach ($forbiddenTokens as $tok) {
                        if (str_contains($clave, $tok)) {
                            $contienePii = true;
                            break;
                        }
                    }
                    if ($contienePii || isset($seenKeys[$clave])) {
                        continue;
                    }
                    $seenKeys[$clave] = true;
                    $parsedDims[] = [
                        'clave' => $clave,
                        'titulo' => $titulo,
                        'pregunta' => $pregunta !== '' ? $pregunta : 'Califica de 1 a 5 estrellas.',
                        'activa' => array_key_exists('activa', $d) ? (bool) $d['activa'] : true,
                    ];
                }
                if (!empty($parsedDims)) {
                    $anyAct = false;
                    foreach ($parsedDims as $pd) {
                        if ($pd['activa']) {
                            $anyAct = true;
                            break;
                        }
                    }
                    if (!$anyAct) {
                        $parsedDims[0]['activa'] = true;
                    }
                    $dimensiones = $parsedDims;
                }
            }
        }

        // 3. Plantillas de respuesta rápida institucional
        $plantillas = $actual['plantillas_respuesta'];
        if (array_key_exists('plantillas_respuesta', $input)) {
            $rawPl = self::decodeJsonOrArray($input['plantillas_respuesta']);
            if ($rawPl !== null) {
                $parsedPl = [];
                foreach ($rawPl as $pl) {
                    if (!is_array($pl) || count($parsedPl) >= 12) {
                        continue;
                    }
                    $tit = mb_substr(trim(strip_tags((string) ($pl['titulo'] ?? ''))), 0, 90);
                    $cnt = mb_substr(trim(strip_tags((string) ($pl['contenido'] ?? ''))), 0, 800);
                    if ($tit !== '' && $cnt !== '') {
                        $parsedPl[] = ['titulo' => $tit, 'contenido' => $cnt];
                    }
                }
                $plantillas = $parsedPl;
            }
        }

        // 4. Comunicados / Noticias del Portal OIRS
        $comunicados = $actual['comunicados_portal'];
        if (array_key_exists('comunicados_portal', $input)) {
            $rawCom = self::decodeJsonOrArray($input['comunicados_portal']);
            if ($rawCom !== null) {
                $parsedCom = [];
                foreach ($rawCom as $cm) {
                    if (!is_array($cm) || count($parsedCom) >= 10) {
                        continue;
                    }
                    $tit = mb_substr(trim(strip_tags((string) ($cm['titulo'] ?? ''))), 0, 120);
                    $res = mb_substr(trim(strip_tags((string) ($cm['resumen'] ?? ''))), 0, 400);
                    if ($tit === '' || $res === '') {
                        continue;
                    }
                    $cat = mb_substr(trim(strip_tags((string) ($cm['categoria'] ?? 'Comunicado DSM'))), 0, 50);
                    $fec = trim(strip_tags((string) ($cm['fecha'] ?? date('Y-m-d'))));
                    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fec)) {
                        $fec = date('Y-m-d');
                    }
                    $parsedCom[] = [
                        'titulo' => $tit,
                        'fecha' => $fec,
                        'categoria' => $cat !== '' ? $cat : 'Comunicado DSM',
                        'resumen' => $res,
                        'activo' => array_key_exists('activo', $cm) ? (bool) $cm['activo'] : true,
                    ];
                }
                $comunicados = $parsedCom;
            }
        }

        // 5. Preguntas Frecuentes (FAQ) del Portal OIRS
        $faqs = $actual['faqs_portal'];
        if (array_key_exists('faqs_portal', $input)) {
            $rawFaq = self::decodeJsonOrArray($input['faqs_portal']);
            if ($rawFaq !== null) {
                $parsedFaq = [];
                foreach ($rawFaq as $fq) {
                    if (!is_array($fq) || count($parsedFaq) >= 12) {
                        continue;
                    }
                    $preg = mb_substr(trim(strip_tags((string) ($fq['pregunta'] ?? ''))), 0, 180);
                    $resp = mb_substr(trim(strip_tags((string) ($fq['respuesta'] ?? ''))), 0, 600);
                    if ($preg === '' || $resp === '') {
                        continue;
                    }
                    $parsedFaq[] = [
                        'pregunta' => $preg,
                        'respuesta' => $resp,
                        'activa' => array_key_exists('activa', $fq) ? (bool) $fq['activa'] : true,
                    ];
                }
                $faqs = $parsedFaq;
            }
        }

        // 6. Detalle informativo por centro de salud (horario, dirección, teléfono)
        $detalleCentros = is_array($actual['detalle_centros'] ?? null) ? $actual['detalle_centros'] : [];
        if (array_key_exists('detalle_centros', $input)) {
            $rawDet = self::decodeJsonOrArray($input['detalle_centros']);
            if ($rawDet !== null) {
                $parsedDet = [];
                foreach ($rawDet as $nombreCentro => $info) {
                    if (!is_string($nombreCentro) || !is_array($info) || count($parsedDet) >= 30) {
                        continue;
                    }
                    $cleanKey = mb_substr(trim(strip_tags($nombreCentro)), 0, 100);
                    if ($cleanKey === '') {
                        continue;
                    }
                    $parsedDet[$cleanKey] = [
                        'horario' => mb_substr(trim(strip_tags((string) ($info['horario'] ?? ''))), 0, 100),
                        'direccion' => mb_substr(trim(strip_tags((string) ($info['direccion'] ?? ''))), 0, 140),
                        'telefono' => mb_substr(trim(strip_tags((string) ($info['telefono'] ?? ''))), 0, 40),
                    ];
                }
                $detalleCentros = $parsedDet;
            }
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
            'aviso_activo' => array_key_exists('aviso_activo', $input)
                ? (bool) $input['aviso_activo']
                : (bool) ($actual['aviso_activo'] ?? true),
            'aviso_tipo' => $avisoTipo,
            'aviso_titulo' => $cleanStr('aviso_titulo', 100),
            'aviso_texto' => $cleanStr('aviso_texto', 320),
            'color_primario' => $cleanHex('color_primario', '#0063B9'),
            'color_secundario' => $cleanHex('color_secundario', '#09579C'),
            'color_acento' => $cleanHex('color_acento', '#C41E3A'),
            'mostrar_accesos_demo' => array_key_exists('mostrar_accesos_demo', $input)
                ? (bool) $input['mostrar_accesos_demo']
                : (bool) ($actual['mostrar_accesos_demo'] ?? true),
            'tipologias_oirs' => $tipologias,
            'dimensiones_encuesta' => $dimensiones,
            'plantillas_respuesta' => $plantillas,
            'comunicados_portal' => $comunicados,
            'faqs_portal' => $faqs,
            'detalle_centros' => $detalleCentros,
        ];

        $path = $this->baseDir . DIRECTORY_SEPARATOR . 'portal_config.json';
        file_put_contents($path, json_encode($nuevo, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", LOCK_EX);
        return $nuevo;
    }

    public function restaurarPortalConfigDefaults(): array
    {
        $defaults = self::portalConfigDefaults();
        $path = $this->baseDir . DIRECTORY_SEPARATOR . 'portal_config.json';
        file_put_contents($path, json_encode($defaults, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", LOCK_EX);
        return $defaults;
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
