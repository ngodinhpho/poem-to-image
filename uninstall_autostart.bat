@echo off
rem THOVIET - go bo tu khoi dong AI server.
set "VBS=%APPDATA%\Microsoft\Windows\Start Menu\Programs\Startup\THOVIET AI Server.vbs"
if exist "%VBS%" (
  del "%VBS%"
  echo Da go bo tu khoi dong.
) else (
  echo Chua cai tu khoi dong (khong thay tap lenh).
)
echo AI server dang chay (neu co) van tiep tuc cho den khi ban chay stop_ai_server.bat hoac tat may.
pause
