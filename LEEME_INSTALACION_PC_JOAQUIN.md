# Guía de Instalación y Arranque en Windows — Sistema OIRS DSM Padre Las Casas (ES4)

Esta guía está pensada para que puedas levantar el proyecto en tu PC en **menos de 2 minutos**, evitando los errores típicos de rutas, puertos y base de datos.

---

## 1. Requerimientos Mínimos en tu PC (Windows)

Solo necesitas **UNA** de estas dos opciones instaladas para tener **PHP 8.1 o superior**:

1. **Opción más fácil (Recomendada): XAMPP para Windows (PHP 8.2+)**
   - Descargar gratis desde: https://www.apachefriends.org/es/index.html
   - Instalar en la ruta por defecto `C:\xampp` (esto ya trae PHP + MariaDB/MySQL incluidos).
2. **Opción liviana (solo PHP):** Laragon (`C:\laragon`) o Laravel Herd Lite.

> **Importante:** Antes de ejecutar nada, **descomprime todo el archivo `.zip`** en una carpeta normal (por ejemplo `C:\OIRS_PLC\`). **No** ejecutes los archivos desde dentro del `.zip`.

---

## 2. Opción A — Arranque Rápido en 1 Clic (Modo SQLite — Sin configurar MariaDB)

Ideal para ensayar la presentación y probar **100% de las pantallas y funciones** al instante:

1. Entra a la carpeta donde descomprimiste el paquete.
2. Haz **doble clic** en **`INICIAR_OIRS_RAPIDO.bat`**.
3. El script hará todo automáticamente:
   - Busca `php.exe` en tu PC (PATH, XAMPP, Laragon o Herd).
   - Crea tu archivo local `dsm-oirs-app\.env` con una llave `DSM_JWT_SECRET` segura.
   - Crea y siembra la base de datos SQLite (`database/seed.php`) con los **6 CESFAMs**, las **9 cuentas de prueba** y folios de ejemplo.
   - Abre automáticamente tu navegador en **`http://127.0.0.1:8080`**.
4. **No cierres la ventana negra** mientras uses el sistema (para detenerlo presiona `Ctrl + C`).

---

## 3. Opción B — Modo Completo con MariaDB / MySQL (XAMPP)

Si quieres correrlo conectado al motor **MariaDB/MySQL** de XAMPP (igual que en producción):

1. Abre **XAMPP Control Panel** y presiona **Start** en **MySQL**.
2. Abre **phpMyAdmin** (`http://localhost/phpmyadmin`), crea una base de datos llamada **`dsm_oirs_db`** (cotejamiento `utf8mb4_unicode_ci`).
3. En phpMyAdmin, entra a `dsm_oirs_db` → pestaña **Importar** → selecciona `dsm-oirs-app\database\schema_mariadb.sql` → presiona **Importar**.
4. Abre `dsm-oirs-app\.env` (si no existe, copia `.env.example` y renómbralo a `.env`) y deja estas líneas:
   ```env
   DB_DRIVER=mysql
   DB_HOST=127.0.0.1
   DB_PORT=3306
   DB_NAME=dsm_oirs_db
   DB_USER=root
   DB_PASS=
   DSM_JWT_SECRET=MiClaveSecretaLocalParaComisionES4PadreLasCasas2026
   DSM_JSON_STORAGE_DIR=storage/json
   ```
   *(En XAMPP por defecto el usuario es `root` sin contraseña).*
5. Abre PowerShell dentro de `dsm-oirs-app` y ejecuta:
   ```powershell
   C:\xampp\php\php.exe database/seed.php
   C:\xampp\php\php.exe -S 127.0.0.1:8080 -t public public/index.php
   ```
6. Abre `http://127.0.0.1:8080` en tu navegador.

---

## 4. Opción C (Opcional) — Plugin en WordPress

El plugin nativo está incluido en `dsm-oirs-app\wordpress-plugin\dsm-oirs-plc\`.
1. Si tienes WordPress local (ej. en `C:\xampp\htdocs\wordpress`), copia la carpeta `dsm-oirs-plc` dentro de `wp-content\plugins\`.
2. Entra a `wp-admin` → **Plugins** → activa **DSM OIRS Padre Las Casas**.
3. Aparecerá el menú **OIRS Salud PLC** en la barra izquierda y podrás insertar el portal ciudadano en cualquier página con el shortcode `[dsm_oirs_portal]`.

---

## 5. Cuentas de Prueba Incluidas (6 Establecimientos + Roles Institucionales)

| Usuario | Contraseña | Rol | Establecimiento |
| :--- | :--- | :--- | :--- |
| `admin.dsm` | `DemoAdmin2026!` | Administrador General | Todos (Acceso total + Feriados + Centros + Portal + Logs) |
| `direccion.plc` | `DemoDir2026!` | Dirección (Solo Lectura) | CESFAM Padre Las Casas |
| `liset.comunal` | `DemoComunal2026!` | Encargado Comunal OIRS | Todos (6 Establecimientos) |
| `rodrigo.oirs` | `DemoLocal2026!` | Encargado Local OIRS | CESFAM Las Colinas |
| `carlos.plc` | `DemoPlc2026!` | Encargado Local OIRS | CESFAM Padre Las Casas |
| `paula.pulmahue` | `DemoPulmahue2026!` | Encargado Local OIRS | CESFAM Pulmahue |
| `diego.conunhuenu` | `DemoConun2026!` | Encargado Local OIRS | CESFAM Conunhuenu |
| `sofia.sar` | `DemoSar2026!` | Encargado Local OIRS | SAR Padre Las Casas |
| `mateo.sanramon` | `DemoRural2026!` | Encargado Local OIRS | Posta Rural San Ramón |

---

## 6. Solución Rápida a Errores Comunes en Windows

- **"No se encontró php.exe":** Instala XAMPP en `C:\xampp` y vuelve a hacer doble clic en `INICIAR_OIRS_RAPIDO.bat`.
- **"Windows protegió su PC" (SmartScreen):** Haz clic en **Más información** → **Ejecutar de todas formas** (es un script local de texto plano).
- **"Puerto 8080 en uso":** Cierra cualquier otra ventana negra de PHP abierta o edita el puerto `8080` por `8090` en `INICIAR_OIRS_RAPIDO.ps1`.
- **"Error PDO SQLite driver not found" en XAMPP:** Abre `C:\xampp\php\php.ini`, busca `;extension=pdo_sqlite` y `;extension=sqlite3`, quítales el punto y coma `;` del inicio, guarda y vuelve a abrir `INICIAR_OIRS_RAPIDO.bat`.
- **"Error 503 Base de datos no disponible":** Si elegiste Modo MariaDB (`DB_DRIVER=mysql`), verifica en XAMPP que **MySQL** esté en verde (Running).

---

## 7. Archivos de la Evaluación Sumativa 4 (ES4) Incluidos en este Paquete

- **`ES4_Informe_Comision_OIRS_PLC.docx`** — Informe Ejecutivo Técnico para Comisión (con diagramas UML, DER y Plan de Mantención de 20 pts).
- **`ES4_Manual_Vistas_OIRS_PLC.docx`** — Manual de Vistas con 12 interfaces reales del sistema.
- **`ES4_Presentacion_Comision_OIRS_PLC.pptx`** — Presentación PowerPoint (11 diapositivas listas para exponer).
- **`ES4_Guion_Defensa_Comision.md`** — Guion oral, reparto de tiempos, ruta de demo en vivo y preguntas de comisión.
