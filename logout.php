<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && same_origin() && csrf_verify((string) ($_POST['csrf_token'] ?? ''))) {
    $forget = ($_POST['forget'] ?? '') === '1';
    $uid = $_SESSION['user_id'] ?? null;
    if (is_int($uid)) {
        audit($uid, $forget ? 'logout.forget' : 'logout');
    }
    logout_user($forget);
}
redirect('index.php');
