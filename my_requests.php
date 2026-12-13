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
    error_log('My requests user lookup error: ' . $e->getMessage());
}

$isApprovedVolunteer = strtolower($volunteerStatus) === 'approved';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = trim((string) ($_POST['action'] ?? ''));
    $requestId = (int) ($_POST['request_id'] ?? 0);

    if ($action === 'cancel_request' && $requestId > 0) {
        try {
            $checkStmt = $pdo->prepare("
                SELECT id, request_code, category, status
                FROM assistance_requests
                WHERE id = :rid AND user_id = :uid
                LIMIT 1
            ");
            $checkStmt->execute([':rid' => $requestId, ':uid' => $userId]);
            $reqRow = $checkStmt->fetch();

            if (!$reqRow) {
                $noticeMessage = 'Assistance request not found.';
                $noticeIsError = true;
            } elseif (strtolower((string) ($reqRow['status'] ?? '')) !== 'pending') {
                $noticeMessage = 'Only Pending assistance requests can be cancelled.';
                $noticeIsError = true;
            } else {
                $pdo->beginTransaction();

                $updStmt = $pdo->prepare("
                    UPDATE assistance_requests
                    SET status = 'Cancelled', updated_at = NOW()
                    WHERE id = :rid AND user_id = :uid AND status = 'Pending'
                ");
                $updStmt->execute([':rid' => $requestId, ':uid' => $userId]);

                $notif = $pdo->prepare("
                    INSERT INTO notifications (user_id, category, title, message, is_read)
                    VALUES (:uid, 'assistance', 'Assistance Request Cancelled', :msg, 0)
                ");
                $notif->execute([
                    ':uid' => $userId,
                    ':msg' => 'Your assistance request (' . ($reqRow['request_code'] ?? '#' . $requestId) . ') has been cancelled.',
                ]);

                $log = $pdo->prepare("
                    INSERT INTO activity_logs (user_id, actor_role, module, action, description)
                    VALUES (:uid, :role, 'My Requests', 'Cancel Request', :desc)
                ");
                $log->execute([
                    ':uid'  => $userId,
                    ':role' => $userRole === 'admin' ? 'admin' : 'user',
                    ':desc' => 'Cancelled assistance request ' . ($reqRow['request_code'] ?? '#' . $requestId) . '.',
                ]);

                $pdo->commit();
                $noticeMessage = 'Assistance request ' . ($reqRow['request_code'] ?? '') . ' has been cancelled.';
                $noticeIsError = false;
            }
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Cancel request error: ' . $e->getMessage());
            $noticeMessage = 'Unable to cancel your assistance request right now.';
            $noticeIsError = true;
        }
    }
}

$requests = [];
$counts = [
    'total'        => 0,
    'pending'      => 0,
    'approved'     => 0,
    'rejected_can' => 0,
];

try {
    $stmt = $pdo->prepare("
        SELECT id, request_code, category, urgency_level, description,
               admin_remarks, status, submitted_at, updated_at
        FROM assistance_requests
        WHERE user_id = :uid
        ORDER BY submitted_at DESC, id DESC
        LIMIT 100
    ");
    $stmt->execute([':uid' => $userId]);
    $requests = $stmt->fetchAll();

    $counts['total'] = count($requests);
    foreach ($requests as $r) {
        $st = strtolower((string) ($r['status'] ?? ''));
        if ($st === 'pending' || $st === 'under review') {
            $counts['pending']++;
        } elseif ($st === 'approved' || $st === 'completed' || $st === 'fulfilled') {
            $counts['approved']++;
        } elseif ($st === 'rejected' || $st === 'cancelled') {
            $counts['rejected_can']++;
        }
    }
} catch (PDOException $e) {
    error_log('My requests fetch error: ' . $e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>My Requests | Bayanihan Hub</title>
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
.stats{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:13px;margin-bottom:18px}.stat-card{padding:15px;background:rgba(255,255,255,.97);border:1px solid var(--border);border-radius:10px}.stat-card h3{color:#084783;font-size:12px;margin-bottom:8px}.stat-num{font-size:24px;font-weight:bold;color:#084783;margin-bottom:4px}.stat-card p{color:var(--muted);font-size:10px}
.panel{padding:18px;margin-bottom:18px;background:rgba(255,255,255,.97);border:1px solid var(--border);border-radius:10px;box-shadow:0 3px 12px rgba(10,65,100,.04)}.panel h3{color:#084783;font-size:17px;margin-bottom:5px}.panel .desc{color:var(--muted);font-size:12px;margin-bottom:14px;line-height:1.5}
.toolbar{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:14px}.toolbar input,.toolbar select{padding:10px 12px;border:1px solid var(--border);border-radius:8px;background:#fff;color:var(--text);font-size:12px}.toolbar input{flex:1 1 220px}
.table-scroll{width:100%;overflow-x:auto}table{width:100%;border-collapse:collapse;text-align:left}th{padding:11px 9px;background:#edf6fb;color:#084783;font-size:11px;white-space:nowrap}td{padding:12px 9px;border-bottom:1px solid #e5eff5;color:#244d78;font-size:11px;vertical-align:top}
.badge{display:inline-block;padding:4px 9px;border-radius:20px;font-size:10px;font-weight:bold;background:#d9edff;color:#07539b}.badge.pending{background:#fff0bd;color:#996000}.badge.approved,.badge.completed{background:#d7f7e4;color:#07834d}.badge.rejected,.badge.cancelled{background:#ffe0e2;color:#b42332}
.btn{padding:7px 12px;border:0;border-radius:7px;background:#07965e;color:#fff;font-size:11px;font-weight:bold;cursor:pointer;text-decoration:none;display:inline-block}.btn.danger{background:#fff0f1;color:#b42332;border:1px solid #f1d2d5}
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
        <a class="menu-item active" href="my_requests.php" aria-current="page"><span class="menu-icon">▤</span><span>My Requests</span></a>
        <a class="menu-item" href="activities.php"><span class="menu-icon">♧</span><span>Community Activities and Assignments</span></a>
        <a class="menu-item" href="volunteer_application.php"><span class="menu-icon">✚</span><span>Apply as Volunteer</span></a>
        <a class="menu-item" href="qr_attend.php"><span class="menu-icon">▦</span><span>QR Code Attendance</span></a>
        <a class="menu-item" href="my_participation.php"><span class="menu-icon">◷</span><span>My Participation</span></a>
        <a class="menu-item" href="notifications.php"><span class="menu-icon">✉</span><span>Notifications</span></a>
        <a class="menu-item" href="my_profile.php"><span class="menu-icon">⚙</span><span>My Profile</span></a>
        <a class="menu-item" href="my_activity_logs.php"><span class="menu-icon">▣</span><span>My Activity Logs</span></a>
        <a class="menu-item logout-item" href="user_logout.php"><span class="menu-icon">↪</span><span>Logout</span></a>
    </nav>
</aside>
<main class="content">
    <div class="page-heading">
        <div>
            <h2>My Requests</h2>
            <p>View and track all assistance requests you have submitted to Bayanihan Hub.</p>
        </div>
        <a href="request_assistance.php" class="btn">+ Request Assistance</a>
    </div>

    <?php if ($noticeMessage !== ''): ?>
        <div class="notice <?php echo $noticeIsError ? 'error' : ''; ?>" role="status"><?php echo htmlspecialchars($noticeMessage, ENT_QUOTES, 'UTF-8'); ?></div>
    <?php endif; ?>

    <section class="stats">
        <article class="stat-card"><h3>Total Requests</h3><div class="stat-num"><?php echo (int) $counts['total']; ?></div><p>All submitted requests</p></article>
        <article class="stat-card"><h3>Pending / Review</h3><div class="stat-num"><?php echo (int) $counts['pending']; ?></div><p>Awaiting action</p></article>
        <article class="stat-card"><h3>Approved / Done</h3><div class="stat-num"><?php echo (int) $counts['approved']; ?></div><p>Granted or completed</p></article>
        <article class="stat-card"><h3>Rejected / Cancelled</h3><div class="stat-num"><?php echo (int) $counts['rejected_can']; ?></div><p>Closed requests</p></article>
    </section>

    <section class="panel">
        <h3>Submitted Assistance Requests</h3>
        <p class="desc">Search or filter by status to check your request details and administrator remarks.</p>

        <div class="toolbar">
            <input type="search" id="reqSearch" placeholder="Search request code, category, urgency, or remarks..." oninput="filterRequests()">
            <select id="reqStatusFilter" onchange="filterRequests()">
                <option value="">All Statuses</option>
                <option value="Pending">Pending</option>
                <option value="Under Review">Under Review</option>
                <option value="Approved">Approved</option>
                <option value="Completed">Completed</option>
                <option value="Rejected">Rejected</option>
                <option value="Cancelled">Cancelled</option>
            </select>
        </div>

        <div class="table-scroll">
            <table id="requestsTable">
                <thead>
                    <tr>
                        <th>Request ID</th>
                        <th>Category & Urgency</th>
                        <th>Description & Remarks</th>
                        <th>Date Submitted</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($requests)): ?>
                        <tr class="empty-row"><td colspan="6" class="empty">You have not submitted any assistance requests yet.</td></tr>
                    <?php else: ?>
                        <?php foreach ($requests as $req): ?>
                            <?php
                                $st = (string) ($req['status'] ?? 'Pending');
                                $stLower = strtolower($st);
                                $badgeClass = in_array($stLower, ['pending', 'under review'], true)
                                    ? 'pending'
                                    : (in_array($stLower, ['approved', 'completed'], true) ? 'approved' : (in_array($stLower, ['rejected', 'cancelled'], true) ? 'rejected' : ''));
                            ?>
                            <tr data-status="<?php echo htmlspecialchars($st, ENT_QUOTES, 'UTF-8'); ?>" data-search="<?php echo htmlspecialchars(strtolower(($req['request_code'] ?? '') . ' ' . ($req['category'] ?? '') . ' ' . ($req['urgency_level'] ?? '') . ' ' . ($req['description'] ?? '') . ' ' . ($req['admin_remarks'] ?? '')), ENT_QUOTES, 'UTF-8'); ?>">
                                <td><strong><?php echo htmlspecialchars($req['request_code'] ?? ('REQ-' . $req['id']), ENT_QUOTES, 'UTF-8'); ?></strong></td>
                                <td>
                                    <?php echo htmlspecialchars($req['category'] ?? 'General', ENT_QUOTES, 'UTF-8'); ?><br>
                                    <small style="color:var(--muted);">Urgency: <?php echo htmlspecialchars($req['urgency_level'] ?? 'Normal', ENT_QUOTES, 'UTF-8'); ?></small>
                                </td>
                                <td>
                                    <?php echo htmlspecialchars($req['description'] ?? '', ENT_QUOTES, 'UTF-8'); ?>
                                    <?php if (!empty($req['admin_remarks'])): ?>
                                        <br><small style="color:#07539b;"><strong>Remarks:</strong> <?php echo htmlspecialchars($req['admin_remarks'], ENT_QUOTES, 'UTF-8'); ?></small>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo htmlspecialchars($req['submitted_at'] ?? '', ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><span class="badge <?php echo htmlspecialchars($badgeClass, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($st, ENT_QUOTES, 'UTF-8'); ?></span></td>
                                <td>
                                    <?php if ($stLower === 'pending'): ?>
                                        <form method="POST" action="my_requests.php" style="display:inline;" onsubmit="return confirm('Cancel this assistance request?');">
                                            <input type="hidden" name="action" value="cancel_request">
                                            <input type="hidden" name="request_id" value="<?php echo (int) $req['id']; ?>">
                                            <button type="submit" class="btn danger">Cancel</button>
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
function filterRequests(){
    const q = document.getElementById('reqSearch').value.trim().toLowerCase();
    const st = document.getElementById('reqStatusFilter').value;
    document.querySelectorAll('#requestsTable tbody tr:not(.empty-row)').forEach(row => {
        const matchQ = !q || (row.dataset.search || '').includes(q);
        const matchS = !st || row.dataset.status === st;
        row.style.display = (matchQ && matchS) ? '' : 'none';
    });
}
</script>
</body>
</html>