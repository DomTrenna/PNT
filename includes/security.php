<?php
declare(strict_types=1);

if (!defined('PONTO_BOOT')) { http_response_code(403); exit; }

/* ------------------------------------------------------------------ runtime */

function configure_runtime(): void
{
    // Nunca exibir erros ao usuário; tudo vai para o log.
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
    error_reporting(E_ALL);
    set_exception_handler('handle_exception');

    $logDir = ROOT_PATH . '/logs';
    if (is_dir($logDir) && is_writable($logDir)) {
        ini_set('error_log', $logDir . '/app.log');
    }
    date_default_timezone_set((string) config('timezone'));
    mb_internal_encoding('UTF-8');
}

function handle_exception(Throwable $e): void
{
    error_log(sprintf('%s: %s em %s:%d', get_class($e), $e->getMessage(), basename($e->getFile()), $e->getLine()));
    if (!headers_sent()) {
        http_response_code(500);
        header('Cache-Control: no-store');
    }
    if (defined('PONTO_API')) {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode(['ok' => false, 'error' => 'Erro interno. Tente novamente em instantes.']);
        return;
    }
    if (!headers_sent()) {
        header('Content-Type: text/html; charset=utf-8');
    }
    echo '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
       . '<title>Erro</title></head><body style="font-family:system-ui,sans-serif;padding:2rem;text-align:center">'
       . '<h1>Algo deu errado</h1><p>Não foi possível processar sua solicitação. Tente novamente em instantes.</p></body></html>';
}

/* ------------------------------------------------------------------ HTTPS / headers */

function is_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    if ((int) ($_SERVER['SERVER_PORT'] ?? 0) === 443) {
        return true;
    }
    return config('trust_proxy') === true
        && strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}

function enforce_https(): void
{
    if (config('force_https') === true && !is_https() && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
        $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
        if ($host !== '' && preg_match('/^[A-Za-z0-9.\-:\[\]]+$/', $host)) {
            header('Location: https://' . $host . ($_SERVER['REQUEST_URI'] ?? '/'), true, 301);
            exit;
        }
    }
}

function send_security_headers(): void
{
    header_remove('X-Powered-By');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
    header('Permissions-Policy: geolocation=(), camera=(), microphone=(), payment=()');
    header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; "
         . "font-src 'self'; connect-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'");
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');
    if (is_https()) {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
}

/* ------------------------------------------------------------------ sessão */

function start_secure_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');
    session_name('PONTOSESSID');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();

    $now = time();
    if (!isset($_SESSION['created_at'], $_SESSION['last_seen'])) {
        $_SESSION['created_at'] = $now;
        $_SESSION['last_seen']  = $now;
    }
    if ($now - (int) $_SESSION['last_seen'] > (int) config('session_idle')
        || $now - (int) $_SESSION['created_at'] > (int) config('session_max')) {
        $_SESSION = [];
        session_regenerate_id(true);
        $_SESSION['created_at'] = $now;
    }
    $_SESSION['last_seen'] = $now;

    // Troca periódica do ID da sessão.
    if (!isset($_SESSION['rotated_at'])) {
        $_SESSION['rotated_at'] = $now;
    } elseif ($now - (int) $_SESSION['rotated_at'] > 900) {
        session_regenerate_id(true);
        $_SESSION['rotated_at'] = $now;
    }
}

function destroy_session(): void
{
    $_SESSION = [];
    if (session_status() === PHP_SESSION_ACTIVE) {
        setcookie(session_name(), '', [
            'expires'  => time() - 3600,
            'path'     => '/',
            'secure'   => is_https(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_destroy();
    }
}

/* ------------------------------------------------------------------ CSRF / origem */

function csrf_token(): string
{
    if (empty($_SESSION['csrf']) || !is_string($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_verify(?string $token): bool
{
    return is_string($token) && $token !== ''
        && isset($_SESSION['csrf']) && is_string($_SESSION['csrf'])
        && hash_equals($_SESSION['csrf'], $token);
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
}

/** Se o navegador enviou Origin/Referer, ele precisa apontar para o mesmo host. */
function same_origin(): bool
{
    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    foreach (['HTTP_ORIGIN', 'HTTP_REFERER'] as $h) {
        if (!empty($_SERVER[$h])) {
            $p = parse_url((string) $_SERVER[$h]);
            if (!is_array($p) || empty($p['host'])) {
                return false;
            }
            $origin = strtolower($p['host'] . (isset($p['port']) ? ':' . $p['port'] : ''));
            return hash_equals($host, $origin);
        }
    }
    return true; // o token CSRF continua sendo obrigatório
}

/* ------------------------------------------------------------------ utilidades */

function e(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function redirect(string $path): never
{
    header('Location: ' . $path, true, 303);
    exit;
}

function json_out(array $data, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function client_ip(): string
{
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    if (config('trust_proxy') === true && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $first = trim(explode(',', (string) $_SERVER['HTTP_X_FORWARDED_FOR'])[0]);
        if (filter_var($first, FILTER_VALIDATE_IP)) {
            $ip = $first;
        }
    }
    return $ip;
}

function key_hash(string $value): string
{
    return hash_hmac('sha256', $value, (string) config('app_key'));
}

/* ------------------------------------------------------------------ rate limit */

function rate_limited(string $action, string $key, int $max, int $windowSeconds): bool
{
    $since = (new DateTimeImmutable('now', new DateTimeZone((string) config('timezone'))))
        ->modify('-' . $windowSeconds . ' seconds')->format('Y-m-d H:i:s');
    $stmt = db()->prepare('SELECT COUNT(*) FROM rate_limits WHERE action = ? AND key_hash = ? AND created_at > ?');
    $stmt->execute([$action, key_hash($key), $since]);
    return (int) $stmt->fetchColumn() >= $max;
}

function rate_limit_hit(string $action, string $key): void
{
    $now = new DateTimeImmutable('now', new DateTimeZone((string) config('timezone')));
    $stmt = db()->prepare('INSERT INTO rate_limits (action, key_hash, created_at) VALUES (?, ?, ?)');
    $stmt->execute([$action, key_hash($key), $now->format('Y-m-d H:i:s')]);
    if (random_int(1, 50) === 1) {
        $del = db()->prepare('DELETE FROM rate_limits WHERE created_at < ?');
        $del->execute([$now->modify('-1 day')->format('Y-m-d H:i:s')]);
    }
}

/* ------------------------------------------------------------------ cookies */

function set_app_cookie(string $name, string $value, int $expires): void
{
    setcookie($name, $value, [
        'expires'  => $expires,
        'path'     => '/',
        'secure'   => is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    $_COOKIE[$name] = $value;
}

function clear_app_cookie(string $name): void
{
    setcookie($name, '', [
        'expires'  => time() - 3600,
        'path'     => '/',
        'secure'   => is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    unset($_COOKIE[$name]);
}
