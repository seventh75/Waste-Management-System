<?php
require_once 'config.php';
$authUser = requireAdmin();

$flash = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'create') {
        $name  = trim($_POST['full_name'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $pass  = (string)($_POST['password'] ?? '');
        $role  = in_array($_POST['role'] ?? '', ['admin', 'collector', 'viewer'], true) ? $_POST['role'] : 'collector';

        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($pass) < 6) {
            $flash = ['danger', 'Provide a valid name, email, and password (at least 6 characters).'];
        } else {
            $exists = $pdo->prepare('SELECT user_id FROM users WHERE email = :email LIMIT 1');
            $exists->execute(['email' => $email]);
            if ($exists->fetch()) {
                $flash = ['warning', "An account with {$email} already exists."];
            } else {
                $pdo->prepare(
                    'INSERT INTO users (full_name, email, password_hash, role, is_active) VALUES (:n, :e, :h, :r, 1)'
                )->execute([
                    'n' => $name,
                    'e' => $email,
                    'h' => password_hash($pass, PASSWORD_DEFAULT),
                    'r' => $role,
                ]);
                $flash = ['success', "User {$name} ({$role}) created."];
            }
        }
    } elseif ($action === 'update') {
        $uid    = (int)($_POST['user_id'] ?? 0);
        $role   = in_array($_POST['role'] ?? '', ['admin', 'collector', 'viewer'], true) ? $_POST['role'] : 'viewer';
        $active = isset($_POST['is_active']) ? 1 : 0;
        $newPass = (string)($_POST['new_password'] ?? '');

        if ($uid === (int)$authUser['user_id'] && $active === 0) {
            $flash = ['warning', 'You cannot deactivate your own active session account.'];
        } elseif ($newPass !== '' && strlen($newPass) < 6) {
            $flash = ['danger', 'New password must be at least 6 characters.'];
        } else {
            if ($newPass !== '') {
                $pdo->prepare('UPDATE users SET role = :r, is_active = :a, password_hash = :h WHERE user_id = :id')
                    ->execute(['r' => $role, 'a' => $active, 'h' => password_hash($newPass, PASSWORD_DEFAULT), 'id' => $uid]);
            } else {
                $pdo->prepare('UPDATE users SET role = :r, is_active = :a WHERE user_id = :id')
                    ->execute(['r' => $role, 'a' => $active, 'id' => $uid]);
            }
            $flash = ['success', "Updated user #{$uid}."];
        }
    }
}

$users = $pdo->query('SELECT user_id, full_name, email, role, is_active, last_login_at, created_at FROM users ORDER BY user_id ASC')->fetchAll();

ob_start();
?>
<?php if ($flash): ?>
  <div class="alert alert-<?= e($flash[0]) ?> alert-dismissible fade show">
    <?= e($flash[1]) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button>
  </div>
<?php endif; ?>

<div class="row g-4">
  <div class="col-12 col-lg-4">
    <div class="card card-clean p-4">
      <h5 class="fw-bold mb-3"><i class="bi bi-person-plus-fill me-2"></i>Add CMS User</h5>
      <form method="post">
        <input type="hidden" name="action" value="create">
        <div class="mb-3">
          <label class="form-label">Full Name <span class="req">*</span></label>
          <input type="text" name="full_name" class="form-control" placeholder="e.g. Juan Dela Cruz" required>
        </div>
        <div class="mb-3">
          <label class="form-label">Email <span class="req">*</span></label>
          <input type="email" name="email" class="form-control" placeholder="user@swms.local" required>
        </div>
        <div class="mb-3">
          <label class="form-label">Role <span class="req">*</span></label>
          <select name="role" class="form-select">
            <option value="admin">Admin</option>
            <option value="collector" selected>Collector</option>
            <option value="viewer">Viewer</option>
          </select>
        </div>
        <div class="mb-3">
          <label class="form-label">Password (min 6 chars) <span class="req">*</span></label>
          <input type="password" name="password" class="form-control" minlength="6" required>
        </div>
        <button type="submit" class="btn btn-success w-100"><i class="bi bi-plus-lg me-1"></i>Create Account</button>
      </form>
    </div>
  </div>

  <div class="col-12 col-lg-8">
    <div class="card card-clean p-4">
      <h5 class="fw-bold mb-3"><i class="bi bi-people-fill me-2"></i>Registered System Users</h5>
      <div class="table-responsive">
        <table class="table lms-table align-middle">
          <thead class="table-light">
            <tr>
              <th>#</th>
              <th>Name</th>
              <th>Email</th>
              <th>Role</th>
              <th>Status</th>
              <th>Reset Password</th>
              <th>Action</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($users as $u): ?>
              <?php $fid = 'user-form-' . (int)$u['user_id']; ?>
              <tr>
                <td><?= (int)$u['user_id'] ?></td>
                <td class="fw-semibold">
                  <?= e($u['full_name']) ?>
                  <div class="small text-muted">Last login: <?= e($u['last_login_at'] ?: 'Never') ?></div>
                </td>
                <td class="small"><?= e($u['email']) ?></td>
                <td>
                  <select form="<?= $fid ?>" name="role" class="form-select form-select-sm">
                    <?php foreach (['admin', 'collector', 'viewer'] as $r): ?>
                      <option value="<?= $r ?>" <?= $u['role'] === $r ? 'selected' : '' ?>><?= ucfirst($r) ?></option>
                    <?php endforeach; ?>
                  </select>
                </td>
                <td>
                  <div class="form-check form-switch">
                    <input form="<?= $fid ?>" class="form-check-input" type="checkbox" name="is_active" <?= (int)$u['is_active'] === 1 ? 'checked' : '' ?>>
                    <label class="form-check-label small"><?= (int)$u['is_active'] === 1 ? 'Active' : 'Disabled' ?></label>
                  </div>
                </td>
                <td>
                  <input form="<?= $fid ?>" type="password" name="new_password" class="form-control form-control-sm" placeholder="Optional" minlength="6">
                </td>
                <td>
                  <form id="<?= $fid ?>" method="post">
                    <input type="hidden" name="action" value="update">
                    <input type="hidden" name="user_id" value="<?= (int)$u['user_id'] ?>">
                    <button type="submit" class="btn btn-sm btn-primary"><i class="bi bi-save me-1"></i>Save</button>
                  </form>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</div>
<?php
$content = ob_get_clean();
$pageTitle = 'Login and User Management';
$activePage = 'users';
require 'layout.php';
