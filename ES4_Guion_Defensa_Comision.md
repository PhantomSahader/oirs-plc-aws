# Guion de Exposición Oral, Demo en Vivo y Defensa ante Comisión (ES4)

**Proyecto:** Sistema de Gestión de Satisfacción Usuaria, Requerimientos Ciudadanos (OIRS) y Portal Web — DSM Padre Las Casas  
**Equipo (Grupo 6):** Joaquín Andrés Soto Cifuentes & Rodrigo Gallardo  
**Objetivo:** Asegurar *Destacado* en `4.1.2.2` (Demo 20 pts), `4.1.2.3` (Normativas 10 pts), `4.1.3.7` (Exposición 10 pts) y `4.1.3.8` (Defensa 10 pts).

---

## 1. Estructura Sugerida de la Exposición (12 – 15 minutos)

| Bloque | Tiempo | Diapositivas / Entorno | Expositor sugerido | Qué destacar ante la comisión |
| :--- | :---: | :--- | :--- | :--- |
| **1. Diagnóstico y Solución** | 2.5 min | Slides 1 – 3 | Integrante 1 | 6 CESFAMs reales, problema del papel (4 min por ingreso), riesgo Ley 20.584 (15 días hábiles), privacidad Ley 19.628 y costo $0 en licencias. |
| **2. Arquitectura, BD y Seguridad** | 3.0 min | Slides 4 – 7 | Integrante 2 | Despliegue UML (Nginx TLS 1.3 → PHP → MariaDB `:3306` aislado), DER 3FN + `UNIQUE(idempotency_key)`, JSON disociado, SHA-256 y OWASP Top 10. |
| **3. Demo en Vivo (20 pts)** | 4.5 min | `127.0.0.1:8080` y `:8081` | Ambos | Flujo completo sin errores (ver guion de demo abajo). |
| **4. Resultados y Plan de Mantención (20 pts)** | 3.0 min | Slides 8 – 11 | Ambos | Reducción 82.5% tiempo (240 s → 42 s), PHPUnit 14/14, Integración 9/9, Carga 50/50 (P95 872 ms) y Plan de Mantención ISO/IEC 14764 (SLA, respaldos GPG, `wp_feriados`, escalabilidad). |

---

## 2. Ruta de la Demostración en Vivo (5 minutos — Cero Errores)

> **Antes de entrar a la sala**, verificar que estén levantados los 3 servicios locales:
> - **MariaDB 10.11** (`127.0.0.1:3306`)
> - **App OIRS Autónoma:** `http://127.0.0.1:8080`
> - **Portal WordPress:** `http://127.0.0.1:8081/wp-admin` (usuario `admin.dsm` / clave `DemoAdmin2026!`)

1. **Portal Ciudadano (`http://127.0.0.1:8080`):**
   - Mostrar validación inline de RUN (Módulo 11) y hacer clic en **Limpiar** para mostrar el **modal accesible de confirmación** (sin `confirm()` nativo).
   - Usar **Cargar ejemplo** y enviar una OIRS → mostrar el **comprobante con folio único**, botón **Copiar código** e **Imprimir / PDF**.
   - Ir a **Evaluar Atención** → enviar encuesta y mostrar el **mensaje amigable de agradecimiento** (sin mostrar JSON crudo) explicando que se guarda sin RUN ni IP (Ley 19.628).
2. **Intranet de Funcionarios (`http://127.0.0.1:8080` → Acceso Funcionarios):**
   - Entrar como `admin.dsm` / `DemoAdmin2026!` → mostrar las **5 tarjetas KPI** (incluyendo causa vencida `PLC-OIRS-2026-000105` en rojo) y el filtro por cualquiera de los **6 CESFAMs**.
   - Cambiar el estado de un folio directamente desde el **selector inline** en la bandeja (`PENDIENTE` → `EN_PROCESO`) y mostrar el **Modal de Cierre**.
   - Abrir la pestaña **Logs / Auditoría** y destacar la columna **"Desde dónde (Origen / IP)"** + cadena **SHA-256 íntegra**.
   - Abrir la pestaña **Administración y Roles**: mostrar la **botonera rápida**, el mantenedor de **Feriados (`wp_feriados`)** y el botón de **Cambiar Contraseña / Restablecer Clave**.
3. **Integración WordPress (`http://127.0.0.1:8081/wp-admin`):**
   - Abrir el menú **OIRS Salud PLC** en `wp-admin` para demostrar que el plugin propio `dsm-oirs-plc` lee los mismos folios desde MariaDB 10.11 y escribe en la misma cadena SHA-256.

---

## 3. Banco de Preguntas Críticas de Comisión y Respuestas Técnicas (`4.1.3.8`)

1. **¿Por qué usaron persistencia híbrida (MariaDB + JSON) y no todo en MariaDB?**
   - *Respuesta:* Por cumplimiento normativo y auditoría forense. Los folios OIRS requieren integridad referencial ACID, llaves foráneas y cálculo SQL de días hábiles (`fn_dias_habiles()`), por lo que viven en MariaDB 10.11. En cambio, las encuestas anónimas se disocian físicamente en `encuestas_satisfaccion.json` sin RUN ni IP para cumplir estrictamente la Ley N° 19.628, y `bitacora_auditoria.json` implementa una cadena hash SHA-256 independiente del motor SQL para impedir que un DBA altere registros sin romper la cadena.

2. **¿Cómo evitan que se dupliquen solicitudes si el vecino hace doble clic o si vuelve el internet tras un corte?**
   - *Respuesta:* Aplicamos defensa en dos capas: en el frontend bloqueamos el botón durante el envío (`setBusySubmit`) y generamos un UUID v4 (`idempotency_key`) que se guarda en la Cola Offline (`localStorage`) si falla la red o responde `HTTP 503`; en la base de datos MariaDB agregamos una restricción `UNIQUE(idempotency_key)` en `wp_oirs_folios`. Si llega un reintento con la misma llave, el backend detecta la coincidencia y devuelve el folio original (`HTTP 200`, `duplicado_evitado: true`) sin crear duplicados.

3. **¿Qué pasa si se cae la base de datos MariaDB en plena atención de mesón?**
   - *Respuesta:* El front-controller y el controlador capturan globalmente cualquier `PDOException` con timeout corto (`3 s`) y devuelven un `HTTP 503` controlado (`DB_UNAVAILABLE`) sin filtrar jamás trazas ni credenciales SQL. En el navegador aparece un banner claro con botón *Reintentar ahora* y cualquier envío nuevo se respalda automáticamente en la Cola Offline local para sincronizarse en cuanto vuelva el servicio.

4. **¿Cómo aseguran que un funcionario de un CESFAM no vea reclamos de otro centro?**
   - *Respuesta:* Mediante control RBAC aplicado estrictamente en el servidor (`AuthService` + `OirsController`), no solo ocultando botones en el frontend. Cada token JWT incluye el `rol_oirs` y el `establecimiento_id`; cuando un Encargado Local o Delegado consulta la bandeja o intenta cerrar un folio, el backend fuerza la cláusula `WHERE establecimiento_id = ?` y rechaza con `HTTP 403` cualquier intento de acceso cruzado.

5. **¿Cómo se mantiene vigente el sistema en 2 o 3 años si cambian los feriados o las claves?**
   - *Respuesta:* Está cubierto en nuestro Plan de Mantención proactivo: los feriados legales no están en código duro sino en la tabla `wp_feriados` con CRUD web en el panel Admin (UC08), por lo que el Encargado Comunal actualiza el calendario cada diciembre en 5 minutos. Además, el plan contempla respaldos `mysqldump` cifrados con GPG diarios a las 03:00, pruebas mensuales de restauración en staging, rotación semestral de `DSM_JWT_SECRET` y parches periódicos de PHP, MariaDB y WordPress con costo $0 en licencias.

6. **¿Por qué PHP nativo con PDO y no un framework pesado como Laravel?**
   - *Respuesta:* Porque la contraparte municipal opera un portal institucional en WordPress (PHP + MariaDB). Usar PHP 8.x nativo con arquitectura MVC/Servicios limpia permite cero fricción de despliegue en el mismo servidor VPS municipal, latencia P95 de `872 ms` bajo 50 usuarios concurrentes, total compatibilidad con el plugin `dsm-oirs-plc` y menor superficie de dependencias externas vulnerables que mantener.
