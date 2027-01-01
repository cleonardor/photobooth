#!/bin/bash
# Runs as root at container start (webdevops entrypoint.d).
if [ ! -f /data/config/my.config.inc.php ]; then
  cp /opt/photobooth/my.config.inc.php /data/config/my.config.inc.php
fi
chown -R application:application /data/config /app/data /app/private
touch /var/log/capture.log
chown application:application /var/log/capture.log
