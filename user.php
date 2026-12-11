<?php
require_once 'config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php');
    exit;
}

$email = trim($_POST['email'] ?? '');
$pass  = (string)($_POST['pass'] ?? '');

if ($email === '' || $pass === '') {
    header('Location: index.php?error=empty');
    exit;
}

$stmt = $pdo->prepare('SELECT user_id, full_name, email, password_hash, role, is_active FROM users WHERE email = :email LIMIT 1');
$stmt->execute(['email' => $email]);
$user = $stmt->fetch();

if (!$user || !password_verify($pass, $user['password_hash'])) {
    header('Location: index.php?error=invalid');
    exit;
}

if ((int)$user['is_active'] !== 1) {
    header('Location: index.php?error=inactive');
    exit;
}

startSwmsSession();
session_regenerate_id(true);
$_SESSION['swms_user'] = [
    'user_id'   => (int)$user['user_id'],
    'full_name' => $user['full_name'],
    'email'     => $user['email'],
    'role'      => $user['role'],
];

$pdo->prepare('UPDATE users SET last_login_at = NOW() WHERE user_id = :id')->execute(['id' => (int)$user['user_id']]);

header('Location: landing.php');
exit;
