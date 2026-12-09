@echo off
setlocal
cd /d "%~dp0"
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0one_click_server_deploy_pc.ps1" %*
exit /b %ERRORLEVEL%
