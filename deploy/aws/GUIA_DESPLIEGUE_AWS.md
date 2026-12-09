# Guía Paso a Paso de Despliegue en AWS (EC2 + RDS + Elastic IP + Security Groups)

Esta guía sigue exactamente la arquitectura sugerida para la defensa ante comisión: **1 instancia Amazon EC2** (WordPress + App OIRS tras Nginx) + **1 base de datos Amazon RDS (MariaDB)** + **Elastic IP** + **Security Groups aislados**.

---

## 1. Arquitectura en AWS (¿1 o 2 instancias EC2?)

- **¿Por qué 1 instancia Amazon EC2 + 1 Amazon RDS (y no 2 EC2)?**
  - Siguiendo la guía del docente (*"no necesariamente deben ser 2 instancias; pueden alojar frontend y backend en una misma instancia EC2"*), esta arquitectura es la óptima para OIRS + WordPress por 4 razones técnicas:
    1. **Mismo origen sin errores CORS:** Nginx publica WordPress en `/` y la app OIRS + API REST en `/oirs/` bajo la misma IP/URL, permitiendo sesiones y embebido en `iframe` (`SameSite=Lax`) sin conflictos cross-domain.
    2. **Estado JSON compartido en disco:** WordPress (`dsm-oirs-plc`) y la app OIRS leen y escriben el mismo directorio `dsm-oirs-app/storage/json/` (`portal_config.json`, `config_global.json`, `bitacora_auditoria.json`) con bloqueo atómico `flock(LOCK_EX)`. Con 2 EC2 separadas se requeriría EFS/S3 adicional solo para sincronizar esos archivos.
    3. **Menor costo y créditos AWS Academy:** 1 EC2 + 1 RDS mantiene el despliegue simple, económico y dentro de capa gratuita/académica.
    4. *(Solo se usarían 2+ EC2 si en el futuro se separa frontend/backend tras un Application Load Balancer para alta disponibilidad).*

- **Amazon EC2 (1 instancia Ubuntu 24.04 LTS, `t3.small` o `t3.micro`):**
  - Nginx en puerto `80` sirviendo:
    - `/` → **WordPress 7.x** (`wordpress/`) con el plugin **OIRS Salud PLC** para editar casos, centros, feriados, usuarios/roles, textos del portal, parámetros globales y auditoría SHA-256.
    - `/oirs/` → **Aplicación OIRS Autónoma** (`dsm-oirs-app/public/index.php`) y API REST bajo el **mismo origen** (sin problemas de CORS ni puertos extra).
- **Amazon RDS (1 instancia MariaDB):**
  - Base de datos única compartida (`dsm_oirs_db`) para las tablas de WordPress y las 6 tablas OIRS.
  - **Sin acceso público** (`Public access: No`).
- **Amazon S3:**
  - *Opcional según la guía del profesor:* no se habilita por defecto porque los comprobantes se imprimen en navegador y las exportaciones CSV se generan en cliente. (Puede agregarse en una fase futura para respaldos `mysqldump` o adjuntos).

---

## 2. Crear la Base de Datos en Amazon RDS (MariaDB)

1. En la consola AWS, ve a **RDS → Parameter groups → Create parameter group**:
   - Engine: `mariadb10.11` (o la versión MariaDB que elijas en RDS).
   - Busca el parámetro **`log_bin_trust_function_creators`** y cámbialo a **`1`** (esto permite crear la función almacenada `fn_dias_habiles`; de todas formas el código PHP incluye tolerancia si está en `0`).
2. Ve a **RDS → Databases → Create database**:
   - Creación estándar → **MariaDB**.
   - Plantilla: **Free tier** / **Dev/Test** (instancia `db.t3.micro` o `db.t4g.micro`).
   - DB instance identifier: `dsm-oirs-rds`
   - Master username: `admin` (o `dsm_oirs_app`) y define una contraseña segura.
   - Initial database name (Additional configuration): `dsm_oirs_db`.
   - DB parameter group: selecciona el creado en el paso 1.
   - Connectivity:
     - **Public access:** `No` (obligatorio por seguridad).
     - VPC Security Group: crea uno nuevo llamado **`SG-RDS-OIRS`**.
3. Anota el **Endpoint** del RDS cuando pase a estado *Available*.

---

## 3. Crear la Instancia Amazon EC2 y Elastic IP

1. Ve a **EC2 → Instances → Launch instances**:
   - Nombre: `dsm-oirs-web-server`
   - AMI: **Ubuntu Server 24.04 LTS** (x86_64)
   - Instance type: **`t3.small`** (recomendado para PHP + WordPress + Nginx) o `t3.micro`.
   - Key pair: crea o selecciona tu archivo `.pem`.
   - Network / Security Group (**`SG-WEB-OIRS`**):
     - `SSH (22)` → **My IP** (solo tu IP).
     - `HTTP (80)` → `0.0.0.0/0`.
     - *(Opcional si configuras dominio HTTPS)* `HTTPS (443)` → `0.0.0.0/0`.
2. Ve a **EC2 → Elastic IPs → Allocate Elastic IP address → Associate Elastic IP** con tu instancia `dsm-oirs-web-server`.
   - Anota tu **IP Elástica** (esta no cambiará si reinicias la instancia).

---

## 4. Configurar el Security Group del RDS (Aislamiento estricto)

1. Ve a **EC2 → Security Groups → `SG-RDS-OIRS` → Edit inbound rules**.
2. Deja **solo una regla** de entrada:
   - Type: **`MYSQL/Aurora (3306)`**
   - Source: selecciona el Security Group **`SG-WEB-OIRS`** (nunca `0.0.0.0/0`).

---

## 5. Transferir el Proyecto y Ejecutar el Instalador en EC2

Desde PowerShell en tu PC Windows (en lugar de subir 5.600 archivos sueltos, sube el `.zip` en segundos):

```powershell
# 1. Subir el paquete .zip completo a /home/ubuntu en la EC2
scp -i "C:\ruta\tu-llave.pem" "C:\Users\joaqu\.gemini\antigravity\scratch\PAQUETE_ES4_OIRS_WP_AWS.zip" ubuntu@<TU_ELASTIC_IP>:/home/ubuntu/
```

Luego conéctate por SSH a la EC2, descomprime y ejecuta el instalador automático:

```bash
ssh -i "C:\ruta\tu-llave.pem" ubuntu@<TU_ELASTIC_IP>
sudo apt-get update -y && sudo apt-get install -y unzip
unzip -q PAQUETE_ES4_OIRS_WP_AWS.zip
cd oirs-plc-aws
sudo bash deploy/aws/setup-ec2-ubuntu.sh
```

El script te pedirá:
- Endpoint de RDS, puerto (`3306`), nombre BD (`dsm_oirs_db`), usuario y contraseña.
- Tu URL pública (`http://<TU_ELASTIC_IP>`, o `auto`).

Automáticamente instalará Nginx, PHP-FPM, WP-CLI, sembrará las tablas y las **9 cuentas de prueba**, activará el plugin `dsm-oirs-plc`, creará la página inicial con `[dsm_oirs_portal]` y probará `GET /oirs/api/health`.

---

## 6. Verificación desde un Equipo Externo (Antes de Presentar)

Abre desde otro navegador o tu celular (conectado a datos móviles / otra red):
1. **`http://<TU_ELASTIC_IP>/`** → Portal WordPress con el sistema OIRS embebido.
2. **`http://<TU_ELASTIC_IP>/oirs/`** → Portal autónomo OIRS e Intranet de funcionarios.
3. **`http://<TU_ELASTIC_IP>/oirs/api/health`** → Debe responder HTTP 200 con `"database":"connected","driver":"mysql"`.
4. **`http://<TU_ELASTIC_IP>/wp-admin`** → Entra con `admin.dsm` / `DemoAdmin2026!` → menú **OIRS Salud PLC** para editar casos, centros, feriados, usuarios, textos del portal, parámetros y ver logs SHA-256.

---

## 7. Checklist de Seguridad Aplicado en AWS (Para Responder a la Comisión)

1. **Aislamiento de Red (Security Groups):** `SG-RDS-OIRS` solo acepta puerto `3306` desde `SG-WEB-OIRS` (`Public access: No`). `SSH (22)` en EC2 restringido a `My IP`.
2. **Secretos y Producción (`APP_ENV=production`):** El script genera `.env` con permisos `chmod 640`, secreto `DSM_JWT_SECRET` único (obligatorio en producción) y bloqueo de `fecha_ingreso_simulada`.
3. **Endurecimiento Nginx + WordPress:** `server_tokens off`, bloqueo de `.env`, `wp-config.php`, `xmlrpc.php`, `debug.log` y ejecución PHP en `wp-content/uploads/`, más `DISALLOW_FILE_EDIT=true` en `wp-config.php`.
4. **Privacidad y Concurrencia:** Enmascaramiento de RUN/PII en consulta pública (`consultarFolio`), cookies `HttpOnly` + `SameSite=Lax` + `Secure` automático si hay HTTPS, bloqueo `flock(LOCK_EX)` en bitácora SHA-256 / JTI e idempotencia concurrente (`SQLSTATE 23000`).
5. **HTTPS opcional:** Si asocias un dominio DNS a la Elastic IP, puedes activar TLS gratuito con `sudo certbot --nginx`.

## 8. Cuidados para Cuentas Académicas (AWS Academy / Créditos)

- Si usas **AWS Academy Learner Lab**, al terminar el ensayo puedes presionar *Stop* en la instancia EC2, pero recuerda que si apagas el Lab completo las IP dinámicas cambian si no usas Elastic IP (y en RDS, si lo detienes, AWS lo vuelve a encender automáticamente después de 7 días).
- Verifica **al menos 1 hora antes de la comisión** que la sesión del Lab / instancia EC2 + RDS esté en estado *Running* y prueba `/oirs/api/health`.
