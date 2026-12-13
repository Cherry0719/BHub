<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!empty($_SESSION['user_id'])) {
    try {
        require_once __DIR__ . '/db_connect.php';
        $uid = (int) $_SESSION['user_id'];
        $role = strtolower((string) ($_SESSION['user_role'] ?? 'user')) === 'admin' ? 'admin' : 'user';
        $logStmt = $pdo->prepare("
            INSERT INTO activity_logs (user_id, actor_role, module, action, description)
            VALUES (:uid, :role, 'Authentication', 'Logout', 'User logged out of Bayanihan Hub.')
        ");
        $logStmt->execute([
            ':uid'  => $uid,
            ':role' => $role,
        ]);
    } catch (Throwable $e) {
        error_log('Logout activity log error: ' . $e->getMessage());
    }
}

$_SESSION = [];

if (ini_get('session.use_cookies')) {
    $cookieParams = session_get_cookie_params();
    $cookieOptions = [
        'expires'  => time() - 42000,
        'path'     => $cookieParams['path'] ?: '/',
        'domain'   => $cookieParams['domain'] ?? '',
        'secure'   => (bool) ($cookieParams['secure'] ?? false),
        'httponly' => (bool) ($cookieParams['httponly'] ?? true),
    ];
    if (!empty($cookieParams['samesite'])) {
        $cookieOptions['samesite'] = $cookieParams['samesite'];
    }

    setcookie(session_name(), '', $cookieOptions);
}

session_destroy();

header('Location: index.php');
exit;