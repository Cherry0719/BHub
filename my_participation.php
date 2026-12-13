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
$membershipExpiration = null;
$noticeMessage = '';
$noticeIsError = false;

try {
    $uStmt = $pdo->prepare("
        SELECT full_name, volunteer_status, membership_expiration
        FROM users
        WHERE id = :id
        LIMIT 1
    ");
    $uStmt->execute([':id' => $userId]);
    if ($uRow = $uStmt->fetch()) {
        $userName = $uRow['full_name'] ?: $userName;
        $userAvatar = strtoupper(substr(trim($userName), 0, 1) ?: 'U');
        $volunteerStatus = $uRow['volunteer_status'] ?: 'Not Applied';
        $membershipExpiration = $uRow['membership_expiration'];
    }
} catch (PDOException $e) {
    error_log('Participation user lookup error: ' . $e->getMessage());
}

$isApprovedVolunteer = strtolower($volunteerStatus) === 'approved';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = trim((string) ($_POST['action'] ?? ''));
    $assignmentId = (int) ($_POST['assignment_id'] ?? 0);

    if ($action === 'mark_completed' && $assignmentId > 0) {
        try {
            $checkStmt = $pdo->prepare("
                SELECT aa.id, aa.status, ca.title, ca.status AS activity_status,
                       (
                           SELECT ar.status
                           FROM attendance_records ar
                           WHERE ar.activity_id = ca.id AND ar.volunteer_id = aa.volunteer_id
                           ORDER BY ar.id DESC
                           LIMIT 1
                       ) AS attendance_status
                FROM activity_assignments aa
                INNER JOIN community_activities ca ON ca.id = aa.activity_id
                WHERE aa.id = :aid AND aa.volunteer_id = :uid
                LIMIT 1
            ");
            $checkStmt->execute([':aid' => $assignmentId, ':uid' => $userId]);
            $row = $checkStmt->fetch();

            $attSt = strtolower((string) ($row['attendance_status'] ?? ''));
            $actSt = (string) ($row['activity_status'] ?? '');

            if (!$row) {
                $noticeMessage = 'Assignment record not found.';
                $noticeIsError = true;
            } elseif (strtolower((string) $row['status']) === 'completed') {
                $noticeMessage = 'This participation record is already marked as Completed.';
                $noticeIsError = false;
            } elseif (!in_array($actSt, ['Ongoing', 'Completed'], true) || !in_array($attSt, ['present', 'late'], true)) {
                $noticeMessage = 'You can mark this task Completed once the activity is Ongoing/Completed and your attendance is recorded.';
                $noticeIsError = true;
            } else {
                $pdo->beginTransaction();

                $updStmt = $pdo->prepare("
                    UPDATE activity_assignments
                    SET status = 'Completed', completed_at = NOW()
                    WHERE id = :aid AND volunteer_id = :uid
                ");
                $updStmt->execute([':aid' => $assignmentId, ':uid' => $userId]);

                $logStmt = $pdo->prepare("
                    INSERT INTO activity_logs (user_id, actor_role, module, action, description)
                    VALUES (:uid, :role, 'My Participation', 'Complete Task', :desc)
                ");
                $logStmt->execute([
                    ':uid'  => $userId,
                    ':role' => $userRole === 'admin' ? 'admin' : 'user',
                    ':desc' => 'Marked volunteer participation as Completed for "' . ($row['title'] ?? 'activity') . '".',
                ]);

                $pdo->commit();
                $noticeMessage = 'Participation for "' . ($row['title'] ?? 'activity') . '" has been marked as Completed.';
                $noticeIsError = false;
            }
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Participation update error: ' . $e->getMessage());
            $noticeMessage = 'Unable to update participation status right now.';
            $noticeIsError = true;
        }
    }
}

$records = [];
$summary = [
    'total'     => 0,
    'completed' => 0,
    'active'    => 0,
    'present'   => 0,
    'absent'    => 0,
];

try {
    $stmt = $pdo->prepare("
        SELECT aa.id AS assignment_id, aa.task_role, aa.assignment_notes, aa.status AS assignment_status,
               aa.assigned_at, aa.completed_at,
               ca.id AS activity_id, ca.activity_code, ca.title, ca.category,
               ca.activity_date, ca.activity_time, ca.location, ca.status AS activity_status,
               (
                   SELECT ar.status
                   FROM attendance_records ar
                   WHERE ar.activity_id = ca.id AND ar.volunteer_id = aa.volunteer_id
                   ORDER BY ar.id DESC
                   LIMIT 1
               ) AS attendance_status
        FROM activity_assignments aa
        INNER JOIN community_activities ca ON ca.id = aa.activity_id
        WHERE aa.volunteer_id = :uid
        ORDER BY ca.activity_date DESC, aa.id DESC
    ");
    $stmt->execute([':uid' => $userId]);
    $records = $stmt->fetchAll();

    $summary['total'] = count($records);
    foreach ($records as $rec) {
        $st = strtolower((string) ($rec['assignment_status'] ?? ''));
        if ($st === 'completed') {
            $summary['completed']++;
        } elseif ($st !== 'cancelled') {
            $summary['active']++;
        }
    }

    $attStmt = $pdo->prepare("
        SELECT status, COUNT(*) AS cnt
        FROM attendance_records
        WHERE volunteer_id = :uid
        GROUP BY status
    ");
    $attStmt->execute([':uid' => $userId]);
    foreach ($attStmt->fetchAll() as $attRow) {
        $ast = strtolower((string) ($attRow['status'] ?? ''));
        if ($ast === 'present') {
            $summary['present'] = (int) $attRow['cnt'];
        } elseif ($ast === 'absent') {
            $summary['absent'] = (int) $attRow['cnt'];
        }
    }
} catch (PDOException $e) {
    error_log('My participation fetch error: ' . $e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>My Participation | Bayanihan Hub</title>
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
.notice{margin-bottom:15px;padding:12px 15px;border-radius:8px;background:#e2f7eb;color:#087443;font-size:12px;line-height:1.6}.notice.error{background:#fff0f1;color:#a12626}.notice.warn{background:#fff8db;color:#996000}
.stats{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:13px;margin-bottom:18px}.stat-card{padding:15px;background:rgba(255,255,255,.97);border:1px solid var(--border);border-radius:10px}.stat-card h3{color:#084783;font-size:12px;margin-bottom:8px}.stat-num{font-size:24px;font-weight:bold;color:#084783;margin-bottom:4px}.stat-card p{color:var(--muted);font-size:10px}
.panel{padding:18px;margin-bottom:18px;background:rgba(255,255,255,.97);border:1px solid var(--border);border-radius:10px;box-shadow:0 3px 12px rgba(10,65,100,.04)}.panel h3{color:#084783;font-size:17px;margin-bottom:5px}.panel .desc{color:var(--muted);font-size:12px;margin-bottom:14px;line-height:1.5}
.toolbar{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:14px}.toolbar input,.toolbar select{padding:10px 12px;border:1px solid var(--border);border-radius:8px;background:#fff;color:var(--text);font-size:12px}.toolbar input{flex:1 1 220px}
.table-scroll{width:100%;overflow-x:auto}table{width:100%;border-collapse:collapse;text-align:left}th{padding:11px 9px;background:#edf6fb;color:#084783;font-size:11px;white-space:nowrap}td{padding:12px 9px;border-bottom:1px solid #e5eff5;color:#244d78;font-size:11px}
.badge{display:inline-block;padding:4px 9px;border-radius:20px;font-size:10px;font-weight:bold;background:#d9edff;color:#07539b}.badge.completed{background:#d7f7e4;color:#07834d}.badge.pending,.badge.cancelled{background:#fff0bd;color:#996000}
.btn{padding:6px 11px;border:0;border-radius:7px;background:#07965e;color:#fff;font-size:11px;font-weight:bold;cursor:pointer}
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
        <a class="menu-item active" href="my_participation.php" aria-current="page"><span class="menu-icon">◷</span><span>My Participation</span></a>
        <a class="menu-item" href="notifications.php"><span class="menu-icon">✉</span><span>Notifications</span></a>
        <a class="menu-item" href="my_profile.php"><span class="menu-icon">⚙</span><span>My Profile</span></a>
        <a class="menu-item" href="my_activity_logs.php"><span class="menu-icon">▣</span><span>My Activity Logs</span></a>
        <a class="menu-item logout-item" href="user_logout.php"><span class="menu-icon">↪</span><span>Logout</span></a>
    </nav>
</aside>
<main class="content">
    <div class="page-heading">
        <h2>My Participation</h2>
        <p>Track your joined community activities, volunteer assignments, attendance status, and completed service tasks.</p>
    </div>

    <?php if (!$isApprovedVolunteer && $userRole !== 'admin'): ?>
        <div class="notice warn" role="status">
            <strong>Volunteer Status:</strong> <?php echo htmlspecialchars($volunteerStatus, ENT_QUOTES, 'UTF-8'); ?>. Any activity participation you joined as a resident or volunteer is listed below.
        </div>
    <?php endif; ?>

    <?php if ($noticeMessage !== ''): ?>
        <div class="notice <?php echo $noticeIsError ? 'error' : ''; ?>" role="status"><?php echo htmlspecialchars($noticeMessage, ENT_QUOTES, 'UTF-8'); ?></div>
    <?php endif; ?>

    <section class="stats">
        <article class="stat-card"><h3>Total Participations</h3><div class="stat-num"><?php echo (int) $summary['total']; ?></div><p>Assigned & joined activities</p></article>
        <article class="stat-card"><h3>Completed Tasks</h3><div class="stat-num"><?php echo (int) $summary['completed']; ?></div><p>Finished volunteer services</p></article>
        <article class="stat-card"><h3>Active / Assigned</h3><div class="stat-num"><?php echo (int) $summary['active']; ?></div><p>Pending or ongoing tasks</p></article>
        <article class="stat-card"><h3>Attendance (Present)</h3><div class="stat-num"><?php echo (int) $summary['present']; ?></div><p><?php echo (int) $summary['absent']; ?> Absent recorded</p></article>
    </section>

    <section class="panel">
        <h3>Participation & Task History</h3>
        <p class="desc">View your assignment details, attendance check-in status, and completion status.</p>
        <div class="toolbar">
            <input type="search" id="partSearch" placeholder="Search activity title, code, role, or location..." oninput="filterParticipation()">
            <select id="partStatusFilter" onchange="filterParticipation()">
                <option value="">All Statuses</option>
                <option value="Pending">Pending</option>
                <option value="Assigned">Assigned</option>
                <option value="Completed">Completed</option>
                <option value="Cancelled">Cancelled</option>
            </select>
        </div>
        <div class="table-scroll">
            <table id="participationTable">
                <thead>
                    <tr>
                        <th>Activity</th>
                        <th>Role & Notes</th>
                        <th>Schedule & Location</th>
                        <th>Attendance</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($records)): ?>
                        <tr class="empty-row"><td colspan="6" class="empty">No participation or volunteer assignment records found yet.</td></tr>
                    <?php else: ?>
                        <?php foreach ($records as $rec): ?>
                            <?php
                                $aStatus = (string) ($rec['assignment_status'] ?? 'Assigned');
                                $attStatus = (string) ($rec['attendance_status'] ?? 'Not Recorded');
                                $canComplete = in_array($aStatus, ['Pending', 'Assigned'], true)
                                    && in_array((string) ($rec['activity_status'] ?? ''), ['Ongoing', 'Completed'], true)
                                    && in_array(strtolower($attStatus), ['present', 'late'], true);
                            ?>
                            <tr data-status="<?php echo htmlspecialchars($aStatus, ENT_QUOTES, 'UTF-8'); ?>" data-search="<?php echo htmlspecialchars(strtolower(($rec['activity_code'] ?? '') . ' ' . ($rec['title'] ?? '') . ' ' . ($rec['task_role'] ?? '') . ' ' . ($rec['location'] ?? '')), ENT_QUOTES, 'UTF-8'); ?>">
                                <td>
                                    <strong><?php echo htmlspecialchars($rec['title'], ENT_QUOTES, 'UTF-8'); ?></strong><br>
                                    <small style="color:var(--muted);"><?php echo htmlspecialchars($rec['activity_code'], ENT_QUOTES, 'UTF-8'); ?> · <?php echo htmlspecialchars($rec['category'] ?? 'Community Service', ENT_QUOTES, 'UTF-8'); ?></small>
                                </td>
                                <td>
                                    <?php echo htmlspecialchars($rec['task_role'] ?: 'Volunteer Task', ENT_QUOTES, 'UTF-8'); ?>
                                    <?php if (!empty($rec['assignment_notes'])): ?>
                                        <br><small style="color:var(--muted);"><?php echo htmlspecialchars($rec['assignment_notes'], ENT_QUOTES, 'UTF-8'); ?></small>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php echo htmlspecialchars($rec['activity_date'], ENT_QUOTES, 'UTF-8'); ?> · <?php echo htmlspecialchars($rec['activity_time'] ?: 'TBA', ENT_QUOTES, 'UTF-8'); ?><br>
                                    <small style="color:var(--muted);"><?php echo htmlspecialchars($rec['location'], ENT_QUOTES, 'UTF-8'); ?></small>
                                </td>
                                <td><span class="badge"><?php echo htmlspecialchars($attStatus, ENT_QUOTES, 'UTF-8'); ?></span></td>
                                <td><span class="badge <?php echo strtolower($aStatus) === 'completed' ? 'completed' : (in_array(strtolower($aStatus), ['pending', 'cancelled'], true) ? 'pending' : ''); ?>"><?php echo htmlspecialchars($aStatus, ENT_QUOTES, 'UTF-8'); ?></span></td>
                                <td>
                                    <?php if ($canComplete): ?>
                                        <form method="POST" action="my_participation.php" style="display:inline;">
                                            <input type="hidden" name="action" value="mark_completed">
                                            <input type="hidden" name="assignment_id" value="<?php echo (int) $rec['assignment_id']; ?>">
                                            <button type="submit" class="btn">Mark Completed</button>
                                        </form>
                                    <?php else: ?>
                                        <span style="color:var(--muted);">—</span>
                                    <?php endif; ?>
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
function filterParticipation(){
    const q = document.getElementById('partSearch').value.trim().toLowerCase();
    const st = document.getElementById('partStatusFilter').value;
    const rows = document.querySelectorAll('#participationTable tbody tr:not(.empty-row)');
    rows.forEach(row => {
        const matchQ = !q || (row.dataset.search || '').includes(q);
        const matchSt = !st || row.dataset.status === st;
        row.style.display = (matchQ && matchSt) ? '' : 'none';
    });
}
</script>
</body>
</html>