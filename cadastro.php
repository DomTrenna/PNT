<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';

if (current_user() !== null) {
    redirect('dashboard.php');
}

$error = null;
$nick  = '';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $nick = clean_nickname((string) ($_POST['nickname'] ?? ''));
    if (!same_origin() || !csrf_verify((string) ($_POST['csrf_token'] ?? ''))) {
        $error = 'Sessão expirada. Tente novamente.';
    } elseif (rate_limited('register', client_ip(), 5, 3600)) {
        $error = 'Muitas tentativas de cadastro. Aguarde um pouco e tente novamente.';
    } else {
        rate_limit_hit('register', client_ip());
        [$user, $code, $err] = register_user($nick);
        if ($user === null) {
            $error = $err;
        } else {
            login_user((int) $user['id']);
            issue_device_token((int) $user['id']);
            set_app_cookie(COOKIE_NICK, (string) $user['nickname'], time() + 365 * 86400);
            $_SESSION['new_recovery_code'] = $code;
            audit((int) $user['id'], 'register');
            redirect('dashboard.php');
        }
    }
}

page_head('Criar nickname', ['page' => 'register']);
?>
<section class="auth card">
  <div class="auth-logo"><?= icon('logo') ?></div>
  <h1>Criar nickname</h1>
  <p class="muted">Basta escolher um nickname único. Sem senha, e-mail ou dados pessoais.</p>
<?php if ($error !== null): ?>
  <p class="alert alert-bad" role="alert"><?= icon('alert') ?><?= e($error) ?></p>
<?php endif; ?>
  <form method="post" action="cadastro.php" novalidate data-nick-form>
    <?= csrf_field() ?>
    <label for="nickname">Nickname</label>
    <input id="nickname" name="nickname" type="text" value="<?= e($nick) ?>" minlength="<?= NICK_MIN ?>" maxlength="<?= NICK_MAX ?>"
           autocomplete="username" autocapitalize="off" spellcheck="false" required>
    <p class="hint"><?= NICK_MIN ?> a <?= NICK_MAX ?> caracteres: letras, números, ponto, hífen e sublinhado. Maiúsculas e minúsculas contam como iguais.</p>
    <button class="btn btn-primary btn-block" type="submit">Criar e entrar</button>
  </form>
  <p class="auth-alt">Já tem um nickname? <a href="index.php">Entrar</a></p>
</section>
<?php page_foot();
