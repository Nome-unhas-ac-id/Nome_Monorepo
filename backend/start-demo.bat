@echo off
cd /d %~dp0
start "Laravel" cmd /k php artisan serve --host=127.0.0.1 --port=8000
start "Queue" cmd /k php artisan queue:work
start "Scheduler" cmd /k php artisan schedule:work
start "ngrok" cmd /k ngrok http --domain=shelving-untie-sandbag.ngrok-free.dev 8000