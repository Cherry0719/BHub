<?php
session_start();

if (isset($_SESSION['user_id'])) {
    $userId = (int) $_SESSION['user_id'];
    $sessionRole = strtolower((string) ($_SESSION['user_role'] ?? 'admin'));

    if ($userId > 0) {
        try {
            require_once __DIR__ . '/db_connect.php';

            $logStmt = $pdo->prepare("
                INSERT INTO activity_logs (user_id, actor_role, module, action, description)
                VALUES (:uid, :role, 'Authentication', 'Logout', 'Administrator logged out of Bayanihan Hub.')
            ");
            $logStmt->execute([
                ':uid'  => $userId,
                ':role' => $sessionRole === 'admin' ? 'admin' : 'user',
            ]);
        } catch (PDOException $e) {
            error_log('Admin logout log error: ' . $e->getMessage());
        }
    }
}

$_SESSION = [];

if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(
        session_name(),
        '',
        time() - 42000,
        $params['path'] ?? '/',
        $params['domain'] ?? '',
        (bool) ($params['secure'] ?? false),
        (bool) ($params['httponly'] ?? true)
    );
}

session_destroy();

header('Location: index.php?logged_out=1');
exit;