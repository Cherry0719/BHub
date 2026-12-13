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
    error_log('Attendance records admin lookup error: ' . $e->getMessage());
}

$noticeMessage = '';
$noticeIsError = false;
$allowedStatuses = ['Present', 'Absent'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = trim((string) ($_POST['action'] ?? ''));
    $recordId = (int) ($_POST['record_id'] ?? 0);

    try {
        if ($action === 'update_status' && $recordId > 0) {
            $newStatus = trim((string) ($_POST['status'] ?? ''));

            if (!in_array($newStatus, $allowedStatuses, true)) {
                $noticeMessage = 'Invalid attendance status selected.';
                $noticeIsError = true;
            } else {
                $chkStmt = $pdo->prepare("
                    SELECT ar.id, ar.attendance_code, ar.volunteer_id, ar.attendance_date, ca.title
                    FROM attendance_records ar
                    INNER JOIN community_activities ca ON ca.id = ar.activity_id
                    WHERE ar.id = :rid
                    LIMIT 1
                ");
                $chkStmt->execute([':rid' => $recordId]);
                $recRow = $chkStmt->fetch();

                if (!$recRow) {
                    $noticeMessage = 'Attendance record not found.';
                    $noticeIsError = true;
                } else {
                    $pdo->beginTransaction();

                    $upd = $pdo->prepare("UPDATE attendance_records SET status = :status WHERE id = :rid");
                    $upd->execute([':status' => $newStatus, ':rid' => $recordId]);

                    $volId = (int) ($recRow['volunteer_id'] ?? 0);
                    $attCode = (string) ($recRow['attendance_code'] ?? ('ATT-' . $recordId));

                    if ($volId > 0) {
                        $notif = $pdo->prepare("
                            INSERT INTO notifications (user_id, category, title, message, is_read)
                            VALUES (:uid, 'activities', 'Attendance Status Updated', :msg, 0)
                        ");
                        $notif->execute([
                            ':uid' => $volId,
                            ':msg' => 'Your attendance (' . $attCode . ') for "' . ($recRow['title'] ?? 'activity') . '" on ' . ($recRow['attendance_date'] ?? '') . ' is now marked as ' . $newStatus . '.',
                        ]);
                    }

                    $log = $pdo->prepare("
                        INSERT INTO activity_logs (user_id, actor_role, module, action, description)
                        VALUES (:uid, 'admin', 'Attendance Records', 'Update Status', :desc)
                    ");
                    $log->execute([
                        ':uid'  => $adminId,
                        ':desc' => 'Updated attendance record ' . $attCode . ' (ID ' . $recordId . ') to ' . $newStatus . '.',
                    ]);

                    $pdo->commit();
                    $noticeMessage = 'Attendance record ' . $attCode . ' updated to ' . $newStatus . '.';
                    $noticeIsError = false;
                }
            }
        } elseif ($action === 'delete_record' && $recordId > 0) {
            $chkStmt = $pdo->prepare("SELECT id, attendance_code FROM attendance_records WHERE id = :rid LIMIT 1");
            $chkStmt->execute([':rid' => $recordId]);
            $recRow = $chkStmt->fetch();

            if (!$recRow) {
                $noticeMessage = 'Attendance record not found.';
                $noticeIsError = true;
            } else {
                $pdo->beginTransaction();

                $del = $pdo->prepare("DELETE FROM attendance_records WHERE id = :rid");
                $del->execute([':rid' => $recordId]);

                $attCode = (string) ($recRow['attendance_code'] ?? ('ATT-' . $recordId));
                $log = $pdo->prepare("
                    INSERT INTO activity_logs (user_id, actor_role, module, action, description)
                    VALUES (:uid, 'admin', 'Attendance Records', 'Delete Record', :desc)
                ");
                $log->execute([
                    ':uid'  => $adminId,
                    ':desc' => 'Deleted attendance record ' . $attCode . ' (ID ' . $recordId . ').',
                ]);

                $pdo->commit();
                $noticeMessage = 'Attendance record ' . $attCode . ' was deleted.';
                $noticeIsError = false;
            }
        }
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Attendance records POST error: ' . $e->getMessage());
        $noticeMessage = 'Unable to process attendance record action right now.';
        $noticeIsError = true;
    }
}

$records = [];
$activities = [];
$counts = [
    'total'   => 0,
    'present' => 0,
    'absent'  => 0,
];

try {
    $actStmt = $pdo->query("SELECT id, activity_code, title FROM community_activities ORDER BY activity_date DESC, id DESC");
    $activities = $actStmt->fetchAll();

    $recStmt = $pdo->query("
        SELECT ar.id, ar.attendance_code, ar.activity_id, ar.volunteer_id,
               ar.attendance_date, ar.attendance_time, ar.qr_payload, ar.status,
               u.full_name AS volunteer_name, u.email AS volunteer_email, u.contact_number,
               ca.activity_code, ca.title AS activity_title, ca.location
        FROM attendance_records ar
        INNER JOIN users u ON u.id = ar.volunteer_id
        INNER JOIN community_activities ca ON ca.id = ar.activity_id
        ORDER BY ar.attendance_date DESC, ar.attendance_time DESC, ar.id DESC
    ");
    $records = $recStmt->fetchAll();

    $counts['total'] = count($records);
    foreach ($records as $r) {
        $stL = strtolower((string) ($r['status'] ?? ''));
        if ($stL === 'present') {
            $counts['present']++;
        } elseif ($stL === 'absent') {
            $counts['absent']++;
        }
    }
} catch (PDOException $e) {
    error_log('Attendance records load error: ' . $e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Attendance Records | Bayanihan Hub</title>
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
.content{min-width:0;padding:22px 25px}.page-heading{display:flex;justify-content:space-between;align-items:flex-end;gap:14px;flex-wrap:wrap;margin-bottom:17px}.page-heading h2{margin-top:6px;color:#084783;font-size:30px}.page-heading p{margin-top:6px;color:var(--muted);font-size:12px;line-height:1.6}
.notice{margin-bottom:15px;padding:12px 15px;border-radius:8px;background:#e2f7eb;color:#087443;font-size:12px;line-height:1.6}.notice.error{background:#fff0f1;color:#a12626}
.stats{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:13px;margin-bottom:18px}.stat-card{padding:15px;background:rgba(255,255,255,.97);border:1px solid var(--border);border-radius:10px}.stat-card h3{color:#084783;font-size:12px;margin-bottom:8px}.stat-num{font-size:25px;font-weight:bold;color:#084783;margin-bottom:4px}.stat-card p{color:var(--muted);font-size:10px}
.panel{padding:18px;margin-bottom:18px;background:rgba(255,255,255,.97);border:1px solid var(--border);border-radius:10px;box-shadow:0 3px 12px rgba(10,65,100,.04)}.panel h3{color:#084783;font-size:17px;margin-bottom:5px}.panel .desc{color:var(--muted);font-size:12px;margin-bottom:14px;line-height:1.5}
.toolbar{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:14px}.toolbar input,.toolbar select{padding:10px 12px;border:1px solid var(--border);border-radius:8px;background:#fff;color:var(--text);font-size:12px}.toolbar input{flex:1 1 220px}
.table-scroll{width:100%;overflow-x:auto}table{width:100%;border-collapse:collapse;text-align:left}th{padding:10px 8px;background:#edf6fb;color:#084783;font-size:11px;white-space:nowrap}td{padding:11px 8px;border-bottom:1px solid #e5eff5;color:#244d78;font-size:11px;vertical-align:top}
.badge{display:inline-block;padding:3px 8px;border-radius:20px;font-size:10px;font-weight:bold;background:#d7f7e4;color:#07834d}.badge.absent{background:#ffe0e2;color:#b42332}
.inline-form{display:flex;gap:5px;align-items:center;flex-wrap:wrap}.inline-form select{padding:6px 7px;border:1px solid var(--border);border-radius:6px;font-size:11px;color:var(--text);background:#fff}
.btn{padding:6px 10px;border:0;border-radius:6px;background:#07965e;color:#fff;font-size:11px;font-weight:bold;cursor:pointer;text-decoration:none;display:inline-block}.btn.secondary{background:#edf6fb;color:#07539b;border:1px solid var(--border);padding:8px 13px}.btn.danger{background:#fff0f1;color:#b42332;border:1px solid #f1d2d5}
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
        <a class="menu-item" href="assistance_requests.php"><span class="menu-icon">▤</span><span>Assistance Requests</span></a>
        <a class="menu-item" href="community_activities.php"><span class="menu-icon">♧</span><span>Community Activities</span></a>
        <a class="menu-item" href="qr_attendance.php"><span class="menu-icon">▦</span><span>QR Attendance</span></a>
        <a class="menu-item active" href="attendance_records.php"><span class="menu-icon">◷</span><span>Attendance Records</span></a>
        <a class="menu-item" href="reports.php"><span class="menu-icon">▥</span><span>Reports</span></a>
        <a class="menu-item" href="admin_logs.php"><span class="menu-icon">▣</span><span>Activity Logs</span></a>
        <a class="menu-item" href="admin_profile.php"><span class="menu-icon">⚙</span><span>My Profile</span></a>
        <a class="menu-item logout-item" href="admin_logout.php"><span class="menu-icon">↪</span><span>Logout</span></a>
    </nav>
</aside>
<main class="content">
    <div class="page-heading">
        <div>
            <h2>Attendance Records</h2>
            <p>View, filter, update, or remove volunteer attendance records across community activities.</p>
        </div>
        <a href="qr_attendance.php" class="btn secondary">+ Record via QR Attendance</a>
    </div>

    <?php if ($noticeMessage !== ''): ?>
        <div class="notice <?php echo $noticeIsError ? 'error' : ''; ?>" role="status"><?php echo htmlspecialchars($noticeMessage, ENT_QUOTES, 'UTF-8'); ?></div>
    <?php endif; ?>

    <section class="stats">
        <article class="stat-card"><h3>Total Records</h3><div class="stat-num"><?php echo (int) $counts['total']; ?></div><p>All logged check-ins</p></article>
        <article class="stat-card"><h3>Present</h3><div class="stat-num"><?php echo (int) $counts['present']; ?></div><p>Confirmed present</p></article>
        <article class="stat-card"><h3>Absent</h3><div class="stat-num"><?php echo (int) $counts['absent']; ?></div><p>Marked absent</p></article>
    </section>

    <section class="panel">
        <h3>Volunteer Attendance Log</h3>
        <p class="desc">Filter by activity, status, or volunteer name/code.</p>

        <div class="toolbar">
            <input type="search" id="attSearch" placeholder="Search code, volunteer, activity, or payload..." oninput="filterAttendance()">
            <select id="attActivityFilter" onchange="filterAttendance()">
                <option value="">All Activities</option>
                <?php foreach ($activities as $act): ?>
                    <option value="<?php echo (int) $act['id']; ?>">
                        <?php echo htmlspecialchars($act['activity_code'] . ' - ' . $act['title'], ENT_QUOTES, 'UTF-8'); ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <select id="attStatusFilter" onchange="filterAttendance()">
                <option value="">All Statuses</option>
                <?php foreach ($allowedStatuses as $stOpt): ?>
                    <option value="<?php echo htmlspecialchars($stOpt, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($stOpt, ENT_QUOTES, 'UTF-8'); ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="table-scroll">
            <table id="attendanceTable">
                <thead>
                    <tr>
                        <th>Code & Date/Time</th>
                        <th>Volunteer</th>
                        <th>Activity</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($records)): ?>
                        <tr class="empty-row"><td colspan="5" class="empty">No attendance records found in the database.</td></tr>
                    <?php else: ?>
                        <?php foreach ($records as $rec): ?>
                            <?php
                                $st = (string) ($rec['status'] ?? 'Present');
                                $stL = strtolower($st);
                                $bCls = $stL === 'absent' ? 'absent' : '';
                            ?>
                            <tr data-activity="<?php echo (int) ($rec['activity_id'] ?? 0); ?>" data-status="<?php echo htmlspecialchars($st, ENT_QUOTES, 'UTF-8'); ?>" data-search="<?php echo htmlspecialchars(strtolower(($rec['attendance_code'] ?? '') . ' ' . ($rec['volunteer_name'] ?? '') . ' ' . ($rec['volunteer_email'] ?? '') . ' ' . ($rec['activity_title'] ?? '') . ' ' . ($rec['qr_payload'] ?? '')), ENT_QUOTES, 'UTF-8'); ?>">
                                <td>
                                    <strong><?php echo htmlspecialchars($rec['attendance_code'], ENT_QUOTES, 'UTF-8'); ?></strong><br>
                                    <small style="color:var(--muted);"><?php echo htmlspecialchars($rec['attendance_date'] . ' · ' . $rec['attendance_time'], ENT_QUOTES, 'UTF-8'); ?></small>
                                </td>
                                <td>
                                    <strong><?php echo htmlspecialchars($rec['volunteer_name'] ?? 'Volunteer', ENT_QUOTES, 'UTF-8'); ?></strong><br>
                                    <small style="color:var(--muted);"><?php echo htmlspecialchars($rec['volunteer_email'] ?? '', ENT_QUOTES, 'UTF-8'); ?></small>
                                </td>
                                <td>
                                    <?php echo htmlspecialchars($rec['activity_title'] ?? 'Activity', ENT_QUOTES, 'UTF-8'); ?><br>
                                    <small style="color:var(--muted);"><?php echo htmlspecialchars($rec['location'] ?? '', ENT_QUOTES, 'UTF-8'); ?></small>
                                </td>
                                <td><span class="badge <?php echo htmlspecialchars($bCls, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($st, ENT_QUOTES, 'UTF-8'); ?></span></td>
                                <td>
                                    <div class="inline-form">
                                        <form method="POST" action="attendance_records.php" style="display:inline-flex;gap:5px;align-items:center;">
                                            <input type="hidden" name="action" value="update_status">
                                            <input type="hidden" name="record_id" value="<?php echo (int) $rec['id']; ?>">
                                            <select name="status">
                                                <?php foreach ($allowedStatuses as $stOpt): ?>
                                                    <option value="<?php echo htmlspecialchars($stOpt, ENT_QUOTES, 'UTF-8'); ?>" <?php echo $st === $stOpt ? 'selected' : ''; ?>>
                                                        <?php echo htmlspecialchars($stOpt, ENT_QUOTES, 'UTF-8'); ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                            <button type="submit" class="btn">Save</button>
                                        </form>
                                        <form method="POST" action="attendance_records.php" style="display:inline;" onsubmit="return confirm('Delete this attendance record?');">
                                            <input type="hidden" name="action" value="delete_record">
                                            <input type="hidden" name="record_id" value="<?php echo (int) $rec['id']; ?>">
                                            <button type="submit" class="btn danger">Delete</button>
                                        </form>
                                    </div>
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
function filterAttendance(){
    const q = document.getElementById('attSearch').value.trim().toLowerCase();
    const act = document.getElementById('attActivityFilter').value;
    const st = document.getElementById('attStatusFilter').value;
    document.querySelectorAll('#attendanceTable tbody tr:not(.empty-row)').forEach(row => {
        const matchQ = !q || (row.dataset.search || '').includes(q);
        const matchA = !act || row.dataset.activity === act;
        const matchS = !st || row.dataset.status === st;
        row.style.display = (matchQ && matchA && matchS) ? '' : 'none';
    });
}
</script>
</body>
</html>