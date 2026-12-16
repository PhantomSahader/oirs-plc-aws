#!/usr/bin/env bash
set -euo pipefail

# Script de aprovisionamiento reproducible en Amazon EC2 (Ubuntu 22.04 / 24.04 LTS)
# Ejecuta Nginx + PHP-FPM con WordPress en / y Sistema OIRS en /oirs/ conectado a Amazon RDS MariaDB.

if [[ $EUID -ne 0 ]]; then
  echo "[ERROR] Ejecuta este script con sudo: sudo bash setup-ec2-ubuntu.sh"
  exit 1
fi

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SOURCE_ROOT="$(cd "${SCRIPT_DIR}/../.." && pwd)"
TARGET_DIR="/var/www/oirs-plc"

echo "=== 1. Instalando Nginx, PHP-FPM, extensiones y cliente MariaDB ==="
export DEBIAN_FRONTEND=noninteractive
apt-get update -y
apt-get install -y nginx php-fpm php-mysql php-sqlite3 php-mbstring php-xml php-curl php-zip php-intl php-gd mariadb-client unzip curl openssl unattended-upgrades

if ! command -v wp >/dev/null 2>&1; then
  echo "=== 1b. Instalando WP-CLI ==="
  curl -fsSL https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar -o /usr/local/bin/wp
  chmod +x /usr/local/bin/wp
fi

PHP_SOCK="$(ls /run/php/php*-fpm.sock 2>/dev/null | head -n 1 || true)"
if [[ -z "${PHP_SOCK}" ]]; then
  PHP_VER="$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')"
  systemctl enable --now "php${PHP_VER}-fpm"
  PHP_SOCK="/run/php/php${PHP_VER}-fpm.sock"
fi
echo "[OK] Socket PHP-FPM detectado: ${PHP_SOCK}"

echo "=== 2. Solicitando datos de conexión Amazon RDS y URL pública ==="
read -rp "Endpoint de Amazon RDS MariaDB (ej: oirs-db.xxxx.us-east-1.rds.amazonaws.com): " RDS_HOST
read -rp "Puerto RDS [3306]: " RDS_PORT
RDS_PORT="${RDS_PORT:-3306}"
read -rp "Nombre de la base de datos en RDS [dsm_oirs_db]: " RDS_DB
RDS_DB="${RDS_DB:-dsm_oirs_db}"
read -rp "Usuario maestro/app de RDS [admin]: " RDS_USER
RDS_USER="${RDS_USER:-admin}"
read -rsp "Contraseña de RDS: " RDS_PASS
echo ""
read -rp "IP Elástica o URL pública de EC2 (ej: http://3.88.12.34, o Enter para auto): " PUBLIC_URL
PUBLIC_URL="${PUBLIC_URL:-auto}"
PUBLIC_URL="${PUBLIC_URL%/}"

echo "=== 3. Copiando proyecto a ${TARGET_DIR} ==="
mkdir -p "${TARGET_DIR}"
cp -a "${SOURCE_ROOT}/dsm-oirs-app" "${TARGET_DIR}/"
cp -a "${SOURCE_ROOT}/wordpress" "${TARGET_DIR}/"

JWT_SECRET="$(openssl rand -hex 24)"
WP_K1="$(openssl rand -hex 16)"
WP_K2="$(openssl rand -hex 16)"
WP_K3="$(openssl rand -hex 16)"
WP_K4="$(openssl rand -hex 16)"
WP_S1="$(openssl rand -hex 16)"
WP_S2="$(openssl rand -hex 16)"
WP_S3="$(openssl rand -hex 16)"
WP_S4="$(openssl rand -hex 16)"

curl -fsSL https://truststore.pki.rds.amazonaws.com/global/global-bundle.pem -o "${TARGET_DIR}/dsm-oirs-app/rds-global-bundle.pem" || true

cat > "${TARGET_DIR}/dsm-oirs-app/.env" <<EOF
APP_ENV=production
APP_TIMEZONE=America/Santiago
APP_BASE_PATH=/oirs
APP_ALLOWED_FRAME_ANCESTORS='self'
DB_DRIVER=mysql
DB_SSL=true
DB_SSL_CA=rds-global-bundle.pem
DB_HOST=${RDS_HOST}
DB_PORT=${RDS_PORT}
DB_NAME=${RDS_DB}
DB_USER=${RDS_USER}
DB_PASS=${RDS_PASS}
WP_PUBLIC_URL=${PUBLIC_URL}
WP_AUTH_KEY=${WP_K1}
WP_SECURE_AUTH_KEY=${WP_K2}
WP_LOGGED_IN_KEY=${WP_K3}
WP_NONCE_KEY=${WP_K4}
WP_AUTH_SALT=${WP_S1}
WP_SECURE_AUTH_SALT=${WP_S2}
WP_LOGGED_IN_SALT=${WP_S3}
WP_NONCE_SALT=${WP_S4}
DSM_JWT_SECRET=${JWT_SECRET}
DSM_JSON_STORAGE_DIR=storage/json
EOF

chmod 640 "${TARGET_DIR}/dsm-oirs-app/.env"

echo "=== 4. Creando base de datos en RDS (si no existe) e instalando WordPress ==="
mysql -h "${RDS_HOST}" -P "${RDS_PORT}" -u "${RDS_USER}" -p"${RDS_PASS}" \
  -e "CREATE DATABASE IF NOT EXISTS \`${RDS_DB}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"

WP_URL_INSTALL="${PUBLIC_URL}"
if [[ "${WP_URL_INSTALL}" == "auto" ]]; then
  IMDS_TOKEN="$(curl -fsS --max-time 2 -X PUT 'http://169.254.169.254/latest/api/token' -H 'X-aws-ec2-metadata-token-ttl-seconds: 60' 2>/dev/null || true)"
  if [[ -n "${IMDS_TOKEN}" ]]; then
    EC2_IP="$(curl -fsS --max-time 2 -H "X-aws-ec2-metadata-token: ${IMDS_TOKEN}" 'http://169.254.169.254/latest/meta-data/public-ipv4' 2>/dev/null || true)"
  else
    EC2_IP="$(curl -fsS --max-time 2 'http://169.254.169.254/latest/meta-data/public-ipv4' 2>/dev/null || true)"
  fi
  if [[ -z "${EC2_IP}" ]]; then
    EC2_IP="$(curl -fsS --max-time 3 'https://checkip.amazonaws.com' 2>/dev/null || echo '127.0.0.1')"
  fi
  WP_URL_INSTALL="http://${EC2_IP}"
fi

if ! wp core is-installed --path="${TARGET_DIR}/wordpress" --allow-root 2>/dev/null; then
  wp core install \
    --path="${TARGET_DIR}/wordpress" \
    --url="${WP_URL_INSTALL}" \
    --title="Portal de Salud Municipal — Padre Las Casas" \
    --admin_user="admin.dsm" \
    --admin_password="DemoAdmin2026!" \
    --admin_email="admin@dsmplc.cl" \
    --skip-email \
    --allow-root
fi

if [[ ! -f "${TARGET_DIR}/dsm-oirs-app/vendor/autoload.php" ]]; then
  echo "=== 4b. Instalando Composer y dependencias PHP (vendor/) ==="
  apt-get install -y composer
  COMPOSER_ALLOW_SUPERUSER=1 composer install --working-dir="${TARGET_DIR}/dsm-oirs-app" --no-interaction --optimize-autoloader
fi

echo "=== 5. Ejecutando esquema MariaDB y datos de prueba OIRS (seed.php) ==="
php "${TARGET_DIR}/dsm-oirs-app/database/seed.php"

echo "=== 6. Activando plugin dsm-oirs-plc v2.1 y creando página principal con shortcodes ==="
wp plugin activate dsm-oirs-plc --path="${TARGET_DIR}/wordpress" --allow-root
wp eval "if (function_exists('dsm_oirs_ensure_roles_and_caps')) { dsm_oirs_ensure_roles_and_caps(); }" --path="${TARGET_DIR}/wordpress" --allow-root || true
wp post delete 1 --force --path="${TARGET_DIR}/wordpress" --allow-root >/dev/null 2>&1 || true

PAGE_ID="$(wp post list --post_type=page --name=portal-oirs --field=ID --path="${TARGET_DIR}/wordpress" --allow-root || true)"
if [[ -z "${PAGE_ID}" ]]; then
  PAGE_ID="$(wp post create --post_type=page --post_title="Portal OIRS — Salud Padre Las Casas" --post_name="portal-oirs" --post_status=publish --post_content="[dsm_oirs_portal]

[dsm_oirs_noticias]" --porcelain --path="${TARGET_DIR}/wordpress" --allow-root)"
fi
NEWS_EXIST="$(wp post list --post_type=post --post_status=publish --field=ID --path="${TARGET_DIR}/wordpress" --allow-root || true)"
if [[ -z "${NEWS_EXIST}" ]]; then
  PRENSA_ID="$(wp user get prensa.dsm --field=ID --path="${TARGET_DIR}/wordpress" --allow-root 2>/dev/null || echo 1)"
  wp post create --post_type=post --post_author="${PRENSA_ID}" --post_title="Portal OIRS y Campaña de Atención Primaria 2026" --post_content="La red de salud municipal de Padre Las Casas recuerda a la comunidad que puede ingresar reclamos, consultas y felicitaciones en línea con seguimiento por folio y encuesta 100% anónima." --post_status=publish --path="${TARGET_DIR}/wordpress" --allow-root >/dev/null || true
fi
wp option update show_on_front page --path="${TARGET_DIR}/wordpress" --allow-root
wp option update page_on_front "${PAGE_ID}" --path="${TARGET_DIR}/wordpress" --allow-root
wp option update dsm_oirs_portal_embed_url "/oirs/" --path="${TARGET_DIR}/wordpress" --allow-root

echo "=== 7. Ajustando permisos y configurando Nginx ==="
mkdir -p "${TARGET_DIR}/dsm-oirs-app/storage/json" "${TARGET_DIR}/wordpress/wp-content/uploads"
chown -R www-data:www-data "${TARGET_DIR}"
chmod -R 755 "${TARGET_DIR}"
chmod 640 "${TARGET_DIR}/dsm-oirs-app/.env" "${TARGET_DIR}/wordpress/wp-config.php"
chmod -R 775 "${TARGET_DIR}/dsm-oirs-app/storage" "${TARGET_DIR}/wordpress/wp-content/uploads"

sed "s|__PHP_FPM_SOCK__|${PHP_SOCK}|g" "${SCRIPT_DIR}/nginx-oirs-plc.conf" > /etc/nginx/sites-available/oirs-plc
ln -sf /etc/nginx/sites-available/oirs-plc /etc/nginx/sites-enabled/oirs-plc
rm -f /etc/nginx/sites-enabled/default

nginx -t
systemctl enable --now nginx
systemctl restart nginx

echo "=== 8. Verificando endpoint /oirs/api/health ==="
curl -fsS "http://127.0.0.1/oirs/api/health" && echo ""
echo ""
echo "================================================================"
echo " DESPLIEGUE COMPLETADO EN AWS EC2 + RDS"
echo " Portal WordPress + OIRS: ${WP_URL_INSTALL}/"
echo " App OIRS Directa:        ${WP_URL_INSTALL}/oirs/"
echo " Admin WordPress (Editar TODO): ${WP_URL_INSTALL}/wp-admin"
echo " Usuario Admin: admin.dsm | Clave: DemoAdmin2026!"
echo " [SEGURIDAD] Recuerda rotar las claves demo después de la evaluación si dejas la instancia pública."
echo " [HTTPS OPCIONAL] Si asocias un dominio, instala Certbot: sudo apt install -y certbot python3-certbot-nginx && sudo certbot --nginx"
echo "================================================================"
