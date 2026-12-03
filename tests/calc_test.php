<?php
declare(strict_types=1);
// Teste dos cálculos (não usa banco). Execute:  php tests/calc_test.php
define('PONTO_BOOT', true);
putenv('APP_KEY=' . str_repeat('k', 40));
putenv('APP_TIMEZONE=America/Sao_Paulo');
require __DIR__ . '/../config/app.php';
require __DIR__ . '/../config/database.php';
require __DIR__ . '/../includes/security.php';
require __DIR__ . '/../includes/functions.php';
require __DIR__ . '/../includes/auth.php';
date_default_timezone_set('America/Sao_Paulo');

$fail = 0;
function check(string $name, mixed $got, mixed $want): void
{
    global $fail;
    if ($got === $want) { echo "OK   $name\n"; return; }
    $fail++;
    echo "FAIL $name  (obtido: " . var_export($got, true) . ", esperado: " . var_export($want, true) . ")\n";
}
$rec = fn(array $o) => $o + ['entry_time' => null, 'lunch_start' => null, 'lunch_end' => null, 'exit_time' => null, 'work_date' => '2026-12-03'];

// Exemplo da especificação: 08:00 / 12:00 / 13:00 / 17:00 => 8h trabalhadas, 1h de intervalo
$m = record_metrics($rec(['entry_time' => '2026-12-03 08:00:00', 'lunch_start' => '2026-12-03 12:00:00', 'lunch_end' => '2026-12-03 13:00:00', 'exit_time' => '2026-12-03 17:00:00']));
check('total 8h', fmt_hm($m['worked']), '08:00');
check('intervalo 1h', fmt_hm($m['break']), '01:00');
check('jornada completa', $m['complete'], true);

// Segundos não geram erro de arredondamento (tudo é truncado ao minuto)
$m = record_metrics($rec(['entry_time' => '2026-12-03 08:00:59', 'lunch_start' => '2026-12-03 12:00:01', 'lunch_end' => '2026-12-03 13:00:30', 'exit_time' => '2026-12-03 17:00:10']));
check('truncamento por minuto', fmt_hm($m['worked']), '08:00');

// Jornada incompleta não é concluída
$m = record_metrics($rec(['entry_time' => '2026-12-03 08:00:00', 'lunch_start' => '2026-12-03 12:00:00']));
check('incompleta', $m['complete'], false);
check('manhã parcial', fmt_hm($m['worked']), '04:00');

// Virada de dia: 22:00 -> 02:00 | 02:30 -> 06:30  => 8h
$m = record_metrics($rec(['entry_time' => '2026-12-03 22:00:00', 'lunch_start' => '2026-12-04 02:00:00', 'lunch_end' => '2026-12-04 02:30:00', 'exit_time' => '2026-12-04 06:30:00']));
check('virada de dia: total', fmt_hm($m['worked']), '08:00');
check('virada de dia: intervalo', fmt_hm($m['break']), '00:30');
check('rótulo +1d', fmt_mark('2026-12-04 02:00:00', '2026-12-03'), '02:00 (+1d)');

// Próximo passo
check('próximo: entrada', next_step_of($rec([])), 'entry');
check('próximo: almoço', next_step_of($rec(['entry_time' => 'x'])), 'lunch_start');
check('concluída: nenhum', next_step_of($rec(['entry_time' => 'x', 'lunch_start' => 'x', 'lunch_end' => 'x', 'exit_time' => 'x'])), null);

// Nickname
check('nick válido', nickname_error('Maria_01'), null);
check('nick curto', nickname_error('ab') !== null, true);
check('nick com espaço', nickname_error('ana maria') !== null, true);
check('nick normalizado', normalize_nickname('  MaRiA '), 'maria');
check('código recuperação', (bool) preg_match('/^[A-Z2-9]{4}(-[A-Z2-9]{4}){3}$/', generate_recovery_code()), true);

exit($fail > 0 ? 1 : 0);
