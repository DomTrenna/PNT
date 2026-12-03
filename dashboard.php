<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';

$user  = require_login();
$state = day_state((int) $user['id']);

$recovery = $_SESSION['new_recovery_code'] ?? null;
unset($_SESSION['new_recovery_code']);

$endpoints = [
    'entry'       => 'api/clock-in.php',
    'lunch_start' => 'api/lunch-start.php',
    'lunch_end'   => 'api/lunch-end.php',
    'exit'        => 'api/clock-out.php',
];
$cards = [
    'entry'       => ['Entrada', 'login'],
    'lunch_start' => ['Saída para almoço', 'coffee'],
    'lunch_end'   => ['Retorno do almoço', 'back'],
    'exit'        => ['Saída', 'logout'],
];
$statusLabels = [
    'none' => 'Nenhuma marcação hoje', 'in_progress' => 'Jornada em andamento',
    'complete' => 'Jornada concluída', 'incomplete' => 'Jornada incompleta',
];
$hasNext = $state['next'] !== null;
$btnText = $hasNext
    ? 'Registrar ' . $state['next_label']
    : ($state['status'] === 'complete' ? 'Jornada de hoje concluída' : 'Jornada incompleta');

page_head('Registrar ponto', ['user' => $user, 'active' => 'dashboard', 'page' => 'dashboard']);
?>
<?php if (is_string($recovery)): ?>
<section class="card recovery" role="alert">
  <h2><?= icon('shield') ?>Guarde seu código de recuperação</h2>
  <p>Como não há senha, este código é a única forma de acessar sua conta em outro dispositivo ou depois de limpar os cookies.
     <strong>Ele aparece somente agora.</strong></p>
  <div class="recovery-row">
    <code id="recovery-code"><?= e($recovery) ?></code>
    <button type="button" class="btn btn-ghost" data-copy="#recovery-code"><?= icon('copy') ?>Copiar</button>
  </div>
</section>
<?php endif; ?>

<section class="hero card" id="dashboard" data-state="<?= e((string) json_encode($state, JSON_UNESCAPED_UNICODE)) ?>">
  <div class="hero-top">
    <div>
      <p class="muted small">Olá, <strong><?= e((string) $user['nickname']) ?></strong></p>
      <p class="date" id="today-date">&nbsp;</p>
    </div>
    <div class="clock" id="clock" aria-label="Hora do servidor">--:--:--</div>
  </div>
  <div class="hero-total">
    <div>
      <span class="label">Total trabalhado hoje</span>
      <strong class="total" id="total-worked"><?= e($state['worked']) ?></strong>
      <span class="live" id="live-flag" hidden>em andamento</span>
    </div>
    <div class="hero-side">
      <span class="label">Intervalo</span>
      <strong id="total-break"><?= e($state['break']) ?></strong>
    </div>
  </div>
  <span class="badge badge-<?= e($state['status']) ?>" id="day-status"><?= e($statusLabels[$state['status']]) ?></span>
</section>

<section class="marks" aria-label="Marcações do dia">
<?php foreach ($cards as $step => [$label, $ico]):
    $time = $state['marks'][$step]; ?>
  <article class="card mark <?= $time !== null ? 'is-done' : '' ?> <?= $state['next'] === $step ? 'is-next' : '' ?>" data-mark="<?= e($step) ?>">
    <div class="mark-ico"><?= icon($ico) ?></div>
    <h3><?= e($label) ?></h3>
    <strong class="mark-time"><?= e($time ?? '--:--') ?></strong>
    <span class="chip"><?= $time !== null ? 'Registrado' : 'Pendente' ?></span>
  </article>
<?php endforeach; ?>
</section>

<section class="actions">
  <button type="button" id="mark-btn" class="btn btn-primary btn-lg" data-endpoints="<?= e((string) json_encode($endpoints)) ?>" <?= $hasNext ? '' : 'disabled' ?>>
    <?= icon('clock') ?><span id="mark-btn-text"><?= e($btnText) ?></span>
  </button>
  <a class="btn btn-outline btn-lg" href="historico.php"><?= icon('list') ?>Consultar jornada</a>
</section>
<p class="hint center">O horário é sempre o do servidor e as marcações não podem ser alteradas depois de registradas.</p>
<?php page_foot();
