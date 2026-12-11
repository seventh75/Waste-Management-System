<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Manila');

$dbHost = getenv('SWMS_DB_HOST') ?: '127.0.0.1';
$dbName = getenv('SWMS_DB_NAME') ?: 'smart_waste';
$dbUser = getenv('SWMS_DB_USER') ?: 'root';
$dbPass = getenv('SWMS_DB_PASS');
if ($dbPass === false) {
    $dbPass = '';
}

try {
    $pdo = new PDO(
        "mysql:host={$dbHost};dbname={$dbName};charset=utf8mb4",
        $dbUser,
        $dbPass,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
} catch (Throwable $e) {
    if (isset($_GET['ajax']) || str_contains($_SERVER['SCRIPT_NAME'] ?? '', 'readings.php')) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => 'Database connection failed: ' . $e->getMessage()]);
        exit;
    }
    die('Database connection failed: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8'));
}

function startSwmsSession(): void
{
    if (session_status() === PHP_SESSION_NONE) {
        session_set_cookie_params([
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }
}

function currentUser(): ?array
{
    startSwmsSession();
    $u = $_SESSION['swms_user'] ?? null;
    return is_array($u) ? $u : null;
}

function requireAuth(bool $jsonResponse = false): array
{
    $user = currentUser();
    if ($user !== null) {
        return $user;
    }
    if ($jsonResponse || (isset($_GET['ajax']) && $_GET['ajax'] === '1')) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => 'Authentication required']);
        exit;
    }
    header('Location: index.php?error=auth');
    exit;
}

function requireAdmin(): array
{
    $user = requireAuth();
    if (($user['role'] ?? '') !== 'admin') {
        http_response_code(403);
        die('Access denied: Administrator privileges required.');
    }
    return $user;
}

function e(mixed $val): string
{
    return htmlspecialchars((string)($val ?? ''), ENT_QUOTES, 'UTF-8');
}

function statusBadge(?string $status): string
{
    return match ($status) {
        'full'      => '<span class="badge bg-danger">FULL</span>',
        'near_full' => '<span class="badge bg-warning text-dark">NEARLY FULL</span>',
        'error'     => '<span class="badge bg-dark">SENSOR ERROR</span>',
        'normal'    => '<span class="badge bg-success">AVAILABLE</span>',
        default     => '<span class="badge bg-secondary">NO DATA</span>',
    };
}

function getUnreadNotificationCount(PDO $pdo): int
{
    try {
        return (int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE read_at IS NULL")->fetchColumn();
    } catch (Throwable) {
        return 0;
    }
}
