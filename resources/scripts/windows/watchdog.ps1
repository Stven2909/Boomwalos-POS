# ============================================================================
# watchdog.ps1 - Monitor y auto-recuperacion de la terminal POS (Windows)
# ----------------------------------------------------------------------------
# Ejecutar como tarea programada cada 60 segundos.
# Comprueba, en orden:
#   1. WEB: que el POS responda en $WebUrl. Se usa 127.0.0.1 (NO "localhost")
#      para evitar el fallback a IPv6 ::1, que da falsos negativos cuando
#      `artisan serve` escucha solo en IPv4. Reinicia el stack solo tras
#      $WebFailThreshold fallos CONSECUTIVOS (evita reinicios por parpadeos).
#   2. COLA: si el worker `queue:work` no esta corriendo lo relanza usando
#      queue-worker.cmd (el mismo lanzador de start-pos.bat, con queue.log y
#      rotacion). Si hay trabajos reservados atascados > $QueueStuckMinutes
#      reinicia SOLO el worker, sin tumbar web ni scheduler. Consulta SQLite
#      con busy_timeout y usa reserved_at (no available_at) para atascos.
#   3. KIOSK: si no hay chrome del perfil kiosk, relanza kiosk.cmd OCULTO
#      (via run-hidden.vbs, para no mostrar ninguna ventana de consola).
# Log con rotacion diaria (conserva $LogKeepDays archivos).
# ----------------------------------------------------------------------------
# NOTA OPERATIVA 1: al reiniciar el stack web (fallo de WEB) mata TODOS los
#   php.exe de la maquina y el Chrome del perfil kiosk, y relanza pos-startup.
#   No correr tinker/debug manual en la terminal mientras el watchdog este activo.
# NOTA OPERATIVA 2 (deuda tecnica): la deteccion de cola consulta las columnas
#   reserved_at/available_at de la tabla `jobs` directamente por SQL. Si una
#   futura migracion de Laravel renombra esas columnas, revisar este script.
# ============================================================================

param(
    [string]$PosRoot = 'C:\pos',
    [string]$AppRoot = '',
    [string]$WebUrl = 'http://127.0.0.1:8000',
    [string]$PhpPath = 'C:\php\php.exe',
    [string]$KioskCmd = 'C:\pos\boomwalos-pos\resources\scripts\windows\kiosk.cmd',
    [string]$QueueWorkerCmd = 'C:\pos\boomwalos-pos\resources\scripts\windows\queue-worker.cmd',
    [string]$RunHidden = 'C:\pos\run-hidden.vbs',
    [string]$TaskStartup = 'pos-startup',
    [int]$QueueStuckMinutes = 5,
    [int]$WebFailThreshold = 3,
    [int]$LogKeepDays = 7
)

$ErrorActionPreference = 'SilentlyContinue'
$global:PosStackRestarted = $false

if (-not $AppRoot) { $AppRoot = Join-Path $PosRoot 'boomwalos-pos' }
$DbFile = Join-Path $AppRoot 'database\database.sqlite'
$LogDir = Join-Path $PosRoot 'logs'
$LogFile = Join-Path $LogDir 'watchdog.log'
$WebFailFile = Join-Path $LogDir 'web-fail.count'

New-Item -ItemType Directory -Force -Path $LogDir | Out-Null

function Write-Log {
    param([string]$Message)
    $line = "[$(Get-Date -Format 'yyyy-MM-dd HH:mm:ss')] $Message"
    Add-Content -Path $LogFile -Value $line -Encoding UTF8
    $logItem = Get-Item $LogFile -ErrorAction SilentlyContinue
    if ($logItem -and $logItem.Length -gt 1MB) {
        $stamp = Get-Date -Format 'yyyyMMdd'
        Rename-Item $LogFile -NewName "watchdog-$stamp.log" -Force | Out-Null
        foreach ($old in Get-ChildItem $LogDir -Filter 'watchdog-*.log' |
                Where-Object { $_.LastWriteTime -lt (Get-Date).AddDays(-$LogKeepDays) }) {
            Remove-Item $old.FullName -Force
        }
    }
}

function Test-PosWeb {
    param([int]$Attempts = 2)
    for ($i = 0; $i -lt $Attempts; $i++) {
        try {
            $r = Invoke-WebRequest -UseBasicParsing -Uri $WebUrl -TimeoutSec 3
            if ($r.StatusCode -lt 500) { return $true }
        } catch { }
        Start-Sleep -Seconds 3
    }
    return $false
}

function Get-PortListener {
    param([int]$Port)
    return Get-NetTCPConnection -State Listen -LocalPort $Port -ErrorAction SilentlyContinue |
        Select-Object -First 1
}

function Get-QueueHealth {
    param([string]$DatabaseFile)

    if (-not (Test-Path -LiteralPath $DatabaseFile)) { return $null }

    $cutoff = [int]([DateTimeOffset]::UtcNow.ToUnixTimeSeconds()) - ($QueueStuckMinutes * 60)
    $code = @'
$db = '__DB__';
$cutoff = __CUTOFF__;
try {
    if (!is_file($db)) {
        echo json_encode(['error' => 'db_missing']);
        exit;
    }
    $pdo = new PDO('sqlite:' . $db);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA busy_timeout = 5000');
    $pdo->exec('PRAGMA query_only = ON');
    $now = time();
    $row = $pdo->query(
        'SELECT '
        . '(SELECT COUNT(*) FROM jobs WHERE reserved_at IS NULL) AS pending, '
        . '(SELECT COUNT(*) FROM jobs WHERE reserved_at IS NULL AND available_at > ' . $now . ') AS delayed, '
        . '(SELECT COUNT(*) FROM jobs WHERE reserved_at IS NULL AND available_at <= ' . $cutoff . ') AS overdue, '
        . '(SELECT COUNT(*) FROM jobs WHERE reserved_at IS NOT NULL AND reserved_at < ' . $cutoff . ') AS stale'
    )->fetch(PDO::FETCH_ASSOC);
    echo json_encode([
        'pending' => (int) ($row['pending'] ?? 0),
        'delayed' => (int) ($row['delayed'] ?? 0),
        'overdue' => (int) ($row['overdue'] ?? 0),
        'stale' => (int) ($row['stale'] ?? 0),
    ]);
} catch (Throwable $e) {
    echo json_encode(['error' => $e->getMessage()]);
}
'@
    $code = $code.Replace('__DB__', $DatabaseFile.Replace('\', '/')).Replace('__CUTOFF__', [string]$cutoff)
    $out = (& $PhpPath -r $code 2>$null) -join ''
    if (-not $out) { return $null }

    try {
        return $out | ConvertFrom-Json
    } catch {
        return $null
    }
}

function Get-QueueWorker {
    return @(Get-CimInstance Win32_Process -Filter "Name='php.exe'" -ErrorAction SilentlyContinue |
        Where-Object { $_.CommandLine -match '(?i)\bqueue:(work|listen)\b' })
}

function Start-Hidden {
    # Lanza un proceso sin ventana visible, usando el shim run-hidden.vbs.
    param([string]$Exe, [string]$Arguments)
    if (Test-Path $RunHidden) {
        Start-Process -FilePath 'wscript.exe' -ArgumentList @($RunHidden, $Exe, $Arguments) -WindowStyle Hidden
    } else {
        Start-Process -FilePath $Exe -ArgumentList $Arguments -WindowStyle Hidden
    }
}

function Start-QueueWorker {
    if (Test-Path -LiteralPath $QueueWorkerCmd) {
        Write-Log "COLA: relanzando worker via '$QueueWorkerCmd'."
        Start-Hidden -Exe 'cmd.exe' -Arguments "/c `"$QueueWorkerCmd`""
        return $true
    }

    Write-Log "COLA: no existe '$QueueWorkerCmd'; iniciando worker directo."

    if (-not (Test-Path -LiteralPath $PhpPath)) {
        Write-Log "COLA: no existe PHP en '$PhpPath'; no se pudo iniciar el worker."
        return $false
    }

    $arguments = @(
        'artisan', 'queue:work', 'database',
        '--tries=3', '--sleep=3', '--timeout=90', '-v', '--no-interaction'
    )
    Start-Process -FilePath $PhpPath -ArgumentList $arguments -WorkingDirectory $AppRoot -WindowStyle Hidden

    return $true
}

function Restart-QueueWorker {
    param([string]$Reason)

    Write-Log "COLA: reiniciando solo el worker queue:work ($Reason)."
    Get-QueueWorker | ForEach-Object {
        Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue
    }
    Start-Sleep -Seconds 2
    Start-QueueWorker | Out-Null
}

function Restart-PosStack {
    param([string]$Reason)

    $global:PosStackRestarted = $true
    Write-Log "STACK: reiniciando stack completo ($Reason)."
    Get-Process -Name php -ErrorAction SilentlyContinue | Stop-Process -Force -ErrorAction SilentlyContinue
    Get-CimInstance Win32_Process -Filter "Name='chrome.exe'" -ErrorAction SilentlyContinue |
        Where-Object { $_.CommandLine -like '*pos-kiosk-profile*' } |
        ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue }
    Start-Sleep -Seconds 2
    schtasks /run /tn $TaskStartup | Out-Null
}

# --- 1. WEB ---
$webOk = Test-PosWeb
if ($webOk) {
    if (Test-Path $WebFailFile) { Remove-Item $WebFailFile -Force -ErrorAction SilentlyContinue }
} else {
    $fails = 0
    if (Test-Path $WebFailFile) {
        $fails = [int](((Get-Content $WebFailFile -ErrorAction SilentlyContinue) -join '').Trim())
    }
    $fails++
    Set-Content -Path $WebFailFile -Value $fails -Encoding ASCII

    if ($fails -ge $WebFailThreshold) {
        $listener = Get-PortListener 8000
        if ($listener) {
            Restart-PosStack "puerto 8000 escucha pero la app no responde (PID $($listener.OwningProcess))"
        } else {
            Restart-PosStack 'no responde, puerto 8000 sin listener'
        }
        Remove-Item $WebFailFile -Force -ErrorAction SilentlyContinue
    } else {
        Write-Log "WEB: sin respuesta (fallo $fails/$WebFailThreshold consecutivo); aun no reinicio."
    }
}

# --- 2. COLA ---
# Si el stack se reinicio, pos-startup acaba de lanzar web+queue+scheduler:
# esperar al siguiente ciclo (60 s) evita arrancar un segundo worker.
if (-not $global:PosStackRestarted) {
    $workers = @(Get-QueueWorker)

    if ($workers.Count -eq 0) {
        $health = Get-QueueHealth -DatabaseFile $DbFile
        $pendingInfo = ''
        if ($health -and $null -ne $health.pending) {
            $pendingInfo = " pendientes=$($health.pending) vencidos=$($health.overdue) atascados=$($health.stale)."
        }
        Write-Log "WORKER: queue:work no esta corriendo.$pendingInfo Relanzando worker."
        Start-QueueWorker | Out-Null
    } else {
        $health = Get-QueueHealth -DatabaseFile $DbFile
        if ($health -and $health.PSObject.Properties['error']) {
            Write-Log "COLA: no se pudo consultar jobs en SQLite: $($health.error)"
        } elseif ($health) {
            if ($health.stale -gt 0) {
                Restart-QueueWorker "$($health.stale) trabajo(s) reservado(s) hace > $QueueStuckMinutes min; pendientes=$($health.pending)"
            } elseif ($health.overdue -gt 0) {
                Write-Log "COLA: $($health.overdue) trabajo(s) vencido(s) sin reservar hace > $QueueStuckMinutes min (pendientes=$($health.pending)); worker activo, se mantiene."
            }
        } else {
            Write-Log 'COLA: no se pudo obtener el estado de la cola (SQLite/PHP); se omite la comprobacion.'
        }
    }
}

# --- 3. KIOSK ---
if (-not $global:PosStackRestarted) {
    $kioskPid = Get-CimInstance Win32_Process -Filter "Name='chrome.exe'" |
        Where-Object { $_.CommandLine -like '*pos-kiosk-profile*' } |
        Select-Object -First 1 -ExpandProperty ProcessId

    if (-not $kioskPid) {
        Write-Log 'KIOSK: sin instancia de chrome kiosk. Relanzando kiosk.cmd (oculto).'
        Start-Hidden -Exe 'cmd.exe' -Arguments "/c $KioskCmd"
    }
}
