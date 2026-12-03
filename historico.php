<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';

$user = require_login();

page_head('Consultar jornada', ['user' => $user, 'active' => 'historico', 'page' => 'history']);
?>
<section class="card filters">
  <h1 class="h2">Consultar jornada</h1>
  <form id="filter-form" class="filter-grid" novalidate>
    <div><label for="from">De</label><input type="date" id="from" name="from"></div>
    <div><label for="to">Até</label><input type="date" id="to" name="to"></div>
    <button class="btn btn-primary" type="submit"><?= icon('calendar') ?>Filtrar</button>
  </form>
  <div class="quick">
    <button type="button" class="btn btn-ghost" data-range="today">Hoje</button>
    <button type="button" class="btn btn-ghost" data-range="week">Esta semana</button>
    <button type="button" class="btn btn-ghost" data-range="month">Este mês</button>
  </div>
  <p id="filter-error" class="alert alert-bad" role="alert" hidden></p>
</section>

<noscript><p class="alert alert-bad">É necessário habilitar o JavaScript para consultar o histórico.</p></noscript>

<section class="summary" id="summary" aria-live="polite">
  <article class="card sum"><span class="label">Hoje</span><strong id="sum-today">--:--</strong><span class="small muted" id="sum-today-note"></span></article>
  <article class="card sum"><span class="label">Esta semana</span><strong id="sum-week">--:--</strong><span class="small muted" id="sum-week-note"></span></article>
  <article class="card sum"><span class="label">Este mês</span><strong id="sum-month">--:--</strong><span class="small muted" id="sum-month-note"></span></article>
  <article class="card sum sum-main"><span class="label">Período filtrado</span><strong id="sum-period">--:--</strong><span class="small muted" id="sum-period-note"></span></article>
</section>

<section class="card table-card">
  <div class="table-wrap">
    <table class="table" id="history-table">
      <thead>
        <tr><th>Data</th><th>Entrada</th><th>Saída almoço</th><th>Retorno</th><th>Saída</th><th>Intervalo</th><th>Trabalhado</th><th>Status</th></tr>
      </thead>
      <tbody id="history-body"><tr><td colspan="8" class="muted center">Carregando…</td></tr></tbody>
    </table>
  </div>
  <p class="hint">Totais somam apenas jornadas concluídas (as quatro marcações). Dias incompletos aparecem como tal e não entram na soma.</p>
</section>
<?php page_foot();
