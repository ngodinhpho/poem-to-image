@echo off
rem THOVIET - dung AI server mot cach em (cho anh dang ve xong roi moi tat).
cd /d "%~dp0"
if not exist logs mkdir logs
echo stop> logs\STOP
echo Da gui yeu cau dung. Trinh giam sat se tat AI server trong it giay roi thoat.
timeout /t 5 >nul
