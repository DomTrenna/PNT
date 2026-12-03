<?php
declare(strict_types=1);

if (!defined('PONTO_BOOT')) { http_response_code(403); exit; }

/** Erro de regra de negócio, com mensagem segura para exibir ao usuário. */
class PontoException extends RuntimeException
{
    public function __construct(string $message, private int $httpCode = 422)
    {
        parent::__construct($message);
    }

    public function httpCode(): int
    {
        return $this->httpCode;
    }
}

/* ------------------------------------------------------------------ tempo */

function app_tz(): DateTimeZone
{
    static $tz = null;
    return $tz ??= new DateTimeZone((string) config('timezone'));
}

function now_dt(): DateTimeImmutable
{
    return new DateTimeImmutable('now', app_tz());
}

/** Timestamp truncado ao minuto: toda a contabilidade é feita em minutos exatos (sem arredondar). */
function ts_min(?string $dt): ?int
{
    if ($dt === null) {
        return null;
    }
    return intdiv((new DateTimeImmutable($dt, app_tz()))->getTimestamp(), 60) * 60;
}

/** Formata segundos como HH:MM (trunca os segundos restantes). */
function fmt_hm(int $seconds): string
{
    $m = intdiv(max(0, $seconds), 60);
    return sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
}

/* ------------------------------------------------------------------ marcações */

/** Whitelist: passo => coluna. Nunca vem do cliente diretamente. */
function step_columns(): array
{
    return [
        'entry'       => 'entry_time',
        'lunch_start' => 'lunch_start',
        'lunch_end'   => 'lunch_end',
        'exit'        => 'exit_time',
    ];
}

function step_label(?string $step): string
{
    return [
        'entry'       => 'Entrada',
        'lunch_start' => 'Saída para almoço',
        'lunch_end'   => 'Retorno do almoço',
        'exit'        => 'Saída',
    ][$step ?? ''] ?? '';
}

function next_step_of(array $r): ?string
{
    foreach (step_columns() as $step => $col) {
        if ($r[$col] === null) {
            return $step;
        }
    }
    return null;
}

function is_open_recent(array $r, DateTimeImmutable $now): bool
{
    if ($r['exit_time'] !== null) {
        return false;
    }
    $limit = (int) config('max_cycle_hours') * 3600;
    return (ts_min($r['entry_time']) ?? 0) + $limit > $now->getTimestamp();
}

function latest_record(PDO $pdo, int $userId, bool $lock = false): ?array
{
    $sql = 'SELECT * FROM time_records WHERE user_id = ? ORDER BY work_date DESC LIMIT 1' . ($lock ? ' FOR UPDATE' : '');
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$userId]);
    $row = $stmt->fetch();
    return $row === false ? null : $row;
}

function last_mark_ts(array $r): int
{
    $last = 0;
    foreach (step_columns() as $col) {
        if ($r[$col] !== null) {
            $last = max($last, (new DateTimeImmutable($r[$col], app_tz()))->getTimestamp());
        }
    }
    return $last;
}

/**
 * Registra a próxima marcação do usuário usando EXCLUSIVAMENTE o horário do servidor.
 * Toda a validação de sequência acontece aqui, dentro de uma transação com lock do usuário.
 */
function register_mark(int $userId, string $step): array
{
    $cols = step_columns();
    if (!isset($cols[$step])) {
        throw new PontoException('Marcação inválida.', 422);
    }
    $pdo    = db();
    $now    = now_dt();
    $nowStr = $now->format('Y-m-d H:i:s');
    $today  = $now->format('Y-m-d');

    $pdo->beginTransaction();
    try {
        // Serializa requisições simultâneas do mesmo usuário.
        $lock = $pdo->prepare("SELECT id FROM users WHERE id = ? AND status = 'active' FOR UPDATE");
        $lock->execute([$userId]);
        if ($lock->fetchColumn() === false) {
            throw new PontoException('Usuário indisponível.', 403);
        }

        $rec  = latest_record($pdo, $userId, true);
        $open = $rec !== null && is_open_recent($rec, $now);

        if ($step === 'entry') {
            if ($open) {
                throw new PontoException('Já existe uma jornada em andamento. Conclua-a antes de registrar nova entrada.', 409);
            }
            if ($rec !== null && $rec['work_date'] === $today) {
                throw new PontoException(
                    $rec['exit_time'] !== null
                        ? 'A jornada de hoje já foi concluída.'
                        : 'A jornada de hoje está incompleta e não pode ser reaberta.',
                    409
                );
            }
            $ins = $pdo->prepare('INSERT INTO time_records (user_id, work_date, entry_time) VALUES (?, ?, ?)');
            $ins->execute([$userId, $today, $nowStr]);
        } else {
            if (!$open) {
                throw new PontoException('Não há jornada em andamento. Registre a entrada primeiro.', 409);
            }
            $expected = next_step_of($rec);
            if ($expected !== $step) {
                $msg = $rec[$cols[$step]] !== null
                    ? 'Esta marcação já foi registrada.'
                    : 'Marcação fora de sequência. Próxima marcação: ' . step_label($expected) . '.';
                throw new PontoException($msg, 409);
            }
            if ($now->getTimestamp() < last_mark_ts($rec)) {
                throw new PontoException('Horário do servidor anterior à última marcação. Tente novamente.', 409);
            }
            $col = $cols[$step]; // vem da whitelist acima
            $upd = $pdo->prepare("UPDATE time_records SET {$col} = ? WHERE id = ? AND user_id = ? AND {$col} IS NULL");
            $upd->execute([$nowStr, $rec['id'], $userId]);
            if ($upd->rowCount() !== 1) {
                throw new PontoException('Esta marcação já foi registrada.', 409);
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    audit($userId, 'mark.' . $step, $nowStr);
    return day_state($userId);
}

/* ------------------------------------------------------------------ cálculos */

function record_metrics(array $r): array
{
    $e  = ts_min($r['entry_time']);
    $ls = ts_min($r['lunch_start']);
    $le = ts_min($r['lunch_end']);
    $x  = ts_min($r['exit_time']);

    $morning   = ($e !== null && $ls !== null) ? max(0, $ls - $e) : 0;
    $afternoon = ($le !== null && $x !== null) ? max(0, $x - $le) : 0;
    $break     = ($ls !== null && $le !== null) ? max(0, $le - $ls) : 0;

    return [
        'worked'   => $morning + $afternoon,
        'break'    => $break,
        'complete' => $e !== null && $ls !== null && $le !== null && $x !== null,
    ];
}

function row_status(array $r, DateTimeImmutable $now): string
{
    if (record_metrics($r)['complete']) {
        return 'complete';
    }
    return is_open_recent($r, $now) ? 'in_progress' : 'incomplete';
}

function fmt_mark(?string $dt, string $workDate): ?string
{
    if ($dt === null) {
        return null;
    }
    $d = new DateTimeImmutable($dt, app_tz());
    $s = $d->format('H:i');
    $days = (int) (new DateTimeImmutable($workDate, app_tz()))->diff($d->setTime(0, 0))->format('%a');
    return $days > 0 ? $s . ' (+' . $days . 'd)' : $s;
}

function marks_of(array $r): array
{
    $out = [];
    foreach (step_columns() as $step => $col) {
        $out[$step] = fmt_mark($r[$col], (string) $r['work_date']);
    }
    return $out;
}

/** Estado da jornada exibida no painel (registro de hoje ou jornada ainda aberta). */
function day_state(int $userId): array
{
    $now = now_dt();
    $rec = latest_record(db(), $userId);
    if ($rec !== null && !($rec['work_date'] === $now->format('Y-m-d') || is_open_recent($rec, $now))) {
        $rec = null;
    }
    return build_state($rec, $now);
}

function build_state(?array $rec, DateTimeImmutable $now): array
{
    $empty = ['entry' => null, 'lunch_start' => null, 'lunch_end' => null, 'exit' => null];
    if ($rec === null) {
        return [
            'date' => $now->format('Y-m-d'), 'marks' => $empty, 'next' => 'entry', 'next_label' => step_label('entry'),
            'status' => 'none', 'worked_min' => 0, 'break_min' => 0, 'worked' => '00:00', 'break' => '00:00',
            'running' => null, 'server_now' => $now->getTimestamp(),
        ];
    }
    $m      = record_metrics($rec);
    $status = row_status($rec, $now);
    $next   = $status === 'in_progress' ? next_step_of($rec) : null;

    $running = null;
    if ($status === 'in_progress') {
        if ($rec['lunch_start'] === null) {
            $running = ['kind' => 'work', 'since' => ts_min($rec['entry_time'])];
        } elseif ($rec['lunch_end'] === null) {
            $running = ['kind' => 'break', 'since' => ts_min($rec['lunch_start'])];
        } else {
            $running = ['kind' => 'work', 'since' => ts_min($rec['lunch_end'])];
        }
    }
    return [
        'date'       => (string) $rec['work_date'],
        'marks'      => marks_of($rec),
        'next'       => $next,
        'next_label' => step_label($next),
        'status'     => $status,
        'worked_min' => intdiv($m['worked'], 60),
        'break_min'  => intdiv($m['break'], 60),
        'worked'     => fmt_hm($m['worked']),
        'break'      => fmt_hm($m['break']),
        'running'    => $running,
        'server_now' => $now->getTimestamp(),
    ];
}

/* ------------------------------------------------------------------ histórico */

function fetch_range(int $userId, string $from, string $to): array
{
    $stmt = db()->prepare(
        'SELECT * FROM time_records WHERE user_id = ? AND work_date BETWEEN ? AND ? ORDER BY work_date DESC'
    );
    $stmt->execute([$userId, $from, $to]);
    return $stmt->fetchAll();
}

/** Totais: só jornadas COMPLETAS entram na soma; as demais são apenas contadas. */
function summarize(array $rows, DateTimeImmutable $now): array
{
    $work = 0;
    $break = 0;
    $incomplete = 0;
    $complete = 0;
    foreach ($rows as $r) {
        $st = row_status($r, $now);
        if ($st === 'complete') {
            $m = record_metrics($r);
            $work  += $m['worked'];
            $break += $m['break'];
            $complete++;
        } elseif ($st === 'incomplete') {
            $incomplete++;
        }
    }
    return [
        'total' => fmt_hm($work), 'break' => fmt_hm($break),
        'total_min' => intdiv($work, 60),
        'complete_days' => $complete, 'incomplete_days' => $incomplete,
    ];
}

function parse_ymd(string $s): ?DateTimeImmutable
{
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $s, app_tz());
    return ($d !== false && $d->format('Y-m-d') === $s) ? $d : null;
}

function history_data(int $userId, ?string $from, ?string $to): array
{
    $now        = now_dt();
    $today      = $now->setTime(0, 0);
    $weekStart  = $today->modify('monday this week');
    $monthStart = $today->modify('first day of this month');

    $fromD = $from !== null && $from !== '' ? parse_ymd($from) : $monthStart;
    $toD   = $to !== null && $to !== '' ? parse_ymd($to) : $today;
    if ($fromD === null || $toD === null) {
        throw new PontoException('Data inválida. Use o formato AAAA-MM-DD.', 422);
    }
    if ($toD < $fromD) {
        throw new PontoException('A data final deve ser igual ou posterior à data inicial.', 422);
    }
    if ($fromD->diff($toD)->days > 366) {
        throw new PontoException('O período máximo de consulta é de 366 dias.', 422);
    }

    $earliest = min($weekStart, $monthStart);
    $recent   = fetch_range($userId, $earliest->format('Y-m-d'), $today->format('Y-m-d'));
    $inRange  = static fn(string $start) => array_values(array_filter($recent, static fn($r) => $r['work_date'] >= $start));
    $todayRows = array_values(array_filter($recent, static fn($r) => $r['work_date'] === $today->format('Y-m-d')));

    $periodRows = fetch_range($userId, $fromD->format('Y-m-d'), $toD->format('Y-m-d'));
    $weekdays   = ['dom', 'seg', 'ter', 'qua', 'qui', 'sex', 'sáb'];

    $days = [];
    foreach ($periodRows as $r) {
        $m  = record_metrics($r);
        $st = row_status($r, $now);
        $d  = new DateTimeImmutable((string) $r['work_date'], app_tz());
        $days[] = [
            'date'       => $r['work_date'],
            'date_label' => $d->format('d/m/Y'),
            'weekday'    => $weekdays[(int) $d->format('w')],
            'marks'      => marks_of($r),
            'worked'     => $st === 'complete' ? fmt_hm($m['worked']) : null,
            'break'      => $m['break'] > 0 ? fmt_hm($m['break']) : null,
            'status'     => $st,
        ];
    }

    return [
        'ranges' => [
            'today' => $today->format('Y-m-d'),
            'week_start' => $weekStart->format('Y-m-d'),
            'month_start' => $monthStart->format('Y-m-d'),
        ],
        'from'   => $fromD->format('Y-m-d'),
        'to'     => $toD->format('Y-m-d'),
        'totals' => [
            'today'  => summarize($todayRows, $now),
            'week'   => summarize($inRange($weekStart->format('Y-m-d')), $now),
            'month'  => summarize($inRange($monthStart->format('Y-m-d')), $now),
            'period' => summarize($periodRows, $now),
        ],
        'days'   => $days,
    ];
}

/* ------------------------------------------------------------------ API helpers / auditoria / UI */

function api_boot(string $method): array
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== $method) {
        header('Allow: ' . $method);
        json_out(['ok' => false, 'error' => 'Método não permitido.'], 405);
    }
    $user = current_user();
    if ($user === null) {
        json_out(['ok' => false, 'error' => 'Sessão expirada. Entre novamente.'], 401);
    }
    if ($method === 'POST') {
        if (!same_origin() || !csrf_verify((string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
            json_out(['ok' => false, 'error' => 'Requisição inválida. Recarregue a página.'], 403);
        }
    }
    return $user;
}

function api_mark(string $step): never
{
    $user = api_boot('POST');
    $uid  = (int) $user['id'];
    // O corpo da requisição é ignorado de propósito: o horário é sempre o do servidor.
    if (rate_limited('mark', (string) $uid, 20, 60)) {
        json_out(['ok' => false, 'error' => 'Muitas requisições. Aguarde um instante.'], 429);
    }
    rate_limit_hit('mark', (string) $uid);
    try {
        $state = register_mark($uid, $step);
        $time  = $state['marks'][$step] ?? '';
        json_out(['ok' => true, 'message' => step_label($step) . ' registrada às ' . $time . '.', 'state' => $state]);
    } catch (PontoException $e) {
        json_out(['ok' => false, 'error' => $e->getMessage(), 'state' => day_state($uid)], $e->httpCode());
    }
}

function audit(?int $userId, string $event, string $details = ''): void
{
    try {
        $stmt = db()->prepare('INSERT INTO audit_log (user_id, event, details, ip_hash, created_at) VALUES (?, ?, ?, ?, ?)');
        $stmt->execute([$userId, $event, mb_substr($details, 0, 250), key_hash(client_ip()), now_dt()->format('Y-m-d H:i:s')]);
    } catch (Throwable $e) {
        error_log('audit falhou: ' . $e->getMessage());
    }
}

function icon(string $name): string
{
    return '<svg class="icon" aria-hidden="true" focusable="false"><use href="assets/images/icons.svg#i-' . e($name) . '"></use></svg>';
}
