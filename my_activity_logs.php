<?php
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/db_connect.php';

$userId = (int) $_SESSION['user_id'];
$userName = $_SESSION['user_name'] ?? 'Registered User';
$userAvatar = strtoupper(substr(trim($userName), 0, 1) ?: 'U');

$volunteerStatus = 'Not Applied';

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
    error_log('Activity logs user lookup error: ' . $e->getMessage());
}

$isApprovedVolunteer = strtolower($volunteerStatus) === 'approved';

$logs = [];
$modules = [];

try {
    $stmt = $pdo->prepare("
        SELECT id, actor_role, module, action, description, created_at
        FROM activity_logs
        WHERE user_id = :uid
        ORDER BY created_at DESC, id DESC
        LIMIT 150
    ");
    $stmt->execute([':uid' => $userId]);
    $logs = $stmt->fetchAll();

    foreach ($logs as $row) {
        $mod = trim((string) ($row['module'] ?? ''));
        if ($mod !== '' && !in_array($mod, $modules, true)) {
            $modules[] = $mod;
        }
    }
} catch (PDOException $e) {
    error_log('Activity logs fetch error: ' . $e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>My Activity Logs | Bayanihan Hub</title>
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
.panel{padding:18px;margin-bottom:18px;background:rgba(255,255,255,.97);border:1px solid var(--border);border-radius:10px;box-shadow:0 3px 12px rgba(10,65,100,.04)}.panel h3{color:#084783;font-size:17px;margin-bottom:5px}.panel .desc{color:var(--muted);font-size:12px;margin-bottom:14px;line-height:1.5}
.toolbar{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:14px}.toolbar input,.toolbar select{padding:10px 12px;border:1px solid var(--border);border-radius:8px;background:#fff;color:var(--text);font-size:12px}.toolbar input{flex:1 1 220px}
.table-scroll{width:100%;overflow-x:auto}table{width:100%;border-collapse:collapse;text-align:left}th{padding:11px 9px;background:#edf6fb;color:#084783;font-size:11px;white-space:nowrap}td{padding:12px 9px;border-bottom:1px solid #e5eff5;color:#244d78;font-size:11px}
.badge{display:inline-block;padding:4px 9px;border-radius:20px;font-size:10px;font-weight:bold;background:#d9edff;color:#07539b}
.empty{padding:22px;text-align:center;color:var(--muted);font-size:12px}
.footer{margin-top:auto;padding:14px 25px;text-align:center;color:#fff;background:#07539b;border-top:2px solid #168b50;font-size:11px;line-height:1.8}.footer p{margin-top:3px;color:#d7eaff}
@media(max-width:1100px){.layout{grid-template-columns:210px minmax(0,1fr)}}
@media(max-width:680px){body{background-attachment:scroll}.header{padding:9px 12px;gap:9px}.logo{width:45px;height:45px}.brand h1{font-size:18px}.brand p{max-width:250px;font-size:9px}.user-account>div:last-child{display:none}.avatar{width:32px;height:32px}.layout{display:flex;flex-direction:column}.sidebar{padding:15px 10px}.menu{grid-template-columns:repeat(2,minmax(0,1fr))}.menu-item{font-size:10px}.content{padding:17px 12px}.page-heading h2{font-size:25px}}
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
        <a class="menu-item" href="notifications.php"><span class="menu-icon">✉</span><span>Notifications</span></a>
        <a class="menu-item" href="my_profile.php"><span class="menu-icon">⚙</span><span>My Profile</span></a>
        <a class="menu-item active" href="my_activity_logs.php" aria-current="page"><span class="menu-icon">▣</span><span>My Activity Logs</span></a>
        <a class="menu-item logout-item" href="user_logout.php"><span class="menu-icon">↪</span><span>Logout</span></a>
    </nav>
</aside>
<main class="content">
    <div class="page-heading">
        <h2>My Activity Logs</h2>
        <p>Review your recent account actions, assistance requests, volunteer applications, and attendance logs.</p>
    </div>

    <section class="panel">
        <h3>Account Activity History</h3>
        <p class="desc">Showing your recorded actions in Bayanihan Hub (latest 150 entries).</p>

        <div class="toolbar">
            <input type="search" id="logSearch" placeholder="Search action, module, or description..." oninput="filterLogs()">
            <select id="moduleFilter" onchange="filterLogs()">
                <option value="">All Modules</option>
                <?php foreach ($modules as $mod): ?>
                    <option value="<?php echo htmlspecialchars($mod, ENT_QUOTES, 'UTF-8'); ?>">
                        <?php echo htmlspecialchars($mod, ENT_QUOTES, 'UTF-8'); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="table-scroll">
            <table id="logsTable">
                <thead>
                    <tr>
                        <th>Date & Time</th>
                        <th>Module</th>
                        <th>Action</th>
                        <th>Description</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($logs)): ?>
                        <tr class="empty-row"><td colspan="4" class="empty">No activity logs recorded yet for your account.</td></tr>
                    <?php else: ?>
                        <?php foreach ($logs as $log): ?>
                            <?php
                                $modVal = (string) ($log['module'] ?? 'System');
                                $actVal = (string) ($log['action'] ?? '');
                                $descVal = (string) ($log['description'] ?? '');
                            ?>
                            <tr data-module="<?php echo htmlspecialchars($modVal, ENT_QUOTES, 'UTF-8'); ?>" data-search="<?php echo htmlspecialchars(strtolower($modVal . ' ' . $actVal . ' ' . $descVal), ENT_QUOTES, 'UTF-8'); ?>">
                                <td><?php echo htmlspecialchars($log['created_at'] ?? '', ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><span class="badge"><?php echo htmlspecialchars($modVal, ENT_QUOTES, 'UTF-8'); ?></span></td>
                                <td><strong><?php echo htmlspecialchars($actVal, ENT_QUOTES, 'UTF-8'); ?></strong></td>
                                <td><?php echo htmlspecialchars($descVal, ENT_QUOTES, 'UTF-8'); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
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
function filterLogs(){
    const q = document.getElementById('logSearch').value.trim().toLowerCase();
    const m = document.getElementById('moduleFilter').value;
    document.querySelectorAll('#logsTable tbody tr:not(.empty-row)').forEach(row => {
        const matchQ = !q || (row.dataset.search || '').includes(q);
        const matchM = !m || row.dataset.module === m;
        row.style.display = (matchQ && matchM) ? '' : 'none';
    });
}
</script>
</body>
</html>