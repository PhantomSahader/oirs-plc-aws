$ErrorActionPreference = "Stop"
$RootDir = Split-Path -Parent $MyInvocation.MyCommand.Path
$AppDir = Join-Path $RootDir "dsm-oirs-app"

Write-Host "==========================================================" -ForegroundColor Cyan
Write-Host "  Sistema OIRS DSM Padre Las Casas - Arranque Rapido ES4  " -ForegroundColor Cyan
Write-Host "==========================================================" -ForegroundColor Cyan

if (-not (Test-Path $AppDir)) {
    Write-Host "[ERROR] No se encontro la carpeta 'dsm-oirs-app'. Descomprime el ZIP completo primero." -ForegroundColor Red
    exit 1
}

# 1. Buscar php.exe automaticamente
$phpCandidates = @(
    (Get-Command php -ErrorAction SilentlyContinue | Select-Object -ExpandProperty Source -ErrorAction SilentlyContinue),
    "C:\xampp\php\php.exe",
    "$env:USERPROFILE\.config\herd-lite\bin\php.exe",
    "C:\php\php.exe"
)
# Agregar Laragon si existe
if (Test-Path "C:\laragon\bin\php") {
    $laragonPhps = Get-ChildItem "C:\laragon\bin\php" -Filter "php.exe" -Recurse -ErrorAction SilentlyContinue | Select-Object -ExpandProperty FullName
    $phpCandidates += $laragonPhps
}

$phpExe = $null
foreach ($c in $phpCandidates) {
    if ($c -and (Test-Path $c)) {
        $phpExe = $c
        break
    }
}

if (-not $phpExe) {
    Write-Host "[ERROR] No se encontro PHP en tu PC." -ForegroundColor Red
    Write-Host "Instala XAMPP gratis desde https://www.apachefriends.org/es/index.html en C:\xampp" -ForegroundColor Yellow
    Write-Host "y vuelve a hacer doble clic en INICIAR_OIRS_RAPIDO.bat." -ForegroundColor Yellow
    exit 1
}

Write-Host "[OK] PHP detectado en: $phpExe" -ForegroundColor Green

# 2. Crear .env seguro (modo SQLite por defecto) si no existe
$envFile = Join-Path $AppDir ".env"
if (-not (Test-Path $envFile)) {
    $randKey = -join ((48..57) + (65..90) + (97..122) | Get-Random -Count 48 | ForEach-Object {[char]$_})
    $envContent = @"
APP_ENV=development
APP_TIMEZONE=America/Santiago
DB_DRIVER=sqlite
DB_SQLITE_PATH=storage/dsm_oirs.sqlite
DB_HOST=127.0.0.1
DB_PORT=3306
DB_NAME=dsm_oirs_db
DB_USER=root
DB_PASS=
DSM_JWT_SECRET=$randKey
DSM_JSON_STORAGE_DIR=storage/json
"@
    [System.IO.File]::WriteAllText($envFile, $envContent, (New-Object System.Text.UTF8Encoding $false))
    Write-Host "[OK] Archivo .env creado automaticamente en modo SQLite (sin necesidad de MariaDB)." -ForegroundColor Green
}

# 3. Inicializar base de datos si no existe
$sqliteFile = Join-Path $AppDir "storage\dsm_oirs.sqlite"
if (-not (Test-Path $sqliteFile)) {
    Write-Host "[INFO] Inicializando base de datos y cuentas de prueba (6 CESFAMs)..." -ForegroundColor Yellow
    Push-Location $AppDir
    & $phpExe "database/seed.php"
    Pop-Location
    Write-Host "[OK] Base de datos inicializada correctamente." -ForegroundColor Green
}

# 4. Abrir navegador y levantar servidor PHP
Write-Host ""
Write-Host ">>> Abriendo http://127.0.0.1:8080 en tu navegador..." -ForegroundColor Cyan
Write-Host ">>> Usuario Admin: admin.dsm  |  Clave: DemoAdmin2026!" -ForegroundColor Yellow
Write-Host ">>> NO cierres esta ventana mientras uses el sistema (Ctrl+C para detener)." -ForegroundColor Gray
Write-Host ""

Start-Process "http://127.0.0.1:8080"
Push-Location $AppDir
& $phpExe -S 127.0.0.1:8080 -t public public/index.php
Pop-Location
