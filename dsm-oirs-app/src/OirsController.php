<?php

declare(strict_types=1);

namespace DsmOirs;

use PDO;
use RuntimeException;
use Throwable;

class OirsController
{
    private PDO $pdo;
    private JsonStoreService $jsonStore;
    private EncuestaJwtService $jwtService;

    public function __construct(?PDO $pdo = null, ?JsonStoreService $jsonStore = null)
    {
        $this->pdo = $pdo ?? Database::connect();
        $this->jsonStore = $jsonStore ?? new JsonStoreService();
        $this->jwtService = new EncuestaJwtService($this->jsonStore);
    }

    public static function sanitizeText(?string $val, int $maxLen = 500): string
    {
        $clean = trim(strip_tags((string) ($val ?? '')));
        return mb_substr($clean, 0, $maxLen);
    }

    public static function normalizarClaveCentro(string $nombre): string
    {
        $sinAcentos = strtr($nombre, [
            'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ñ' => 'N',
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n',
        ]);
        $upper = strtoupper(trim($sinAcentos));
        return preg_replace('/[^A-Z0-9]+/', '_', $upper) ?: 'OTRO';
    }

    public function handleRequest(string $method, string $path, array $body, array $query, ?string $csrfHeader): array
    {
        try {
            // GET /api/health
            if ($method === 'GET' && $path === '/api/health') {
                $this->pdo->query('SELECT 1')->fetchColumn();
                $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
                return [
                    'status' => 200,
                    'data' => [
                        'status' => 'ok',
                        'database' => 'connected',
                        'driver' => $driver,
                        'json_writable' => is_writable($this->jsonStore->getBaseDir()),
                        'integridad_sha256' => $this->jsonStore->verificarCadenaAuditoria(),
                        'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
                    ],
                ];
            }

            // GET /api/csrf
            if ($method === 'GET' && $path === '/api/csrf') {
                return ['status' => 200, 'data' => ['csrf_token' => AuthService::generarCsrfToken()]];
            }

            // GET /api/portal/config
            if ($method === 'GET' && $path === '/api/portal/config') {
                $centros = $this->pdo->query('SELECT id_establecimiento, nombre_centro, tipo_centro, comuna FROM wp_establecimientos WHERE activo = 1 ORDER BY id_establecimiento')->fetchAll();
                $cfg = $this->jsonStore->obtenerConfigGlobal();
                return [
                    'status' => 200,
                    'data' => [
                        'portal_config' => $this->jsonStore->obtenerPortalConfig(),
                        'establecimientos' => $centros,
                        'plazo_legal_dias_habiles' => (int) ($cfg['plazo_legal_dias_habiles'] ?? 15),
                    ],
                ];
            }

            // GET /api/establecimientos
            if ($method === 'GET' && $path === '/api/establecimientos') {
                $rows = $this->pdo->query('SELECT id_establecimiento, nombre_centro, tipo_centro, comuna FROM wp_establecimientos WHERE activo = 1 ORDER BY id_establecimiento')->fetchAll();
                return ['status' => 200, 'data' => ['establecimientos' => $rows]];
            }

            // POST /api/auth/login
            if ($method === 'POST' && $path === '/api/auth/login') {
                $username = self::sanitizeText($body['username'] ?? '', 60);
                $password = (string) ($body['password'] ?? '');
                if ($username === '' || $password === '') {
                    return ['status' => 400, 'data' => ['error' => 'Debe ingresar usuario y contraseña.']];
                }
                $cfg = $this->jsonStore->obtenerConfigGlobal();
                $res = AuthService::autenticar(
                    $this->pdo,
                    $username,
                    $password,
                    (int) ($cfg['max_intentos_login'] ?? 5),
                    (int) ($cfg['minutos_bloqueo_login'] ?? 15)
                );
                if (!$res['ok']) {
                    $this->jsonStore->registrarAuditoria(0, 'ANONIMO', 'LOGIN_FALLIDO', null, ['usuario' => $username, 'status' => $res['status']]);
                    return ['status' => $res['status'], 'data' => ['error' => $res['error']]];
                }
                if (($res['user']['rol_sistema'] ?? '') === 'WP_EDITOR') {
                    $this->jsonStore->registrarAuditoria((int) $res['user']['ID'], 'WP_EDITOR', 'ACCESO_DENEGADO_403', null, ['usuario' => $username, 'ruta' => $path]);
                    return ['status' => 403, 'data' => ['error' => 'Su perfil (Editor de Noticias WordPress) administra únicamente Entradas y Páginas en /wp-admin y no tiene acceso a expedientes OIRS (Ley N.° 19.628).']];
                }
                if (session_status() === PHP_SESSION_ACTIVE) {
                    session_regenerate_id(true);
                }
                $_SESSION['dsm_user'] = $res['user'];
                $_SESSION['dsm_last_activity'] = time();
                $csrf = AuthService::generarCsrfToken();
                $this->jsonStore->registrarAuditoria((int) $res['user']['ID'], (string) $res['user']['rol_sistema'], 'LOGIN_EXITOSO', null, ['usuario' => $username]);
                return ['status' => 200, 'data' => ['user' => $res['user'], 'csrf_token' => $csrf]];
            }

            // POST /api/auth/logout
            if ($method === 'POST' && $path === '/api/auth/logout') {
                unset($_SESSION['dsm_user']);
                return ['status' => 200, 'data' => ['mensaje' => 'Sesión cerrada correctamente.']];
            }

            // GET /api/auth/me
            if ($method === 'GET' && $path === '/api/auth/me') {
                $user = $_SESSION['dsm_user'] ?? null;
                return ['status' => 200, 'data' => ['authenticated' => $user !== null, 'user' => $user, 'csrf_token' => AuthService::generarCsrfToken()]];
            }

            // POST /api/oirs/solicitud (Ingreso público web con CSRF, Módulo 11, 15 días hábiles y transacción SQL)
            if ($method === 'POST' && $path === '/api/oirs/solicitud') {
                if (!AuthService::validarCsrfToken($csrfHeader)) {
                    $this->jsonStore->registrarAuditoria(0, 'CIUDADANO', 'CSRF_RECHAZADO', null, ['ruta' => $path]);
                    return ['status' => 403, 'data' => ['error' => 'Solicitud no autorizada: token anti-CSRF inválido o ausente.']];
                }
                return $this->registrarSolicitudWeb($body);
            }

            // GET /api/oirs/consulta?q=FOLIO_O_RUN
            if ($method === 'GET' && $path === '/api/oirs/consulta') {
                return $this->consultarFolio((string) ($query['q'] ?? ''));
            }

            // POST /api/encuesta/token (Emite token JWT efímero HS256 sin RUN ni IP)
            if ($method === 'POST' && $path === '/api/encuesta/token') {
                $centro = self::sanitizeText($body['id_establecimiento'] ?? 'CESFAM_LAS_COLINAS', 80);
                $token = $this->jwtService->emitirToken($centro);
                return ['status' => 200, 'data' => ['token_jwt' => $token, 'expira_horas' => 72]];
            }

            // POST /api/encuesta (Valida JWT, quema jti_hash y persiste en JSON sin RUN ni IP)
            if ($method === 'POST' && $path === '/api/encuesta') {
                return $this->registrarEncuestaAnonima($body);
            }

            // --- RUTAS PROTEGIDAS POR RBAC ---
            $user = $_SESSION['dsm_user'] ?? null;

            // GET /api/oirs/bandeja
            if ($method === 'GET' && $path === '/api/oirs/bandeja') {
                if (!RbacService::puedeVerBandeja($user)) {
                    $this->jsonStore->registrarAuditoria(0, 'ANONIMO', 'ACCESO_DENEGADO_403', null, ['ruta' => $path]);
                    return ['status' => 403, 'data' => ['error' => 'Acceso denegado: requiere sesión de funcionario autorizado.']];
                }
                return $this->listarBandeja($user);
            }

            // POST /api/oirs/meson (Digitalización rápida 3 campos)
            if ($method === 'POST' && $path === '/api/oirs/meson') {
                if (!RbacService::puedeDigitalizarMeson($user)) {
                    return ['status' => 403, 'data' => ['error' => 'Acceso denegado: su perfil no tiene permiso para digitalizar en mesón.']];
                }
                if (!AuthService::validarCsrfToken($csrfHeader)) {
                    return ['status' => 403, 'data' => ['error' => 'Token anti-CSRF inválido o ausente.']];
                }
                return $this->registrarMesonPapel($body, $user);
            }

            // POST /api/oirs/derivar
            if ($method === 'POST' && $path === '/api/oirs/derivar') {
                if (!AuthService::validarCsrfToken($csrfHeader)) {
                    return ['status' => 403, 'data' => ['error' => 'Token anti-CSRF inválido o ausente.']];
                }
                $idFolio = (int) ($body['id_folio'] ?? 0);
                if (!RbacService::puedeGestionarFolio($this->pdo, $user, $idFolio)) {
                    $this->jsonStore->registrarAuditoria((int) ($user['ID'] ?? 0), (string) ($user['rol_sistema'] ?? 'ANONIMO'), 'RBAC_VIOLACION_403', $idFolio, ['accion' => 'DERIVAR']);
                    return ['status' => 403, 'data' => ['error' => 'Acceso denegado: no tiene permisos sobre expedientes de otro establecimiento.']];
                }
                return $this->derivarFolio($idFolio, self::sanitizeText($body['unidad_derivada'] ?? '', 50), $user);
            }

            // POST /api/oirs/cerrar
            if ($method === 'POST' && $path === '/api/oirs/cerrar') {
                if (!AuthService::validarCsrfToken($csrfHeader)) {
                    return ['status' => 403, 'data' => ['error' => 'Token anti-CSRF inválido o ausente.']];
                }
                $idFolio = (int) ($body['id_folio'] ?? 0);
                if (!RbacService::puedeGestionarFolio($this->pdo, $user, $idFolio)) {
                    $this->jsonStore->registrarAuditoria((int) ($user['ID'] ?? 0), (string) ($user['rol_sistema'] ?? 'ANONIMO'), 'RBAC_VIOLACION_403', $idFolio, ['accion' => 'CERRAR']);
                    return ['status' => 403, 'data' => ['error' => 'Acceso denegado: no tiene permisos sobre este expediente.']];
                }
                return $this->cerrarFolio($idFolio, self::sanitizeText($body['resolucion_formal'] ?? '', 2000), $user);
            }

            // GET /api/reportes/comunal
            if ($method === 'GET' && $path === '/api/reportes/comunal') {
                if (!RbacService::puedeVerReporteComunal($user)) {
                    $this->jsonStore->registrarAuditoria((int) ($user['ID'] ?? 0), (string) ($user['rol_sistema'] ?? 'ANONIMO'), 'RBAC_REPORTE_403', null, ['ruta' => $path]);
                    return ['status' => 403, 'data' => ['error' => 'Acceso denegado: vista exclusiva de Dirección Comunal DSM o Administrador.']];
                }
                return $this->reporteComunal();
            }

            // GET /api/auditoria (Logs por usuario y trazabilidad de cambios)
            if ($method === 'GET' && $path === '/api/auditoria') {
                if (!RbacService::puedeVerAuditoria($user)) {
                    return ['status' => 403, 'data' => ['error' => 'Acceso denegado: vista de auditoría exclusiva para Administración o Dirección Comunal.']];
                }
                return $this->listarAuditoriaEnriquecida();
            }

            // GET /api/admin/config (Leer configuración global de cantidades)
            if ($method === 'GET' && $path === '/api/admin/config') {
                if (!RbacService::puedeVerAuditoria($user)) {
                    return ['status' => 403, 'data' => ['error' => 'Acceso denegado.']];
                }
                return ['status' => 200, 'data' => ['config' => $this->jsonStore->obtenerConfigGlobal()]];
            }

            // POST /api/admin/config (Guardar configuración global — exclusivo ADMIN)
            if ($method === 'POST' && $path === '/api/admin/config') {
                if (!RbacService::esAdmin($user)) {
                    $this->jsonStore->registrarAuditoria((int) ($user['ID'] ?? 0), (string) ($user['rol_sistema'] ?? 'ANONIMO'), 'ADMIN_CONFIG_403', null, ['ruta' => $path]);
                    return ['status' => 403, 'data' => ['error' => 'Acceso denegado: solo el Administrador General puede cambiar la configuración global.']];
                }
                if (!AuthService::validarCsrfToken($csrfHeader)) {
                    return ['status' => 403, 'data' => ['error' => 'Token anti-CSRF inválido o ausente.']];
                }
                return $this->guardarConfigAdmin($body, $user);
            }

            // GET /api/admin/usuarios (Listado de cuentas y roles — exclusivo ADMIN)
            if ($method === 'GET' && $path === '/api/admin/usuarios') {
                if (!RbacService::esAdmin($user)) {
                    return ['status' => 403, 'data' => ['error' => 'Acceso denegado: exclusivo Administrador General.']];
                }
                return $this->listarUsuariosAdmin();
            }

            // POST /api/admin/usuarios (Crear nueva cuenta de funcionario — exclusivo ADMIN)
            if ($method === 'POST' && $path === '/api/admin/usuarios') {
                if (!RbacService::esAdmin($user)) {
                    return ['status' => 403, 'data' => ['error' => 'Acceso denegado: exclusivo Administrador General.']];
                }
                if (!AuthService::validarCsrfToken($csrfHeader)) {
                    return ['status' => 403, 'data' => ['error' => 'Token anti-CSRF inválido o ausente.']];
                }
                return $this->crearUsuarioAdmin($body, $user);
            }

            // POST /api/admin/usuarios/actualizar (Cambiar rol, CESFAM o estado — exclusivo ADMIN)
            if ($method === 'POST' && $path === '/api/admin/usuarios/actualizar') {
                if (!RbacService::esAdmin($user)) {
                    return ['status' => 403, 'data' => ['error' => 'Acceso denegado: exclusivo Administrador General.']];
                }
                if (!AuthService::validarCsrfToken($csrfHeader)) {
                    return ['status' => 403, 'data' => ['error' => 'Token anti-CSRF inválido o ausente.']];
                }
                return $this->actualizarUsuarioAdmin($body, $user);
            }

            // POST /api/auth/cambiar-password (Cambio de clave propio autenticado)
            if ($method === 'POST' && $path === '/api/auth/cambiar-password') {
                if (!$user) {
                    return ['status' => 403, 'data' => ['error' => 'Debe iniciar sesión para cambiar su contraseña.']];
                }
                if (!AuthService::validarCsrfToken($csrfHeader)) {
                    return ['status' => 403, 'data' => ['error' => 'Token anti-CSRF inválido o ausente.']];
                }
                $res = AuthService::cambiarPassword(
                    $this->pdo,
                    (int) $user['ID'],
                    (string) ($body['password_actual'] ?? ''),
                    (string) ($body['password_nueva'] ?? '')
                );
                if (!$res['ok']) {
                    return ['status' => $res['status'], 'data' => ['error' => $res['error']]];
                }
                $this->jsonStore->registrarAuditoria((int) $user['ID'], (string) $user['rol_sistema'], 'CAMBIO_PASSWORD_PROPIO', null, [
                    'usuario' => $user['user_login'] ?? '',
                ]);
                return ['status' => 200, 'data' => ['mensaje' => 'Contraseña actualizada correctamente con Bcrypt coste 12.']];
            }

            // POST /api/admin/usuarios/password (Restablecer clave y desbloquear — exclusivo ADMIN)
            if ($method === 'POST' && $path === '/api/admin/usuarios/password') {
                if (!RbacService::esAdmin($user)) {
                    return ['status' => 403, 'data' => ['error' => 'Acceso denegado: exclusivo Administrador General.']];
                }
                if (!AuthService::validarCsrfToken($csrfHeader)) {
                    return ['status' => 403, 'data' => ['error' => 'Token anti-CSRF inválido o ausente.']];
                }
                $targetId = (int) ($body['id_usuario'] ?? 0);
                $res = AuthService::restablecerPasswordAdmin($this->pdo, $targetId, (string) ($body['password_nueva'] ?? ''));
                if (!$res['ok']) {
                    return ['status' => $res['status'], 'data' => ['error' => $res['error']]];
                }
                $this->jsonStore->registrarAuditoria((int) $user['ID'], (string) $user['rol_sistema'], 'ADMIN_RESET_PASSWORD', null, [
                    'usuario_afectado' => $res['user_login'],
                    'desbloqueado' => true,
                ]);
                return ['status' => 200, 'data' => ['mensaje' => "Contraseña de {$res['user_login']} restablecida y cuenta desbloqueada."]];
            }

            // POST /api/oirs/estado (Cambio rápido de estado de un caso)
            if ($method === 'POST' && $path === '/api/oirs/estado') {
                if (!AuthService::validarCsrfToken($csrfHeader)) {
                    return ['status' => 403, 'data' => ['error' => 'Token anti-CSRF inválido o ausente.']];
                }
                $idFolio = (int) ($body['id_folio'] ?? 0);
                if (!RbacService::puedeGestionarFolio($this->pdo, $user, $idFolio)) {
                    return ['status' => 403, 'data' => ['error' => 'Acceso denegado sobre este expediente.']];
                }
                return $this->cambiarEstadoFolio($idFolio, strtoupper(self::sanitizeText($body['estado_ticket'] ?? '', 20)), $user);
            }

            // GET /api/admin/feriados
            if ($method === 'GET' && $path === '/api/admin/feriados') {
                if (!RbacService::puedeVerAuditoria($user)) {
                    return ['status' => 403, 'data' => ['error' => 'Acceso denegado.']];
                }
                $rows = $this->pdo->query('SELECT id_feriado, fecha, glosa, irrenunciable FROM wp_feriados ORDER BY fecha ASC')->fetchAll();
                return ['status' => 200, 'data' => ['feriados' => $rows]];
            }

            // POST /api/admin/feriados (Crear feriado — exclusivo ADMIN)
            if ($method === 'POST' && $path === '/api/admin/feriados') {
                if (!RbacService::esAdmin($user)) {
                    return ['status' => 403, 'data' => ['error' => 'Acceso denegado: exclusivo Administrador General.']];
                }
                if (!AuthService::validarCsrfToken($csrfHeader)) {
                    return ['status' => 403, 'data' => ['error' => 'Token anti-CSRF inválido o ausente.']];
                }
                return $this->crearFeriadoAdmin($body, $user);
            }

            // POST /api/admin/feriados/actualizar (Editar feriado — exclusivo ADMIN)
            if ($method === 'POST' && $path === '/api/admin/feriados/actualizar') {
                if (!RbacService::esAdmin($user)) {
                    return ['status' => 403, 'data' => ['error' => 'Acceso denegado: exclusivo Administrador General.']];
                }
                if (!AuthService::validarCsrfToken($csrfHeader)) {
                    return ['status' => 403, 'data' => ['error' => 'Token anti-CSRF inválido o ausente.']];
                }
                return $this->actualizarFeriadoAdmin($body, $user);
            }

            // GET /api/admin/establecimientos
            if ($method === 'GET' && $path === '/api/admin/establecimientos') {
                if (!RbacService::puedeVerAuditoria($user)) {
                    return ['status' => 403, 'data' => ['error' => 'Acceso denegado.']];
                }
                $rows = $this->pdo->query('SELECT id_establecimiento, nombre_centro, tipo_centro, comuna, activo FROM wp_establecimientos ORDER BY id_establecimiento ASC')->fetchAll();
                return ['status' => 200, 'data' => ['establecimientos' => $rows]];
            }

            // POST /api/admin/establecimientos (Crear centro — exclusivo ADMIN)
            if ($method === 'POST' && $path === '/api/admin/establecimientos') {
                if (!RbacService::esAdmin($user)) {
                    return ['status' => 403, 'data' => ['error' => 'Acceso denegado: exclusivo Administrador General.']];
                }
                if (!AuthService::validarCsrfToken($csrfHeader)) {
                    return ['status' => 403, 'data' => ['error' => 'Token anti-CSRF inválido o ausente.']];
                }
                return $this->crearEstablecimientoAdmin($body, $user);
            }

            // POST /api/admin/establecimientos/actualizar (Editar centro — exclusivo ADMIN)
            if ($method === 'POST' && $path === '/api/admin/establecimientos/actualizar') {
                if (!RbacService::esAdmin($user)) {
                    return ['status' => 403, 'data' => ['error' => 'Acceso denegado: exclusivo Administrador General.']];
                }
                if (!AuthService::validarCsrfToken($csrfHeader)) {
                    return ['status' => 403, 'data' => ['error' => 'Token anti-CSRF inválido o ausente.']];
                }
                return $this->actualizarEstablecimientoAdmin($body, $user);
            }

            // POST /api/admin/portal-config (Guardar textos y personalización del portal — exclusivo ADMIN)
            if ($method === 'POST' && $path === '/api/admin/portal-config') {
                if (!RbacService::esAdmin($user)) {
                    return ['status' => 403, 'data' => ['error' => 'Acceso denegado: exclusivo Administrador General.']];
                }
                if (!AuthService::validarCsrfToken($csrfHeader)) {
                    return ['status' => 403, 'data' => ['error' => 'Token anti-CSRF inválido o ausente.']];
                }
                return $this->guardarPortalConfigAdmin($body, $user);
            }

            // POST /api/admin/portal-config/reset (Restaurar portal_config.json a valores de fábrica — exclusivo ADMIN)
            if ($method === 'POST' && $path === '/api/admin/portal-config/reset') {
                if (!RbacService::esAdmin($user)) {
                    return ['status' => 403, 'data' => ['error' => 'Acceso denegado: exclusivo Administrador General.']];
                }
                if (!AuthService::validarCsrfToken($csrfHeader)) {
                    return ['status' => 403, 'data' => ['error' => 'Token anti-CSRF inválido o ausente.']];
                }
                return $this->restaurarPortalConfigAdmin($user);
            }

            // POST /api/admin/config/reset (Restaurar config_global.json a valores de fábrica — exclusivo ADMIN)
            if ($method === 'POST' && $path === '/api/admin/config/reset') {
                if (!RbacService::esAdmin($user)) {
                    return ['status' => 403, 'data' => ['error' => 'Acceso denegado: exclusivo Administrador General.']];
                }
                if (!AuthService::validarCsrfToken($csrfHeader)) {
                    return ['status' => 403, 'data' => ['error' => 'Token anti-CSRF inválido o ausente.']];
                }
                return $this->restaurarConfigGlobalAdmin($user);
            }

            // DELETE /api/admin/feriados?id=X (Eliminar feriado — exclusivo ADMIN)
            if ($method === 'DELETE' && $path === '/api/admin/feriados') {
                if (!RbacService::esAdmin($user)) {
                    return ['status' => 403, 'data' => ['error' => 'Acceso denegado: exclusivo Administrador General.']];
                }
                if (!AuthService::validarCsrfToken($csrfHeader)) {
                    return ['status' => 403, 'data' => ['error' => 'Token anti-CSRF inválido o ausente.']];
                }
                return $this->eliminarFeriadoAdmin((int) ($query['id'] ?? $body['id_feriado'] ?? 0), $user);
            }

            return ['status' => 404, 'data' => ['error' => 'Recurso API no encontrado.']];
        } catch (\PDOException $e) {
            error_log('[DSM-OIRS DB_ERROR] ' . $e->getMessage());
            return [
                'status' => 503,
                'data' => [
                    'error' => 'No pudimos conectar con la base de datos en este momento. Intenta nuevamente en unos minutos.',
                    'codigo_error' => 'DB_UNAVAILABLE',
                ],
            ];
        } catch (Throwable $e) {
            // Gestión de errores segura (Sección 7.5): jamás exponer trazas ni rutas internas
            error_log('[DSM-OIRS ERROR] ' . $e->getMessage());
            return ['status' => 500, 'data' => ['error' => 'Error interno al procesar la solicitud.']];
        }
    }

    private function esTipologiaActiva(string $tipo): bool
    {
        $pc = $this->jsonStore->obtenerPortalConfig();
        $tips = is_array($pc['tipologias_oirs'] ?? null) ? $pc['tipologias_oirs'] : [];
        foreach ($tips as $t) {
            if (is_array($t) && strtoupper((string) ($t['codigo'] ?? '')) === $tipo) {
                return !empty($t['activa']);
            }
        }
        return true;
    }

    private function registrarSolicitudWeb(array $body): array
    {
        $tipo = strtoupper(self::sanitizeText($body['tipo_solicitud'] ?? '', 20));
        $validTipos = ['RECLAMO', 'CONSULTA', 'SUGERENCIA', 'SOLICITUD', 'FELICITACION'];
        if (!in_array($tipo, $validTipos, true) || !$this->esTipologiaActiva($tipo)) {
            return ['status' => 400, 'data' => ['error' => 'Tipología de solicitud inválida o deshabilitada por administración.']];
        }

        $runRaw = (string) ($body['run_solicitante'] ?? '');
        if (!ValidadorRun::validar($runRaw)) {
            return ['status' => 400, 'data' => ['error' => 'RUN inválido según algoritmo Módulo 11.']];
        }
        $run = ValidadorRun::normalizar($runRaw);

        $nombres = self::sanitizeText($body['nombres_solicitante'] ?? '', 100);
        $apellidos = self::sanitizeText($body['apellidos_solicitante'] ?? '', 100);
        $desc = self::sanitizeText($body['descripcion_caso'] ?? '', 2000);
        $peticion = self::sanitizeText($body['peticion_ciudadana'] ?? '', 1000);
        $centroId = (int) ($body['id_establecimiento'] ?? 0);
        $unidad = self::sanitizeText($body['unidad_derivada'] ?? 'SOME / Admisión', 50);
        $autoriza = !empty($body['autoriza_email']) ? 1 : 0;
        $email = trim((string) ($body['email_solicitante'] ?? ''));
        $tieneAfectado = !empty($body['tiene_afectado']) ? 1 : 0;
        $runAfectado = $tieneAfectado ? ValidadorRun::normalizar((string) ($body['run_afectado'] ?? '')) : null;
        $nombresAfectado = $tieneAfectado ? self::sanitizeText($body['nombres_afectado'] ?? '', 100) : null;

        if ($nombres === '' || $apellidos === '' || $desc === '' || $centroId <= 0) {
            return ['status' => 400, 'data' => ['error' => 'Debe completar todos los campos obligatorios.']];
        }
        if (!$this->centroActivo($centroId)) {
            return ['status' => 400, 'data' => ['error' => 'El establecimiento seleccionado no existe o no está activo.']];
        }
        if ($autoriza === 1 && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['status' => 400, 'data' => ['error' => 'Debe ingresar un correo electrónico válido para notificación digital.']];
        }
        if ($tieneAfectado === 1 && !ValidadorRun::validar((string) $runAfectado)) {
            return ['status' => 400, 'data' => ['error' => 'El RUN de la persona afectada es inválido.']];
        }

        $idempotencyKey = self::sanitizeText($body['idempotency_key'] ?? '', 64);
        if ($idempotencyKey === '') {
            $idempotencyKey = null;
        } else {
            $stmtDup = $this->pdo->prepare(
                'SELECT id_folio, codigo_seguimiento, fecha_ingreso, fecha_limite_legal
                 FROM wp_oirs_folios WHERE idempotency_key = :ik LIMIT 1'
            );
            $stmtDup->execute([':ik' => $idempotencyKey]);
            $existente = $stmtDup->fetch();
            if ($existente) {
                return [
                    'status' => 200,
                    'data' => [
                        'mensaje' => 'Solicitud ya registrada anteriormente (duplicado evitado).',
                        'duplicado_evitado' => true,
                        'id_folio' => (int) $existente['id_folio'],
                        'folio' => $existente['codigo_seguimiento'],
                        'fecha_ingreso' => $existente['fecha_ingreso'],
                        'fecha_limite_legal' => $existente['fecha_limite_legal'],
                        'plazo_legal' => '15 días hábiles (Ley N° 20.584)',
                    ],
                ];
            }
        }

        $cfg = $this->jsonStore->obtenerConfigGlobal();
        $plazoDias = (int) ($cfg['plazo_legal_dias_habiles'] ?? 15);
        $esProd = strtolower((string) (getenv('APP_ENV') ?: 'development')) === 'production';
        $fechaIngreso = (!$esProd && !empty($body['fecha_ingreso_simulada']))
            ? self::sanitizeText((string) $body['fecha_ingreso_simulada'], 19)
            : date('Y-m-d H:i:s');
        $fechaLimite = HelperPlazos::calcularFechaLimite($this->pdo, $fechaIngreso, $plazoDias);

        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare(
                'INSERT INTO wp_oirs_folios
                 (tipo_solicitud, canal_ingreso, id_establecimiento, run_solicitante, nombres_solicitante,
                  apellidos_solicitante, email_solicitante, autoriza_email, tiene_afectado, run_afectado,
                  nombres_afectado, descripcion_caso, peticion_ciudadana, fecha_ingreso, fecha_limite_legal,
                  estado_ticket, unidad_derivada, idempotency_key)
                 VALUES (:tipo, :canal, :est, :run, :nom, :ape, :email, :aut, :taf, :raf, :naf, :desc, :pet, :fing, :flim, :estado, :uni, :ikey)'
            );
            $stmt->execute([
                ':tipo' => $tipo,
                ':canal' => 'WEB',
                ':est' => $centroId,
                ':run' => $run,
                ':nom' => $nombres,
                ':ape' => $apellidos,
                ':email' => $email !== '' ? $email : null,
                ':aut' => $autoriza,
                ':taf' => $tieneAfectado,
                ':raf' => $runAfectado,
                ':naf' => $nombresAfectado,
                ':desc' => $desc,
                ':pet' => $peticion !== '' ? $peticion : null,
                ':fing' => $fechaIngreso,
                ':flim' => $fechaLimite,
                ':estado' => 'PENDIENTE',
                ':uni' => $unidad,
                ':ikey' => $idempotencyKey,
            ]);

            $idFolio = (int) $this->pdo->lastInsertId();
            $codigo = sprintf('PLC-OIRS-%s-%06d', substr($fechaIngreso, 0, 4), $idFolio);

            $this->pdo->prepare('UPDATE wp_oirs_folios SET codigo_seguimiento = :cod WHERE id_folio = :id')
                ->execute([':cod' => $codigo, ':id' => $idFolio]);

            $this->pdo->commit();
        } catch (\PDOException $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($idempotencyKey !== null && (string) $e->getCode() === '23000') {
                $stmtDup = $this->pdo->prepare(
                    'SELECT id_folio, codigo_seguimiento, fecha_ingreso, fecha_limite_legal
                     FROM wp_oirs_folios WHERE idempotency_key = :ik LIMIT 1'
                );
                $stmtDup->execute([':ik' => $idempotencyKey]);
                $existente = $stmtDup->fetch();
                if ($existente) {
                    return [
                        'status' => 200,
                        'data' => [
                            'mensaje' => 'Solicitud ya registrada anteriormente (duplicado evitado).',
                            'duplicado_evitado' => true,
                            'id_folio' => (int) $existente['id_folio'],
                            'folio' => $existente['codigo_seguimiento'],
                            'fecha_ingreso' => $existente['fecha_ingreso'],
                            'fecha_limite_legal' => $existente['fecha_limite_legal'],
                            'plazo_legal' => "{$plazoDias} días hábiles (Ley N° 20.584)",
                        ],
                    ];
                }
            }
            throw $e;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        $this->jsonStore->registrarAuditoria(0, 'CIUDADANO', 'CREACION_WEB', $idFolio, ['codigo' => $codigo, 'establecimiento' => $centroId]);

        return [
            'status' => 201,
            'data' => [
                'mensaje' => 'Solicitud recepcionada con éxito.',
                'id_folio' => $idFolio,
                'folio' => $codigo,
                'fecha_ingreso' => $fechaIngreso,
                'fecha_limite_legal' => $fechaLimite,
                'plazo_legal' => '15 días hábiles (Ley N° 20.584)',
            ],
        ];
    }

    private function registrarMesonPapel(array $body, array $user): array
    {
        $runRaw = (string) ($body['run_solicitante'] ?? '');
        if (!ValidadorRun::validar($runRaw)) {
            return ['status' => 400, 'data' => ['error' => 'RUN inválido según Módulo 11.']];
        }
        $run = ValidadorRun::normalizar($runRaw);
        $tipo = strtoupper(self::sanitizeText($body['tipo_solicitud'] ?? 'RECLAMO', 20));
        $validTipos = ['RECLAMO', 'CONSULTA', 'SUGERENCIA', 'SOLICITUD', 'FELICITACION'];
        if (!in_array($tipo, $validTipos, true) || !$this->esTipologiaActiva($tipo)) {
            return ['status' => 400, 'data' => ['error' => 'Tipología de solicitud inválida o deshabilitada por administración.']];
        }
        $nombres = self::sanitizeText($body['nombres_solicitante'] ?? 'Usuario Mesón', 100);
        $desc = self::sanitizeText($body['descripcion_caso'] ?? '', 2000);
        if ($desc === '') {
            return ['status' => 400, 'data' => ['error' => 'Debe ingresar la síntesis del requerimiento en papel.']];
        }

        $idempotencyKey = self::sanitizeText($body['idempotency_key'] ?? '', 64);
        if ($idempotencyKey === '') {
            $idempotencyKey = null;
        } else {
            $stmtDup = $this->pdo->prepare(
                'SELECT id_folio, codigo_seguimiento, fecha_limite_legal
                 FROM wp_oirs_folios WHERE idempotency_key = :ik LIMIT 1'
            );
            $stmtDup->execute([':ik' => $idempotencyKey]);
            $existente = $stmtDup->fetch();
            if ($existente) {
                return [
                    'status' => 200,
                    'data' => [
                        'mensaje' => 'Formulario físico ya digitalizado anteriormente (duplicado evitado).',
                        'duplicado_evitado' => true,
                        'id_folio' => (int) $existente['id_folio'],
                        'folio' => $existente['codigo_seguimiento'],
                        'fecha_limite_legal' => $existente['fecha_limite_legal'],
                    ],
                ];
            }
        }

        $cfg = $this->jsonStore->obtenerConfigGlobal();
        $plazoDias = (int) ($cfg['plazo_legal_dias_habiles'] ?? 15);
        $centroId = (int) ($user['id_establecimiento'] ?? 2);
        $fechaIngreso = date('Y-m-d H:i:s');
        $fechaLimite = HelperPlazos::calcularFechaLimite($this->pdo, $fechaIngreso, $plazoDias);

        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare(
                'INSERT INTO wp_oirs_folios
                 (tipo_solicitud, canal_ingreso, id_establecimiento, run_solicitante, nombres_solicitante,
                  apellidos_solicitante, autoriza_email, descripcion_caso, fecha_ingreso, fecha_limite_legal,
                  estado_ticket, unidad_derivada, id_usuario_gestor, idempotency_key)
                 VALUES (:tipo, :canal, :est, :run, :nom, :ape, 0, :desc, :fing, :flim, :estado, :uni, :gestor, :ikey)'
            );
            $stmt->execute([
                ':tipo' => $tipo,
                ':canal' => 'MESON_PAPEL',
                ':est' => $centroId,
                ':run' => $run,
                ':nom' => $nombres,
                ':ape' => '(Mesón)',
                ':desc' => $desc,
                ':fing' => $fechaIngreso,
                ':flim' => $fechaLimite,
                ':estado' => 'PENDIENTE',
                ':uni' => 'Mesón OIRS',
                ':gestor' => (int) $user['ID'],
                ':ikey' => $idempotencyKey,
            ]);
            $idFolio = (int) $this->pdo->lastInsertId();
            $codigo = sprintf('PLC-OIRS-%s-%06d', date('Y'), $idFolio);
            $this->pdo->prepare('UPDATE wp_oirs_folios SET codigo_seguimiento = :cod WHERE id_folio = :id')
                ->execute([':cod' => $codigo, ':id' => $idFolio]);
            $this->pdo->commit();
        } catch (\PDOException $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($idempotencyKey !== null && (string) $e->getCode() === '23000') {
                $stmtDup = $this->pdo->prepare(
                    'SELECT id_folio, codigo_seguimiento, fecha_limite_legal
                     FROM wp_oirs_folios WHERE idempotency_key = :ik LIMIT 1'
                );
                $stmtDup->execute([':ik' => $idempotencyKey]);
                $existente = $stmtDup->fetch();
                if ($existente) {
                    return [
                        'status' => 200,
                        'data' => [
                            'mensaje' => 'Formulario físico ya digitalizado anteriormente (duplicado evitado).',
                            'duplicado_evitado' => true,
                            'id_folio' => (int) $existente['id_folio'],
                            'folio' => $existente['codigo_seguimiento'],
                            'fecha_limite_legal' => $existente['fecha_limite_legal'],
                        ],
                    ];
                }
            }
            throw $e;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        $this->jsonStore->registrarAuditoria((int) $user['ID'], (string) $user['rol_sistema'], 'DIGITALIZACION_PAPEL', $idFolio, ['codigo' => $codigo]);

        return [
            'status' => 201,
            'data' => [
                'mensaje' => 'Formulario físico digitalizado con éxito.',
                'id_folio' => $idFolio,
                'folio' => $codigo,
                'fecha_limite_legal' => $fechaLimite,
            ],
        ];
    }

    private function consultarFolio(string $queryRaw): array
    {
        $q = strtoupper(trim($queryRaw));
        if ($q === '') {
            return ['status' => 400, 'data' => ['error' => 'Debe ingresar un código de seguimiento o RUT.']];
        }

        $qNormRun = ValidadorRun::normalizar($q);
        $stmt = $this->pdo->prepare(
            'SELECT f.*, e.nombre_centro
             FROM wp_oirs_folios f
             INNER JOIN wp_establecimientos e ON e.id_establecimiento = f.id_establecimiento
             WHERE UPPER(f.codigo_seguimiento) = :cod OR UPPER(f.run_solicitante) = :run
             ORDER BY f.id_folio DESC
             LIMIT 1'
        );
        $stmt->execute([':cod' => $q, ':run' => $qNormRun]);
        $row = $stmt->fetch();

        if (!$row) {
            return ['status' => 404, 'data' => ['error' => 'No se encontró ninguna solicitud con ese código o RUT.']];
        }

        $ticket = $this->enriquecerTicket($row);
        unset($ticket['email_solicitante'], $ticket['run_afectado'], $ticket['nombres_afectado'], $ticket['idempotency_key']);
        if (!empty($ticket['run_solicitante'])) {
            $runStr = (string) $ticket['run_solicitante'];
            $ticket['run_solicitante'] = strlen($runStr) > 5
                ? substr($runStr, 0, 3) . '****' . substr($runStr, -2)
                : '***';
        }
        return ['status' => 200, 'data' => ['ticket' => $ticket]];
    }

    private function listarBandeja(array $user): array
    {
        $rol = (string) ($user['rol_sistema'] ?? '');
        if (in_array($rol, ['COMUNAL_OIRS', 'ADMIN'], true)) {
            $stmt = $this->pdo->query(
                'SELECT f.*, e.nombre_centro
                 FROM wp_oirs_folios f
                 INNER JOIN wp_establecimientos e ON e.id_establecimiento = f.id_establecimiento
                 ORDER BY CASE WHEN f.estado_ticket IN (\'CERRADO\', \'RESPONDIDO\') THEN 1 ELSE 0 END, f.fecha_limite_legal ASC'
            );
            $rows = $stmt->fetchAll();
        } else {
            $stmt = $this->pdo->prepare(
                'SELECT f.*, e.nombre_centro
                 FROM wp_oirs_folios f
                 INNER JOIN wp_establecimientos e ON e.id_establecimiento = f.id_establecimiento
                 WHERE f.id_establecimiento = :est
                 ORDER BY CASE WHEN f.estado_ticket IN (\'CERRADO\', \'RESPONDIDO\') THEN 1 ELSE 0 END, f.fecha_limite_legal ASC'
            );
            $stmt->execute([':est' => (int) $user['id_establecimiento']]);
            $rows = $stmt->fetchAll();
        }

        $cfg = $this->jsonStore->obtenerConfigGlobal();
        $feriados = HelperPlazos::obtenerFeriados($this->pdo);
        $limite = max(10, (int) ($cfg['limite_filas_bandeja'] ?? 100));
        $tickets = array_map(
            fn(array $r) => $this->enriquecerTicket($r, $cfg, $feriados),
            array_slice($rows, 0, $limite)
        );
        return ['status' => 200, 'data' => ['tickets' => $tickets, 'rol' => $rol]];
    }

    private function cambiarEstadoFolio(int $idFolio, string $nuevoEstado, array $user): array
    {
        $validos = ['PENDIENTE', 'EN_PROCESO', 'DERIVADO'];
        if (!in_array($nuevoEstado, $validos, true)) {
            return ['status' => 400, 'data' => ['error' => 'Estado inválido. Use PENDIENTE, EN_PROCESO o DERIVADO (para cerrar use el botón Responder).']];
        }
        $prev = $this->pdo->prepare('SELECT estado_ticket, codigo_seguimiento FROM wp_oirs_folios WHERE id_folio = :id');
        $prev->execute([':id' => $idFolio]);
        $row = $prev->fetch();
        if (!$row) {
            return ['status' => 404, 'data' => ['error' => 'Expediente no encontrado.']];
        }
        $this->pdo->prepare('UPDATE wp_oirs_folios SET estado_ticket = :est, id_usuario_gestor = :uid WHERE id_folio = :id')
            ->execute([':est' => $nuevoEstado, ':uid' => (int) $user['ID'], ':id' => $idFolio]);

        $this->jsonStore->registrarAuditoria((int) $user['ID'], (string) $user['rol_sistema'], 'CAMBIO_ESTADO_TICKET', $idFolio, [
            'codigo' => $row['codigo_seguimiento'],
            'antes' => ['estado' => $row['estado_ticket']],
            'despues' => ['estado' => $nuevoEstado],
        ]);
        return ['status' => 200, 'data' => ['mensaje' => "Estado de {$row['codigo_seguimiento']} cambiado a {$nuevoEstado}."]];
    }

    private function crearFeriadoAdmin(array $body, array $user): array
    {
        $fecha = trim((string) ($body['fecha'] ?? ''));
        $glosa = self::sanitizeText($body['glosa'] ?? '', 120);
        $irr = !empty($body['irrenunciable']) ? 1 : 0;
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $fecha, $partes)
            || !checkdate((int) $partes[2], (int) $partes[3], (int) $partes[1])
            || $glosa === '') {
            return ['status' => 400, 'data' => ['error' => 'Ingrese una fecha válida (AAAA-MM-DD) y una descripción.']];
        }
        $exists = $this->pdo->prepare('SELECT COUNT(*) FROM wp_feriados WHERE fecha = :f');
        $exists->execute([':f' => $fecha]);
        if ((int) $exists->fetchColumn() > 0) {
            return ['status' => 409, 'data' => ['error' => 'Ya existe un feriado registrado en esa fecha.']];
        }
        $this->pdo->prepare('INSERT INTO wp_feriados (fecha, glosa, irrenunciable) VALUES (:f, :g, :i)')
            ->execute([':f' => $fecha, ':g' => $glosa, ':i' => $irr]);
        $newId = (int) $this->pdo->lastInsertId();
        $this->jsonStore->registrarAuditoria((int) $user['ID'], (string) $user['rol_sistema'], 'ADMIN_CREAR_FERIADO', null, [
            'antes' => null,
            'despues' => ['id' => $newId, 'fecha' => $fecha, 'glosa' => $glosa, 'irrenunciable' => $irr],
        ]);
        return ['status' => 201, 'data' => ['mensaje' => "Feriado {$fecha} ({$glosa}) agregado correctamente."]];
    }

    private function actualizarFeriadoAdmin(array $body, array $user): array
    {
        $idFeriado = (int) ($body['id_feriado'] ?? 0);
        $fecha = trim((string) ($body['fecha'] ?? ''));
        $glosa = self::sanitizeText($body['glosa'] ?? '', 120);
        $irr = !empty($body['irrenunciable']) ? 1 : 0;

        if ($idFeriado <= 0
            || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $fecha, $partes)
            || !checkdate((int) $partes[2], (int) $partes[3], (int) $partes[1])
            || $glosa === '') {
            return ['status' => 400, 'data' => ['error' => 'Datos de feriado inválidos (verifique ID, fecha AAAA-MM-DD y descripción).']];
        }

        $stmt = $this->pdo->prepare('SELECT id_feriado, fecha, glosa, irrenunciable FROM wp_feriados WHERE id_feriado = :id');
        $stmt->execute([':id' => $idFeriado]);
        $antes = $stmt->fetch();
        if (!$antes) {
            return ['status' => 404, 'data' => ['error' => 'Feriado no encontrado.']];
        }

        $dup = $this->pdo->prepare('SELECT COUNT(*) FROM wp_feriados WHERE fecha = :f AND id_feriado <> :id');
        $dup->execute([':f' => $fecha, ':id' => $idFeriado]);
        if ((int) $dup->fetchColumn() > 0) {
            return ['status' => 409, 'data' => ['error' => 'Ya existe otro feriado registrado en esa fecha.']];
        }

        $this->pdo->prepare('UPDATE wp_feriados SET fecha = :f, glosa = :g, irrenunciable = :i WHERE id_feriado = :id')
            ->execute([':f' => $fecha, ':g' => $glosa, ':i' => $irr, ':id' => $idFeriado]);

        $this->jsonStore->registrarAuditoria((int) $user['ID'], (string) $user['rol_sistema'], 'ADMIN_EDITAR_FERIADO', null, [
            'antes' => $antes,
            'despues' => ['id_feriado' => $idFeriado, 'fecha' => $fecha, 'glosa' => $glosa, 'irrenunciable' => $irr],
        ]);
        return ['status' => 200, 'data' => ['mensaje' => "Feriado {$fecha} actualizado correctamente."]];
    }

    private function eliminarFeriadoAdmin(int $idFeriado, array $user): array
    {
        if ($idFeriado <= 0) {
            return ['status' => 400, 'data' => ['error' => 'ID de feriado inválido.']];
        }
        $stmt = $this->pdo->prepare('SELECT fecha, glosa FROM wp_feriados WHERE id_feriado = :id');
        $stmt->execute([':id' => $idFeriado]);
        $antes = $stmt->fetch();
        if (!$antes) {
            return ['status' => 404, 'data' => ['error' => 'Feriado no encontrado.']];
        }
        $this->pdo->prepare('DELETE FROM wp_feriados WHERE id_feriado = :id')->execute([':id' => $idFeriado]);
        $this->jsonStore->registrarAuditoria((int) $user['ID'], (string) $user['rol_sistema'], 'ADMIN_ELIMINAR_FERIADO', null, [
            'antes' => $antes,
            'despues' => null,
        ]);
        return ['status' => 200, 'data' => ['mensaje' => "Feriado {$antes['fecha']} eliminado."]];
    }

    private function derivarFolio(int $idFolio, string $unidad, array $user): array
    {
        if ($unidad === '') {
            return ['status' => 400, 'data' => ['error' => 'Debe indicar la unidad interna destino.']];
        }

        $prev = $this->pdo->prepare('SELECT estado_ticket, unidad_derivada, codigo_seguimiento FROM wp_oirs_folios WHERE id_folio = :id');
        $prev->execute([':id' => $idFolio]);
        $antes = $prev->fetch() ?: [];

        $stmt = $this->pdo->prepare('UPDATE wp_oirs_folios SET estado_ticket = :est, unidad_derivada = :uni, id_usuario_gestor = :uid WHERE id_folio = :id');
        $stmt->execute([':est' => 'DERIVADO', ':uni' => $unidad, ':uid' => (int) $user['ID'], ':id' => $idFolio]);

        $this->jsonStore->registrarAuditoria((int) $user['ID'], (string) $user['rol_sistema'], 'DERIVACION_TICKET', $idFolio, [
            'codigo' => $antes['codigo_seguimiento'] ?? '',
            'antes' => ['estado' => $antes['estado_ticket'] ?? '', 'unidad' => $antes['unidad_derivada'] ?? ''],
            'despues' => ['estado' => 'DERIVADO', 'unidad' => $unidad],
        ]);

        return ['status' => 200, 'data' => ['mensaje' => "Expediente derivado formalmente a {$unidad}."]];
    }

    private function cerrarFolio(int $idFolio, string $resolucion, array $user): array
    {
        if ($resolucion === '') {
            return ['status' => 400, 'data' => ['error' => 'Debe redactar la resolución formal institucional.']];
        }

        $stmtGet = $this->pdo->prepare('SELECT * FROM wp_oirs_folios WHERE id_folio = :id');
        $stmtGet->execute([':id' => $idFolio]);
        $folio = $stmtGet->fetch();
        if (!$folio) {
            return ['status' => 404, 'data' => ['error' => 'Expediente no encontrado.']];
        }

        $diasConsumidos = max(1, HelperPlazos::diasHabilesRestantes($this->pdo, (string) $folio['fecha_ingreso'], date('Y-m-d')));

        $stmt = $this->pdo->prepare(
            'UPDATE wp_oirs_folios
             SET estado_ticket = :est, resolucion_formal = :res, dias_consumidos_cierre = :dias, id_usuario_gestor = :uid
             WHERE id_folio = :id'
        );
        $stmt->execute([
            ':est' => 'CERRADO',
            ':res' => $resolucion,
            ':dias' => $diasConsumidos,
            ':uid' => (int) $user['ID'],
            ':id' => $idFolio,
        ]);

        $notif = NotificacionService::despacharResolucion(
            $this->pdo,
            $idFolio,
            $folio['email_solicitante'] ?? null,
            ((int) $folio['autoriza_email']) === 1,
            (string) $folio['codigo_seguimiento']
        );

        $this->jsonStore->registrarAuditoria(
            (int) $user['ID'],
            (string) $user['rol_sistema'],
            'CIERRE_RESOLUCION',
            $idFolio,
            [
                'codigo' => $folio['codigo_seguimiento'] ?? '',
                'antes' => ['estado' => $folio['estado_ticket'] ?? ''],
                'despues' => ['estado' => 'CERRADO', 'dias_consumidos' => $diasConsumidos],
                'notificacion' => $notif['estado_envio'],
            ]
        );

        return [
            'status' => 200,
            'data' => [
                'mensaje' => 'Resolución emitida, semáforo congelado y notificación registrada.',
                'dias_consumidos' => $diasConsumidos,
                'notificacion' => $notif,
            ],
        ];
    }

    private function registrarEncuestaAnonima(array $body): array
    {
        $token = (string) ($body['token_jwt'] ?? '');
        if ($token === '') {
            return ['status' => 400, 'data' => ['error' => 'Token JWT de sesión anónima requerido.']];
        }

        try {
            $valid = $this->jwtService->validarYConsumir($token);
        } catch (RuntimeException $e) {
            $code = $e->getMessage() === 'token_consumido' ? 409 : 401;
            return ['status' => $code, 'data' => ['error' => $e->getMessage()]];
        }

        $evaluacion = is_array($body['evaluacion'] ?? null) ? $body['evaluacion'] : [];
        $comentarios = (string) ($body['comentarios'] ?? '');
        $origen = self::sanitizeText($body['origen'] ?? 'WEB', 20);

        $doc = $this->jsonStore->guardarEncuesta(
            $valid['id_establecimiento'],
            $evaluacion,
            $comentarios,
            $valid['jti_hash'],
            $origen
        );

        return ['status' => 201, 'data' => ['mensaje' => 'Evaluación anónima registrada con éxito.', 'documento' => $doc]];
    }

    private function reporteComunal(): array
    {
        $centros = $this->pdo->query(
            'SELECT e.id_establecimiento, e.nombre_centro,
                    COUNT(f.id_folio) AS total_folios,
                    SUM(CASE WHEN f.estado_ticket IN (\'CERRADO\', \'RESPONDIDO\') THEN 1 ELSE 0 END) AS cerrados
             FROM wp_establecimientos e
             LEFT JOIN wp_oirs_folios f ON f.id_establecimiento = e.id_establecimiento
             GROUP BY e.id_establecimiento, e.nombre_centro
             ORDER BY e.id_establecimiento'
        )->fetchAll();

        $encuestas = $this->jsonStore->listarEncuestas();
        $resumenEncuestas = [];
        $acumDimensiones = [];
        foreach ($encuestas as $e) {
            $est = self::normalizarClaveCentro((string) ($e['id_establecimiento'] ?? 'OTRO'));
            $evalArr = is_array($e['evaluacion'] ?? null) ? $e['evaluacion'] : [];
            $vals = array_values($evalArr ?: [5]);
            $prom = count($vals) > 0 ? array_sum($vals) / count($vals) : 5;
            if (!isset($resumenEncuestas[$est])) {
                $resumenEncuestas[$est] = ['votos' => 0, 'suma' => 0.0];
            }
            $resumenEncuestas[$est]['votos']++;
            $resumenEncuestas[$est]['suma'] += $prom;

            foreach ($evalArr as $dimKey => $score) {
                $k = (string) $dimKey;
                if (!isset($acumDimensiones[$k])) {
                    $acumDimensiones[$k] = ['votos' => 0, 'suma' => 0.0];
                }
                $acumDimensiones[$k]['votos']++;
                $acumDimensiones[$k]['suma'] += (float) $score;
            }
        }

        $portalCfgRep = $this->jsonStore->obtenerPortalConfig();
        $dimTitulos = [];
        foreach (($portalCfgRep['dimensiones_encuesta'] ?? []) as $dCfg) {
            if (is_array($dCfg) && !empty($dCfg['clave'])) {
                $dimTitulos[(string) $dCfg['clave']] = (string) ($dCfg['titulo'] ?? $dCfg['clave']);
            }
        }
        $promedioPorDimension = [];
        foreach ($acumDimensiones as $k => $st) {
            $promedioPorDimension[] = [
                'clave' => $k,
                'titulo' => $dimTitulos[$k] ?? ucwords(str_replace('_', ' ', $k)),
                'votos' => $st['votos'],
                'promedio' => $st['votos'] > 0 ? round($st['suma'] / $st['votos'], 2) : null,
            ];
        }

        $indicadores = array_map(function (array $c) use ($resumenEncuestas) {
            $key = self::normalizarClaveCentro((string) $c['nombre_centro']);
            $votos = $resumenEncuestas[$key]['votos'] ?? 0;
            $promedio = $votos > 0 ? round($resumenEncuestas[$key]['suma'] / $votos, 2) : null;
            return [
                'id_establecimiento' => (int) $c['id_establecimiento'],
                'nombre_centro' => $c['nombre_centro'],
                'total_folios' => (int) $c['total_folios'],
                'cerrados' => (int) $c['cerrados'],
                'votos_encuesta' => $votos,
                'promedio_satisfaccion' => $promedio,
            ];
        }, $centros);

        // Reporte detallado de causas (activas, vencidas, urgentes, por vencer, en plazo, cerradas)
        $allFolios = $this->pdo->query(
            'SELECT f.*, e.nombre_centro
             FROM wp_oirs_folios f
             INNER JOIN wp_establecimientos e ON e.id_establecimiento = f.id_establecimiento'
        )->fetchAll();

        $resumenGlobal = [
            'total' => 0,
            'activas' => 0,
            'vencidas' => 0,
            'urgentes_rojo' => 0,
            'por_vencer_amarillo' => 0,
            'en_plazo_verde' => 0,
            'cerradas' => 0,
            'cumplimiento_pct' => 100,
        ];

        $porCentro = [];
        foreach ($centros as $c) {
            $cid = (int) $c['id_establecimiento'];
            $porCentro[$cid] = [
                'id_establecimiento' => $cid,
                'nombre_centro' => $c['nombre_centro'],
                'total' => 0,
                'activas' => 0,
                'vencidas' => 0,
                'urgentes' => 0,
                'por_vencer' => 0,
                'en_plazo' => 0,
                'cerradas' => 0,
                'cumplimiento_pct' => 100,
            ];
        }

        $cfgReporte = $this->jsonStore->obtenerConfigGlobal();
        $feriadosReporte = HelperPlazos::obtenerFeriados($this->pdo);

        foreach ($allFolios as $f) {
            $enr = $this->enriquecerTicket($f, $cfgReporte, $feriadosReporte);
            $cid = (int) $enr['id_establecimiento'];
            $resumenGlobal['total']++;
            if (isset($porCentro[$cid])) {
                $porCentro[$cid]['total']++;
            }

            if ($enr['semaforo'] === 'CERRADO') {
                $resumenGlobal['cerradas']++;
                if (isset($porCentro[$cid])) {
                    $porCentro[$cid]['cerradas']++;
                }
            } else {
                $resumenGlobal['activas']++;
                if (isset($porCentro[$cid])) {
                    $porCentro[$cid]['activas']++;
                }
                if (!empty($enr['vencida'])) {
                    $resumenGlobal['vencidas']++;
                    if (isset($porCentro[$cid])) {
                        $porCentro[$cid]['vencidas']++;
                    }
                } elseif ($enr['semaforo'] === 'ROJO') {
                    $resumenGlobal['urgentes_rojo']++;
                    if (isset($porCentro[$cid])) {
                        $porCentro[$cid]['urgentes']++;
                    }
                } elseif ($enr['semaforo'] === 'AMARILLO') {
                    $resumenGlobal['por_vencer_amarillo']++;
                    if (isset($porCentro[$cid])) {
                        $porCentro[$cid]['por_vencer']++;
                    }
                } else {
                    $resumenGlobal['en_plazo_verde']++;
                    if (isset($porCentro[$cid])) {
                        $porCentro[$cid]['en_plazo']++;
                    }
                }
            }
        }

        if ($resumenGlobal['total'] > 0) {
            $resumenGlobal['cumplimiento_pct'] = round((($resumenGlobal['total'] - $resumenGlobal['vencidas']) / $resumenGlobal['total']) * 100, 1);
        }
        foreach ($porCentro as &$pc) {
            if ($pc['total'] > 0) {
                $pc['cumplimiento_pct'] = round((($pc['total'] - $pc['vencidas']) / $pc['total']) * 100, 1);
            }
        }
        unset($pc);

        return [
            'status' => 200,
            'data' => [
                'indicadores_centros' => $indicadores,
                'reporte_causas' => [
                    'resumen' => $resumenGlobal,
                    'por_establecimiento' => array_values($porCentro),
                ],
                'total_encuestas_json' => count($encuestas),
                'promedio_por_dimension' => $promedioPorDimension,
                'integridad_bitacora_sha256' => $this->jsonStore->verificarCadenaAuditoria(),
            ],
        ];
    }

    private function listarAuditoriaEnriquecida(): array
    {
        $logs = $this->jsonStore->listarAuditoria();
        $usersRows = $this->pdo->query('SELECT ID, user_login, display_name FROM wp_users')->fetchAll();
        $userMap = [];
        foreach ($usersRows as $u) {
            $userMap[(int) $u['ID']] = $u['display_name'] . ' (' . $u['user_login'] . ')';
        }

        $enriquecidos = array_map(static function (array $ev) use ($userMap): array {
            $uid = (int) ($ev['id_usuario_responsable'] ?? 0);
            $ev['usuario_nombre'] = $uid > 0 ? ($userMap[$uid] ?? "Usuario #{$uid}") : 'Ciudadano / Sistema';
            return $ev;
        }, array_reverse($logs));

        return [
            'status' => 200,
            'data' => [
                'logs' => array_slice($enriquecidos, 0, 150),
                'total' => count($logs),
                'integridad_sha256' => $this->jsonStore->verificarCadenaAuditoria(),
            ],
        ];
    }

    private function guardarConfigAdmin(array $body, array $user): array
    {
        $antes = $this->jsonStore->obtenerConfigGlobal();
        $despues = $this->jsonStore->guardarConfigGlobal($body);

        $this->jsonStore->registrarAuditoria(
            (int) $user['ID'],
            (string) $user['rol_sistema'],
            'CAMBIO_CONFIG_GLOBAL',
            null,
            ['antes' => $antes, 'despues' => $despues]
        );

        return [
            'status' => 200,
            'data' => [
                'mensaje' => 'Configuración global actualizada y auditada con SHA-256.',
                'config' => $despues,
            ],
        ];
    }

    private function guardarPortalConfigAdmin(array $body, array $user): array
    {
        $antes = $this->jsonStore->obtenerPortalConfig();
        $despues = $this->jsonStore->guardarPortalConfig($body);

        $this->jsonStore->registrarAuditoria(
            (int) $user['ID'],
            (string) $user['rol_sistema'],
            'CAMBIO_PORTAL_CONFIG',
            null,
            ['antes' => $antes, 'despues' => $despues]
        );

        return [
            'status' => 200,
            'data' => [
                'mensaje' => 'Personalización del portal guardada y auditada con SHA-256.',
                'portal_config' => $despues,
            ],
        ];
    }

    private function restaurarPortalConfigAdmin(array $user): array
    {
        $antes = $this->jsonStore->obtenerPortalConfig();
        $despues = $this->jsonStore->restaurarPortalConfigDefaults();

        $this->jsonStore->registrarAuditoria(
            (int) $user['ID'],
            (string) $user['rol_sistema'],
            'ADMIN_RESET_PORTAL_CONFIG',
            null,
            ['antes' => $antes, 'despues' => $despues]
        );

        return [
            'status' => 200,
            'data' => [
                'mensaje' => 'Portal restaurado a valores institucionales de fábrica y auditado con SHA-256.',
                'portal_config' => $despues,
            ],
        ];
    }

    private function restaurarConfigGlobalAdmin(array $user): array
    {
        $antes = $this->jsonStore->obtenerConfigGlobal();
        $despues = $this->jsonStore->restaurarConfigGlobalDefaults();

        $this->jsonStore->registrarAuditoria(
            (int) $user['ID'],
            (string) $user['rol_sistema'],
            'ADMIN_RESET_CONFIG_GLOBAL',
            null,
            ['antes' => $antes, 'despues' => $despues]
        );

        return [
            'status' => 200,
            'data' => [
                'mensaje' => 'Parámetros globales restaurados a valores de fábrica y auditados con SHA-256.',
                'config' => $despues,
            ],
        ];
    }

    private function crearEstablecimientoAdmin(array $body, array $user): array
    {
        $nombre = self::sanitizeText($body['nombre_centro'] ?? '', 100);
        $tipo = strtoupper(self::sanitizeText($body['tipo_centro'] ?? 'CESFAM', 20));
        $comuna = self::sanitizeText($body['comuna'] ?? 'Padre Las Casas', 50);
        $activo = isset($body['activo']) ? ((int) $body['activo'] ? 1 : 0) : 1;

        $validTipos = ['CESFAM', 'CECOSF', 'SAR', 'POSTA_RURAL', 'DSM'];
        if ($nombre === '' || $comuna === '' || !in_array($tipo, $validTipos, true)) {
            return ['status' => 400, 'data' => ['error' => 'Ingrese nombre, comuna y tipo válido (CESFAM, CECOSF, SAR, POSTA_RURAL o DSM).']];
        }

        $exists = $this->pdo->prepare('SELECT COUNT(*) FROM wp_establecimientos WHERE LOWER(nombre_centro) = LOWER(:n)');
        $exists->execute([':n' => $nombre]);
        if ((int) $exists->fetchColumn() > 0) {
            return ['status' => 409, 'data' => ['error' => 'Ya existe un establecimiento con ese nombre.']];
        }

        $this->pdo->prepare('INSERT INTO wp_establecimientos (nombre_centro, tipo_centro, comuna, activo) VALUES (:n, :t, :c, :a)')
            ->execute([':n' => $nombre, ':t' => $tipo, ':c' => $comuna, ':a' => $activo]);
        $newId = (int) $this->pdo->lastInsertId();

        $this->jsonStore->registrarAuditoria((int) $user['ID'], (string) $user['rol_sistema'], 'ADMIN_CREAR_ESTABLECIMIENTO', null, [
            'antes' => null,
            'despues' => ['id' => $newId, 'nombre_centro' => $nombre, 'tipo_centro' => $tipo, 'comuna' => $comuna, 'activo' => $activo],
        ]);

        return ['status' => 201, 'data' => ['mensaje' => "Establecimiento {$nombre} creado correctamente.", 'id' => $newId]];
    }

    private function actualizarEstablecimientoAdmin(array $body, array $user): array
    {
        $id = (int) ($body['id_establecimiento'] ?? 0);
        $nombre = self::sanitizeText($body['nombre_centro'] ?? '', 100);
        $tipo = strtoupper(self::sanitizeText($body['tipo_centro'] ?? '', 20));
        $comuna = self::sanitizeText($body['comuna'] ?? 'Padre Las Casas', 50);
        $activo = isset($body['activo']) ? ((int) $body['activo'] ? 1 : 0) : 1;

        $validTipos = ['CESFAM', 'CECOSF', 'SAR', 'POSTA_RURAL', 'DSM'];
        if ($id <= 0 || $nombre === '' || $comuna === '' || !in_array($tipo, $validTipos, true)) {
            return ['status' => 400, 'data' => ['error' => 'Datos de establecimiento inválidos.']];
        }

        $stmt = $this->pdo->prepare('SELECT id_establecimiento, nombre_centro, tipo_centro, comuna, activo FROM wp_establecimientos WHERE id_establecimiento = :id');
        $stmt->execute([':id' => $id]);
        $antes = $stmt->fetch();
        if (!$antes) {
            return ['status' => 404, 'data' => ['error' => 'Establecimiento no encontrado.']];
        }

        $this->pdo->prepare('UPDATE wp_establecimientos SET nombre_centro = :n, tipo_centro = :t, comuna = :c, activo = :a WHERE id_establecimiento = :id')
            ->execute([':n' => $nombre, ':t' => $tipo, ':c' => $comuna, ':a' => $activo, ':id' => $id]);

        $this->jsonStore->registrarAuditoria((int) $user['ID'], (string) $user['rol_sistema'], 'ADMIN_EDITAR_ESTABLECIMIENTO', null, [
            'antes' => $antes,
            'despues' => ['id_establecimiento' => $id, 'nombre_centro' => $nombre, 'tipo_centro' => $tipo, 'comuna' => $comuna, 'activo' => $activo],
        ]);

        return ['status' => 200, 'data' => ['mensaje' => "Establecimiento {$nombre} actualizado y auditado."]];
    }

    private function listarUsuariosAdmin(): array
    {
        $rows = $this->pdo->query(
            'SELECT u.ID, u.user_login, u.user_email, u.display_name, u.activo, u.failed_attempts,
                    r.rol_sistema, r.id_establecimiento, e.nombre_centro
             FROM wp_users u
             LEFT JOIN wp_roles_asignacion r ON r.id_usuario = u.ID
             LEFT JOIN wp_establecimientos e ON e.id_establecimiento = r.id_establecimiento
             ORDER BY u.ID ASC'
        )->fetchAll();

        return ['status' => 200, 'data' => ['usuarios' => $rows]];
    }

    private function centroActivo(int $centroId): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM wp_establecimientos WHERE id_establecimiento = :id AND activo = 1');
        $stmt->execute([':id' => $centroId]);
        return (bool) $stmt->fetchColumn();
    }

    private function crearUsuarioAdmin(array $body, array $user): array
    {
        $login = strtolower(self::sanitizeText($body['user_login'] ?? '', 60));
        $email = trim((string) ($body['user_email'] ?? ''));
        $nombre = self::sanitizeText($body['display_name'] ?? '', 120);
        $pass = (string) ($body['password'] ?? '');
        $rol = strtoupper(self::sanitizeText($body['rol_sistema'] ?? 'LOCAL_OIRS', 20));
        $centroId = (int) ($body['id_establecimiento'] ?? 1);

        $validRoles = ['ADMIN', 'COMUNAL_OIRS', 'LOCAL_OIRS', 'DIRECCION', 'WP_EDITOR'];
        if ($login === '' || $nombre === '' || strlen($pass) < 8 || !filter_var($email, FILTER_VALIDATE_EMAIL) || !in_array($rol, $validRoles, true)) {
            return ['status' => 400, 'data' => ['error' => 'Complete usuario, nombre, correo válido, rol válido y contraseña (mínimo 8 caracteres).']];
        }

        if (!$this->centroActivo($centroId)) {
            return ['status' => 400, 'data' => ['error' => 'Seleccione un establecimiento activo.']];
        }

        $exists = $this->pdo->prepare('SELECT COUNT(*) FROM wp_users WHERE user_login = :l OR user_email = :e');
        $exists->execute([':l' => $login, ':e' => $email]);
        if ((int) $exists->fetchColumn() > 0) {
            return ['status' => 409, 'data' => ['error' => 'Ya existe un usuario con ese nombre de usuario o correo.']];
        }

        $hash = password_hash($pass, PASSWORD_BCRYPT, ['cost' => 12]);
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare(
                'INSERT INTO wp_users (user_login, user_pass, user_email, display_name, activo)
                 VALUES (:login, :pass, :email, :name, 1)'
            );
            $stmt->execute([':login' => $login, ':pass' => $hash, ':email' => $email, ':name' => $nombre]);
            $newId = (int) $this->pdo->lastInsertId();

            $stmtRol = $this->pdo->prepare(
                'INSERT INTO wp_roles_asignacion (id_usuario, rol_sistema, id_establecimiento)
                 VALUES (:uid, :rol, :cid)'
            );
            $stmtRol->execute([':uid' => $newId, ':rol' => $rol, ':cid' => $centroId]);
            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        $this->jsonStore->registrarAuditoria((int) $user['ID'], (string) $user['rol_sistema'], 'ADMIN_CREAR_USUARIO', null, [
            'antes' => null,
            'despues' => ['id' => $newId, 'user_login' => $login, 'rol_sistema' => $rol, 'id_establecimiento' => $centroId],
        ]);

        return ['status' => 201, 'data' => ['mensaje' => "Usuario {$login} creado y asignado con rol {$rol}.", 'id' => $newId]];
    }

    private function actualizarUsuarioAdmin(array $body, array $user): array
    {
        $targetId = (int) ($body['id_usuario'] ?? 0);
        $rol = strtoupper(self::sanitizeText($body['rol_sistema'] ?? '', 20));
        $centroId = (int) ($body['id_establecimiento'] ?? 0);
        $activo = isset($body['activo']) ? ((int) $body['activo'] ? 1 : 0) : 1;

        $validRoles = ['ADMIN', 'COMUNAL_OIRS', 'LOCAL_OIRS', 'DIRECCION', 'WP_EDITOR'];
        if ($targetId <= 0 || $centroId <= 0 || !in_array($rol, $validRoles, true)) {
            return ['status' => 400, 'data' => ['error' => 'Datos de asignación inválidos.']];
        }

        if (!$this->centroActivo($centroId)) {
            return ['status' => 400, 'data' => ['error' => 'Seleccione un establecimiento activo.']];
        }

        $prevStmt = $this->pdo->prepare(
            'SELECT u.user_login, u.activo, r.rol_sistema, r.id_establecimiento
             FROM wp_users u
             LEFT JOIN wp_roles_asignacion r ON r.id_usuario = u.ID
             WHERE u.ID = :id'
        );
        $prevStmt->execute([':id' => $targetId]);
        $antes = $prevStmt->fetch();
        if (!$antes) {
            return ['status' => 404, 'data' => ['error' => 'Usuario no encontrado.']];
        }

        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('UPDATE wp_users SET activo = :act WHERE ID = :id')
                ->execute([':act' => $activo, ':id' => $targetId]);

            $this->pdo->prepare('DELETE FROM wp_roles_asignacion WHERE id_usuario = :id')
                ->execute([':id' => $targetId]);

            $this->pdo->prepare('INSERT INTO wp_roles_asignacion (id_usuario, rol_sistema, id_establecimiento) VALUES (:id, :rol, :cid)')
                ->execute([':id' => $targetId, ':rol' => $rol, ':cid' => $centroId]);

            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        $this->jsonStore->registrarAuditoria((int) $user['ID'], (string) $user['rol_sistema'], 'ADMIN_CAMBIO_USUARIO', null, [
            'usuario_afectado' => $antes['user_login'],
            'antes' => [
                'rol_sistema' => $antes['rol_sistema'],
                'id_establecimiento' => (int) $antes['id_establecimiento'],
                'activo' => (int) $antes['activo'],
            ],
            'despues' => [
                'rol_sistema' => $rol,
                'id_establecimiento' => $centroId,
                'activo' => $activo,
            ],
        ]);

        return ['status' => 200, 'data' => ['mensaje' => "Asignación de {$antes['user_login']} actualizada y registrada en auditoría."]];
    }

    private function enriquecerTicket(array $row, ?array $cfg = null, ?array $feriadosCache = null): array
    {
        $cfg = $cfg ?? $this->jsonStore->obtenerConfigGlobal();
        $dias = HelperPlazos::diasHabilesRestantes($this->pdo, date('Y-m-d'), (string) $row['fecha_limite_legal'], $feriadosCache);
        $estado = strtoupper((string) $row['estado_ticket']);
        $cerrado = in_array($estado, ['CERRADO', 'RESPONDIDO'], true);

        if ($cerrado) {
            $semaforo = 'CERRADO';
        } elseif ($dias <= (int) ($cfg['umbral_rojo_dias'] ?? 2)) {
            $semaforo = 'ROJO';
        } elseif ($dias <= (int) ($cfg['umbral_amarillo_dias'] ?? 5)) {
            $semaforo = 'AMARILLO';
        } else {
            $semaforo = 'VERDE';
        }

        $row['dias_habiles_restantes'] = $dias;
        $row['semaforo'] = $semaforo;
        $row['vencida'] = !$cerrado && $dias < 0;
        return $row;
    }
}
