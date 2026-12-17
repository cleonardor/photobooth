#!/bin/sh
# Connects the camera to the Docker Desktop VM over USB/IP, from the usbipd
# server on Windows (usbipd bind --busid <BUSID>). Runs inside the VM's mount
# namespace (nsenter -t 1 -m), fed through stdin by the "usb" compose service.
# Re-attaches when the camera is turned off and on; detaches on stop.
#
# CAMERA_BUSID: Windows bus id (usbipd list). If empty, the first exported
#               device with vendor CAMERA_VENDOR is used.
# CAMERA_VENDOR: USB vendor id, 04b0 = Nikon.
HOST=host.docker.internal
VENDOR=${CAMERA_VENDOR:-04b0}

log() { echo "usbip-attach: $*"; }

detach() {
  for p in $(usbip port 2>/dev/null | sed -n 's/^Port \([0-9]*\): <Port in Use>.*/\1/p'); do
    usbip detach -p "$p" >/dev/null 2>&1 && log "desconectado puerto $p"
  done
  exit 0
}
trap detach TERM INT

modprobe vhci-hcd || log "modprobe vhci-hcd falló"

attached() { usbip port 2>/dev/null | grep -q "<Port in Use>"; }

find_busid() {
  if [ -n "$CAMERA_BUSID" ]; then
    echo "$CAMERA_BUSID"
    return
  fi
  usbip list -r "$HOST" 2>/dev/null \
    | sed -n "s/^ *\([0-9][0-9.-]*\): .*($VENDOR:[0-9a-f]*).*/\1/p" | head -n 1
}

last=""
while true; do
  if attached; then
    msg="cámara conectada"
  else
    busid=$(find_busid)
    if [ -z "$busid" ]; then
      msg="no hay cámara compartida en Windows (usbipd bind)"
    elif out=$(usbip attach -r "$HOST" -b "$busid" 2>&1); then
      msg="cámara conectada"
    else
      msg="no se pudo conectar $busid: $out"
    fi
  fi
  [ "$msg" != "$last" ] && log "$msg"
  last=$msg
  sleep 3 &
  wait $!
done
