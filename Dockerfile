FROM webdevops/php-apache:8.4

ARG GO2RTC_VERSION=1.9.13
ARG TARGETARCH

# Adjust LimitRequestLine and
# update and install dependencies
RUN echo "LimitRequestLine 12000" > /opt/docker/etc/httpd/conf.d/limits.conf \
    && curl -fsSL https://deb.nodesource.com/setup_20.x | bash - \
    && apt-get update \
    && apt-get install -y --no-install-recommends \
        build-essential \
        git \
        gphoto2 \
        libimage-exiftool-perl \
        rsync \
        udisks2 \
        python3 \
        ca-certificates \
        curl \
        gnupg \
        nodejs \
        procps \
        sudo \
        usbutils \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

# go2rtc: live preview from the camera (gphoto2 --capture-movie) as MJPEG on port 1984
RUN curl -fsSL -o /usr/local/bin/go2rtc \
        "https://github.com/AlexxIT/go2rtc/releases/download/v${GO2RTC_VERSION}/go2rtc_linux_${TARGETARCH:-amd64}" \
    && chmod +x /usr/local/bin/go2rtc

# Camera scripts, go2rtc config and supervisor program
COPY docker/capture docker/gphoto2-live /usr/local/bin/
COPY docker/go2rtc.yaml /etc/go2rtc.yaml
COPY docker/go2rtc.supervisor.conf /opt/docker/etc/supervisor.d/go2rtc.conf
COPY docker/entrypoint.sh /opt/docker/provision/entrypoint.d/30-photobooth.sh
COPY docker/my.config.inc.php /opt/photobooth/my.config.inc.php
# Strip CRLF in case the repo was cloned on Windows without the LF rule in .gitattributes
RUN sed -i 's/\r$//' /usr/local/bin/capture /usr/local/bin/gphoto2-live /etc/go2rtc.yaml \
        /opt/docker/etc/supervisor.d/go2rtc.conf /opt/docker/provision/entrypoint.d/30-photobooth.sh \
        /opt/photobooth/my.config.inc.php \
    && chmod 755 /usr/local/bin/capture /usr/local/bin/gphoto2-live /opt/docker/provision/entrypoint.d/30-photobooth.sh \
    && echo "application ALL=(root) NOPASSWD: /usr/local/bin/capture" > /etc/sudoers.d/photobooth-capture \
    && chmod 440 /etc/sudoers.d/photobooth-capture

# Copy files
WORKDIR /app
COPY . .

# Admin settings live in a volume (/data/config); data/ and private/ are volumes too
RUN mkdir -p /data/config /app/data \
    && ln -sf /data/config/my.config.inc.php /app/config/my.config.inc.php \
    && chown -R application:application /app /data

# switch to application user
USER application

# Install and build
RUN git config --global --add safe.directory /app \
    && git submodule update --init \
    && npm install \
    && npm run build

# supervisord (Apache, PHP-FPM, go2rtc) must start as root
USER root
