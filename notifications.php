<?php
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/db_connect.php';

$userId = (int) $_SESSION['user_id'];
$userName = $_SESSION['user_name'] ?? 'Registered User';
$userRole = strtolower((string) ($_SESSION['user_role'] ?? 'user'));
$userAvatar = strtoupper(substr(trim($userName), 0, 1) ?: 'U');

$volunteerStatus = 'Not Applied';
$noticeMessage = '';
$noticeIsError = false;

try {
    $uStmt = $pdo->prepare("
        SELECT full_name, volunteer_status
        FROM users
        WHERE id = :id
        LIMIT 1
    ");
    $uStmt->execute([':id' => $userId]);
    if ($uRow = $uStmt->fetch()) {
        $userName = $uRow['full_name'] ?: $userName;
        $userAvatar = strtoupper(substr(trim($userName), 0, 1) ?: 'U');
        $volunteerStatus = $uRow['volunteer_status'] ?: 'Not Applied';
    }
} catch (PDOException $e) {
    error_log('Notifications user lookup error: ' . $e->getMessage());
}

$isApprovedVolunteer = strtolower($volunteerStatus) === 'approved';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = trim((string) ($_POST['action'] ?? ''));
    $notifId = (int) ($_POST['notif_id'] ?? 0);

    try {
        if ($action === 'mark_read' && $notifId > 0) {
            $upd = $pdo->prepare("
                UPDATE notifications
                SET is_read = 1
                WHERE id = :nid AND user_id = :uid
            ");
            $upd->execute([':nid' => $notifId, ':uid' => $userId]);

            $log = $pdo->prepare("
                INSERT INTO activity_logs (user_id, actor_role, module, action, description)
                VALUES (:uid, :role, 'Notifications', 'Mark Read', :desc)
            ");
            $log->execute([
                ':uid'  => $userId,
                ':role' => $userRole === 'admin' ? 'admin' : 'user',
                ':desc' => 'Marked notification #' . $notifId . ' as read.',
            ]);

            $noticeMessage = 'Notification marked as read.';
        } elseif ($action === 'mark_all_read') {
            $updAll = $pdo->prepare("
                UPDATE notifications
                SET is_read = 1
                WHERE user_id = :uid AND is_read = 0
            ");
            $updAll->execute([':uid' => $userId]);

            $log = $pdo->prepare("
                INSERT INTO activity_logs (user_id, actor_role, module, action, description)
                VALUES (:uid, :role, 'Notifications', 'Mark All Read', 'Marked all unread notifications as read.')
            ");
            $log->execute([
                ':uid'  => $userId,
                ':role' => $userRole === 'admin' ? 'admin' : 'user',
            ]);

            $noticeMessage = 'All unread notifications have been marked as read.';
        } elseif ($action === 'delete_notif' && $notifId > 0) {
            $del = $pdo->prepare("
                DELETE FROM notifications
                WHERE id = :nid AND user_id = :uid
            ");
            $del->execute([':nid' => $notifId, ':uid' => $userId]);

            if ($del->rowCount() > 0) {
                $log = $pdo->prepare("
                    INSERT INTO activity_logs (user_id, actor_role, module, action, description)
                    VALUES (:uid, :role, 'Notifications', 'Delete Notification', :desc)
                ");
                $log->execute([
                    ':uid'  => $userId,
                    ':role' => $userRole === 'admin' ? 'admin' : 'user',
                    ':desc' => 'Deleted notification #' . $notifId . '.',
                ]);

                $noticeMessage = 'Notification deleted.';
            } else {
                $noticeMessage = 'Notification was not found.';
                $noticeIsError = true;
            }
        }
    } catch (PDOException $e) {
        error_log('Notifications action error: ' . $e->getMessage());
        $noticeMessage = 'Unable to update notifications right now.';
        $noticeIsError = true;
    }
}

$notifications = [];
$unreadCount = 0;

try {
    $stmt = $pdo->prepare("
        SELECT id, category, title, message, is_read, created_at
        FROM notifications
        WHERE user_id = :uid
        ORDER BY created_at DESC, id DESC
        LIMIT 100
    ");
    $stmt->execute([':uid' => $userId]);
    $notifications = $stmt->fetchAll();

    foreach ($notifications as $n) {
        if ((int) ($n['is_read'] ?? 0) === 0) {
            $unreadCount++;
        }
    }
} catch (PDOException $e) {
    error_log('Notifications fetch error: ' . $e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Notifications | Bayanihan Hub</title>
<style>
:root{--blue:#07539b;--navy:#073b70;--green:#168b50;--text:#123b68;--muted:#607b9d;--border:#d9eaf4}
*{margin:0;padding:0;box-sizing:border-box}
body{min-height:100vh;font-family:Arial,Helvetica,sans-serif;color:var(--text);background:#effafa url("Background.png") center/cover fixed}
.page{min-height:100vh;display:flex;flex-direction:column;background:rgba(242,252,251,.78)}
.header{display:flex;align-items:center;gap:12px;padding:8px 25px;color:#fff;background:linear-gradient(110deg,#07539b,#084783);border-bottom:2px solid var(--green)}
.logo{width:58px;height:58px;object-fit:contain;flex-shrink:0}.brand h1{font-size:24px;line-height:1.3}.brand p{color:#e0efff;font-size:12px;line-height:1.5}
.user-account{display:flex;align-items:center;gap:9px;margin-left:auto;color:#fff}.avatar{width:38px;height:38px;display:grid;place-items:center;border-radius:50%;background:#d9edff;color:var(--blue);font-weight:bold;font-size:18px}.user-account strong{display:block;font-size:12px}.user-account small{display:block;margin-top:3px;color:#d8e9fa;font-size:10px}
.layout{display:grid;grid-template-columns:235px minmax(0,1fr);flex:1;width:100%;max-width:1600px;margin:0 auto}
.sidebar{padding:24px 12px;color:#fff;background:linear-gradient(160deg,#084783,#073b70)}.sidebar h2{margin:0 10px 8px;font-size:21px}.sidebar-description{margin:0 10px 20px;color:#c8e3fa;font-size:12px;line-height:1.6}.menu-heading{padding:13px 10px 10px;margin-bottom:8px;border-top:1px solid rgba(255,255,255,.2);color:#a8d6ef;font-size:11px;font-weight:bold}.menu{display:grid;gap:4px}.menu-item{display:flex;align-items:center;gap:10px;min-height:42px;padding:9px 10px;border-radius:9px;color:#fff;text-decoration:none;font-size:12px;line-height:1.5;overflow-wrap:anywhere}.menu-item:hover{background:rgba(255,255,255,.12)}.menu-item.active{background:#079c68;font-weight:bold}.menu-icon{width:28px;height:28px;flex:0 0 28px;display:grid;place-items:center;border-radius:7px;background:rgba(255,255,255,.13);font-size:17px}.logout-item{margin-top:25px;padding-top:15px;border-top:1px solid rgba(255,255,255,.2)}
.content{min-width:0;padding:22px 25px}.page-heading{margin-bottom:17px}.page-heading h2{margin-top:6px;color:#084783;font-size:30px}.page-heading p{margin-top:6px;color:var(--muted);font-size:12px;line-height:1.6}
.notice{margin-bottom:15px;padding:12px 15px;border-radius:8px;background:#e2f7eb;color:#087443;font-size:12px;line-height:1.6}.notice.error{background:#fff0f1;color:#a12626}
.panel{padding:18px;margin-bottom:18px;background:rgba(255,255,255,.97);border:1px solid var(--border);border-radius:10px;box-shadow:0 3px 12px rgba(10,65,100,.04)}.panel-head{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:14px}.panel-head h3{color:#084783;font-size:17px}.panel-head p{color:var(--muted);font-size:12px;margin-top:3px}
.toolbar{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:14px}.toolbar input,.toolbar select{padding:10px 12px;border:1px solid var(--border);border-radius:8px;background:#fff;color:var(--text);font-size:12px}.toolbar input{flex:1 1 220px}
.notif-list{display:grid;gap:10px}
.notif-item{display:flex;justify-content:space-between;align-items:flex-start;gap:14px;padding:14px;border:1px solid var(--border);border-left:4px solid #07539b;border-radius:9px;background:#fbfdff}
.notif-item.unread{background:#f2f9ff;border-left-color:#079c68}
.notif-title{font-size:13px;font-weight:bold;color:#084783}.notif-msg{font-size:12px;color:#244d78;margin-top:5px;line-height:1.55}.notif-meta{font-size:10px;color:var(--muted);margin-top:6px}
.tag{display:inline-block;padding:3px 8px;border-radius:16px;font-size:10px;font-weight:bold;background:#d9edff;color:#07539b;margin-right:6px}.tag.unread{background:#d7f7e4;color:#07834d}
.notif-actions{display:flex;gap:7px;flex-wrap:wrap;flex-shrink:0}
.btn{padding:7px 11px;border:0;border-radius:7px;background:#07965e;color:#fff;font-size:11px;font-weight:bold;cursor:pointer}.btn.secondary{background:#edf6fb;color:#07539b;border:1px solid var(--border)}.btn.danger{background:#fff0f1;color:#b42332;border:1px solid #f1d2d5}
.empty{padding:24px;text-align:center;color:var(--muted);font-size:12px}
.footer{margin-top:auto;padding:14px 25px;text-align:center;color:#fff;background:#07539b;border-top:2px solid #168b50;font-size:11px;line-height:1.8}.footer p{margin-top:3px;color:#d7eaff}
@media(max-width:1100px){.layout{grid-template-columns:210px minmax(0,1fr)}}
@media(max-width:680px){body{background-attachment:scroll}.header{padding:9px 12px;gap:9px}.logo{width:45px;height:45px}.brand h1{font-size:18px}.brand p{max-width:250px;font-size:9px}.user-account>div:last-child{display:none}.avatar{width:32px;height:32px}.layout{display:flex;flex-direction:column}.sidebar{padding:15px 10px}.menu{grid-template-columns:repeat(2,minmax(0,1fr))}.menu-item{font-size:10px}.content{padding:17px 12px}.page-heading h2{font-size:25px}.notif-item{flex-direction:column}}
@media(max-width:360px){.menu{grid-template-columns:1fr}}
</style>
</head>
<body>
<div class="page">
<header class="header">
    <img src="Logo.png" alt="Bayanihan Hub Logo" class="logo">
    <div class="brand"><h1>Bayanihan Hub</h1><p>Community Volunteer and Assistance Coordination System</p></div>
    <div class="user-account">
        <div class="avatar"><?php echo htmlspecialchars($userAvatar, ENT_QUOTES, 'UTF-8'); ?></div>
        <div><strong><?php echo htmlspecialchars($userName, ENT_QUOTES, 'UTF-8'); ?></strong><small><?php echo $isApprovedVolunteer ? 'Approved Volunteer' : 'Community Member'; ?></small></div>
    </div>
</header>
<div class="layout">
<aside class="sidebar">
    <h2>User Dashboard</h2>
    <p class="sidebar-description">Access community services and participate in volunteer activities using one account.</p>
    <div class="menu-heading">MAIN MENU</div>
    <nav class="menu" aria-label="User navigation">
        <a class="menu-item" href="userdashboard.php"><span class="menu-icon">⌂</span><span>Dashboard</span></a>
        <a class="menu-item" href="request_assistance.php"><span class="menu-icon">✚</span><span>Request Assistance</span></a>
        <a class="menu-item" href="my_requests.php"><span class="menu-icon">▤</span><span>My Requests</span></a>
        <a class="menu-item" href="activities.php"><span class="menu-icon">♧</span><span>Community Activities and Assignments</span></a>
        <a class="menu-item" href="volunteer_application.php"><span class="menu-icon">✚</span><span>Apply as Volunteer</span></a>
        <a class="menu-item" href="qr_attend.php"><span class="menu-icon">▦</span><span>QR Code Attendance</span></a>
        <a class="menu-item" href="my_participation.php"><span class="menu-icon">◷</span><span>My Participation</span></a>
        <a class="menu-item active" href="notifications.php" aria-current="page"><span class="menu-icon">✉</span><span>Notifications</span></a>
        <a class="menu-item" href="my_profile.php"><span class="menu-icon">⚙</span><span>My Profile</span></a>
        <a class="menu-item" href="my_activity_logs.php"><span class="menu-icon">▣</span><span>My Activity Logs</span></a>
        <a class="menu-item logout-item" href="user_logout.php"><span class="menu-icon">↪</span><span>Logout</span></a>
    </nav>
</aside>
<main class="content">
    <div class="page-heading">
        <h2>Notifications</h2>
        <p>Stay updated on your assistance requests, volunteer applications, community activities, and attendance alerts.</p>
    </div>

    <?php if ($noticeMessage !== ''): ?>
        <div class="notice <?php echo $noticeIsError ? 'error' : ''; ?>" role="status"><?php echo htmlspecialchars($noticeMessage, ENT_QUOTES, 'UTF-8'); ?></div>
    <?php endif; ?>

    <section class="panel">
        <div class="panel-head">
            <div>
                <h3>Notification Inbox (<?php echo (int) $unreadCount; ?> Unread)</h3>
                <p>Messages and status updates linked to your account.</p>
            </div>
            <?php if ($unreadCount > 0): ?>
                <form method="POST" action="notifications.php" style="display:inline;">
                    <input type="hidden" name="action" value="mark_all_read">
                    <button type="submit" class="btn secondary">Mark All as Read</button>
                </form>
            <?php endif; ?>
        </div>

        <div class="toolbar">
            <input type="search" id="notifSearch" placeholder="Search title or message..." oninput="filterNotifications()">
            <select id="readFilter" onchange="filterNotifications()">
                <option value="">All Messages</option>
                <option value="unread">Unread Only</option>
                <option value="read">Read Only</option>
            </select>
        </div>

        <div class="notif-list" id="notifList">
            <?php if (empty($notifications)): ?>
                <div class="empty">No notifications found for your account.</div>
            <?php else: ?>
                <?php foreach ($notifications as $n): ?>
                    <?php $isUnread = (int) ($n['is_read'] ?? 0) === 0; ?>
                    <article class="notif-item <?php echo $isUnread ? 'unread' : ''; ?>" data-read="<?php echo $isUnread ? 'unread' : 'read'; ?>" data-search="<?php echo htmlspecialchars(strtolower(($n['title'] ?? '') . ' ' . ($n['message'] ?? '') . ' ' . ($n['category'] ?? '')), ENT_QUOTES, 'UTF-8'); ?>">
                        <div>
                            <span class="tag <?php echo $isUnread ? 'unread' : ''; ?>"><?php echo $isUnread ? 'Unread' : 'Read'; ?></span>
                            <span class="tag"><?php echo htmlspecialchars(ucfirst((string) ($n['category'] ?? 'system')), ENT_QUOTES, 'UTF-8'); ?></span>
                            <div class="notif-title" style="margin-top:6px;"><?php echo htmlspecialchars($n['title'] ?? 'Notification', ENT_QUOTES, 'UTF-8'); ?></div>
                            <p class="notif-msg"><?php echo htmlspecialchars($n['message'] ?? '', ENT_QUOTES, 'UTF-8'); ?></p>
                            <div class="notif-meta"><?php echo htmlspecialchars($n['created_at'] ?? '', ENT_QUOTES, 'UTF-8'); ?></div>
                        </div>
                        <div class="notif-actions">
                            <?php if ($isUnread): ?>
                                <form method="POST" action="notifications.php" style="display:inline;">
                                    <input type="hidden" name="action" value="mark_read">
                                    <input type="hidden" name="notif_id" value="<?php echo (int) $n['id']; ?>">
                                    <button type="submit" class="btn">Mark Read</button>
                                </form>
                            <?php endif; ?>
                            <form method="POST" action="notifications.php" style="display:inline;" onsubmit="return confirm('Delete this notification?');">
                                <input type="hidden" name="action" value="delete_notif">
                                <input type="hidden" name="notif_id" value="<?php echo (int) $n['id']; ?>">
                                <button type="submit" class="btn danger">Delete</button>
                            </form>
                        </div>
                    </article>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </section>
</main>
</div>
<footer class="footer">
    <strong>Bayanihan Hub: Community Volunteer and Assistance Coordination System</strong>
    <p>Together in service, united in helping the community.</p>
    <p>&copy; <?php echo date("Y"); ?> Bayanihan Hub. All rights reserved.</p>
</footer>
</div>
<script>
function filterNotifications(){
    const q = document.getElementById('notifSearch').value.trim().toLowerCase();
    const rf = document.getElementById('readFilter').value;
    document.querySelectorAll('#notifList .notif-item').forEach(item => {
        const matchQ = !q || (item.dataset.search || '').includes(q);
        const matchR = !rf || item.dataset.read === rf;
        item.style.display = (matchQ && matchR) ? '' : 'none';
    });
}
</script>
</body>
</html>