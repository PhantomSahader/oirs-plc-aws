PRAGMA foreign_keys = ON;

CREATE TABLE IF NOT EXISTS wp_establecimientos (
    id_establecimiento INTEGER PRIMARY KEY AUTOINCREMENT,
    nombre_centro      TEXT NOT NULL UNIQUE,
    tipo_centro        TEXT NOT NULL CHECK (tipo_centro IN ('CESFAM', 'CECOSF', 'SAR', 'POSTA_RURAL', 'DSM')),
    comuna             TEXT NOT NULL DEFAULT 'Padre Las Casas',
    activo             INTEGER NOT NULL DEFAULT 1 CHECK (activo IN (0, 1))
);

CREATE TABLE IF NOT EXISTS wp_feriados (
    id_feriado    INTEGER PRIMARY KEY AUTOINCREMENT,
    fecha         TEXT NOT NULL UNIQUE,
    glosa         TEXT NOT NULL,
    irrenunciable INTEGER NOT NULL DEFAULT 0 CHECK (irrenunciable IN (0, 1))
);

CREATE TABLE IF NOT EXISTS wp_users (
    ID            INTEGER PRIMARY KEY AUTOINCREMENT,
    user_login    TEXT NOT NULL UNIQUE,
    user_pass     TEXT NOT NULL,
    user_email    TEXT NOT NULL UNIQUE,
    display_name  TEXT NOT NULL,
    failed_attempts INTEGER NOT NULL DEFAULT 0,
    locked_until  TEXT NULL,
    activo        INTEGER NOT NULL DEFAULT 1
);

CREATE TABLE IF NOT EXISTS wp_roles_asignacion (
    id_asignacion      INTEGER PRIMARY KEY AUTOINCREMENT,
    id_usuario         INTEGER NOT NULL,
    rol_sistema        TEXT NOT NULL CHECK (rol_sistema IN ('ADMIN', 'COMUNAL_OIRS', 'LOCAL_OIRS', 'DIRECCION', 'WP_EDITOR')),
    id_establecimiento INTEGER NOT NULL,
    fecha_asignacion   TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (id_usuario, id_establecimiento),
    FOREIGN KEY (id_usuario) REFERENCES wp_users(ID) ON DELETE CASCADE,
    FOREIGN KEY (id_establecimiento) REFERENCES wp_establecimientos(id_establecimiento) ON DELETE RESTRICT
);

CREATE TABLE IF NOT EXISTS wp_oirs_folios (
    id_folio              INTEGER PRIMARY KEY AUTOINCREMENT,
    codigo_seguimiento    TEXT NULL UNIQUE,
    tipo_solicitud        TEXT NOT NULL CHECK (tipo_solicitud IN ('RECLAMO', 'CONSULTA', 'SUGERENCIA', 'SOLICITUD', 'FELICITACION')),
    canal_ingreso         TEXT NOT NULL CHECK (canal_ingreso IN ('WEB', 'MESON_PAPEL')),
    id_establecimiento    INTEGER NOT NULL,
    run_solicitante       TEXT NOT NULL,
    nombres_solicitante   TEXT NOT NULL,
    apellidos_solicitante TEXT NOT NULL,
    email_solicitante     TEXT NULL,
    autoriza_email        INTEGER NOT NULL DEFAULT 0 CHECK (autoriza_email IN (0, 1)),
    tiene_afectado        INTEGER NOT NULL DEFAULT 0 CHECK (tiene_afectado IN (0, 1)),
    run_afectado          TEXT NULL,
    nombres_afectado      TEXT NULL,
    descripcion_caso      TEXT NOT NULL,
    peticion_ciudadana    TEXT NULL,
    fecha_ingreso         TEXT NOT NULL,
    fecha_limite_legal    TEXT NOT NULL,
    estado_ticket         TEXT NOT NULL DEFAULT 'PENDIENTE' CHECK (estado_ticket IN ('PENDIENTE', 'EN_PROCESO', 'DERIVADO', 'RESPONDIDO', 'CERRADO')),
    unidad_derivada       TEXT NULL,
    resolucion_formal     TEXT NULL,
    dias_consumidos_cierre INTEGER NULL,
    id_usuario_gestor     INTEGER NULL,
    idempotency_key       TEXT NULL UNIQUE,
    created_at            TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT chk_email_consentido  CHECK (autoriza_email = 0 OR (email_solicitante IS NOT NULL AND length(trim(email_solicitante)) > 0)),
    CONSTRAINT chk_afectado_definido CHECK (tiene_afectado = 0 OR (run_afectado IS NOT NULL AND length(trim(run_afectado)) > 0)),
    CONSTRAINT chk_plazo_posterior   CHECK (fecha_limite_legal > fecha_ingreso),
    FOREIGN KEY (id_establecimiento) REFERENCES wp_establecimientos(id_establecimiento) ON DELETE RESTRICT,
    FOREIGN KEY (id_usuario_gestor) REFERENCES wp_users(ID) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS notificaciones_log (
    id_notificacion INTEGER PRIMARY KEY AUTOINCREMENT,
    id_folio        INTEGER NOT NULL,
    destinatario    TEXT NOT NULL,
    asunto          TEXT NOT NULL,
    estado_envio    TEXT NOT NULL CHECK (estado_envio IN ('ENVIADO', 'PENDIENTE', 'RETIRO_PRESENCIAL', 'ERROR')),
    fecha_envio     TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (id_folio) REFERENCES wp_oirs_folios(id_folio) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_estado_limite ON wp_oirs_folios (estado_ticket, fecha_limite_legal);
CREATE INDEX IF NOT EXISTS idx_establecimiento ON wp_oirs_folios (id_establecimiento);
CREATE INDEX IF NOT EXISTS idx_run_solicitante ON wp_oirs_folios (run_solicitante);
