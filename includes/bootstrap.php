<?php
declare(strict_types=1);

define('PONTO_BOOT', true);

require __DIR__ . '/../config/app.php';
require __DIR__ . '/../config/database.php';
require __DIR__ . '/security.php';
require __DIR__ . '/functions.php';
require __DIR__ . '/auth.php';
require __DIR__ . '/header.php';

configure_runtime();

if (PHP_SAPI !== 'cli') {
    enforce_https();
    send_security_headers();
    start_secure_session();
}
