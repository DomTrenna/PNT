<?php
declare(strict_types=1);

if (!defined('PONTO_BOOT')) { http_response_code(403); exit; }

function page_head(string $title, array $o = []): void
{
    $user   = $o['user'] ?? null;
    $active = (string) ($o['active'] ?? '');
    $page   = (string) ($o['page'] ?? '');
    $name   = (string) config('name');
    ?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="theme-color" content="#2563eb">
<meta name="csrf-token" content="<?= e(csrf_token()) ?>">
<title><?= e($title) ?> · <?= e($name) ?></title>
<link rel="icon" type="image/svg+xml" href="assets/images/favicon.svg">
<link rel="stylesheet" href="assets/css/style.css">
<script src="assets/js/app.js" defer></script>
</head>
<body data-page="<?= e($page) ?>" data-tz="<?= e((string) config('timezone')) ?>" data-server-now="<?= time() ?>">
<header class="topbar">
  <div class="wrap topbar-in">
    <a class="brand" href="<?= $user ? 'dashboard.php' : 'index.php' ?>">
      <?= icon('logo') ?><span><?= e($name) ?></span>
    </a>
<?php if ($user): ?>
    <nav class="tabs" aria-label="Principal">
      <a href="dashboard.php" class="<?= $active === 'dashboard' ? 'is-active' : '' ?>"><?= icon('clock') ?><span>Registrar ponto</span></a>
      <a href="historico.php" class="<?= $active === 'historico' ? 'is-active' : '' ?>"><?= icon('list') ?><span>Consultar jornada</span></a>
    </nav>
    <details class="menu">
      <summary><?= icon('user') ?><span class="menu-nick"><?= e((string) $user['nickname']) ?></span></summary>
      <form class="menu-panel" method="post" action="logout.php">
        <?= csrf_field() ?>
        <button type="submit" class="btn btn-ghost btn-block"><?= icon('logout') ?>Sair</button>
        <button type="submit" name="forget" value="1" class="btn btn-ghost btn-block">Sair e esquecer este dispositivo</button>
      </form>
    </details>
<?php endif; ?>
  </div>
</header>
<main class="wrap main">
<?php
}

function page_foot(): void
{
    ?>
</main>
<div id="toasts" class="toasts" role="status" aria-live="polite"></div>
</body>
</html>
<?php
}
