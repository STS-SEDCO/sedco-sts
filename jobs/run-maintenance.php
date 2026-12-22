<?php
declare(strict_types=1);

// Only the host's scheduler can invoke this file.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/includes/auth.php';
try {
    $ran = sts_with_lock('maintenance', function (): void {
        sts_ensure_sla_escalations();
        $users = db()->query('SELECT id, role, department FROM users WHERE is_active = 1 AND role IN ("staff","head_of_department","head_of_division")');
        $count = 0;
        while ($user = $users->fetch_assoc()) {
            sts_ensure_followup_notifications($user);
            $count++;
        }
        $users->free();
        // Expired reset credentials need not remain in the database.
        db()->query('DELETE FROM password_reset_tokens WHERE expires_at < NOW()');
        $retries = sts_retry_queued_email();
        echo "STS maintenance: checked $count accounts; processed $retries queued mail records.\n";
    });
    if (!$ran) echo "STS maintenance already running.\n";
} catch (Throwable $error) {
    fwrite(STDERR, "STS maintenance failed. Check database migrations and host mail configuration.\n");
    exit(1);
}
