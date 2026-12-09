# Documento Maestro de Exposición y Defensa ante Comisión — ES4
## Sistema de Gestión de Satisfacción Usuaria, Requerimientos Ciudadanos (OIRS) y Portal Web Institucional — DSM Padre Las Casas

**Institución:** Instituto Profesional INACAP — Sede Temuco  
**Carrera:** Analista Programador | **Asignatura:** Proyecto Integrado (Sección AP-N4-C2)  
**Equipo (Grupo 6):** Joaquín Andrés Soto Cifuentes & Rodrigo Gallardo  
**Contraparte Institucional:** Departamento de Salud Municipal (DSM) de Padre Las Casas (*Liset Crisóstomo — Encargada Comunal OIRS* y *Jonathan Molina — Contraparte Técnica*)  
**Tiempo máximo oficial:** 20 minutos (planificado en **15–16 minutos** para dejar margen holgado a preguntas de comisión).

---

## 1. Ficha de Verdad Única (Alineación ES1 + ES2 + ES3 + Código Real)

Para evitar cualquier contradicción entre ambos expositores, estas son las **cifras y hechos exactos** verificados en el código y los informes:

| Tema | Dato oficial que ambos deben sostener |
| :--- | :--- |
| **Red de Salud (6 centros reales en BD)** | 1. CESFAM Padre Las Casas · 2. CESFAM Las Colinas · 3. CESFAM Pulmahue · 4. CESFAM Conunhuenu · 5. SAR Padre Las Casas · 6. Posta Rural San Ramón |
| **Marco Normativo Chileno** | **Ley N.° 20.584** (15 días hábiles perentorios OIRS) · **Ley N.° 19.628** y **Ley N.° 21.719** (protección y disociación de datos personales) · **Ley N.° 21.180** (transformación digital y notificación electrónica) · **WCAG 2.1 AA** (accesibilidad) |
| **Alcance y Exclusión Explícita** | **Sí incluye:** Portal WordPress (`salud.padrelascasas.cl`), Encuesta anónima JWT, Gestión OIRS multicanal (web + mesón papel), Semáforo 15 días hábiles, Dashboard comunal y Auditoría SHA-256. **Excluido formalmente:** Agendamiento médico / integración con **Rayen Salud** (sistema propietario sin API ni autorización técnica del proveedor) y desarrollo de CMS desde cero (restricción presupuestaria municipal: costo **$0** en licencias). |
| **Impacto Operativo Medido** | Digitalización en mesón reducida de **4 minutos (240 s)** a **42 segundos** (**-82,5%** de tiempo) al pasar de 22 campos a captura rápida de 3 campos esenciales. Llenado autónomo de encuesta móvil: **98%**. |
| **Pruebas Reales Verificadas** | **Unitarias (PHPUnit):** 20/20 pruebas (93 aserciones, incluyendo compatibilidad WordPress/AWS, secreto JWT obligatorio en producción, bloqueo de fecha simulada y enmascaramiento PII). **Integración y Seguridad OWASP:** 9/9 pruebas (CSRF, RBAC 403 cruzado, SQLi, XSS, JWT un solo uso, cierre y SHA-256). **Idempotencia concurrente:** 2 envíos simultáneos con misma `idempotency_key` → 1 folio único (`201` + `200 duplicado_evitado: true`). **Carga (50 usuarios simultáneos):** 50/50 HTTP 200 (100%), latencia P95 bajo 1 segundo (`801 ms` en MariaDB / `473–698 ms` en SQLite, umbral `< 2000 ms`). |
| **Metodología** | **Scrum Adaptado** (Sprint 0 + 3 Sprints de 2 semanas + tablero Kanban) porque permitió entregas incrementales validadas con Liset Crisóstomo y Jonathan Molina, incorporando mejoras reales en terreno (ej. bajar el mesón a 42 s y cambiar lenguaje técnico por lenguaje ciudadano). |

---

## 2. Cómo Cerrar las Observaciones de ES1 y ES2 (Clave para el 100%)

### Brechas técnicas de ES1/ES2 ya resueltas (mencionarlas proactivamente)
1. **ES1 (`1.1.3.7` / `1.1.3.9`):** En ES1 faltaba formalizar el requerimiento funcional de WordPress autónomo → En ES2 y ES4 quedó formalizado como **RF07 / EN-05** y materializado con el plugin nativo `dsm-oirs-plc` + shortcodes (`[dsm_oirs_portal]`) + auditoría automática de ediciones (`save_post` → SHA-256).
2. **ES2 (`2.1.4.9` — BD híbrida):** Faltaba evidencia ejecutable de JSON + integración → Hoy se demuestra en vivo con `encuestas_satisfaccion.json`, `bitacora_auditoria.json` y el script `php tests/audit_db_json.php` con cadena SHA-256 íntegra.
3. **ES2 (`2.1.5.12` — Programación segura):** Faltaba evidencia de ejecución de CSRF, RBAC, manejo de errores y JWT de un solo uso → Hoy está probado en vivo con `run_integration_tests.mjs` (9/9) + manejo global `HTTP 503 DB_UNAVAILABLE` + enmascaramiento de PII en consulta pública + anti-duplicado concurrente (`UNIQUE(idempotency_key)`).
4. **ES2 (`2.1.6.13` / `2.1.6.14` — Evidencia reproducible):** Todos los reportes son reproducibles en un comando (`phpunit`, `run_integration_tests.mjs`, `load_test.mjs`, `audit_db_json.php`).

### Coaching de Exposición Oral (Observaciones individuales de ES2)
- **Para Rodrigo (evitar la muletilla *«cómo se llama»* y reforzar precisión en defensa):**
  - Cuando busques un término técnico, haz una **pausa limpia de 1 segundo** en silencio en vez de decir *«cómo se llama»*. El silencio proyecta seguridad; la muletilla resta fluidez.
  - Ten a mano estas **8 palabras exactas** (evitan trabarse): *disociación criptográfica*, *token JWT efímero*, *llave de idempotencia (`idempotency_key`)*, *control RBAC en servidor*, *consultas preparadas PDO*, *semáforo de 15 días hábiles*, *cadena SHA-256* y *estándar WCAG 2.1 AA*.
  - En las preguntas de defensa, responde con estructura **3 pasos**: **(1) Respuesta directa** → **(2) Mecanismo técnico concreto** → **(3) Impacto en el negocio / ley**.
- **Para Joaquín (reducir lectura de apoyo):**
  - No leas las diapositivas. Usa máximo **3 ideas ancla por lámina** y mira a la comisión mientras explicas el *por qué* de cada decisión (despliegue, modelo híbrido, seguridad y mantención).

---

## 3. Estructura y Cronograma de la Exposición (16 minutos totales)

| Bloque | Duración | Slides / Pantalla | Expositor | Foco evaluativo |
| :--- | :---: | :--- | :--- | :--- |
| **1. Problemática y Solución** | **3.0 min** | Slides 1 – 3 | **Rodrigo** | Contexto DSM real, dolor del papel (240 s), Ley 20.584/19.628, alcance/exclusión Rayen y Portal WCAG AA. |
| **2. Arquitectura, BD y Seguridad** | **3.5 min** | Slides 4 – 7 | **Joaquín** | Despliegue UML, Persistencia híbrida 3FN + `idempotency_key` + JSON disociado, UC01–UC08 y OWASP Top 10. |
| **3. Demostración en Vivo** | **6.0 min** | Navegador (AWS Elastic IP o local `:8080` y `:8081`) | **Rodrigo (3 min) + Joaquín (3 min)** | Flujo ciudadano completo + Intranet RBAC + Cierre + Auditoría SHA-256 + Edición integral desde WordPress (`OIRS Salud PLC`). |
| **4. Resultados, Mantención y Cierre** | **3.5 min** | Slides 8 – 11 | **Joaquín (Slides 8–9) + Rodrigo (Slides 10–11)** | Evidencia cuantificable (-82,5%), pruebas automatizadas, Plan de Mantención ISO/IEC 14764 (20 pts) y conclusión. |

---

## 4. Guion Hablado Lámina por Lámina (Slides 1 a 11)

> **Regla de oro:** Las viñetas son **guías mentales para hablar con naturalidad**, no texto para leer palabra por palabra.

### Slide 1 — Portada (0:20 min · Rodrigo)
- **Qué decir:** Saludo formal a la comisión. Presentar el nombre del proyecto, la contraparte real (**Departamento de Salud Municipal de Padre Las Casas**, 6 establecimientos APS) y al equipo (Joaquín Soto y Rodrigo Gallardo).
- **Frase puente:** *"Hoy les presentaremos cómo resolvimos la brecha digital de atención ciudadana y satisfacción usuaria del DSM de Padre Las Casas, cumpliendo la normativa legal chilena con costo cero en licencias."*

### Slide 2 — 1. Diagnóstico y Problemática Detectada (1:20 min · Rodrigo)
- **3 ideas ancla:**
  1. **Operación manual fragmentada:** Reclamos, sugerencias y felicitaciones en papel/Excel por separado en los 6 centros; digitalizar o registrar un caso tomaba **4 minutos (240 s)** y las respuestas por carta certificada eran lentas y caras.
  2. **Riesgo legal real:** La **Ley N.° 20.584** exige responder en **15 días hábiles**; sin control centralizado el municipio arriesgaba vencimientos y sumarios de la Superintendencia de Salud.
  3. **Cero medición de satisfacción + web subutilizada:** No existía un instrumento anónimo para medir percepción usuaria, y el portal `salud.padrelascasas.cl` en WordPress no entregaba servicios interactivos.
- **Dato clave de contexto:** Mencionar que esto se levantó directamente con **Liset Crisóstomo** y **Jonathan Molina** (DSM), y que se excluyó explícitamente **Rayen Salud** por ser un sistema propietario sin API pública.

### Slide 3 — 2. Plan de Mejora y Solución Propuesta (1:20 min · Rodrigo)
- **3 ideas ancla:**
  1. **Portal Ciudadano accesible (WCAG 2.1 AA):** Lenguaje ciudadano claro (pensado para adultos mayores y sectores rurales como San Ramón), formulario OIRS con validación de RUN Módulo 11, consulta de seguimiento pública (con enmascaramiento de datos sensibles) y encuesta 100% anónima.
  2. **Intranet RBAC (4 roles / 6 establecimientos):** Aislamiento estricto por centro, captura rápida de mesón en **42 segundos** (3 campos clave), semáforo automático de 15 días hábiles y panel directivo comunal.
  3. **Integración sin fricción en WordPress (`dsm-oirs-plc`):** Respetamos el CMS municipal existente con costo **$0** en licencias, permitiendo autonomía editorial (RF07) y auditoría automática.

### Slide 4 — 3. Diseño Arquitectónico — Diagrama de Despliegue UML (0:55 min · Joaquín)
- **3 ideas ancla:**
  1. **Infraestructura Cloud AWS:** **1 instancia Amazon EC2** (Ubuntu + **Nginx** mismo origen sirviendo WordPress en `/` y App OIRS + API en `/oirs/` sobre PHP-FPM 8.x, tras Elastic IP) + Security Group web (`SG-WEB-OIRS`). *(TLS/HTTPS configurable con Certbot si se asocia dominio).*
  2. **Aislamiento de datos:** **1 instancia Amazon RDS (MariaDB)** sin acceso público (`Public access: No`, puerto `3306` abierto solo al Security Group `SG-WEB-OIRS`) + almacén documental **JSON** compartido localmente con bloqueo atómico `flock(LOCK_EX)`.
  3. **Tolerancia a fallos:** Timeout corto (`3 s`) y captura global de `PDOException` (`HTTP 503 DB_UNAVAILABLE`) sin filtrar trazas SQL, respaldado por Cola Offline en el navegador.

### Slide 5 — 4. Modelo de Datos — Persistencia Híbrida (DER) (1:00 min · Joaquín)
- **3 ideas ancla:**
  1. **Por qué híbrido:** Lo transaccional vive en **MariaDB 10.11 (3FN)** con integridad referencial (`wp_establecimientos`, `wp_feriados`, `wp_users`, `wp_roles_asignacion`, `wp_oirs_folios`, `notificaciones_log`) y función SQL `fn_dias_habiles()`.
  2. **Anti-duplicidad real:** Restricción `UNIQUE(idempotency_key)` en `wp_oirs_folios` + manejo de concurrencia en servidor (`SQLSTATE 23000` → devuelve el folio original con `HTTP 200` y `duplicado_evitado: true`).
  3. **Disociación estricta (Ley 19.628):** Las encuestas viven en `encuestas_satisfaccion.json` sin RUN, IP ni llave foránea; el único puente es un **JWT HS256 efímero de un solo uso** (`jti_hash`). La bitácora `bitacora_auditoria.json` encadena cada evento con **SHA-256** bajo bloqueo atómico `flock(LOCK_EX)`.

### Slide 6 — 5. Alcance Funcional — Casos de Uso UML (0:45 min · Joaquín)
- **3 ideas ancla:**
  1. **8 casos de uso (UC01 a UC08)** cubriendo todo el ciclo: ingreso web, encuesta anónima, digitalización de mesón, derivación, cierre formal con notificación, monitoreo local, reporte comunal y administración de cuentas/feriados.
  2. **Segregación RBAC en servidor:** Un `LOCAL_OIRS` solo opera su centro; `DIRECCION` solo consulta gerencialmente; `COMUNAL_OIRS` supervisa los 6 centros; `ADMIN` gestiona usuarios, roles y `wp_feriados`.

### Slide 7 — 6. Adherencia a Normativas, Ciberseguridad y Resiliencia (0:50 min · Joaquín)
- **3 ideas ancla:**
  1. **Cumplimiento legal en código:** Ley 20.584 (calendario `wp_feriados` parametrizable), Ley 19.628 (disociación + enmascaramiento de PII en consulta pública), Ley 21.180 (consentimiento explícito y registro de notificación digital).
  2. **Controles OWASP Top 10 verificados:** Consultas preparadas PDO (anti-SQLi), sanitización y escape (anti-XSS), tokens CSRF + cookies `HttpOnly` + `SameSite=Lax` + `Secure` dinámico bajo HTTPS + `Cache-Control: no-store` en API, CSP `frame-ancestors`, Bcrypt coste 12 con bloqueo tras 5 intentos fallidos, `DSM_JWT_SECRET` obligatorio en producción, endurecimiento Nginx/WordPress (`DISALLOW_FILE_EDIT`, bloqueo PHP en `uploads/` y `.env`) y bloqueo atómico `flock` en auditoría SHA-256.

---

## 5. Guion de Demostración en Vivo (6 minutos — Cero Errores)

### Checklist 5 minutos antes de entrar a la sala
1. Confirmar despliegue activo en **AWS** (`http://<TU_ELASTIC_IP>/`, `/oirs/` y `/oirs/api/health`), o en prueba local ejecutando `INICIAR_PRUEBA_COMPLETA_WP.bat` (levanta MariaDB `:3306`, App OIRS `:8080` y WordPress `:8081/wp-admin`; o `INICIAR_OIRS_RAPIDO.bat` solo para `:8080`).
2. Tener anotadas las **credenciales reales verificadas en `database/seed.php`**:
   - **Admin General:** `admin.dsm` / `DemoAdmin2026!`
   - **Encargado Comunal:** `liset.comunal` / `DemoComunal2026!`
   - **Encargado Local (CESFAM Las Colinas):** `rodrigo.oirs` / `DemoLocal2026!`
   - **Dirección:** `direccion.plc` / `DemoDir2026!`

### Parte 1 — Portal Ciudadano (3 min · Rodrigo)
1. **Inicio (`http://127.0.0.1:8080`):** Mostrar los 6 centros cargados dinámicamente desde la API y explicar el lenguaje ciudadano y contraste WCAG 2.1 AA.
2. **Ingreso OIRS:**
   - Probar un RUN inválido para mostrar validación **Módulo 11** en línea.
   - Hacer clic en **Limpiar** para mostrar el **modal accesible de confirmación** (sin `confirm()` nativo).
   - Usar **Cargar ejemplo** y enviar → mostrar el **comprobante oficial con folio único** (`PLC-OIRS-2026-...`), plazo calculado a 15 días hábiles, botón **Copiar código** e **Imprimir / PDF**.
3. **Seguimiento público:** Consultar el folio recién creado → destacar que el estado y semáforo son visibles, pero el **RUN aparece enmascarado** (`123****-5`) y **no se expone el correo electrónico** (protección de PII, Ley 19.628).
4. **Encuesta Anónima:** Ir a **Evaluar Atención** → enviar una evaluación → mostrar el mensaje amigable de agradecimiento explicando que se validó con **JWT efímero de un solo uso** y se guardó en JSON sin RUN ni IP.

### Parte 2 — Intranet RBAC, Auditoría y WordPress (3 min · Joaquín)
1. **Login como `admin.dsm` / `DemoAdmin2026!`:**
   - Mostrar las **5 tarjetas KPI** (incluyendo folios vencidos en rojo) y el filtro por los **6 establecimientos**.
   - Cambiar el estado de un folio desde el **selector rápido inline** (`PENDIENTE` → `EN_PROCESO`) y mostrar el **Modal de Cierre Formal** con resolución y registro de notificación.
2. **Logs / Auditoría:** Abrir la pestaña de Auditoría → mostrar la columna **«Desde dónde (Origen / IP / Navegador)»**, el registro del cambio recién hecho (`antes` / `despues`) y la insignia **Cadena SHA-256 Íntegra**.
3. **Administración y Feriados (UC08):** Mostrar el mantenedor de usuarios/roles, cambio/restablecimiento de clave y el CRUD de **Feriados (`wp_feriados`)** (clave para la vigencia a largo plazo del Plan de Mantención).
4. **Prueba rápida de aislamiento RBAC (si da el tiempo):** Mencionar (o mostrar) que al entrar como `rodrigo.oirs` (`DemoLocal2026!`) la bandeja se filtra automáticamente solo a **CESFAM Las Colinas** y el servidor devuelve `HTTP 403` ante cualquier intento de operar otro centro.
5. **Edición total desde WordPress (`/wp-admin`):** Mostrar el menú **OIRS Salud PLC** (8 pestañas: *Dashboard y Casos*, *Digitalizar Mesón*, *Establecimientos*, *Personalización Portal*, *Feriados*, *Usuarios y Roles*, *Parámetros Globales* y *Auditoría SHA-256*) leyendo los mismos datos en RDS/MariaDB, editando textos/centros/casos sin tocar código y escribiendo en la misma cadena SHA-256.

> **Plan B de contingencia (si algo falla en la sala):** Si WordPress no responde o falla la red hacia AWS, levantar localmente `INICIAR_PRUEBA_COMPLETA_WP.bat` (o `INICIAR_OIRS_RAPIDO.bat` en `:8080`, 100% autónomo) y exhibir la Cola Offline más los reportes reales en `dsm-oirs-app/tests/reports/` o `php tests/audit_db_json.php`.

---

## 6. Cierre de Slides (Slides 8 a 11 — 3.5 minutos)

### Slide 8 — 7. Resultados Cuantificables (0:50 min · Joaquín)
- **Qué destacar:** Reducción de **240 s → 42 s (-82,5%)** en mesón, **100%** de trazabilidad con folio único, **0** fugas de identidad en encuestas y **$0** en costos de licenciamiento.

### Slide 9 — 8. Resultados de Pruebas Automatizadas y Carga (0:50 min · Joaquín)
- **Qué destacar:**
  - **Unitarias (PHPUnit):** 20/20 (93 aserciones) validando Módulo 11, feriados 12 oct / Fiestas Patrias, semáforo en frontera, Bcrypt coste 12, compatibilidad WordPress `$wp`, `APP_ENV=production`, enmascaramiento PII, centros activos y SHA-256.
  - **Integración y Seguridad OWASP:** 9/9 aprobadas + prueba de **idempotencia concurrente** (2 envíos simultáneos = 1 solo folio) + enmascaramiento de PII.
  - **Carga (50 usuarios concurrentes):** 50/50 `HTTP 200`, P95 bajo 1 segundo (`801 ms` en MariaDB / `473–698 ms` en SQLite, holgadamente bajo el umbral de `2000 ms`).

### Slide 10 — 9. Propuesta de Plan de Mantención Proactivo — 20 pts (1:00 min · Rodrigo)
- **Por qué es clave:** Este criterio pesa **20 puntos**; mostrar dominio concreto de los **4 pilares ISO/IEC 14764**:
  1. **Preventiva (Diaria/Semanal):** Respaldos `mysqldump` cifrados con **GPG** diarios a las `03:00` con retención de 30 días, ensayo mensual de restauración en staging, monitoreo de disponibilidad y verificación periódica de integridad SHA-256.
  2. **Correctiva (SLA P1–P4):** Incidentes críticos P1 (caída BD o acceso) con respuesta ≤ 15 min y resolución ≤ 2 h; P2–P4 escalonados según impacto operativo.
  3. **Adaptativa (Anual / Semestral):** Actualización en 5 minutos del calendario legal en `wp_feriados` cada diciembre (sin tocar código), rotación semestral de `DSM_JWT_SECRET` y parches periódicos de PHP, MariaDB y WordPress.
  4. **Evolutiva / Escalabilidad (24 meses):** Preparado para pasar de 6 centros a red provincial, migrar a réplica de lectura MariaDB, habilitar ClaveÚnica / DocDigital o activar modo PWA offline en postas rurales.

### Slide 11 — 10. Conclusiones (0:40 min · Rodrigo)
- **Cierre potente:** Cumplimos los 3 ejes comprometidos con el DSM de Padre Las Casas (portal institucional, satisfacción anónima y gestión OIRS trazable), resolvimos los desafíos técnicos más complejos (disociación criptográfica, plazos hábiles legales, idempotencia concurrente e integración sin tocar el core de WordPress) y dejamos una solución auditable, ética, mantenible y lista para aportar valor público real a la comunidad.

---

## 7. Banco de 12 Preguntas Difíciles de Comisión y Respuestas Modelo

1. **¿Por qué usaron persistencia híbrida (MariaDB + JSON) y no todo en MariaDB?**
   - *Respuesta:* Por cumplimiento normativo y auditoría forense. Los folios OIRS requieren integridad referencial ACID, claves foráneas y cálculo SQL de días hábiles (`fn_dias_habiles()`), por lo que van en MariaDB. En cambio, las encuestas se disocian físicamente en `encuestas_satisfaccion.json` sin RUN ni IP para cumplir la Ley N.° 19.628, y `bitacora_auditoria.json` mantiene una cadena SHA-256 independiente del motor SQL para que ni siquiera un DBA pueda alterar registros sin romper la integridad.

2. **¿Cómo evitan duplicados en la base de datos si el ciudadano hace doble clic o si dos peticiones llegan al mismo tiempo?**
   - *Respuesta:* Aplicamos defensa en tres capas: (1) en el frontend bloqueamos el botón durante el envío y generamos un UUID v4 (`idempotency_key`) persistido en Cola Offline si cae la red; (2) en la base de datos `wp_oirs_folios` tiene una restricción `UNIQUE(idempotency_key)`; y (3) en el backend, además de verificar previamente la llave, capturamos cualquier violación de unicidad concurrente (`SQLSTATE 23000`) y devolvemos el folio original con `HTTP 200` y `duplicado_evitado: true` — tanto en canal Web como en Mesón Papel.

3. **¿Qué pasa si un desconocido consulta `GET /api/oirs/consulta` con el RUT de otra persona? ¿No filtran datos privados?**
   - *Respuesta:* No. Aplicamos el principio de minimización de datos de la Ley N.° 19.628: el endpoint público omite `email_solicitante`, `run_afectado`, `nombres_afectado` e `idempotency_key`, y enmascara el RUT del solicitante (por ejemplo `123****-5`), exponiendo únicamente el estado de tramitación, establecimiento y semáforo legal.

4. **¿Qué ocurre si dos funcionarios escriben al mismo tiempo en la bitácora JSON? ¿No se corrompe la cadena SHA-256?**
   - *Respuesta:* No, porque `JsonStoreService::registrarAuditoria()` y el plugin de WordPress utilizan bloqueo exclusivo atómico (`fopen('c+')` + `flock($fp, LOCK_EX)`) cubriendo todo el ciclo lectura → cálculo de `hash_anterior` → escritura → `fflush`, evitando condiciones de carrera.

5. **¿Cómo garantizan que un funcionario de un CESFAM no vea ni cierre reclamos de otro establecimiento?**
   - *Respuesta:* Con control RBAC estricto en servidor (`RbacService` + `OirsController`), nunca solo ocultando botones en el frontend. Cada sesión guarda el rol y el `id_establecimiento`; al listar la bandeja se fuerza `WHERE id_establecimiento = :est` y al derivar, cambiar estado o cerrar un folio de otro centro el backend responde `HTTP 403` y registra el evento `RBAC_VIOLACION_403` en auditoría.

6. **¿Qué pasa si se cae la base de datos MariaDB en plena atención de mesón?**
   - *Respuesta:* El front-controller y el controlador capturan globalmente `PDOException` (con timeout corto de `3 s`) y devuelven `HTTP 503` controlado (`DB_UNAVAILABLE`) sin filtrar jamás trazas ni credenciales SQL. En pantalla se muestra un aviso claro con reintento y los envíos nuevos se respaldan en la Cola Offline (`localStorage`) para sincronizarse al volver el servicio.

7. **¿Por qué eligieron PHP nativo con PDO y no Laravel o Node.js?**
   - *Respuesta:* Por alineación con la infraestructura real del municipio: el DSM ya opera WordPress sobre PHP + MariaDB con presupuesto `$0` en licencias. PHP 8.x nativo con PSR-4, MVC limpio y PDO nos dio despliegue sin fricción junto al plugin `dsm-oirs-plc`, menor superficie de dependencias vulnerables y latencia P95 bajo 1 segundo con 50 usuarios concurrentes.

8. **¿Por qué excluyeron la integración con Rayen Salud?**
   - *Respuesta:* Por factibilidad técnica y gestión responsable del alcance. Rayen es un sistema clínico propietario sin API pública ni autorización del proveedor para leer o escribir sus bases de datos; forzar una integración no soportada pondría en riesgo la continuidad clínica del CESFAM.

9. **¿Por qué eligieron Scrum Adaptado y cómo impactó realmente al cliente?**
   - *Respuesta:* Porque la contraparte (Liset Crisóstomo y Jonathan Molina) necesitaba ver avances tangibles cada 2 semanas. Gracias a esas revisiones de sprint detectamos en terreno que digitalizar 22 campos en mesón tomaba 4 minutos y lo redujimos a 3 campos (42 segundos), además de reemplazar jerga legal por lenguaje ciudadano comprensible para adultos mayores.

10. **¿Cómo se mantiene vigente el sistema en 2 años si cambian los feriados, suben los usuarios o hay vulnerabilidades?**
    - *Respuesta:* Está cubierto por el Plan de Mantención ISO/IEC 14764: los feriados viven en la tabla `wp_feriados` con CRUD web en Admin (UC08), los respaldos `mysqldump` cifrados con GPG corren a diario con prueba mensual de restauración, `DSM_JWT_SECRET` se exige obligatoriamente en producción y se rota semestralmente, y la arquitectura soporta escalar a réplica de lectura MariaDB o integración con ClaveÚnica sin reescribir el núcleo.

11. **¿Cómo evitan que alguien reutilice un enlace de encuesta para inflar o sabotear las calificaciones de un CESFAM?**
    - *Respuesta:* Cada encuesta requiere un token **JWT HS256** efímero (expira en 72 h) con un identificador único `jti`. Al recibir la respuesta, el backend verifica la firma con `hash_equals`, calcula el hash SHA-256 del `jti` y lo quema atómicamente en `jti_consumidos.json`. Cualquier segundo intento con el mismo token es rechazado con `HTTP 409 (token_consumido)`.

12. **¿Cuál es el impacto ético y profesional más relevante de su solución?**
    - *Respuesta:* Proteger a pacientes en situación de vulnerabilidad social y ruralidad: el anonimato criptográfico en las encuestas elimina el temor a represalias en futuras atenciones médicas, la accesibilidad WCAG 2.1 AA incluye a adultos mayores, y la auditoría inmutable SHA-256 garantiza transparencia ante la Superintendencia de Salud impidiendo alterar plazos vencidos.

13. **¿Por qué desplegaron en 1 instancia EC2 + 1 RDS y no en 2 instancias EC2 (ni S3)?**
    - *Respuesta:* Siguiendo exactamente la guía técnica del docente: 1 EC2 con Nginx como proxy inverso publica WordPress (`/`) y la App OIRS (`/oirs/`) bajo el **mismo origen**, eliminando errores CORS, manteniendo cookies `SameSite=Lax` compatibles con el `iframe` y compartiendo directamente `storage/json/` (bitácora SHA-256 y configuración del portal) sin costos ni complejidad de EFS. Solo 1 RDS MariaDB privada (aislada tras Security Group `SG-RDS-OIRS`) centraliza la base relacional, y no agregamos S3 porque los comprobantes se imprimen en navegador y los CSV se generan en cliente (se reservan como evolución futura si se adjuntan archivos pesados).
