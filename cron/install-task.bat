@echo off
REM DocuNest - install the background sync task (run as Administrator)
REM Syncs with the cloud copy every 5 minutes, even when nobody is signed in.
set PHP=C:\xampp\php\php.exe
set SCRIPT=%~dp0sync.php
schtasks /Create /SC MINUTE /MO 5 /TN "DocuNest Sync" /TR "\"%PHP%\" \"%SCRIPT%\"" /F
if %errorlevel%==0 (echo Task "DocuNest Sync" installed.) else (echo Could not install the task. Right-click and "Run as administrator".)
pause
