<?php
if (session_status() === PHP_SESSION_NONE) {
    $isSecure = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    session_set_cookie_params([
        'httponly' => true,
        'secure' => $isSecure,
        'samesite' => 'Lax',
    ]);
    session_start();
}

require_once __DIR__ . '/db_connect.php';

function csrfToken(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function verifyCsrfToken(): bool
{
    $provided = (string) ($_POST['csrf_token'] ?? '');
    return $provided !== ''
        && isset($_SESSION['csrf_token'])
        && hash_equals((string) $_SESSION['csrf_token'], $provided);
}

function requireLogin(): void
{
    if (!isset($_SESSION['user_id'])) {
        header('Location: login.php?error=unauthorized');
        exit();
    }

    static $validatedThisRequest = false;
    if ($validatedThisRequest) {
        return;
    }

    global $pdo;
    $stmt = $pdo->prepare('SELECT u.full_name, u.role, u.status, u.must_change_password, r.name AS role_name, r.permissions FROM users u LEFT JOIN user_roles r ON r.id = u.role_id WHERE u.id = :id LIMIT 1');
    $stmt->execute([':id' => (int) $_SESSION['user_id']]);
    $user = $stmt->fetch();
    if (!$user || $user['status'] !== 'active') {
        $_SESSION = [];
        session_regenerate_id(true);
        header('Location: login.php?error=unauthorized');
        exit();
    }
    if ($user['role'] !== 'admin'
        && (int) $user['must_change_password'] === 1
        && basename((string) ($_SERVER['SCRIPT_NAME'] ?? '')) !== 'change_password.php') {
        header('Location: change_password.php');
        exit();
    }

    $_SESSION['full_name'] = $user['full_name'];
    $_SESSION['role'] = $user['role'];
    $_SESSION['role_name'] = $user['role_name'] ?? $user['role'];
    $_SESSION['permissions'] = json_decode((string) ($user['permissions'] ?? '[]'), true) ?: [];
    $validatedThisRequest = true;
}

function requirePermission(string $permission): void
{
    requireLogin();
    if (($_SESSION['role'] ?? '') === 'admin'
        || in_array($permission, $_SESSION['permissions'] ?? [], true)) {
        return;
    }

    http_response_code(403);
    exit('You do not have permission to perform this action.');
}

function requireRole(array $allowedRoles): void
{
    requireLogin();

    if (!isset($_SESSION['role']) || !in_array($_SESSION['role'], $allowedRoles, true)) {
        http_response_code(403);
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>Forbidden</title>';
        echo '<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet"><link href="app.css" rel="stylesheet"></head>';
        echo '<body class="container mt-5 text-center"><h1 class="text-danger">403 Forbidden</h1>';
        echo '<p class="lead">You do not have access to this page.</p>';
        echo '<a href="' . (($_SESSION['role'] ?? 'staff') === 'admin' ? 'admin_dashboard.php' : 'staff_dashboard.php') . '" class="btn btn-primary">Return to dashboard</a></body></html>';
        exit();
    }
}
