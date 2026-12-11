@echo off
rem Abre la interfaz del compilador DOMUS en el navegador.
rem Deje esta ventana abierta mientras la usa; ciérrela para detener el servidor.
cd /d "%~dp0"
start "" http://localhost:8080
php -S localhost:8080 -t interfaz
