# Photobooth on Docker Desktop (Windows, Nikon D5300)

The image contains:

- Photobooth with Apache and PHP 8.4.
- `gphoto2` and `go2rtc` 1.9.13 for the live preview.
- `/usr/local/bin/capture` and `/usr/local/bin/gphoto2-live`, which stop live view cleanly before each photo so the mirror does not stay up.

No Linux distribution in WSL is needed: only Docker Desktop and `usbipd` on Windows.
Everything is done in PowerShell.

## Platforms

- **Windows:** supported and tested, as described below.
- **macOS:** the image builds and runs (Apache, PHP, go2rtc, Admin), but **the camera cannot be
  used**. Docker on macOS runs inside a Linux virtual machine that does not get the Mac's USB
  devices. Docker Desktop can attach USB devices over USB/IP, as on Windows, but that needs a
  USB/IP server on macOS, and there is none that works with cameras. The only working option is
  a Linux virtual machine with USB passthrough (UTM or Parallels) running Docker inside it. It is
  discarded for now because it is too heavy for this use. On macOS the image is only useful for
  testing without a camera.
- **Linux:** should work but is not tested. Docker runs directly on the host, so the container
  sees the camera through `/dev/bus/usb` without USB/IP, and the `usb` service is not needed. It
  still starts (`photobooth` depends on it), loads the `vhci-hcd` kernel module on the host if
  available, and logs that no camera is shared. If the desktop auto-mounts the camera, gphoto2 cannot claim
  it; see [gphoto2 troubleshooting](../docs/faq/gphoto2-troubleshooting.md).

## How the camera reaches the container

1. `usbipd` (Windows) shares the camera over USB/IP (`usbipd bind`).
2. The `usb` service in `docker-compose.yml` attaches it to the Docker Desktop virtual machine
   (`usbip attach -r host.docker.internal`). It finds the first shared Nikon camera on its own and
   re-attaches it when you turn the camera off and on.
3. The `photobooth` service sees all of `/dev/bus/usb`.

The camera can only be attached to one place at a time: either Docker or Ubuntu (`usbipd attach --wsl`).

## Ports

So it can run next to a Photobooth installed in WSL:

| What | Address |
|---|---|
| Photobooth | `http://localhost:8080` |
| go2rtc stream | `http://localhost:1985/api/stream.mjpeg?src=photobooth` |

## Installation (once)

1. Install Docker Desktop (WSL2 engine, the default) and update WSL in PowerShell as administrator:
   ```powershell
   wsl --update
   ```
2. Share the camera, in PowerShell as administrator:
   ```powershell
   usbipd list
   usbipd bind --busid <BUSID>
   ```
   In `usbipd list` the Nikon must show as **Shared**. The `bind` is remembered after a reboot.
   If it shows as **Attached** (attached to Ubuntu): `usbipd detach --busid <BUSID>`.
3. Get the code and start it, in a regular PowerShell:
   ```powershell
   git clone -b docker-wsl-camera https://github.com/cleonardor/photobooth.git
   cd photobooth
   docker compose up -d --build
   ```
   The first time takes several minutes.

## Check the camera

```powershell
docker compose logs usb
docker compose exec photobooth gphoto2 --auto-detect
```
The first one must say `camera attached` and the second one must list the Nikon.

If several Nikon cameras or devices are shared, you can pin which one to use: create a `.env`
file next to `docker-compose.yml` with the line `CAMERA_BUSID=<BUSID>` and run `docker compose up -d` again.

## Admin settings

On first start the container loads these values (`docker/my.config.inc.php`):

| Setting | Value |
|---|---|
| Commands → Take picture / collage / custom | `sudo -n /usr/local/bin/capture %s` |
| Commands → live preview / kill live preview | empty |
| Live Preview → Preview mode | `from URL` |
| Live Preview → Preview-URL | `http://localhost:1985/api/stream.mjpeg?src=photobooth` |
| Live Preview → Capture screenshot | disabled |
| Live Preview → `url_delay` | 0 ms (Photobooth already waits up to 3 s for the first frame) |
| Live Preview → `stop_time` | 1 |
| Collage → countdown | 6 s |

Changes made in Admin are saved in the `config` volume and survive rebuilds.

## Copy photos to the computer

Photos are stored in the `data` volume, in `/app/data/images` inside the container.
To save the whole folder at once, run this in PowerShell from the `photobooth` folder:

```powershell
docker compose cp photobooth:/app/data/images ./photos
```

This creates a `photos` folder next to `docker-compose.yml` with every picture. It works while
Photobooth is running. If `photos` already exists, Docker copies the folder inside it
(`photos/images`), so delete it first or use a different name.

To copy individual photos instead, use the gallery at `http://localhost:8080` and download them
one by one.

### Restore photos

To put a saved `photos` folder back, for example on another computer:

```powershell
docker compose cp ./photos/. photobooth:/app/data/images
docker compose restart photobooth
```

The `/.` copies the contents of `photos` instead of the folder itself. The restart gives the
copied files back to the user Photobooth runs as; without it Photobooth fails with
`Failed to change permissions of directory` (see [Known issues](#known-issues)).

The gallery does not show the restored photos yet: Photobooth keeps its list of pictures in a
separate file in `/app/data`, outside `images`. To rebuild that list, open Admin, switch the view
to **Expert**, and in **General** press **Rebuild** next to the database setting.

## Back up custom collages

Custom collage layouts are stored in the `private` volume (`/app/private/collage/` and
`/app/private/collage.json`), together with the backgrounds, frames, placeholders and fonts they
use (`/app/private/images/`, `/app/private/fonts/`). To keep everything a collage needs, save the
whole `private` folder:

```powershell
docker compose cp photobooth:/app/private ./private-backup
```

As with photos, if `private-backup` already exists the copy ends up in `private-backup/private`.

To restore it, for example on another computer:

```powershell
docker compose cp ./private-backup/. photobooth:/app/private
docker compose restart photobooth
```

The restart gives the copied files back to the user Photobooth runs as.

## Logs

```powershell
docker compose logs usb
docker compose exec photobooth cat /var/log/capture.log
docker compose exec photobooth tail -50 /app/var/log/main.log
docker compose logs --tail 50 photobooth
```

## If the camera gets stuck (mirror up)

```powershell
docker compose exec photobooth pkill -9 gphoto2
```
Turn the camera off and on. The `usb` service re-attaches it on its own; if not:
`docker compose restart`.

## Known issues

- **`mse: codec not matched: video:JPEG => ...` in the go2rtc page.** Not an error. The go2rtc
  web page (`http://localhost:1985`) plays streams with MSE by default, which only supports
  H264/H265, and the camera sends MJPEG. Open the stream with one of these instead:
  - `http://localhost:1985/api/stream.mjpeg?src=photobooth` (the URL Photobooth uses)
  - `http://localhost:1985/stream.html?src=photobooth&mode=mjpeg`
- **`fork/exec /usr/local/bin/gphoto2-live: no such file or directory`.** The script has Windows
  line endings (CRLF), which happens with clones made before `.gitattributes` forced LF. The
  `Dockerfile` now strips them, so rebuild with `docker compose up -d --build`.
- **`Failed to change permissions of directory: /app/data/images`** (or another folder in
  `/app/data` or `/app/private`) and `localhost:8080` does not load. Files copied in with
  `docker compose cp` belong to root, and Photobooth cannot write to them. Run
  `docker compose restart photobooth`: on start the container gives `/app/data`, `/app/private`
  and the configuration back to the user Photobooth runs as.

## Give the camera back to Ubuntu (WSL)

```powershell
docker compose down
usbipd attach --wsl --busid <BUSID>
```
On stop, the `usb` service detaches the camera from Docker.

## Update

```powershell
git pull
docker compose up -d --build
```
Photos (`data`), files in `private/` and the configuration are stored in volumes and are kept.
`docker compose down -v` deletes those volumes: don't use it unless you want to start from scratch.
