<?php
require_once 'config.php';

if (currentUser() !== null) {
    header('Location: landing.php');
    exit;
}

$error = $_GET['error'] ?? '';
$statusMsg = $_GET['status'] ?? '';

$errorText = match ($error) {
    'invalid'  => 'Invalid email or password. Please try again.',
    'inactive' => 'This user account is deactivated. Contact an administrator.',
    'auth'     => 'Please log in to access the Smart Waste Management CMS.',
    'empty'    => 'Please enter both email and password.',
    default    => '',
};

$statusText = match ($statusMsg) {
    'logged_out' => 'You have logged out cleanly.',
    default      => '',
};
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login — Smart Waste Management System</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="login.css">
</head>

<body>

    <div class="icon-box left">
        <img src="waste-mgmt.png" alt="Logo" class="img-fluid">
        <h1>SMART WASTE MANAGEMENT SYSTEM</h1>
    </div>
    <div class="login-register-texts">
        <span>SUPPORT THE ENVIRONMENT BY</span>
        <h1>MANAGING WASTE PROPERLY.</h1>
        <h5>Simple yet effective approach to waste management.</h5>
    </div>

    <div class="container">
        <form action="user.php" method="POST" autocomplete="off">
            <div class="icon-box">
                <img src="waste-mgmt.png" alt="Logo" class="img-fluid">
            </div>
            <h3>LOGIN ACCOUNT</h3>

            <?php if ($errorText !== ''): ?>
                <div class="alert alert-danger py-2 px-3 small mb-3" role="alert">
                    <i class="bi bi-exclamation-triangle-fill me-1"></i><?= e($errorText) ?>
                </div>
            <?php endif; ?>

            <?php if ($statusText !== ''): ?>
                <div class="alert alert-success py-2 px-3 small mb-3" role="alert">
                    <i class="bi bi-check-circle-fill me-1"></i><?= e($statusText) ?>
                </div>
            <?php endif; ?>

            <div class="input-group mb-4">
                <span class="input-group-text"><i class="bi bi-envelope"></i></span>
                <input type="email" name="email" id="email" class="form-control" placeholder="Email" required autocomplete="off">
            </div>

            <div class="input-group mb-4">
                <span class="input-group-text"><i class="bi bi-lock"></i></span>
                <input type="password" name="pass" id="pass" class="form-control" placeholder="Password" minlength="6" maxlength="64" required autocomplete="off">
                <i class="bi bi-eye-slash log" id="togglePass" style="cursor:pointer;" title="Show/Hide Password"></i>
            </div>

            <button class="btn btn-md btn-login w-100" type="submit">Login</button>

            <div class="mt-3 text-center small text-muted">
                Default: <code>BSIT3D@gmail.com</code> / <code>BSIT3D</code>
            </div>
        </form>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        const passInput = document.getElementById('pass');
        const togglePass = document.getElementById('togglePass');
        if (passInput && togglePass) {
            togglePass.addEventListener('click', () => {
                const isHidden = passInput.type === 'password';
                passInput.type = isHidden ? 'text' : 'password';
                togglePass.classList.toggle('bi-eye-slash', !isHidden);
                togglePass.classList.toggle('bi-eye', isHidden);
            });
        }
    </script>
</body>

</html>
