<?php
declare(strict_types=1);
const PONTO_API = true;
require __DIR__ . '/../includes/bootstrap.php';

$user = api_boot('GET');
json_out(['ok' => true, 'state' => day_state((int) $user['id'])]);
