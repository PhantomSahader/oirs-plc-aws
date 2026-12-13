-- Script DDL Oficial: MariaDB 11.4 LTS / 10.11+
-- Sistema de Gestión OIRS y Satisfacción Usuaria - DSM Padre Las Casas

CREATE TABLE IF NOT EXISTS wp_establecimientos (
    id_establecimiento INT(11) AUTO_INCREMENT PRIMARY KEY,
    nombre_centro      VARCHAR(100) NOT NULL UNIQUE,
    tipo_centro        ENUM('CESFAM','CECOSF','SAR','POSTA_RURAL','DSM') NOT NULL,
    comuna             VARCHAR(50) NOT NULL DEFAULT 'Padre Las Casas',
    activo             TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS wp_feriados (
    id_feriado    INT(11) AUTO_INCREMENT PRIMARY KEY,
    fecha         DATE NOT NULL UNIQUE,
    glosa         VARCHAR(120) NOT NULL,
    irrenunciable TINYINT(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS wp_users (
    ID                  BIGINT(20) UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_login          VARCHAR(60) NOT NULL UNIQUE,
    user_pass           VARCHAR(255) NOT NULL,
    user_nicename       VARCHAR(50) NOT NULL DEFAULT '',
    user_email          VARCHAR(150) NOT NULL UNIQUE,
    user_url            VARCHAR(100) NOT NULL DEFAULT '',
    user_registered     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    user_activation_key VARCHAR(255) NOT NULL DEFAULT '',
    user_status         INT(11) NOT NULL DEFAULT 0,
    display_name        VARCHAR(150) NOT NULL,
    failed_attempts     INT(11) NOT NULL DEFAULT 0,
    locked_until        DATETIME NULL,
    activo              TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS wp_roles_asignacion (
    id_asignacion      INT(11) AUTO_INCREMENT PRIMARY KEY,
    id_usuario         BIGINT(20) UNSIGNED NOT NULL,
    rol_sistema        ENUM('ADMIN','COMUNAL_OIRS','LOCAL_OIRS','DIRECCION','WP_EDITOR') NOT NULL,
    id_establecimiento INT(11) NOT NULL,
    fecha_asignacion   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uk_usuario_centro (id_usuario, id_establecimiento),
    FOREIGN KEY (id_usuario) REFERENCES wp_users(ID) ON DELETE CASCADE,
    FOREIGN KEY (id_establecimiento) REFERENCES wp_establecimientos(id_establecimiento) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS wp_oirs_folios (
    id_folio              INT(11) AUTO_INCREMENT PRIMARY KEY,
    codigo_seguimiento    VARCHAR(32) NULL UNIQUE,
    tipo_solicitud        ENUM('RECLAMO','CONSULTA','SUGERENCIA','SOLICITUD','FELICITACION') NOT NULL,
    canal_ingreso         ENUM('WEB','MESON_PAPEL') NOT NULL,
    id_establecimiento    INT(11) NOT NULL,
    run_solicitante       VARCHAR(12) NOT NULL,
    nombres_solicitante   VARCHAR(100) NOT NULL,
    apellidos_solicitante VARCHAR(100) NOT NULL,
    email_solicitante     VARCHAR(150) NULL,
    autoriza_email        TINYINT(1) NOT NULL DEFAULT 0,
    tiene_afectado        TINYINT(1) NOT NULL DEFAULT 0,
    run_afectado          VARCHAR(12) NULL,
    nombres_afectado      VARCHAR(100) NULL,
    descripcion_caso      TEXT NOT NULL,
    peticion_ciudadana    TEXT NULL,
    fecha_ingreso         DATETIME NOT NULL,
    fecha_limite_legal    DATETIME NOT NULL,
    estado_ticket         ENUM('PENDIENTE','EN_PROCESO','DERIVADO','RESPONDIDO','CERRADO') NOT NULL DEFAULT 'PENDIENTE',
    unidad_derivada       VARCHAR(50) NULL,
    resolucion_formal     TEXT NULL,
    dias_consumidos_cierre INT(11) NULL,
    id_usuario_gestor     BIGINT(20) UNSIGNED NULL,
    idempotency_key       VARCHAR(64) NULL UNIQUE,
    created_at            TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT chk_email_consentido  CHECK (autoriza_email = 0 OR (email_solicitante IS NOT NULL AND CHAR_LENGTH(TRIM(email_solicitante)) > 0)),
    CONSTRAINT chk_afectado_definido CHECK (tiene_afectado = 0 OR (run_afectado IS NOT NULL AND CHAR_LENGTH(TRIM(run_afectado)) > 0)),
    CONSTRAINT chk_plazo_posterior   CHECK (fecha_limite_legal > fecha_ingreso),
    INDEX idx_estado_limite (estado_ticket, fecha_limite_legal),
    INDEX idx_establecimiento (id_establecimiento),
    INDEX idx_run_solicitante (run_solicitante),
    FOREIGN KEY (id_establecimiento) REFERENCES wp_establecimientos(id_establecimiento) ON DELETE RESTRICT,
    FOREIGN KEY (id_usuario_gestor) REFERENCES wp_users(ID) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS notificaciones_log (
    id_notificacion INT(11) AUTO_INCREMENT PRIMARY KEY,
    id_folio        INT(11) NOT NULL,
    destinatario    VARCHAR(150) NOT NULL,
    asunto          VARCHAR(200) NOT NULL,
    estado_envio    ENUM('ENVIADO','PENDIENTE','RETIRO_PRESENCIAL','ERROR') NOT NULL,
    fecha_envio     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (id_folio) REFERENCES wp_oirs_folios(id_folio) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
