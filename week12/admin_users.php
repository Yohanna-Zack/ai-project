<?php
require_once __DIR__ . '/auth.php';
requireRole(['admin']);
require_once __DIR__ . '/db_connect.php';

$message = '';
$error = '';
$availablePermissions = ['inventory', 'sales', 'staff', 'wallets', 'wallet_adjustments', 'reports', 'audit', 'patients', 'appointments', 'credit_sales', 'discounts'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken()) {
        $error = 'Your session expired. Please reload and try again.';
    } elseif (($_POST['action'] ?? '') === 'create_role') {
        $name = strtolower(trim((string) ($_POST['role_name'] ?? '')));
        $description = trim((string) ($_POST['description'] ?? ''));
        $permissions = array_values(array_intersect($availablePermissions, (array) ($_POST['permissions'] ?? [])));

        if (!preg_match('/^[a-z][a-z0-9_]{1,49}$/', $name)) {
            $error = 'Role names must start with a letter and contain only letters, numbers, and underscores.';
        } else {
            try {
                $stmt = $pdo->prepare('INSERT INTO user_roles (name, description, permissions) VALUES (:name, :description, :permissions)');
                $stmt->execute([
                    ':name' => $name,
                    ':description' => $description !== '' ? $description : null,
                    ':permissions' => json_encode($permissions),
                ]);
                logActivity($pdo, (int) $_SESSION['user_id'], 'role_created', 'user_role', 'Created role ' . $name, (int) $pdo->lastInsertId());
                $message = 'Role created successfully.';
            } catch (PDOException $e) {
                if ($e->getCode() === '23000') {
                    $error = 'A role with that name already exists.';
                } else {
                    throw $e;
                }
            }
        }
    } elseif (($_POST['action'] ?? '') === 'save_user') {
        $userId = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT);
        $fullName = trim((string) ($_POST['full_name'] ?? ''));
        $email = trim((string) ($_POST['email'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        $roleId = filter_var($_POST['role_id'] ?? null, FILTER_VALIDATE_INT);
        $status = (string) ($_POST['status'] ?? '');

        $roleStmt = $pdo->prepare('SELECT id, name, permissions FROM user_roles WHERE id = :id');
        $roleStmt->execute([':id' => $roleId]);
        $selectedRole = $roleStmt->fetch();
        if ($userId === false || $userId < 0 || $fullName === '' || strlen($fullName) > 100 || strlen($email) > 150
            || !filter_var($email, FILTER_VALIDATE_EMAIL) || !$selectedRole || !in_array($status, ['active', 'inactive'], true)) {
            $error = 'Enter a name, valid email address, and an available role.';
        } elseif ($userId === 0 && strlen($password) < 12) {
            $error = 'New accounts require a password of at least 12 characters.';
        } elseif ($password !== '' && strlen($password) < 12) {
            $error = 'Passwords must be at least 12 characters.';
        } elseif ($userId === (int) $_SESSION['user_id'] && $status === 'inactive') {
            $error = 'You cannot deactivate your own account.';
        } else {
            $duplicate = $pdo->prepare('SELECT id FROM users WHERE email = :email AND id <> :id LIMIT 1');
            $duplicate->execute([':email' => $email, ':id' => $userId]);
            if ($duplicate->fetch()) {
                $error = 'A user with this email already exists.';
            } else {
                $legacyRole = $selectedRole['name'] === 'admin' ? 'admin' : 'staff';
                $wasActiveAdmin = false;
                if ($userId > 0) {
                    $currentStmt = $pdo->prepare('SELECT role, status FROM users WHERE id = :id');
                    $currentStmt->execute([':id' => $userId]);
                    $currentUser = $currentStmt->fetch();
                    if (!$currentUser) {
                        $error = 'The selected account no longer exists.';
                    } else {
                        $wasActiveAdmin = $currentUser['role'] === 'admin' && $currentUser['status'] === 'active';
                    }
                }

                $willBeActiveAdmin = $legacyRole === 'admin' && $status === 'active';
                if ($error === '' && $wasActiveAdmin && !$willBeActiveAdmin) {
                    $activeAdmins = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND status = 'active'")->fetchColumn();
                    if ($activeAdmins <= 1) {
                        $error = 'The last active administrator cannot be deactivated or demoted.';
                    }
                }

                if ($error === '') {
                    if ($userId > 0) {
                        $sql = 'UPDATE users SET full_name = :name, email = :email, role = :role, role_id = :role_id, status = :status';
                        $params = [':name' => $fullName, ':email' => $email, ':role' => $legacyRole, ':role_id' => $roleId, ':status' => $status, ':id' => $userId];
                        if ($password !== '') {
                            $sql .= ', password_hash = :password_hash, must_change_password = :must_change_password';
                            $params[':password_hash'] = password_hash($password, PASSWORD_DEFAULT);
                            $params[':must_change_password'] = $legacyRole === 'admin' ? 0 : 1;
                        }
                        $sql .= ' WHERE id = :id';
                        $stmt = $pdo->prepare($sql);
                        $stmt->execute($params);
                        $action = $status === 'inactive' ? 'user_deactivated' : 'user_updated';
                        logActivity($pdo, (int) $_SESSION['user_id'], $action, 'staff', 'Updated staff account ' . $email, $userId);
                        if ($userId === (int) $_SESSION['user_id']) {
                            $_SESSION['full_name'] = $fullName;
                            $_SESSION['role'] = $legacyRole;
                            $_SESSION['role_name'] = $selectedRole['name'];
                            $_SESSION['permissions'] = json_decode((string) $selectedRole['permissions'], true) ?: [];
                            session_regenerate_id(true);
                            if ($password !== '' && $legacyRole !== 'admin') {
                                $_SESSION['must_change_password'] = true;
                                header('Location: change_password.php');
                                exit();
                            }
                            if ($legacyRole === 'admin') {
                                $_SESSION['must_change_password'] = false;
                                header('Location: admin_dashboard.php');
                                exit();
                            }
                            if ($legacyRole !== 'admin') {
                                header('Location: staff_dashboard.php');
                                exit();
                            }
                        }
                        $message = 'Account updated successfully.';
                    } else {
                        $stmt = $pdo->prepare('INSERT INTO users (full_name, email, password_hash, role, role_id, status, must_change_password) VALUES (:name, :email, :password_hash, :role, :role_id, :status, :must_change_password)');
                        $stmt->execute([
                            ':name' => $fullName,
                            ':email' => $email,
                            ':password_hash' => password_hash($password, PASSWORD_DEFAULT),
                            ':role' => $legacyRole,
                            ':role_id' => $roleId,
                            ':status' => $status,
                            ':must_change_password' => $legacyRole === 'admin' ? 0 : 1,
                        ]);
                        $userId = (int) $pdo->lastInsertId();
                        logActivity($pdo, (int) $_SESSION['user_id'], 'user_created', 'staff', 'Created staff account ' . $email, $userId);
                        $message = 'Staff account created successfully.';
                    }
                }
            }
        }
    }
}

$users = $pdo->query('SELECT u.id, u.full_name, u.email, u.role_id, u.status, u.created_at, r.name AS role_name FROM users u LEFT JOIN user_roles r ON r.id = u.role_id ORDER BY u.created_at DESC')->fetchAll();
$roles = $pdo->query('SELECT id, name, description, permissions FROM user_roles ORDER BY name ASC')->fetchAll();
function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>User &amp; Staff Management</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="app.css" rel="stylesheet">
</head>
<body class="bg-light">
<main class="container py-4">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
        <h1 class="h2 mb-0">User &amp; Staff Management</h1>
        <a href="admin_dashboard.php" class="btn btn-dark">Back to Dashboard</a>
    </div>
    <?php if ($message !== ''): ?><div class="alert alert-success"><?php echo h($message); ?></div><?php endif; ?>
    <?php if ($error !== ''): ?><div class="alert alert-danger"><?php echo h($error); ?></div><?php endif; ?>

    <div class="row g-4 mb-4">
        <div class="col-lg-5">
            <section class="card shadow-sm">
                <div class="card-header bg-primary text-white"><strong id="account-form-title">Create Staff Account</strong></div>
                <div class="card-body">
                    <form method="post" id="account-form">
                        <input type="hidden" name="csrf_token" value="<?php echo h(csrfToken()); ?>">
                        <input type="hidden" name="action" value="save_user">
                        <input type="hidden" name="user_id" id="user_id" value="0">
                        <label class="form-label" for="full_name">Full name</label>
                        <input class="form-control mb-3" id="full_name" name="full_name" maxlength="100" required>
                        <label class="form-label" for="email">Email</label>
                        <input class="form-control mb-3" id="email" name="email" type="email" maxlength="150" required>
                        <label class="form-label" for="password">Password</label>
                        <input class="form-control mb-3" id="password" name="password" type="password" minlength="12" autocomplete="new-password">
                        <div class="form-text mb-3">For new accounts, enter at least 12 characters. Leave blank when editing to keep the current password.</div>
                        <label class="form-label" for="role_id">Role</label>
                        <select class="form-select mb-3" id="role_id" name="role_id" required>
                            <?php foreach ($roles as $role): ?>
                                <option value="<?php echo (int) $role['id']; ?>" <?php echo $role['name'] === 'staff' ? 'selected' : ''; ?>><?php echo h(ucwords(str_replace('_', ' ', $role['name']))); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <label class="form-label" for="status">Account status</label>
                        <select class="form-select mb-3" id="status" name="status">
                            <option value="active">Active</option>
                            <option value="inactive">Inactive</option>
                        </select>
                        <button class="btn btn-success w-100" type="submit">Save Account</button>
                    </form>
                </div>
            </section>
        </div>
        <div class="col-lg-7">
            <section class="card shadow-sm">
                <div class="card-header bg-dark text-white"><strong>Create Role</strong></div>
                <div class="card-body">
                    <form method="post" class="row g-3">
                        <input type="hidden" name="csrf_token" value="<?php echo h(csrfToken()); ?>">
                        <input type="hidden" name="action" value="create_role">
                        <div class="col-md-5"><label class="form-label" for="role_name">Role identifier</label><input class="form-control" id="role_name" name="role_name" pattern="[a-z][a-z0-9_]{1,49}" placeholder="pharmacy_technician" required></div>
                        <div class="col-md-7"><label class="form-label" for="description">Description</label><input class="form-control" id="description" name="description" maxlength="255"></div>
                        <div class="col-12"><span class="form-label d-block">Permissions</span>
                            <div class="d-flex flex-wrap gap-3">
                                <?php foreach ($availablePermissions as $permission): ?>
                                    <label class="form-check"><input class="form-check-input" type="checkbox" name="permissions[]" value="<?php echo h($permission); ?>"> <?php echo h(ucfirst($permission)); ?></label>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <div class="col-12"><button class="btn btn-primary" type="submit">Create Role</button></div>
                    </form>
                    <hr>
                    <div class="table-responsive"><table class="table table-sm mb-0">
                        <thead><tr><th>Role</th><th>Description</th><th>Permissions</th></tr></thead>
                        <tbody><?php foreach ($roles as $role): ?>
                            <tr><td><?php echo h(ucwords(str_replace('_', ' ', $role['name']))); ?></td><td><?php echo h($role['description'] ?? ''); ?></td><td><?php echo h(implode(', ', json_decode((string) $role['permissions'], true) ?: [])); ?></td></tr>
                        <?php endforeach; ?></tbody>
                    </table></div>
                </div>
            </section>
        </div>
    </div>

    <section class="card shadow-sm">
        <div class="card-header bg-secondary text-white"><strong>Staff Accounts</strong></div>
        <div class="table-responsive"><table class="table table-striped align-middle mb-0">
            <thead class="table-dark"><tr><th>Name</th><th>Email</th><th>Role</th><th>Status</th><th>Created</th><th>Action</th></tr></thead>
            <tbody>
            <?php if (!$users): ?><tr><td colspan="6" class="text-center text-muted py-3">No users found.</td></tr><?php endif; ?>
            <?php foreach ($users as $user): ?>
                <tr>
                    <td><?php echo h($user['full_name']); ?></td><td><?php echo h($user['email']); ?></td>
                    <td><?php echo h(ucwords(str_replace('_', ' ', $user['role_name'] ?? $user['role']))); ?></td>
                    <td><span class="badge bg-<?php echo $user['status'] === 'active' ? 'success' : 'secondary'; ?>"><?php echo h($user['status']); ?></span></td>
                    <td><?php echo h($user['created_at']); ?></td>
                    <td><button type="button" class="btn btn-sm btn-outline-primary edit-user" data-id="<?php echo (int) $user['id']; ?>" data-name="<?php echo h($user['full_name']); ?>" data-email="<?php echo h($user['email']); ?>" data-role="<?php echo (int) $user['role_id']; ?>" data-status="<?php echo h($user['status']); ?>">Edit</button></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    </section>
</main>
<script>
document.querySelectorAll('.edit-user').forEach((button) => {
    button.addEventListener('click', () => {
        document.getElementById('user_id').value = button.dataset.id;
        document.getElementById('full_name').value = button.dataset.name;
        document.getElementById('email').value = button.dataset.email;
        document.getElementById('role_id').value = button.dataset.role;
        document.getElementById('status').value = button.dataset.status;
        document.getElementById('password').value = '';
        document.getElementById('account-form-title').textContent = 'Edit Staff Account';
        document.getElementById('account-form').scrollIntoView({behavior: 'smooth'});
    });
});
</script>
</body>
</html>
