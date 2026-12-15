# Photobooth en Docker (Windows + WSL2, Nikon D5300)

La imagen trae lo mismo que la instalación en WSL de las sesiones del 1 al 3 de diciembre de 2026:

- Photobooth con Apache y PHP 8.4.
- `gphoto2` y `go2rtc` 1.9.13 para el live preview (puerto 1984).
- `/usr/local/bin/capture` y `/usr/local/bin/gphoto2-live`, con los arreglos del espejo y del cierre del liveview.

Cambios respecto a WSL:

| WSL | Docker |
|---|---|
| `go2rtc.service` con systemd | Programa `go2rtc` de supervisor (`stopsignal=INT`, `stopwaitsecs=10`, sin matar el grupo) |
| `sudo -n systemctl stop/start go2rtc.service` en `capture` | `supervisorctl stop/start go2rtc` |
| Comando en Admin: `/usr/local/bin/capture %s` | `sudo -n /usr/local/bin/capture %s` (el script corre como root) |
| Log en el `/tmp` privado de Apache | `/var/log/capture.log` dentro del contenedor |

La cámara sigue necesitando `usbipd attach` desde Windows.

## Instalación (una vez)

Todo en la terminal de Ubuntu (WSL), salvo lo que dice PowerShell.

1. Instalar Docker Engine dentro de WSL (no Docker Desktop):
   ```bash
   curl -fsSL https://get.docker.com | sudo sh
   sudo usermod -aG docker $USER
   ```
   Cerrar la terminal de Ubuntu y abrirla otra vez.

2. Parar la instalación anterior, que ocupa el puerto 80 y la cámara:
   ```bash
   sudo systemctl disable --now apache2
   sudo systemctl disable --now go2rtc
   ```

3. Construir y arrancar:
   ```bash
   cd ~/photobooth
   git switch docker-wsl-camera
   docker compose up -d --build
   ```
   La primera vez tarda varios minutos.

## Cada vez que conectes la cámara

1. PowerShell como administrador:
   ```powershell
   usbipd list
   usbipd attach --wsl --busid <BUSID>
   ```
2. Ubuntu:
   ```bash
   docker compose exec photobooth gphoto2 --auto-detect
   ```
   Tiene que salir la Nikon. Si no sale: `docker compose restart`.

3. Abrir `http://localhost` en Windows. Stream directo: `http://localhost:1984/api/stream.mjpeg?src=photobooth`.

## Ajustes de Admin

La primera vez el contenedor carga estos valores (`docker/my.config.inc.php`):

| Ajuste | Valor |
|---|---|
| Commands → Take picture / collage / custom | `sudo -n /usr/local/bin/capture %s` |
| Commands → live preview / kill live preview | vacío |
| Live Preview → Preview mode | `from URL` |
| Live Preview → Preview-URL | `http://localhost:1984/api/stream.mjpeg?src=photobooth` |
| Live Preview → Capture screenshot | desactivado |
| Live Preview → `url_delay` | 500 ms |
| Live Preview → `stop_time` | 1 |
| Collage → countdown | 6 s |

Lo que cambies en Admin se guarda en el volumen `config` y no se pierde al reconstruir.

Para usar tu configuración de WSL en lugar de esta:
```bash
docker compose cp /var/www/html/config/my.config.inc.php photobooth:/data/config/my.config.inc.php
docker compose restart
```
Después, en Admin, cambia los comandos a `sudo -n /usr/local/bin/capture %s`.

## Logs

```bash
docker compose exec photobooth cat /var/log/capture.log
docker compose exec photobooth tail -50 /app/var/log/main.log
docker compose logs --tail 50
```
El último muestra Apache, PHP y go2rtc.

## Si la cámara se queda atascada (espejo arriba)

```bash
docker compose exec photobooth pkill -9 gphoto2
```
Apagar y encender la cámara, repetir `usbipd attach` y `docker compose restart`.

## Actualizar

```bash
git pull
docker compose up -d --build
```
Las fotos (`data`), los archivos de `private/` y la configuración están en volúmenes y se conservan.
`docker compose down -v` borra esos volúmenes: no usarlo salvo que quieras empezar de cero.
