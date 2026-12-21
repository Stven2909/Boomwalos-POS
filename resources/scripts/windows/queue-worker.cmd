@echo off
setlocal EnableExtensions

rem ============================================================================
rem queue-worker.cmd - Lanzador unico del worker de cola de la terminal POS.
rem ----------------------------------------------------------------------------
rem Lo usan start-pos.bat y watchdog.ps1. Redirige stdout+stderr a queue.log,
rem rota el log cuando supera 1 MB y permite ajustar memoria de forma opcional
rem con POS_QUEUE_MEMORY (solo si tambien se sube memory_limit de PHP).
rem ============================================================================

set "APP_DIR=%~dp0..\..\.."
for %%I in ("%APP_DIR%") do set "APP_DIR=%%~fI"

if not defined POS_PHP set "POS_PHP=C:\php\php.exe"
if not defined POS_LOG_DIR (
    for %%I in ("%APP_DIR%\..\logs") do set "POS_LOG_DIR=%%~fI"
)

set "QUEUE_LOG=%POS_LOG_DIR%\queue.log"
set "QUEUE_OLD=%POS_LOG_DIR%\queue-old.log"
set "QUEUE_MEMORY_ARG="
if defined POS_QUEUE_MEMORY set "QUEUE_MEMORY_ARG=--memory=%POS_QUEUE_MEMORY%"

if not exist "%POS_PHP%" (
    echo [queue] PHP no encontrado: %POS_PHP%
    exit /b 1
)

if not exist "%POS_LOG_DIR%" mkdir "%POS_LOG_DIR%" >nul 2>&1

if exist "%QUEUE_LOG%" for %%A in ("%QUEUE_LOG%") do if %%~zA GTR 1048576 move /y "%QUEUE_LOG%" "%QUEUE_OLD%" >nul 2>&1

cd /d "%APP_DIR%"
echo [%date% %time%] iniciando worker queue:work>>"%QUEUE_LOG%"
"%POS_PHP%" artisan queue:work database --tries=3 --sleep=3 --timeout=90 -v %QUEUE_MEMORY_ARG% >>"%QUEUE_LOG%" 2>&1
set "EXIT_CODE=%ERRORLEVEL%"
echo [%date% %time%] worker termino con codigo %EXIT_CODE%>>"%QUEUE_LOG%"
endlocal & exit /b %EXIT_CODE%
