<?php
declare(strict_types=1);

if (!defined('PONTO_BOOT')) { http_response_code(403); exit; }

const COOKIE_DEVICE    = 'ponto_device';
const COOKIE_NICK      = 'ponto_nick';
const COOKIE_LOGGEDOUT = 'ponto_loggedout';
const NICK_MIN = 3;
const NICK_MAX = 20;

/* ------------------------------------------------------------------ nickname */

function clean_nickname(string $s): string
{
    if (class_exists('Normalizer')) {
        $n = Normalizer::normalize($s, Normalizer::FORM_C);
        if (is_string($n)) {
            $s = $n;
        }
    }
    return (string) preg_replace('/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', $s);
}

function normalize_nickname(string $s): string
{
    return mb_strtolower(clean_nickname($s), 'UTF-8');
}

/** Retorna null se válido; senão a mensagem de erro. */
function nickname_error(string $nick): ?string
{
    $len = mb_strlen($nick, 'UTF-8');
    if ($len < NICK_MIN || $len > NICK_MAX) {
        return 'O nickname deve ter entre ' . NICK_MIN . ' e ' . NICK_MAX . ' caracteres.';
    }
    if (!preg_match('/^[\p{L}\p{N}][\p{L}\p{N}_.\-]*$/u', $nick)) {
        return 'Use apenas letras, números, ponto, hífen e sublinhado, começando por letra ou número (sem espaços).';
    }
    return null;
}

/* ------------------------------------------------------------------ código de recuperação */

function generate_recovery_code(): string
{
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // sem I, O, 0, 1
    $out = '';
    for ($i = 0; $i < 16; $i++) {
        $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        if ($i % 4 === 3 && $i < 15) {
            $out .= '-';
        }
    }
    return $out;
}

function normalize_recovery_code(string $s): string
{
    return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $s));
}

/* ------------------------------------------------------------------ cadastro / login */

/** @return array{0:?array,1:?string,2:?string} [usuário, código de recuperação, erro] */
function register_user(string $nick): array
{
    $err = nickname_error($nick);
    if ($err !== null) {
        return [null, null, $err];
    }
    $code = generate_recovery_code();
    $hash = password_hash(normalize_recovery_code($code), PASSWORD_DEFAULT);
    try {
        $stmt = db()->prepare('INSERT INTO users (nickname, nickname_normalized, recovery_code_hash) VALUES (?, ?, ?)');
        $stmt->execute([$nick, normalize_nickname($nick), $hash]);
    } catch (PDOException $e) {
        if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
            return [null, null, 'Este nickname já está em uso. Escolha outro.'];
        }
        throw $e;
    }
    $id = (int) db()->lastInsertId();
    return [['id' => $id, 'nickname' => $nick], $code, null];
}

function find_user_by_nick(string $nick): ?array
{
    $stmt = db()->prepare('SELECT id, nickname, recovery_code_hash, status FROM users WHERE nickname_normalized = ? LIMIT 1');
    $stmt->execute([normalize_nickname($nick)]);
    $row = $stmt->fetch();
    return $row === false ? null : $row;
}

/**
 * Entrada de usuário existente. Sem senha, a prova de identidade é:
 *  (a) cookie de dispositivo confiável emitido a este navegador, ou
 *  (b) o código de recuperação gerado no cadastro.
 * A resposta de falha é sempre a mesma (não revela se o nickname existe).
 *
 * @return array{0:?array,1:string} [usuário, método: 'device'|'code'|'']
 */
function attempt_login(string $nick, string $codeInput): array
{
    $user = find_user_by_nick($nick);
    $code = normalize_recovery_code($codeInput);

    if ($user === null || $user['status'] !== 'active') {
        // Gasta o mesmo tempo de uma verificação real.
        password_verify($code !== '' ? $code : 'x', password_hash('dummy-value', PASSWORD_DEFAULT));
        return [null, ''];
    }
    if ($code === '') {
        return device_user_id() === (int) $user['id'] ? [$user, 'device'] : [null, ''];
    }
    return password_verify($code, (string) $user['recovery_code_hash']) ? [$user, 'code'] : [null, ''];
}

function login_user(int $userId): void
{
    session_regenerate_id(true);
    $_SESSION['user_id']    = $userId;
    $_SESSION['created_at'] = time();
    $_SESSION['rotated_at'] = time();
    unset($_SESSION['csrf']);
    $stmt = db()->prepare('UPDATE users SET last_login_at = ? WHERE id = ?');
    $stmt->execute([now_dt()->format('Y-m-d H:i:s'), $userId]);
    clear_app_cookie(COOKIE_LOGGEDOUT);
}

function current_user(): ?array
{
    $id = $_SESSION['user_id'] ?? null;
    if (!is_int($id)) {
        return null;
    }
    $stmt = db()->prepare("SELECT id, nickname FROM users WHERE id = ? AND status = 'active' LIMIT 1");
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if ($row === false) {
        unset($_SESSION['user_id']);
        return null;
    }
    return $row;
}

function require_login(): array
{
    $user = current_user();
    if ($user === null) {
        redirect('index.php');
    }
    return $user;
}

function logout_user(bool $forgetDevice): void
{
    if ($forgetDevice) {
        $p = parse_device_cookie();
        if ($p !== null) {
            $stmt = db()->prepare('DELETE FROM user_devices WHERE selector = ?');
            $stmt->execute([$p[0]]);
        }
        clear_app_cookie(COOKIE_DEVICE);
    }
    destroy_session();
    set_app_cookie(COOKIE_LOGGEDOUT, '1', 0);
}

/* ------------------------------------------------------------------ dispositivo confiável */

function issue_device_token(int $userId): void
{
    $selector  = bin2hex(random_bytes(8));
    $validator = bin2hex(random_bytes(32));
    $expires   = time() + (int) config('device_days') * 86400;
    $now       = now_dt();

    $stmt = db()->prepare(
        'INSERT INTO user_devices (user_id, selector, token_hash, created_at, last_used_at, expires_at) VALUES (?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $userId, $selector, hash('sha256', $validator),
        $now->format('Y-m-d H:i:s'), $now->format('Y-m-d H:i:s'),
        $now->setTimestamp($expires)->format('Y-m-d H:i:s'),
    ]);

    // Mantém no máximo 10 dispositivos por usuário e remove expirados.
    $clean = db()->prepare(
        'DELETE FROM user_devices WHERE user_id = ? AND (expires_at < ? OR id NOT IN '
        . '(SELECT id FROM (SELECT id FROM user_devices WHERE user_id = ? ORDER BY id DESC LIMIT 10) t))'
    );
    $clean->execute([$userId, $now->format('Y-m-d H:i:s'), $userId]);

    set_app_cookie(COOKIE_DEVICE, $selector . '.' . $validator, $expires);
}

/** @return array{0:string,1:string}|null [selector, validator] */
function parse_device_cookie(): ?array
{
    $c = $_COOKIE[COOKIE_DEVICE] ?? null;
    if (!is_string($c) || !preg_match('/^([a-f0-9]{16})\.([a-f0-9]{64})$/', $c, $m)) {
        return null;
    }
    return [$m[1], $m[2]];
}

function device_user_id(): ?int
{
    $p = parse_device_cookie();
    if ($p === null) {
        return null;
    }
    $stmt = db()->prepare(
        "SELECT d.id, d.user_id, d.token_hash, d.expires_at, d.last_used_at FROM user_devices d "
        . "JOIN users u ON u.id = d.user_id AND u.status = 'active' WHERE d.selector = ? LIMIT 1"
    );
    $stmt->execute([$p[0]]);
    $row = $stmt->fetch();
    if ($row === false || !hash_equals((string) $row['token_hash'], hash('sha256', $p[1]))) {
        return null;
    }
    $now = now_dt();
    if (new DateTimeImmutable((string) $row['expires_at'], app_tz()) <= $now) {
        return null;
    }
    if (new DateTimeImmutable((string) $row['last_used_at'], app_tz()) < $now->modify('-1 day')) {
        $up = db()->prepare('UPDATE user_devices SET last_used_at = ? WHERE id = ?');
        $up->execute([$now->format('Y-m-d H:i:s'), $row['id']]);
    }
    return (int) $row['user_id'];
}

function login_by_device_cookie(): bool
{
    $id = device_user_id();
    if ($id === null) {
        return false;
    }
    login_user($id);
    return true;
}
