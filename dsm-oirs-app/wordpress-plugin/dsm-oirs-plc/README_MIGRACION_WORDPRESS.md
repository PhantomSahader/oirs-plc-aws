# Guía de Migración, Registro de Usuarios y Control de Cambios en WordPress 6.x

Este directorio contiene el plugin puente **`DSM OIRS Padre Las Casas`** (`dsm-oirs-plc.php`), diseñado para integrar sin reescritura nuestro núcleo PHP 8 + MariaDB 10.11 (`dsm-oirs-app/`) dentro del ecosistema oficial **WordPress 6.x** comprometido para el Departamento de Salud Municipal (DSM) de Padre Las Casas (`salud.padrelascasas.cl`).

---

## 1. ¿Por qué la migración es directa y sin fricción?

Desde el diseño de la Evaluación Sumativa 2 y la implementación en MariaDB 10.11 (`dsm_oirs_db`), todas las tablas relacionales ya respetan la convención de prefijo estándar **`wp_`**:
* `wp_users` (cuentas de funcionarios)
* `wp_establecimientos` (catálogo de CESFAM, SAR y Posta Rural)
* `wp_feriados` (calendario legal 2026 + función `fn_dias_habiles`)
* `wp_roles_asignacion` (control territorial RBAC por centro)
* `wp_oirs_folios` (expedientes y semáforo de 15 días hábiles)
* `notificaciones_log` (trazabilidad de correos PDF)

---

## 2. Pasos de Migración a Producción en WordPress

1. **Respaldar e importar la base de datos MariaDB:**
   ```bash
   mariadb-dump -u root -p dsm_oirs_db wp_establecimientos wp_feriados wp_roles_asignacion wp_oirs_folios notificaciones_log --routines > migracion_oirs_plc.sql
   mariadb -u wp_user -p wordpress_salud_plc < migracion_oirs_plc.sql
   ```
2. **Publicar el núcleo API y el plugin en el servidor WordPress:**
   * Copiar la carpeta `dsm-oirs-app/wordpress-plugin/dsm-oirs-plc/` dentro de `wp-content/plugins/dsm-oirs-plc/`.
   * Configurar en `.env` las mismas credenciales de base de datos que usa `wp-config.php` (`DB_NAME`, `DB_USER`, `DB_PASSWORD`, `DB_HOST`).
3. **Activar el plugin en `wp-admin`:**
   * Ingresar a **WordPress → Plugins → Plugins instalados → Activar "DSM OIRS Padre Las Casas"**.
   * Al activarse, el plugin registra automáticamente los 3 roles institucionales (`local_oirs`, `comunal_oirs`, `direccion_cesfam`) y deja traza `WP_PLUGIN_ACTIVADO` en `bitacora_auditoria.json`.
4. **Incrustar el portal en páginas de WordPress sin tocar código:**
   * Crear las páginas institucionales en Gutenberg o Elementor y pegar el shortcode correspondiente:
     * `[dsm_oirs_portal]` — Portal completo
     * `[dsm_oirs_formulario]` — Formulario OIRS
     * `[dsm_oirs_encuesta]` — Encuesta Anónima
     * `[dsm_oirs_seguimiento]` — Seguimiento de Folio

---

## 3. Cómo Registrar Nuevos Usuarios en WordPress (con RBAC automático)

1. El administrador TI o Dirección Comunal entra a **`wp-admin → Usuarios → Añadir nuevo`**.
2. Completa nombre de usuario, correo institucional `@padrelascasas.cl` y selecciona el rol de WordPress:
   * **Encargado OIRS Local (CESFAM)** (`local_oirs`)
   * **Dirección Comunal DSM OIRS** (`comunal_oirs`)
   * **Dirección de Establecimiento** (`direccion_cesfam`)
3. En la sección **Asignación Territorial DSM Padre Las Casas** (agregada por el plugin), selecciona el centro de salud (ej. *CESFAM Las Colinas*).
4. Al hacer clic en **Añadir nuevo usuario**, el hook `user_register` del plugin:
   * Sincroniza automáticamente la fila en **`wp_roles_asignacion`**.
   * Registra el evento **`WP_USUARIO_REGISTRADO`** en la cadena criptográfica `bitacora_auditoria.json`.

---

## 4. Cómo Ver y Auditar los Cambios que Hagan en WordPress

Cuando un funcionario o comunicador del DSM modifica contenido en WordPress (horarios de atención de CESFAM, campañas de vacunación, noticias o páginas OIRS):
* **Revisiones nativas de WordPress:** Permiten comparar versiones anteriores y revertir cualquier error editorial en un clic.
* **Auditoría inmutable del plugin (`save_post`):** Cada publicación o edición genera automáticamente un registro **`WP_CAMBIO_CONTENIDO`** con fecha UTC, usuario editor, título de la página y hash **SHA-256** encadenado en `bitacora_auditoria.json`.
* **Panel de control en `wp-admin → OIRS Salud PLC`:** Muestra en tiempo real los folios totales/cerrados de MariaDB y la tabla con los últimos 10 cambios realizados tanto en WordPress como en la Intranet OIRS.
