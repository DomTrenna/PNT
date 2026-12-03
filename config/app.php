<?php
declare(strict_types=1);

if (!defined('PONTO_BOOT')) { http_response_code(403); exit; }

define('ROOT_PATH', dirname(__DIR__));

/**
 * Lê uma variável de ambiente: primeiro do arquivo .env (ou do arquivo indicado
 * em PONTO_ENV_FILE), depois das variáveis reais do servidor.
 */
function env(string $key, ?string $default = null): ?string
{
    static $vars = null;
    if ($vars === null) {
        $vars = [];
        $candidates = [];
        $custom = getenv('PONTO_ENV_FILE');
        if (is_string($custom) && $custom !== '') {
            $candidates[] = $custom;
        }
        $candidates[] = ROOT_PATH . '/.env';
        foreach ($candidates as $file) {
            if (!is_readable($file)) {
                continue;
            }
            $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            foreach ($lines as $line) {
                $line = trim($line);
                if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
                    continue;
                }
                [$k, $v] = explode('=', $line, 2);
                $k = trim($k);
                $v = trim($v);
                if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && substr($v, -1) === $v[0]) {
                    $v = substr($v, 1, -1);
                }
                $vars[$k] = $v;
            }
            break;
        }
    }
    if (array_key_exists($key, $vars)) {
        return $vars[$key];
    }
    $real = getenv($key);
    return $real !== false ? $real : $default;
}

function env_bool(string $key, bool $default = false): bool
{
    $v = env($key);
    if ($v === null) {
        return $default;
    }
    return in_array(strtolower($v), ['1', 'true', 'yes', 'on'], true);
}

/** Configuração central da aplicação. */
function config(string $key): mixed
{
    static $cfg = null;
    if ($cfg === null) {
        $tz = (string) env('APP_TIMEZONE', 'America/Sao_Paulo');
        if (!in_array($tz, DateTimeZone::listIdentifiers(), true)) {
            $tz = 'America/Sao_Paulo';
        }
        $appKey = (string) env('APP_KEY', '');
        if (strlen($appKey) < 32) {
            throw new RuntimeException('APP_KEY ausente ou curta demais (mínimo 32 caracteres). Veja o .env.example.');
        }
        $cfg = [
            'name'            => (string) env('APP_NAME', 'Controle de Ponto'),
            'env'             => (string) env('APP_ENV', 'production'),
            'timezone'        => $tz,
            'app_key'         => $appKey,
            // Tempo máximo (em horas) que uma jornada pode ficar aberta (permite virada de dia).
            'max_cycle_hours' => max(1, min(48, (int) env('MAX_CYCLE_HOURS', '16'))),
            'trust_proxy'     => env_bool('TRUST_PROXY', false),
            'force_https'     => env_bool('FORCE_HTTPS', false),
            'session_idle'    => 7200,    // 2 h sem atividade
            'session_max'     => 43200,   // 12 h no total
            'device_days'     => 180,
        ];
    }
    return $cfg[$key] ?? null;
}
