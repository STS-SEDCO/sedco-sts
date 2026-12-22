<?php
declare(strict_types=1);

function sts_request_password_reset(string $email): void
{
    $base = sts_public_base_url();
    if ($base === null || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return;
    }
    $db = db();
    $db->begin_transaction();
    try {
        // Lock the user first in both request and consumption paths.
        $stmt = $db->prepare('SELECT id, email, password FROM users WHERE email = ? AND is_active = 1 FOR UPDATE');
        $stmt->bind_param('s', $email);
        $stmt->execute();
        $user = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$user) {
            $db->commit();
            return;
        }
        $id = (int) $user['id'];
        $stmt = $db->prepare('SELECT user_id FROM password_reset_tokens WHERE user_id = ? AND created_at > DATE_SUB(NOW(), INTERVAL 5 MINUTE)');
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $recent = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($recent) {
            $db->commit();
            return;
        }
        $token = bin2hex(random_bytes(32));
        $hash = hash('sha256', $token);
        $fingerprint = hash('sha256', $user['password']);
        $stmt = $db->prepare('INSERT INTO password_reset_tokens (user_id, token_hash, password_fingerprint, created_at, expires_at)
            VALUES (?, ?, ?, NOW(), DATE_ADD(NOW(), INTERVAL 30 MINUTE))
            ON DUPLICATE KEY UPDATE token_hash = VALUES(token_hash), password_fingerprint = VALUES(password_fingerprint),
                created_at = NOW(), expires_at = DATE_ADD(NOW(), INTERVAL 30 MINUTE)');
        $stmt->bind_param('iss', $id, $hash, $fingerprint);
        $stmt->execute();
        $stmt->close();
        $db->commit();
    } catch (Throwable $error) {
        $db->rollback();
        throw $error;
    }

    // The raw token is never written to the ordinary notification queue or audit logs.
    $link = $base . 'reset-password.php?token=' . rawurlencode($token);
    sts_send_mail((string) $user['email'], '[STS] Password reset', "Use this link within 30 minutes to reset your password.\n\n" . $link . "\n\nIf you did not request this, ignore this email.");
}

function sts_reset_password(string $token, string $password): bool
{
    if (!preg_match('/^[a-f0-9]{64}$/D', $token) || strlen($password) < 12 || strlen($password) > 72 || str_contains($password, "\0")) {
        return false;
    }
    $hash = hash('sha256', $token);
    $db = db();
    $stmt = $db->prepare('SELECT user_id FROM password_reset_tokens WHERE token_hash = ? AND expires_at > NOW()');
    $stmt->bind_param('s', $hash);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) return false;
    $id = (int) $row['user_id'];
    $db->begin_transaction();
    try {
        $stmt = $db->prepare('SELECT password FROM users WHERE id = ? AND is_active = 1 FOR UPDATE');
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $user = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $stmt = $db->prepare('SELECT password_fingerprint FROM password_reset_tokens WHERE user_id = ? AND token_hash = ? AND expires_at > NOW() FOR UPDATE');
        $stmt->bind_param('is', $id, $hash);
        $stmt->execute();
        $reset = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$user || !$reset || !hash_equals($reset['password_fingerprint'], hash('sha256', $user['password']))) {
            $db->rollback();
            return false;
        }
        $newHash = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $db->prepare('UPDATE users SET password = ? WHERE id = ?');
        $stmt->bind_param('si', $newHash, $id);
        $stmt->execute();
        $stmt->close();
        $stmt = $db->prepare('DELETE FROM password_reset_tokens WHERE user_id = ?');
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $stmt->close();
        $db->commit();
        return true;
    } catch (Throwable $error) {
        $db->rollback();
        throw $error;
    }
}
