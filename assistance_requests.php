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
    error_log('Admin assistance requests user lookup error: ' . $e->getMessage());
}

$noticeMessage = '';
$noticeIsError = false;

$allowedStatuses = ['Pending', 'Under Review', 'Approved', 'In Progress', 'Rejected', 'Completed'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = trim((string) ($_POST['action'] ?? ''));
    $requestId = (int) ($_POST['request_id'] ?? 0);
    $newStatus = trim((string) ($_POST['status'] ?? ''));
    $remarks = trim((string) ($_POST['admin_note'] ?? ''));

    if ($action === 'update_request' && $requestId > 0) {
        if (!in_array($newStatus, $allowedStatuses, true)) {
            $noticeMessage = 'Invalid request status selected.';
            $noticeIsError = true;
        } else {
            try {
                $chkStmt = $pdo->prepare("
                    SELECT id, request_code, user_id, category, status
                    FROM assistance_requests
                    WHERE id = :rid
                    LIMIT 1
                ");
                $chkStmt->execute([':rid' => $requestId]);
                $reqRow = $chkStmt->fetch();

                if (!$reqRow) {
                    $noticeMessage = 'Assistance request not found.';
                    $noticeIsError = true;
                } else {
                    $pdo->beginTransaction();

                    $updStmt = $pdo->prepare("
                        UPDATE assistance_requests
                        SET status = :status,
                            admin_note = :note
                        WHERE id = :rid
                    ");
                    $updStmt->execute([
                        ':status' => $newStatus,
                        ':note'   => $remarks !== '' ? $remarks : null,
                        ':rid'    => $requestId,
                    ]);

                    $targetUserId = (int) ($reqRow['user_id'] ?? 0);
                    $reqCode = (string) ($reqRow['request_code'] ?? ('REQ-' . $requestId));

                    if ($targetUserId > 0) {
                        $notifMsg = 'Your assistance request (' . $reqCode . ') is now marked as ' . $newStatus . '.';
                        if ($remarks !== '') {
                            $notifMsg .= ' Note: ' . $remarks;
                        }

                        $notif = $pdo->prepare("
                            INSERT INTO notifications (user_id, category, title, message, is_read)
                            VALUES (:uid, 'assistance', 'Assistance Request Updated', :msg, 0)
                        ");
                        $notif->execute([
                            ':uid' => $targetUserId,
                            ':msg' => $notifMsg,
                        ]);
                    }

                    $log = $pdo->prepare("
                        INSERT INTO activity_logs (user_id, actor_role, module, action, description)
                        VALUES (:uid, 'admin', 'Assistance Requests', 'Update Status', :desc)
                    ");
                    $log->execute([
                        ':uid'  => $adminId,
                        ':desc' => 'Updated request ' . $reqCode . ' (ID ' . $requestId . ') to status ' . $newStatus . '.',
                    ]);

                    $pdo->commit();
                    $noticeMessage = 'Request ' . $reqCode . ' updated to "' . $newStatus . '".';
                    $noticeIsError = false;
                }
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Admin request update error: ' . $e->getMessage());
                $noticeMessage = 'Unable to update assistance request right now.';
                $noticeIsError = true;
            }
        }
    }
}

$requests = [];
$counts = [
    'total'     => 0,
    'pending'   => 0,
    'approved'  => 0,
    'completed' => 0,
];

try {
    $stmt = $pdo->query("
        SELECT ar.id, ar.request_code, ar.user_id, ar.category, ar.urgency,
               ar.details, ar.admin_note, ar.status, ar.submitted_at, ar.updated_at,
               COALESCE(u.full_name, ar.full_name) AS requester_name,
               COALESCE(u.contact_number, ar.contact_number) AS contact_number,
               COALESCE(u.address, ar.address) AS address
        FROM assistance_requests ar
        LEFT JOIN users u ON u.id = ar.user_id
        ORDER BY ar.submitted_at DESC, ar.id DESC
    ");
    $requests = $stmt->fetchAll();

    $counts['total'] = count($requests);
    foreach ($requests as $r) {
        $st = strtolower((string) ($r['status'] ?? ''));
        if ($st === 'pending' || $st === 'under review') {
            $counts['pending']++;
        } elseif ($st === 'approved' || $st === 'in progress') {
            $counts['approved']++;
        } elseif ($st === 'completed') {
            $counts['completed']++;
        }
    }
} catch (PDOException $e) {
    error_log('Admin assistance requests fetch error: ' . $e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Assistance Requests | Bayanihan Hub</title>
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
.stats{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:13px;margin-bottom:18px}.stat-card{padding:15px;background:rgba(255,255,255,.97);border:1px solid var(--border);border-radius:10px}.stat-card h3{color:#084783;font-size:12px;margin-bottom:8px}.stat-num{font-size:25px;font-weight:bold;color:#084783;margin-bottom:4px}.stat-card p{color:var(--muted);font-size:10px}
.panel{padding:18px;margin-bottom:18px;background:rgba(255,255,255,.97);border:1px solid var(--border);border-radius:10px;box-shadow:0 3px 12px rgba(10,65,100,.04)}.panel h3{color:#084783;font-size:17px;margin-bottom:5px}.panel .desc{color:var(--muted);font-size:12px;margin-bottom:14px;line-height:1.5}
.toolbar{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:14px}.toolbar input,.toolbar select{padding:10px 12px;border:1px solid var(--border);border-radius:8px;background:#fff;color:var(--text);font-size:12px}.toolbar input{flex:1 1 220px}
.table-scroll{width:100%;overflow-x:auto}table{width:100%;border-collapse:collapse;text-align:left}th{padding:10px 8px;background:#edf6fb;color:#084783;font-size:11px;white-space:nowrap}td{padding:11px 8px;border-bottom:1px solid #e5eff5;color:#244d78;font-size:11px;vertical-align:top}
.badge{display:inline-block;padding:3px 8px;border-radius:20px;font-size:10px;font-weight:bold;background:#d9edff;color:#07539b}.badge.pending{background:#fff0bd;color:#996000}.badge.approved,.badge.completed{background:#d7f7e4;color:#07834d}.badge.rejected{background:#ffe0e2;color:#b42332}
.inline-form{display:grid;gap:6px;min-width:190px}.inline-form select,.inline-form input{padding:6px 8px;border:1px solid var(--border);border-radius:6px;font-size:11px;color:var(--text);background:#fff}.btn{padding:6px 11px;border:0;border-radius:6px;background:#07965e;color:#fff;font-size:11px;font-weight:bold;cursor:pointer}
.empty{padding:22px;text-align:center;color:var(--muted);font-size:12px}
.footer{margin-top:auto;padding:14px 25px;text-align:center;color:#fff;background:#07539b;border-top:2px solid #168b50;font-size:11px;line-height:1.8}.footer p{margin-top:3px;color:#d7eaff}
@media(max-width:1100px){.layout{grid-template-columns:210px minmax(0,1fr)}.stats{grid-template-columns:repeat(2,minmax(0,1fr))}}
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
        <a class="menu-item" href="admindashboard.php" aria-current="page"><span class="menu-icon">⌂</span><span>Admin Dashboard</span></a>
        <a class="menu-item" href="user_management.php"><span class="menu-icon">◈</span><span>User Management</span></a>
        <a class="menu-item active" href="assistance_requests.php"><span class="menu-icon">▤</span><span>Assistance Requests</span></a>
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
        <h2>Assistance Requests</h2>
        <p>Review, approve, reject, or complete community assistance requests and notify residents.</p>
    </div>

    <?php if ($noticeMessage !== ''): ?>
        <div class="notice <?php echo $noticeIsError ? 'error' : ''; ?>" role="status"><?php echo htmlspecialchars($noticeMessage, ENT_QUOTES, 'UTF-8'); ?></div>
    <?php endif; ?>

    <section class="stats">
        <article class="stat-card"><h3>Total Requests</h3><div class="stat-num"><?php echo (int) $counts['total']; ?></div><p>All assistance submissions</p></article>
        <article class="stat-card"><h3>Pending / Review</h3><div class="stat-num"><?php echo (int) $counts['pending']; ?></div><p>Needs admin review</p></article>
        <article class="stat-card"><h3>Approved / Active</h3><div class="stat-num"><?php echo (int) $counts['approved']; ?></div><p>Approved or in progress</p></article>
        <article class="stat-card"><h3>Completed</h3><div class="stat-num"><?php echo (int) $counts['completed']; ?></div><p>Fulfilled requests</p></article>
    </section>

    <section class="panel">
        <h3>All Assistance Requests</h3>
        <p class="desc">Filter by keyword or status, then update status and add optional notes.</p>

        <div class="toolbar">
            <input type="search" id="adminReqSearch" placeholder="Search code, requester, category, details, or note..." oninput="filterAdminRequests()">
            <select id="adminReqStatus" onchange="filterAdminRequests()">
                <option value="">All Statuses</option>
                <?php foreach ($allowedStatuses as $stOpt): ?>
                    <option value="<?php echo htmlspecialchars($stOpt, ENT_QUOTES, 'UTF-8'); ?>">
                        <?php echo htmlspecialchars($stOpt, ENT_QUOTES, 'UTF-8'); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="table-scroll">
            <table id="adminRequestsTable">
                <thead>
                    <tr>
                        <th>Code & Date</th>
                        <th>Requester Details</th>
                        <th>Category & Urgency</th>
                        <th>Details & Admin Note</th>
                        <th>Status</th>
                        <th>Update Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($requests)): ?>
                        <tr class="empty-row"><td colspan="6" class="empty">No assistance requests found in the database.</td></tr>
                    <?php else: ?>
                        <?php foreach ($requests as $req): ?>
                            <?php
                                $st = (string) ($req['status'] ?? 'Pending');
                                $stL = strtolower($st);
                                $badgeCls = in_array($stL, ['pending', 'under review'], true) ? 'pending' : (in_array($stL, ['approved', 'in progress', 'completed'], true) ? 'approved' : ($stL === 'rejected' ? 'rejected' : ''));
                            ?>
                            <tr data-status="<?php echo htmlspecialchars($st, ENT_QUOTES, 'UTF-8'); ?>" data-search="<?php echo htmlspecialchars(strtolower(($req['request_code'] ?? '') . ' ' . ($req['requester_name'] ?? '') . ' ' . ($req['category'] ?? '') . ' ' . ($req['details'] ?? '') . ' ' . ($req['admin_note'] ?? '')), ENT_QUOTES, 'UTF-8'); ?>">
                                <td>
                                    <strong><?php echo htmlspecialchars($req['request_code'] ?? ('REQ-' . $req['id']), ENT_QUOTES, 'UTF-8'); ?></strong><br>
                                    <small style="color:var(--muted);"><?php echo htmlspecialchars($req['submitted_at'] ?? '', ENT_QUOTES, 'UTF-8'); ?></small>
                                </td>
                                <td>
                                    <strong><?php echo htmlspecialchars($req['requester_name'] ?? 'Registered User', ENT_QUOTES, 'UTF-8'); ?></strong><br>
                                    <small style="color:var(--muted);"><?php echo htmlspecialchars($req['contact_number'] ?? '', ENT_QUOTES, 'UTF-8'); ?></small><br>
                                    <small style="color:var(--muted);"><?php echo htmlspecialchars($req['address'] ?? '', ENT_QUOTES, 'UTF-8'); ?></small>
                                </td>
                                <td>
                                    <?php echo htmlspecialchars($req['category'] ?? 'General', ENT_QUOTES, 'UTF-8'); ?><br>
                                    <small style="color:var(--muted);">Urgency: <?php echo htmlspecialchars($req['urgency'] ?? 'Medium', ENT_QUOTES, 'UTF-8'); ?></small>
                                </td>
                                <td>
                                    <?php echo htmlspecialchars($req['details'] ?? '', ENT_QUOTES, 'UTF-8'); ?>
                                    <?php if (!empty($req['admin_note'])): ?>
                                        <br><small style="color:#07539b;"><strong>Admin Note:</strong> <?php echo htmlspecialchars($req['admin_note'], ENT_QUOTES, 'UTF-8'); ?></small>
                                    <?php endif; ?>
                                </td>
                                <td><span class="badge <?php echo htmlspecialchars($badgeCls, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($st, ENT_QUOTES, 'UTF-8'); ?></span></td>
                                <td>
                                    <form method="POST" action="assistance_requests.php" class="inline-form">
                                        <input type="hidden" name="action" value="update_request">
                                        <input type="hidden" name="request_id" value="<?php echo (int) $req['id']; ?>">
                                        <select name="status">
                                            <?php foreach ($allowedStatuses as $stOpt): ?>
                                                <option value="<?php echo htmlspecialchars($stOpt, ENT_QUOTES, 'UTF-8'); ?>" <?php echo $st === $stOpt ? 'selected' : ''; ?>>
                                                    <?php echo htmlspecialchars($stOpt, ENT_QUOTES, 'UTF-8'); ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                        <input type="text" name="admin_note" value="<?php echo htmlspecialchars($req['admin_note'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" placeholder="Optional admin note">
                                        <button type="submit" class="btn">Save Update</button>
                                    </form>
                                </td>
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
function filterAdminRequests(){
    const q = document.getElementById('adminReqSearch').value.trim().toLowerCase();
    const st = document.getElementById('adminReqStatus').value;
    document.querySelectorAll('#adminRequestsTable tbody tr:not(.empty-row)').forEach(row => {
        const matchQ = !q || (row.dataset.search || '').includes(q);
        const matchS = !st || row.dataset.status === st;
        row.style.display = (matchQ && matchS) ? '' : 'none';
    });
}
</script>
</body>
</html>