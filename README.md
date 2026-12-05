# ESC/POS Print Bridge (`wss://127.0.0.1:6441`)

Puente local seguro en Windows con **PHP 8.3 (NTS x64)** y **Workerman** para enviar comandos de impresión térmica ESC/POS desde aplicaciones web hacia impresoras locales.

## Estructura prevista

```text
C:\printerWinJVV\
├── php\                     # Binarios PHP 8.3 NTS x64 (descargados desde Releases)
├── iniciar-oculto.vbs       # Lanzador silencioso en segundo plano
├── activar-autoinicio.bat   # Registra la tarea programada EscposBridge6441 al iniciar sesión
├── desactivar-autoinicio.bat# Elimina la tarea programada EscposBridge6441
└── ver-log.bat              # Consulta los registros del servicio