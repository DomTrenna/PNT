<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';

if (current_user() !== null) {
    redirect('dashboard.php');
}
if (empty($_COOKIE[COOKIE_LOGGEDOUT]) && login_by_device_cookie()) {
    redirect('dashboard.php');
}

$error = null;
$nick  = (string) ($_COOKIE[COOKIE_NICK] ?? '');
if (!is_string($nick) || mb_strlen($nick, 'UTF-8') > NICK_MAX) {
    $nick = '';
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $nick = clean_nickname((string) ($_POST['nickname'] ?? ''));
    $code = (string) ($_POST['recovery_code'] ?? '');
    $norm = normalize_nickname($nick);

    if (!same_origin() || !csrf_verify((string) ($_POST['csrf_token'] ?? ''))) {
        $error = 'Sessão expirada. Tente novamente.';
    } elseif (rate_limited('login', client_ip(), 10, 900) || rate_limited('login_nick', $norm, 6, 900)) {
        $error = 'Muitas tentativas. Aguarde alguns minutos e tente de novo.';
    } else {
        [$user, $method] = attempt_login($nick, $code);
        if ($user !== null) {
            login_user((int) $user['id']);
            if ($method === 'code') {
                issue_device_token((int) $user['id']);
            }
            set_app_cookie(COOKIE_NICK, (string) $user['nickname'], time() + 365 * 86400);
            audit((int) $user['id'], 'login.' . $method);
            redirect('dashboard.php');
        }
        rate_limit_hit('login', client_ip());
        rate_limit_hit('login_nick', $norm);
        audit(null, 'login.fail');
        $error = 'Não foi possível entrar. Em um dispositivo novo, informe também o código de recuperação.';
    }
}

page_head('Entrar', ['page' => 'login']);
?>
<section class="auth card">
  <div class="auth-logo"><?= icon('logo') ?></div>
  <h1>Entrar</h1>
  <p class="muted">Informe seu nickname para acessar o controle de ponto.</p>
<?php if (!empty($_COOKIE[COOKIE_LOGGEDOUT]) && $error === null && ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'): ?>
  <p class="alert alert-ok"><?= icon('check') ?>Você saiu da conta.</p>
<?php endif; ?>
<?php if ($error !== null): ?>
  <p class="alert alert-bad" role="alert"><?= icon('alert') ?><?= e($error) ?></p>
<?php endif; ?>
  <form method="post" action="index.php" novalidate data-nick-form>
    <?= csrf_field() ?>
    <label for="nickname">Nickname</label>
    <input id="nickname" name="nickname" type="text" value="<?= e($nick) ?>" minlength="<?= NICK_MIN ?>" maxlength="<?= NICK_MAX ?>"
           autocomplete="username" autocapitalize="off" spellcheck="false" required>
    <label for="recovery_code">Código de recuperação <span class="muted">(só em um dispositivo novo)</span></label>
    <input id="recovery_code" name="recovery_code" type="text" autocomplete="off" autocapitalize="characters" spellcheck="false" maxlength="24" placeholder="XXXX-XXXX-XXXX-XXXX">
    <button class="btn btn-primary btn-block" type="submit"><?= icon('login') ?>Entrar</button>
  </form>
  <p class="auth-alt">Ainda não tem um nickname? <a href="cadastro.php">Criar agora</a></p>
</section>
<?php page_foot();
