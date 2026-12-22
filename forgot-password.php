<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/password-recovery.php';
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
$submitted = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $submitted = true;
    if (time() - (int) ($_SESSION['password_reset_requested_at'] ?? 0) >= 30) {
        $_SESSION['password_reset_requested_at'] = time();
        try {
            sts_request_password_reset(trim((string) ($_POST['email'] ?? '')));
        } catch (Throwable) {
            error_log('STS password recovery request could not be processed.');
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="referrer" content="no-referrer">
<title>Forgot password | SEDCO STS</title>
<link rel="stylesheet" href="password-recovery.css?v=1">
</head>
<body>
<main class="recovery-card">
<img src="assets/sedco-logo.png" width="48" height="48" alt="SEDCO">
<h1>Forgot password</h1>

<?php if ($submitted): ?>
<p role="status">If an active account exists and password recovery is configured, a reset link will be sent. Check your inbox or contact the system administrator.</p>
<?php else: ?>
<p>Enter your registered email address to request a password reset link.</p>
<form method="post" action="forgot-password.php">
<?= csrf_field() ?>
<label for="email">Email address</label>
<input id="email" name="email" type="email" autocomplete="email" required maxlength="190">
<button type="submit">Send reset link</button>
</form>
<?php endif; ?>
<a href="login.php">Back to sign in</a>
</main>
</body>
</html>