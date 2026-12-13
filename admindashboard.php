<?php
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

if (strtolower((string) ($_SESSION['user_role'] ?? 'user')) !== 'admin') {
    header('Location: userdashboard.php');
    exit;
}

require_once __DIR__ . '/db_connect.php';

$adminId = (int) $_SESSION['user_id'];
$adminName = $_SESSION['user_name'] ?? 'System Administrator';
$adminAvatar = strtoupper(substr(trim($adminName), 0, 1) ?: 'A');

try {
    $aStmt = $pdo->prepare("SELECT full_name FROM users WHERE id = :id LIMIT 1");
    $aStmt->execute([':id' => $adminId]);
    if ($aRow = $aStmt->fetch()) {
        $adminName = $aRow['full_name'] ?: $adminName;
        $adminAvatar = strtoupper(substr(trim($adminName), 0, 1) ?: 'A');
    }
} catch (PDOException $e) {
    error_log('Admin dashboard lookup error: ' . $e->getMessage());
}

$stats = [
    'total_users'           => 0,
    'pending_users'         => 0,
    'approved_volunteers'   => 0,
    'pending_volunteers'    => 0,
    'pending_requests'      => 0,
    'total_requests'        => 0,
    'active_activities'     => 0,
    'present_today'         => 0,
];

$recentRequests = [];
$recentLogs = [];

try {
    $stats['total_users'] = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE LOWER(role) = 'user'")->fetchColumn();
    $stats['pending_users'] = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE LOWER(role) = 'user' AND account_status = 'Pending Review'")->fetchColumn();
    $stats['approved_volunteers'] = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE LOWER(role) = 'user' AND volunteer_status = 'Approved'")->fetchColumn();
    $stats['pending_volunteers'] = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE LOWER(role) = 'user' AND volunteer_status = 'Pending'")->fetchColumn();

    $stats['total_requests'] = (int) $pdo->query("SELECT COUNT(*) FROM assistance_requests")->fetchColumn();
    $stats['pending_requests'] = (int) $pdo->query("SELECT COUNT(*) FROM assistance_requests WHERE status IN ('Pending', 'Under Review')")->fetchColumn();

    $stats['active_activities'] = (int) $pdo->query("SELECT COUNT(*) FROM community_activities WHERE status IN ('Planned', 'Ongoing')")->fetchColumn();

    $attStmt = $pdo->prepare("SELECT COUNT(*) FROM attendance_records WHERE attendance_date = :today AND status = 'Present'");
    $attStmt->execute([':today' => date('Y-m-d')]);
    $stats['present_today'] = (int) $attStmt->fetchColumn();

    $reqStmt = $pdo->query("
        SELECT ar.id, ar.request_code, ar.category, ar.urgency, ar.status, ar.submitted_at,
               COALESCE(u.full_name, ar.full_name) AS requester_name
        FROM assistance_requests ar
        LEFT JOIN users u ON u.id = ar.user_id
        ORDER BY ar.submitted_at DESC, ar.id DESC
        LIMIT 6
    ");
    $recentRequests = $reqStmt->fetchAll();

    $logStmt = $pdo->query("
        SELECT al.module, al.action, al.description, al.created_at,
               u.full_name AS actor_name
        FROM activity_logs al
        LEFT JOIN users u ON u.id = al.user_id
        ORDER BY al.created_at DESC, al.id DESC
        LIMIT 6
    ");
    $recentLogs = $logStmt->fetchAll();
} catch (PDOException $e) {
    error_log('Admin dashboard stats error: ' . $e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Admin Dashboard | Bayanihan Hub</title>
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
.stats{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:13px;margin-bottom:18px}.stat-card{padding:15px;background:rgba(255,255,255,.97);border:1px solid var(--border);border-radius:10px;box-shadow:0 3px 12px rgba(10,65,100,.04)}.stat-card h3{color:#084783;font-size:12px;margin-bottom:8px}.stat-num{font-size:25px;font-weight:bold;color:#084783;margin-bottom:4px}.stat-card p{color:var(--muted);font-size:10px}
.quick-links{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:18px}.qbtn{padding:9px 14px;border-radius:8px;background:#07965e;color:#fff;font-size:12px;font-weight:bold;text-decoration:none}.qbtn.secondary{background:#fff;color:#07539b;border:1px solid var(--border)}
.grid-2{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px}
.panel{padding:18px;margin-bottom:18px;background:rgba(255,255,255,.97);border:1px solid var(--border);border-radius:10px;box-shadow:0 3px 12px rgba(10,65,100,.04)}.panel h3{color:#084783;font-size:17px;margin-bottom:5px}.panel .desc{color:var(--muted);font-size:12px;margin-bottom:14px;line-height:1.5}
.table-scroll{width:100%;overflow-x:auto}table{width:100%;border-collapse:collapse;text-align:left}th{padding:10px 8px;background:#edf6fb;color:#084783;font-size:11px;white-space:nowrap}td{padding:11px 8px;border-bottom:1px solid #e5eff5;color:#244d78;font-size:11px;vertical-align:top}
.badge{display:inline-block;padding:3px 8px;border-radius:20px;font-size:10px;font-weight:bold;background:#d9edff;color:#07539b}.badge.pending{background:#fff0bd;color:#996000}.badge.approved{background:#d7f7e4;color:#07834d}.badge.rejected{background:#ffe0e2;color:#b42332}
.empty{padding:20px;text-align:center;color:var(--muted);font-size:12px}
.footer{margin-top:auto;padding:14px 25px;text-align:center;color:#fff;background:#07539b;border-top:2px solid #168b50;font-size:11px;line-height:1.8}.footer p{margin-top:3px;color:#d7eaff}
@media(max-width:1100px){.layout{grid-template-columns:210px minmax(0,1fr)}.stats{grid-template-columns:repeat(2,minmax(0,1fr))}.grid-2{grid-template-columns:1fr}}
@media(max-width:680px){body{background-attachment:scroll}.header{padding:9px 12px;gap:9px}.logo{width:45px;height:45px}.brand h1{font-size:18px}.brand p{max-width:250px;font-size:9px}.user-account>div:last-child{display:none}.avatar{width:32px;height:32px}.layout{display:flex;flex-direction:column}.sidebar{padding:15px 10px}.menu{grid-template-columns:repeat(2,minmax(0,1fr))}.menu-item{font-size:10px}.content{padding:17px 12px}.page-heading h2{font-size:25px}}
@media(max-width:360px){.stats{grid-template-columns:1fr}.menu{grid-template-columns:1fr}}
</style>
</head>
<body>
<div class="page">
<header class="header">
    <img src="Logo.png" alt="Bayanihan Hub Logo" class="logo">
    <div class="brand"><h1>Bayanihan Hub</h1><p>Community Volunteer and Assistance Coordination System</p></div>
    <div class="user-account">
        <div class="avatar"><?php echo htmlspecialchars($adminAvatar, ENT_QUOTES, 'UTF-8'); ?></div>
        <div><strong><?php echo htmlspecialchars($adminName, ENT_QUOTES, 'UTF-8'); ?></strong><small>System Administrator</small></div>
    </div>
</header>
<div class="layout">
<aside class="sidebar">
    <h2>Admin Dashboard</h2>
    <p class="sidebar-description">Manage users, volunteers, assistance requests, activities, and attendance records.</p>
    <div class="menu-heading">ADMIN MENU</div>
    <nav class="menu" aria-label="Admin navigation">
        <a class="menu-item active" href="admindashboard.php" aria-current="page"><span class="menu-icon">⌂</span><span>Admin Dashboard</span></a>
        <a class="menu-item" href="user_management.php"><span class="menu-icon">◈</span><span>User Management</span></a>
        <a class="menu-item" href="assistance_requests.php"><span class="menu-icon">▤</span><span>Assistance Requests</span></a>
        <a class="menu-item" href="community_activities.php"><span class="menu-icon">♧</span><span>Community Activities</span></a>
        <a class="menu-item" href="qr_attendance.php"><span class="menu-icon">▦</span><span>QR Attendance</span></a>
        <a class="menu-item" href="attendance_records.php"><span class="menu-icon">◷</span><span>Attendance Records</span></a>
        <a class="menu-item" href="reports.php"><span class="menu-icon">▥</span><span>Reports</span></a>
        <a class="menu-item" href="admin_logs.php"><span class="menu-icon">▣</span><span>Activity Logs</span></a>
        <a class="menu-item" href="admin_profile.php"><span class="menu-icon">⚙</span><span>My Profile</span></a>
        <a class="menu-item logout-item" href="admin_logout.php"><span class="menu-icon">↪</span><span>Logout</span></a>
    </nav>
</aside>
<main class="content">
    <div class="page-heading">
        <h2>Admin Dashboard</h2>
        <p>Overview of Bayanihan Hub users, volunteer applications, assistance requests, activities, and daily attendance.</p>
    </div>

    <div class="quick-links">
        <a href="user_management.php" class="qbtn">Manage Users & Volunteers</a>
        <a href="assistance_requests.php" class="qbtn secondary">Review Assistance Requests</a>
        <a href="community_activities.php" class="qbtn secondary">Manage Activities</a>
        <a href="reports.php" class="qbtn secondary">View Reports</a>
    </div>

    <section class="stats">
        <article class="stat-card"><h3>Registered Users</h3><div class="stat-num"><?php echo (int) $stats['total_users']; ?></div><p><?php echo (int) $stats['pending_users']; ?> pending account review</p></article>
        <article class="stat-card"><h3>Approved Volunteers</h3><div class="stat-num"><?php echo (int) $stats['approved_volunteers']; ?></div><p><?php echo (int) $stats['pending_volunteers']; ?> pending volunteer approval</p></article>
        <article class="stat-card"><h3>Pending Requests</h3><div class="stat-num"><?php echo (int) $stats['pending_requests']; ?></div><p>Out of <?php echo (int) $stats['total_requests']; ?> total requests</p></article>
        <article class="stat-card"><h3>Active Activities & Today</h3><div class="stat-num"><?php echo (int) $stats['active_activities']; ?></div><p><?php echo (int) $stats['present_today']; ?> present today</p></article>
    </section>

    <div class="grid-2">
        <section class="panel">
            <h3>Recent Assistance Requests</h3>
            <p class="desc">Latest assistance submissions from community members.</p>
            <div class="table-scroll">
                <table>
                    <thead>
                        <tr>
                            <th>Code</th>
                            <th>Requester</th>
                            <th>Category</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($recentRequests)): ?>
                            <tr><td colspan="4" class="empty">No assistance requests found.</td></tr>
                        <?php else: ?>
                            <?php foreach ($recentRequests as $r): ?>
                                <?php
                                    $st = (string) ($r['status'] ?? 'Pending');
                                    $stL = strtolower($st);
                                    $cls = in_array($stL, ['pending', 'under review'], true) ? 'pending' : (in_array($stL, ['approved', 'completed', 'in progress'], true) ? 'approved' : ($stL === 'rejected' ? 'rejected' : ''));
                                ?>
                                <tr>
                                    <td><strong><?php echo htmlspecialchars($r['request_code'] ?? ('REQ-' . $r['id']), ENT_QUOTES, 'UTF-8'); ?></strong></td>
                                    <td><?php echo htmlspecialchars($r['requester_name'] ?? 'User', ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td><?php echo htmlspecialchars($r['category'] ?? 'General', ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td><span class="badge <?php echo htmlspecialchars($cls, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($st, ENT_QUOTES, 'UTF-8'); ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel">
            <h3>Recent System Activity</h3>
            <p class="desc">Latest actions recorded in the activity logs.</p>
            <div class="table-scroll">
                <table>
                    <thead>
                        <tr>
                            <th>Module</th>
                            <th>Action</th>
                            <th>User</th>
                            <th>Time</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($recentLogs)): ?>
                            <tr><td colspan="4" class="empty">No recent activity logs found.</td></tr>
                        <?php else: ?>
                            <?php foreach ($recentLogs as $lg): ?>
                                <tr>
                                    <td><span class="badge"><?php echo htmlspecialchars($lg['module'] ?? 'System', ENT_QUOTES, 'UTF-8'); ?></span></td>
                                    <td><strong><?php echo htmlspecialchars($lg['action'] ?? '', ENT_QUOTES, 'UTF-8'); ?></strong></td>
                                    <td><?php echo htmlspecialchars($lg['actor_name'] ?? 'System', ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td><?php echo htmlspecialchars($lg['created_at'] ?? '', ENT_QUOTES, 'UTF-8'); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</main>
</div>
<footer class="footer">
    <strong>Bayanihan Hub: Community Volunteer and Assistance Coordination System</strong>
    <p>Together in service, united in helping the community.</p>
    <p>&copy; <?php echo date("Y"); ?> Bayanihan Hub. All rights reserved.</p>
</footer>
</div>
</body>
</html>