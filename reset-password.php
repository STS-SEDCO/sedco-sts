<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/password-recovery.php';
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
$token = (string) ($_POST['token'] ?? $_GET['token'] ?? '');
$error = null;
$validFormat = preg_match('/^[a-f0-9]{64}$/D', $token) === 1;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $password = (string) ($_POST['password'] ?? '');
    if (strlen($password) < 12 || strlen($password) > 72 || str_contains($password, "\0") || $password !== (string) ($_POST['confirmation'] ?? '')) {
        $error = 'Enter matching passwords between 12 and 72 bytes.';
    } else {
        try {
            if (sts_reset_password($token, $password)) {
                $_SESSION = [];
                session_regenerate_id(true);
                header('Location: login.php?password_reset=1');
                exit;
            }
        } catch (Throwable) {
            error_log('STS password reset could not be processed.');
        }
        $error = 'This reset link is invalid or expired. Request a new link.';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="referrer" content="no-referrer">
<title>Reset password | SEDCO STS</title>
<link rel="stylesheet" href="password-recovery.css?v=1">
</head>
<body>
<main class="recovery-card">
<img src="assets/sedco-logo.png" width="48" height="48" alt="SEDCO">
<h1>Reset password</h1>

<?php if ($validFormat): ?>
<p>Choose a new password. The reset link is valid for 30 minutes and can only be used once.</p>
<?php if ($error): ?><p role="alert"><?= e($error) ?></p><?php endif; ?>
<form method="post" action="reset-password.php">
<?= csrf_field() ?>
<input type="hidden" name="token" value="<?= e($token) ?>">
<label for="password">New password</label>
<input id="password" name="password" type="password" autocomplete="new-password" minlength="12" maxlength="72" required>
<label for="confirmation">Confirm password</label>
<input id="confirmation" name="confirmation" type="password" autocomplete="new-password" minlength="12" maxlength="72" required>
<button type="submit">Reset password</button>
</form>
<?php else: ?>
<p role="alert">This reset link is invalid or expired.</p>
<?php endif; ?>
<a href="forgot-password.php">Request a new link</a>
<a href="login.php">Back to sign in</a>
</main>
</body>
</html>