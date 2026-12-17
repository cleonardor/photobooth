# Photobooth en Docker Desktop (Windows, Nikon D5300)

La imagen trae lo mismo que la instalación en WSL de las sesiones del 1 al 3 de diciembre de 2026:

- Photobooth con Apache y PHP 8.4.
- `gphoto2` y `go2rtc` 1.9.13 para el live preview.
- `/usr/local/bin/capture` y `/usr/local/bin/gphoto2-live`, con los arreglos del espejo y del cierre del liveview.

No necesita ninguna distribución Linux en WSL: solo Docker Desktop y `usbipd` en Windows.
Todo se hace en PowerShell.

## Cómo llega la cámara al contenedor

1. `usbipd` (Windows) comparte la cámara por USB/IP (`usbipd bind`).
2. El servicio `usb` del `docker-compose.yml` la conecta a la máquina virtual de Docker Desktop
   (`usbip attach -r host.docker.internal`). Busca sola la primera cámara Nikon compartida y la
   vuelve a conectar si apagas y enciendes la cámara.
3. El servicio `photobooth` ve todo `/dev/bus/usb`.

La cámara solo puede estar conectada a un sitio a la vez: o a Docker, o a Ubuntu (`usbipd attach --wsl`).

## Puertos

Para poder convivir con un Photobooth instalado en WSL:

| Qué | Dirección |
|---|---|
| Photobooth | `http://localhost:8080` |
| Stream de go2rtc | `http://localhost:1985/api/stream.mjpeg?src=photobooth` |

## Instalación (una vez)

1. Instalar Docker Desktop (motor WSL2, el de por defecto) y actualizar WSL en PowerShell como administrador:
   ```powershell
   wsl --update
   ```
2. Compartir la cámara, en PowerShell como administrador:
   ```powershell
   usbipd list
   usbipd bind --busid <BUSID>
   ```
   En `usbipd list` la Nikon tiene que quedar como **Shared**. El `bind` se recuerda tras reiniciar.
   Si está como **Attached** (conectada a Ubuntu): `usbipd detach --busid <BUSID>`.
3. Bajar el código y arrancar, en PowerShell normal:
   ```powershell
   git clone -b docker-wsl-camera https://github.com/cleonardor/photobooth.git
   cd photobooth
   docker compose up -d --build
   ```
   La primera vez tarda varios minutos.

## Comprobar la cámara

```powershell
docker compose logs usb
docker compose exec photobooth gphoto2 --auto-detect
```
El primero tiene que decir `cámara conectada` y el segundo mostrar la Nikon.

Si hay varias cámaras o dispositivos Nikon compartidos, se puede fijar cuál usar: crear un archivo
`.env` junto a `docker-compose.yml` con la línea `CAMERA_BUSID=<BUSID>` y repetir `docker compose up -d`.

## Ajustes de Admin

La primera vez el contenedor carga estos valores (`docker/my.config.inc.php`):

| Ajuste | Valor |
|---|---|
| Commands → Take picture / collage / custom | `sudo -n /usr/local/bin/capture %s` |
| Commands → live preview / kill live preview | vacío |
| Live Preview → Preview mode | `from URL` |
| Live Preview → Preview-URL | `http://localhost:1985/api/stream.mjpeg?src=photobooth` |
| Live Preview → Capture screenshot | desactivado |
| Live Preview → `url_delay` | 500 ms |
| Live Preview → `stop_time` | 1 |
| Collage → countdown | 6 s |

Lo que cambies en Admin se guarda en el volumen `config` y no se pierde al reconstruir.

## Logs

```powershell
docker compose logs usb
docker compose exec photobooth cat /var/log/capture.log
docker compose exec photobooth tail -50 /app/var/log/main.log
docker compose logs --tail 50 photobooth
```

## Si la cámara se queda atascada (espejo arriba)

```powershell
docker compose exec photobooth pkill -9 gphoto2
```
Apagar y encender la cámara. El servicio `usb` la vuelve a conectar solo; si no:
`docker compose restart`.

## Devolver la cámara a Ubuntu (WSL)

```powershell
docker compose down
usbipd attach --wsl --busid <BUSID>
```
Al parar, el servicio `usb` desconecta la cámara de Docker.

## Actualizar

```powershell
git pull
docker compose up -d --build
```
Las fotos (`data`), los archivos de `private/` y la configuración están en volúmenes y se conservan.
`docker compose down -v` borra esos volúmenes: no usarlo salvo que quieras empezar de cero.
