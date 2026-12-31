<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/db_connect.php';

$error = '';
$hasUsers = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$hasUsers) {
    $name = trim((string) ($_POST['full_name'] ?? ''));
    $email = trim((string) ($_POST['email'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');
    $passwordConfirm = (string) ($_POST['password_confirm'] ?? '');

    if (!verifyCsrfToken()) {
        $error = 'Your session expired. Please reload and try again.';
    } elseif ($name === '' || strlen($name) > 100 || strlen($email) > 150 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Enter a name and a valid email address.';
    } elseif (strlen($password) < 12 || $password !== $passwordConfirm) {
        $error = 'Use a matching password of at least 12 characters.';
    } else {
        $lock = $pdo->query("SELECT GET_LOCK('pharmacy_first_admin_setup', 5)")->fetchColumn();
        if ((int) $lock !== 1) {
            $error = 'Administrator setup is busy. Please try again.';
        } else {
            try {
                if ((int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0) {
                    $error = 'An account has already been created. Please sign in.';
                } else {
                    $roleId = (int) $pdo->query("SELECT id FROM user_roles WHERE name = 'admin'")->fetchColumn();
                    $insert = $pdo->prepare("INSERT INTO users (full_name, email, password_hash, role, role_id, status) VALUES (:name, :email, :password_hash, 'admin', :role_id, 'active')");
                    $insert->execute([
                        ':name' => $name,
                        ':email' => $email,
                        ':password_hash' => password_hash($password, PASSWORD_DEFAULT),
                        ':role_id' => $roleId,
                    ]);
                    header('Location: login.php?setup=complete');
                    exit();
                }
            } catch (PDOException $e) {
                if ($e->getCode() === '23000') {
                    $error = 'That email address is already in use.';
                } else {
                    throw $e;
                }
            } finally {
                $pdo->query("SELECT RELEASE_LOCK('pharmacy_first_admin_setup')");
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Initial Administrator Setup</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="app.css" rel="stylesheet">
</head>
<body class="bg-light">
    <main class="container py-5" style="max-width: 560px;">
        <div class="card shadow-sm">
            <div class="card-body p-4">
                <h1 class="h3 mb-3">Initial Administrator Setup</h1>
                <?php if ($hasUsers): ?>
                    <div class="alert alert-info">Setup is already complete. <a href="login.php">Sign in</a>.</div>
                <?php else: ?>
                    <p class="text-muted">Create the first administrator account. This page is disabled once an account exists.</p>
                    <?php if ($error !== ''): ?><div class="alert alert-danger"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>
                    <form method="post">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                        <label class="form-label" for="full_name">Full name</label>
                        <input class="form-control mb-3" id="full_name" name="full_name" required maxlength="100">
                        <label class="form-label" for="email">Email</label>
                        <input class="form-control mb-3" id="email" name="email" type="email" required maxlength="150">
                        <label class="form-label" for="password">Password (minimum 12 characters)</label>
                        <input class="form-control mb-3" id="password" name="password" type="password" required minlength="12" autocomplete="new-password">
                        <label class="form-label" for="password_confirm">Confirm password</label>
                        <input class="form-control mb-3" id="password_confirm" name="password_confirm" type="password" required minlength="12" autocomplete="new-password">
                        <button class="btn btn-primary w-100" type="submit">Create administrator</button>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    </main>
</body>
</html>
