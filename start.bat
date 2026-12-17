@echo off
chcp 65001 > nul
setlocal EnableExtensions EnableDelayedExpansion
cd /d "%~dp0"
echo ===================================================
echo   Запуск «ЗаботаРядом» (Production: Nginx + PHP + MySQL)
echo ===================================================
echo.
if not exist ".env.prod" (
    echo [ИНФО] .env.prod не найден — создаю из .env.prod.example со случайными секретами...
)
where powershell.exe >nul 2>&1
if errorlevel 1 (
    if not exist ".env.prod" (
        echo [ОШИБКА] Не найден PowerShell для создания .env.prod.
        pause
        exit /b 1
    )
) else (
    powershell.exe -NoProfile -ExecutionPolicy Bypass -File "%~dp0tools\init-prod-env.ps1" -Template "%~dp0.env.prod.example" -Target "%~dp0.env.prod" -EnsureAppUrl
    if errorlevel 1 (
        if not exist ".env.prod" (
            echo [ОШИБКА] Не удалось создать .env.prod.
            pause
            exit /b 1
        )
        echo [ПРЕДУПРЕЖДЕНИЕ] Не удалось автоматически обновить APP_URL для QR-кодов.
    )
)
if not exist ".env.prod" (
    echo [ОШИБКА] Не найден файл .env.prod.
    pause
    exit /b 1
)

docker info >nul 2>&1
if not errorlevel 1 goto docker_ready

echo Docker Engine не запущен. Пытаюсь запустить Docker Desktop...
set "DOCKER_DESKTOP="
if exist "%ProgramFiles%\Docker\Docker\Docker Desktop.exe" set "DOCKER_DESKTOP=%ProgramFiles%\Docker\Docker\Docker Desktop.exe"
if not defined DOCKER_DESKTOP if exist "%ProgramFiles(x86)%\Docker\Docker\Docker Desktop.exe" set "DOCKER_DESKTOP=%ProgramFiles(x86)%\Docker\Docker\Docker Desktop.exe"
if not defined DOCKER_DESKTOP if exist "%LOCALAPPDATA%\Programs\DockerDesktop\Docker Desktop.exe" set "DOCKER_DESKTOP=%LOCALAPPDATA%\Programs\DockerDesktop\Docker Desktop.exe"
if not defined DOCKER_DESKTOP if exist "%LOCALAPPDATA%\Programs\Docker\Docker\Docker Desktop.exe" set "DOCKER_DESKTOP=%LOCALAPPDATA%\Programs\Docker\Docker\Docker Desktop.exe"
if not defined DOCKER_DESKTOP (
    echo [ОШИБКА] Docker Desktop не найден.
    echo Установите и запустите Docker Desktop, затем повторите запуск.
    pause
    exit /b 1
)

start "" "!DOCKER_DESKTOP!"
echo Ожидаю готовность Docker Engine (до 120 секунд)...
set /a WAIT_COUNT=0
:wait_docker
docker info >nul 2>&1
if not errorlevel 1 goto docker_ready
set /a WAIT_COUNT+=1
if !WAIT_COUNT! GEQ 120 (
    echo [ОШИБКА] Docker Engine не запустился за 120 секунд.
    echo Откройте Docker Desktop, дождитесь статуса Running и запустите start.bat снова.
    pause
    exit /b 1
)
ping -n 2 127.0.0.1 >nul
goto wait_docker

:docker_ready
echo Docker готов.
echo.
echo Запускаю production-стек: приложение, MySQL, Caddy и мониторинг.
echo База заполняется учётными записями из README (SEED_DEMO=true).
echo После старта откройте http://localhost
echo Остановка: docker compose --env-file .env.prod -f docker-compose.prod.yml down
echo.
set SEED_DEMO=true
docker compose --env-file .env.prod -f docker-compose.prod.yml up -d --build
if errorlevel 1 (
    echo [ОШИБКА] Не удалось запустить production-стек.
    echo --- Последние строки журнала приложения ---
    docker logs senior_care_prod --tail 25 2>&1
    echo -------------------------------------------
    echo Проверьте .env.prod: APP_SECRET ^(не короче 32 символов^) и APP_ENCRYPTION_KEY ^(base64: 32 байта^).
    echo Диагностика: docker logs senior_care_prod --tail 100
    echo              curl http://localhost/api/health
    pause
    exit /b 1
)
echo.
echo Ожидание готовности приложения...
ping -n 9 127.0.0.1 >nul
start "" "http://localhost"
