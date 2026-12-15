<?php

// Initial settings for the Docker image, copied to the config volume only
// when it has no my.config.inc.php yet. Values from the WSL sessions of
// 2026-12-01 to 2026-12-03 (Nikon D5300 + go2rtc).
return [
    'commands' => [
        'take_picture' => 'sudo -n /usr/local/bin/capture %s',
        'take_collage' => 'sudo -n /usr/local/bin/capture %s',
        'take_custom' => 'sudo -n /usr/local/bin/capture %s',
        'preview' => '',
        'preview_kill' => '',
    ],
    'preview' => [
        'mode' => 'url',
        'url' => 'http://localhost:1984/api/stream.mjpeg?src=photobooth',
        'camTakesPic' => false,
        'url_delay' => 500,
        'stop_time' => 1,
    ],
    'collage' => [
        'cntdwn_time' => 6,
    ],
];
