@echo off
rem THOVIET - chay trinh giam sat AI server (cua so nay chinh la AI server, dong cua so = dung).
rem Tu dong dung Python trong .venv\ hoac venv\ neu co, khong thi dung "python" trong PATH.
cd /d "%~dp0"
set "PY=python"
if exist ".venv\Scripts\python.exe" set "PY=.venv\Scripts\python.exe"
if exist "venv\Scripts\python.exe" set "PY=venv\Scripts\python.exe"
"%PY%" start_ai_server.py
if errorlevel 1 (
  echo.
  echo Trinh giam sat da dung do loi. Xem logs\supervisor.log va logs\ai_server.log
  pause
)
