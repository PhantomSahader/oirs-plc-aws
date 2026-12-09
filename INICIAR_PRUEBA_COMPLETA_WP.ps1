$ErrorActionPreference = "Stop"
$RootDir = Split-Path -Parent $MyInvocation.MyCommand.Path
$AppDir = Join-Path $RootDir "dsm-oirs-app"
$WpDir = Join-Path $RootDir "wordpress"

function Test-TcpPort([string]$HostName, [int]$Port) {
    $tcp = New-Object System.Net.Sockets.TcpClient
    try {
        $iar = $tcp.BeginConnect($HostName, $Port, $null, $null)
        if (-not $iar.AsyncWaitHandle.WaitOne(800, $false) -or -not $tcp.Connected) {
            return $false
        }
        $tcp.EndConnect($iar)
        return $true
    } catch {
        return $false
    } finally {
        $tcp.Close()
    }
}

Write-Host "==================================================================" -ForegroundColor Cyan
Write-Host "  Prueba Completa Local: MariaDB + WordPress (:8081) + OIRS (:8080)" -ForegroundColor Cyan
Write-Host "==================================================================" -ForegroundColor Cyan

# 1. Detectar php.exe
$phpCandidates = @(
    (Get-Command php -ErrorAction SilentlyContinue | Select-Object -ExpandProperty Source -ErrorAction SilentlyContinue),
    "C:\xampp\php\php.exe",
    "$env:USERPROFILE\.config\herd-lite\bin\php.exe",
    "C:\php\php.exe"
)
$phpExe = $null
foreach ($c in $phpCandidates) {
    if ($c -and (Test-Path $c)) { $phpExe = $c; break }
}
if (-not $phpExe) {
    Write-Host "[ERROR] No se encontro php.exe en el sistema." -ForegroundColor Red
    exit 1
}
Write-Host "[OK] PHP detectado: $phpExe" -ForegroundColor Green

# 2. Verificar MariaDB en 127.0.0.1:3306
if (-not (Test-TcpPort "127.0.0.1" 3306)) {
    Write-Host "[ERROR] MariaDB no responde en 127.0.0.1:3306. Inicia el servicio MariaDB e intentalo de nuevo." -ForegroundColor Red
    exit 1
}
Write-Host "[OK] MariaDB activo en 127.0.0.1:3306" -ForegroundColor Green

if ((Test-TcpPort "127.0.0.1" 8080) -or (Test-TcpPort "127.0.0.1" 8081)) {
    Write-Host "[AVISO] El puerto 8080 u 8081 ya esta en uso. Cierra las ventanas PHP anteriores antes de volver a iniciar." -ForegroundColor Yellow
    exit 1
}

# 3. Configurar .env apuntando a la BD unificada local (wordpress_plc)
$envFile = Join-Path $AppDir ".env"
$jwtSecret = "rTubUcvzmKL52SWJAQFaePHj8XogVy3CI4Y6ql19RDtpkZfn"
if (Test-Path $envFile) {
    $match = Select-String -Path $envFile -Pattern '^DSM_JWT_SECRET=(.+)$' | Select-Object -First 1
    if ($match) { $jwtSecret = $match.Matches.Groups[1].Value.Trim() }
}
$envContent = @"
APP_ENV=development
APP_TIMEZONE=America/Santiago
APP_BASE_PATH=
APP_ALLOWED_FRAME_ANCESTORS=http://127.0.0.1:8081 http://localhost:8081
DB_DRIVER=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_NAME=wordpress_plc
DB_USER=dsm_oirs_app
DB_PASS=Superadmin
WP_PUBLIC_URL=auto
DSM_JWT_SECRET=$jwtSecret
DSM_JSON_STORAGE_DIR=storage/json
"@
[System.IO.File]::WriteAllText($envFile, $envContent, (New-Object System.Text.UTF8Encoding $false))
Write-Host "[OK] Archivo .env configurado en modo MariaDB unificado (DB_NAME=wordpress_plc)." -ForegroundColor Green

# 4. Actualizar esquema y cuentas en wordpress_plc
Write-Host "[INFO] Sincronizando esquema y cuentas de prueba en wordpress_plc..." -ForegroundColor Yellow
Push-Location $AppDir
& $phpExe "database/seed.php"
$seedExit = $LASTEXITCODE
Pop-Location
if ($seedExit -ne 0) {
    Write-Host "[ERROR] Fallo database/seed.php con codigo $seedExit." -ForegroundColor Red
    exit $seedExit
}

# 5. Limpiar bloqueo de mantenimiento previo e iniciar WordPress (:8081) y App OIRS (:8080)
Remove-Item -LiteralPath (Join-Path $WpDir ".maintenance") -Force -ErrorAction SilentlyContinue
$wpProc = $null
$appProc = $null
try {
    $wpProc = Start-Process -FilePath $phpExe -ArgumentList "-S", "127.0.0.1:8081" -WorkingDirectory $WpDir -PassThru -WindowStyle Minimized
    $appProc = Start-Process -FilePath $phpExe -ArgumentList "-S", "127.0.0.1:8080", "-t", "public", "public/index.php" -WorkingDirectory $AppDir -PassThru -WindowStyle Minimized

    $ready = $false
    for ($i = 0; $i -lt 20; $i++) {
        if ((Test-TcpPort "127.0.0.1" 8080) -and (Test-TcpPort "127.0.0.1" 8081)) {
            $ready = $true
            break
        }
        Start-Sleep -Milliseconds 300
    }
    if (-not $ready) {
        throw "Alguno de los servidores PHP (8080/8081) no respondio a tiempo."
    }

    Write-Host "[OK] WordPress activo en http://127.0.0.1:8081 (PID $($wpProc.Id))" -ForegroundColor Green
    Write-Host "[OK] App OIRS activa en http://127.0.0.1:8080 (PID $($appProc.Id))" -ForegroundColor Green
    Write-Host ""
    Write-Host ">>> Portal WordPress + OIRS:        http://127.0.0.1:8081/" -ForegroundColor Cyan
    Write-Host ">>> Admin WordPress (Editar TODO):  http://127.0.0.1:8081/wp-admin/" -ForegroundColor Cyan
    Write-Host ">>> App OIRS Autonoma:              http://127.0.0.1:8080/" -ForegroundColor Cyan
    Write-Host ">>> Usuario Admin: admin.dsm  |  Clave: DemoAdmin2026!" -ForegroundColor Yellow
    Write-Host ">>> NO cierres esta ventana mientras pruebas. Presiona Ctrl+C para detener todo." -ForegroundColor Gray
    Write-Host ""

    Start-Process "http://127.0.0.1:8081/"
    Start-Process "http://127.0.0.1:8081/wp-admin/"
    Start-Process "http://127.0.0.1:8080/"

    while (-not $wpProc.HasExited -and -not $appProc.HasExited) {
        Start-Sleep -Milliseconds 500
    }
} finally {
    if ($wpProc -and -not $wpProc.HasExited) {
        Stop-Process -Id $wpProc.Id -Force -ErrorAction SilentlyContinue
        Write-Host "[OK] Servidor WordPress (:8081) detenido." -ForegroundColor Gray
    }
    if ($appProc -and -not $appProc.HasExited) {
        Stop-Process -Id $appProc.Id -Force -ErrorAction SilentlyContinue
        Write-Host "[OK] Servidor App OIRS (:8080) detenido." -ForegroundColor Gray
    }
}
