<?php
declare(strict_types=1);
const PONTO_API = true;
require __DIR__ . '/../includes/bootstrap.php';

$user = api_boot('GET');
$uid  = (int) $user['id'];

if (rate_limited('history', (string) $uid, 60, 60)) {
    json_out(['ok' => false, 'error' => 'Muitas requisições. Aguarde um instante.'], 429);
}
rate_limit_hit('history', (string) $uid);

try {
    $from = isset($_GET['from']) ? (string) $_GET['from'] : null;
    $to   = isset($_GET['to']) ? (string) $_GET['to'] : null;
    // O user_id vem sempre da sessão, nunca da query string.
    json_out(['ok' => true] + history_data($uid, $from, $to));
} catch (PontoException $e) {
    json_out(['ok' => false, 'error' => $e->getMessage()], $e->httpCode());
}
