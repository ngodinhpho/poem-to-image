@echo off
rem THOVIET - cai dat tu khoi dong AI server cung may (khi dang nhap Windows). Khong can quyen Administrator.
setlocal
cd /d "%~dp0"
set "STARTUP=%APPDATA%\Microsoft\Windows\Start Menu\Programs\Startup"
set "VBS=%STARTUP%\THOVIET AI Server.vbs"
if not exist "%STARTUP%" goto nostartup

rem Tao tap lenh VBS de chay start_ai_server.bat o che do AN (khong hien cua so den). Nhat ky o thu muc logs\
> "%VBS%" echo Set sh = CreateObject("WScript.Shell")
>> "%VBS%" echo sh.CurrentDirectory = "%~dp0"
>> "%VBS%" echo sh.Run """%~dp0start_ai_server.bat""", 0, False

echo.
echo Da cai dat. Tu lan dang nhap Windows tiep theo, AI server se tu chay (an) va tu sao luu CSDL moi ngay.
echo Tap lenh: %VBS%
echo.
echo LUU Y: MySQL cua XAMPP cung phai tu bat. Mo XAMPP Control Panel - Config - tick "Autostart" cho Apache va MySQL.
echo.
choice /m "Chay AI server ngay bay gio"
if errorlevel 2 goto done
start "" wscript "%VBS%"
echo Da khoi dong (chay an). Xem tien trinh trong thu muc logs\
goto done

:nostartup
echo Khong tim thay thu muc Startup: %STARTUP%
echo Hay tu tao shortcut toi start_ai_server.bat trong thu muc Startup (Win+R, go shell:startup).
:done
echo.
pause
