# Sistema de Gestión OIRS y Satisfacción Usuaria — DSM Padre Las Casas

Implementación funcional, segura y reproducible desarrollada para la **Evaluación Sumativa 3 (ES3)** de **Proyecto Integrado — Analista Programador (INACAP)**.

**Equipo (Grupo 6, Sección AP-N4-C2):**
* **Joaquín Andrés Soto Cifuentes:** Arquitectura PHP, Base de Datos Relacional (MariaDB 10.11) y Documental JSON, Motor de Plazos Legales (`fn_dias_habiles`, Ley N.° 20.584), Seguridad (Bcrypt, RBAC, CSRF, JWT HS256) y Pruebas Unitarias.
* **Rodrigo Gallardo:** Interfaz Ciudadana e Intranet (HTML5 + Tailwind CSS WCAG 2.1 AA), Integración API REST, Flujo de Mesón (42 s), Pruebas de Integración/Carga y Documentación.

---

## 1. Requisitos del Entorno
* **Sistema Operativo probado:** Windows 11 (x64)
* **PHP:** 8.2 o superior (probado en PHP 8.5.0) con extensiones `PDO`, `pdo_mysql`, `pdo_sqlite`, `openssl`, `mbstring`, `json`
* **Base de Datos Relacional:** **MariaDB 10.11.11 LTS** (también soporta `DB_DRIVER=sqlite` para ejecución sin servidor de BD y pruebas unitarias aisladas)
* **Composer:** 2.x (instala `phpunit/phpunit 11.5.58`)
* **Node.js:** 18+ (para pruebas HTTP de integración y carga concurrente)

---

## 2. Instalación y Puesta en Marcha Reproducible

```powershell
# 1. Ingresar al directorio del proyecto
cd dsm-oirs-app

# 2. Copiar archivo de configuración (definir DB_DRIVER=mysql y credenciales de su MariaDB local)
Copy-Item .env.example .env

# 3. Instalar dependencias de desarrollo (PHPUnit y autoload PSR-4)
composer install

# 4. Crear la base de datos en MariaDB 10.11
mariadb -u root -p -e "CREATE DATABASE IF NOT EXISTS dsm_oirs_db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"

# 5. Crear esquema relacional (6 tablas + CHECK/FK + fn_dias_habiles) y cargar datos iniciales
php database/seed.php

# 6. Iniciar el servidor web local en el puerto 8080
php -S 127.0.0.1:8080 -t public public/index.php
```

Abrir en el navegador: **http://127.0.0.1:8080/**

---

## 3. Credenciales Ficticias de Evaluación por Rol (RBAC)

| Usuario | Contraseña Demo | Rol RBAC | Alcance Permitido |
| :--- | :--- | :--- | :--- |
| `rodrigo.oirs` | `DemoLocal2026!` | `LOCAL_OIRS` | Bandeja, digitalización y cierre **exclusivo** de `CESFAM Las Colinas`. |
| `liset.comunal` | `DemoComunal2026!` | `COMUNAL_OIRS` | Bandeja global de los 6 establecimientos y Reporte Comparativo Comunal. |
| `direccion.plc` | `DemoDir2026!` | `DIRECCION` | Consulta gerencial de `CESFAM Padre Las Casas` (sin cierre operativo). |
| `admin.dsm` | `DemoAdmin2026!` | `ADMIN` | Acceso administrativo y supervisión de integridad SHA-256 de bitácora. |

---

## 4. Ejecución de Pruebas Automatizadas

```powershell
# Pruebas unitarias y de integridad de BD (PHPUnit 11.5.58)
vendor/bin/phpunit --testdox

# Con el servidor iniciado en http://127.0.0.1:8080:
node tests/Integration/run_integration_tests.mjs   # Integración, RBAC, CSRF, SQLi, XSS y JWT (9/9)
node tests/Load/load_test.mjs                    # Carga concurrente 50 usuarios simultáneos
php tests/audit_db_json.php                      # Auditoría directa MariaDB 10.11 + JSON SHA-256
```
