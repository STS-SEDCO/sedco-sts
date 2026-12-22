<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/permissions.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

function e(?string $value): string
{
    return htmlspecialchars($value ?? '', ENT_QUOTES, 'UTF-8');
}

function require_login(): void
{
    if (empty($_SESSION['user_id']) || current_user() === null) {
        header('Location: login.php');
        exit;
    }

    header('Cache-Control: private, no-store');
    $page = pathinfo((string) ($_SERVER['SCRIPT_NAME'] ?? ''), PATHINFO_FILENAME);
    if (array_key_exists($page, sts_page_roles()) && !user_can_access_page($page)) {
        http_response_code(403);
        exit('You do not have permission to access this page.');
    }
}

function current_user(): ?array
{
    static $cachedUser = false;

    if ($cachedUser !== false) {
        return $cachedUser;
    }

    if (empty($_SESSION['user_id'])) {
        $cachedUser = null;
        return null;
    }

    $stmt = db()->prepare(
        'SELECT id, fullname, email, phone_number, staff_id, department, job_title, role, is_active, created_at, password
         FROM users
         WHERE id = ?
         LIMIT 1'
    );
    $stmt->bind_param('i', $_SESSION['user_id']);
    $stmt->execute();

    $result = $stmt->get_result();
    $cachedUser = $result->fetch_assoc() ?: null;
    $stmt->close();

    if ($cachedUser === null || (int) ($cachedUser['is_active'] ?? 1) !== 1
        || !hash_equals(hash('sha256', (string) ($cachedUser['password'] ?? '')), (string) ($_SESSION['password_fingerprint'] ?? ''))) {
        $cachedUser = null;
        $_SESSION = [];
        session_destroy();
    }

    if ($cachedUser !== null) unset($cachedUser['password']);
    return $cachedUser;
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
}

function verify_csrf(): void
{
    $submitted = (string) ($_POST['_csrf'] ?? '');
    $expected = (string) ($_SESSION['csrf_token'] ?? '');

    if ($expected === '' || $submitted === '' || !hash_equals($expected, $submitted)) {
        http_response_code(419);
        exit('Your session has expired. Please refresh the page and try again.');
    }
}


require_once __DIR__ . '/sts.php';
