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
    error_log('Admin QR attendance user lookup error: ' . $e->getMessage());
}

$noticeMessage = '';
$noticeIsError = false;

$activities = [];
$volunteers = [];

try {
    $actStmt = $pdo->query("
        SELECT id, activity_code, title, activity_date, activity_time, location, status
        FROM community_activities
        ORDER BY activity_date DESC, id DESC
    ");
    $activities = $actStmt->fetchAll();

    $volStmt = $pdo->query("
        SELECT id, full_name, email, volunteer_status
        FROM users
        WHERE LOWER(role) = 'user' AND volunteer_status = 'Approved'
        ORDER BY full_name ASC
    ");
    $volunteers = $volStmt->fetchAll();
} catch (PDOException $e) {
    error_log('Admin QR attendance data load error: ' . $e->getMessage());
}

$selectedActivityId = isset($_GET['activity_id']) ? (int) $_GET['activity_id'] : (!empty($activities) ? (int) $activities[0]['id'] : 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = trim((string) ($_POST['action'] ?? ''));
    $postActivityId = (int) ($_POST['activity_id'] ?? 0);
    $volunteerId = (int) ($_POST['volunteer_id'] ?? 0);
    $attDate = trim((string) ($_POST['attendance_date'] ?? date('Y-m-d')));
    $attStatus = trim((string) ($_POST['status'] ?? 'Present'));
    $qrPayload = trim((string) ($_POST['qr_payload'] ?? ''));

    if ($postActivityId > 0) {
        $selectedActivityId = $postActivityId;
    }

    if ($action === 'manual_checkin') {
        $allowedAttStatus = ['Present', 'Late', 'Excused', 'Absent'];

        if ($postActivityId <= 0 || $volunteerId <= 0) {
            $noticeMessage = 'Please select both a community activity and an approved volunteer.';
            $noticeIsError = true;
        } elseif (!in_array($attStatus, $allowedAttStatus, true)) {
            $noticeMessage = 'Invalid attendance status selected.';
            $noticeIsError = true;
        } else {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $attDate)) {
                $attDate = date('Y-m-d');
            }

            try {
                $actCheck = $pdo->prepare("SELECT id, activity_code, title FROM community_activities WHERE id = :id LIMIT 1");
                $actCheck->execute([':id' => $postActivityId]);
                $actInfo = $actCheck->fetch();

                $volCheck = $pdo->prepare("SELECT id, full_name FROM users WHERE id = :id LIMIT 1");
                $volCheck->execute([':id' => $volunteerId]);
                $volInfo = $volCheck->fetch();

                if (!$actInfo || !$volInfo) {
                    $noticeMessage = 'Selected activity or volunteer was not found.';
                    $noticeIsError = true;
                } else {
                    $dupStmt = $pdo->prepare("
                        SELECT id, attendance_code
                        FROM attendance_records
                        WHERE activity_id = :aid AND volunteer_id = :vid AND attendance_date = :adate
                        LIMIT 1
                    ");
                    $dupStmt->execute([
                        ':aid'   => $postActivityId,
                        ':vid'   => $volunteerId,
                        ':adate' => $attDate,
                    ]);
                    $existing = $dupStmt->fetch();

                    $payloadValue = $qrPayload !== ''
                        ? $qrPayload
                        : ('BH-ACT:' . ($actInfo['activity_code'] ?? $postActivityId) . '|VOL:' . $volunteerId . '|DATE:' . $attDate);

                    $pdo->beginTransaction();

                    if ($existing) {
                        $attCode = (string) $existing['attendance_code'];
                        $updAtt = $pdo->prepare("
                            UPDATE attendance_records
                            SET attendance_time = :atime,
                                qr_payload = :payload,
                                status = :status
                            WHERE id = :id
                        ");
                        $updAtt->execute([
                            ':atime'   => date('H:i:s'),
                            ':payload' => mb_substr($payloadValue, 0, 255),
                            ':status'  => $attStatus,
                            ':id'      => (int) $existing['id'],
                        ]);
                    } else {
                        $attCode = 'ATT-' . date('Ymd', strtotime($attDate)) . '-' . strtoupper(bin2hex(random_bytes(2)));
                        $insAtt = $pdo->prepare("
                            INSERT INTO attendance_records (
                                attendance_code, activity_id, volunteer_id,
                                attendance_date, attendance_time, qr_payload, status
                            ) VALUES (
                                :code, :aid, :vid, :adate, :atime, :payload, :status
                            )
                        ");
                        $insAtt->execute([
                            ':code'    => $attCode,
                            ':aid'     => $postActivityId,
                            ':vid'     => $volunteerId,
                            ':adate'   => $attDate,
                            ':atime'   => date('H:i:s'),
                            ':payload' => mb_substr($payloadValue, 0, 255),
                            ':status'  => $attStatus,
                        ]);
                    }

                    $asgCheck = $pdo->prepare("
                        SELECT id FROM activity_assignments
                        WHERE activity_id = :aid AND volunteer_id = :vid
                        LIMIT 1
                    ");
                    $asgCheck->execute([':aid' => $postActivityId, ':vid' => $volunteerId]);
                    if (!$asgCheck->fetch()) {
                        $insAsg = $pdo->prepare("
                            INSERT INTO activity_assignments (activity_id, volunteer_id, task_role, assignment_notes, status)
                            VALUES (:aid, :vid, 'Volunteer', 'Recorded via Admin QR Attendance', 'Assigned')
                        ");
                        $insAsg->execute([':aid' => $postActivityId, ':vid' => $volunteerId]);
                    }

                    $notif = $pdo->prepare("
                        INSERT INTO notifications (user_id, category, title, message, is_read)
                        VALUES (:uid, 'activities', 'Attendance Recorded by Admin', :msg, 0)
                    ");
                    $notif->execute([
                        ':uid' => $volunteerId,
                        ':msg' => 'Your attendance (' . $attCode . ') for "' . $actInfo['title'] . '" on ' . $attDate . ' was recorded as ' . $attStatus . '.',
                    ]);

                    $log = $pdo->prepare("
                        INSERT INTO activity_logs (user_id, actor_role, module, action, description)
                        VALUES (:uid, 'admin', 'QR Attendance', 'Record Attendance', :desc)
                    ");
                    $log->execute([
                        ':uid'  => $adminId,
                        ':desc' => 'Recorded attendance ' . $attCode . ' (' . $attStatus . ') for ' . ($volInfo['full_name'] ?? ('User #' . $volunteerId)) . ' on "' . $actInfo['title'] . '".',
                    ]);

                    $pdo->commit();
                    $noticeMessage = 'Attendance saved (' . $attCode . ') as ' . $attStatus . ' for ' . ($volInfo['full_name'] ?? 'volunteer') . '.';
                    $noticeIsError = false;
                }
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Admin QR attendance save error: ' . $e->getMessage());
                $noticeMessage = 'Unable to save attendance record right now.';
                $noticeIsError = true;
            }
        }
    }
}

$selectedActivity = null;
foreach ($activities as $a) {
    if ((int) $a['id'] === $selectedActivityId) {
        $selectedActivity = $a;
        break;
    }
}
if (!$selectedActivity && !empty($activities)) {
    $selectedActivity = $activities[0];
    $selectedActivityId = (int) $selectedActivity['id'];
}

$qrTokenValue = $selectedActivity
    ? ('BH-ACT:' . ($selectedActivity['activity_code'] ?? $selectedActivity['id']) . '|ID:' . $selectedActivity['id'])
    : 'BH-NO-ACTIVITY';

$qrImageUrl = 'https://api.qrserver.com/v1/create-qr-code/?size=220x220&data=' . rawurlencode($qrTokenValue);

$activityCheckins = [];
if ($selectedActivityId > 0) {
    try {
        $chkList = $pdo->prepare("
            SELECT ar.attendance_code, ar.attendance_date, ar.attendance_time, ar.qr_payload, ar.status,
                   u.full_name AS volunteer_name, u.email AS volunteer_email
            FROM attendance_records ar
            INNER JOIN users u ON u.id = ar.volunteer_id
            WHERE ar.activity_id = :aid
            ORDER BY ar.attendance_date DESC, ar.attendance_time DESC, ar.id DESC
            LIMIT 40
        ");
        $chkList->execute([':aid' => $selectedActivityId]);
        $activityCheckins = $chkList->fetchAll();
    } catch (PDOException $e) {
        error_log('Activity checkins load error: ' . $e->getMessage());
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>QR Attendance | Bayanihan Hub</title>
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
.grid-2{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1.25fr);gap:16px;margin-bottom:18px;align-items:start}
.panel{padding:18px;margin-bottom:18px;background:rgba(255,255,255,.97);border:1px solid var(--border);border-radius:10px;box-shadow:0 3px 12px rgba(10,65,100,.04)}.panel h3{color:#084783;font-size:17px;margin-bottom:5px}.panel .desc{color:var(--muted);font-size:12px;margin-bottom:14px;line-height:1.5}
.qr-card{text-align:center;padding:14px;border:1px solid var(--border);border-radius:10px;background:#fbfdff}.qr-card img{width:190px;height:190px;object-fit:contain;border:1px solid #d9eaf4;border-radius:8px;background:#fff;padding:8px;margin:10px auto;display:block}
.token-box{padding:8px 10px;border-radius:7px;background:#edf6fb;color:#084783;font-size:11px;font-weight:bold;word-break:break-all;margin-top:8px}
.form-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}.field{min-width:0}.field.full{grid-column:1/-1}.field label{display:block;margin-bottom:5px;color:#084783;font-size:11px;font-weight:bold}.field input,.field select{width:100%;padding:9px 11px;border:1px solid var(--border);border-radius:8px;background:#fff;color:var(--text);font-size:12px}
.btn{padding:9px 14px;border:0;border-radius:7px;background:#07965e;color:#fff;font-size:11px;font-weight:bold;cursor:pointer;text-decoration:none;display:inline-block}.btn.secondary{background:#edf6fb;color:#07539b;border:1px solid var(--border)}
.table-scroll{width:100%;overflow-x:auto}table{width:100%;border-collapse:collapse;text-align:left}th{padding:10px 8px;background:#edf6fb;color:#084783;font-size:11px;white-space:nowrap}td{padding:11px 8px;border-bottom:1px solid #e5eff5;color:#244d78;font-size:11px}
.badge{display:inline-block;padding:3px 8px;border-radius:20px;font-size:10px;font-weight:bold;background:#d7f7e4;color:#07834d}.badge.absent{background:#ffe0e2;color:#b42332}.badge.late{background:#fff0bd;color:#996000}
.empty{padding:22px;text-align:center;color:var(--muted);font-size:12px}
.footer{margin-top:auto;padding:14px 25px;text-align:center;color:#fff;background:#07539b;border-top:2px solid #168b50;font-size:11px;line-height:1.8}.footer p{margin-top:3px;color:#d7eaff}
@media(max-width:1100px){.layout{grid-template-columns:210px minmax(0,1fr)}.grid-2{grid-template-columns:1fr}}
@media(max-width:680px){body{background-attachment:scroll}.header{padding:9px 12px;gap:9px}.logo{width:45px;height:45px}.brand h1{font-size:18px}.brand p{max-width:250px;font-size:9px}.user-account>div:last-child{display:none}.avatar{width:32px;height:32px}.layout{display:flex;flex-direction:column}.sidebar{padding:15px 10px}.menu{grid-template-columns:repeat(2,minmax(0,1fr))}.menu-item{font-size:10px}.content{padding:17px 12px}.page-heading h2{font-size:25px}.form-grid{grid-template-columns:1fr}.field.full{grid-column:auto}}
@media(max-width:360px){.menu{grid-template-columns:1fr}}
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
        <a class="menu-item active" href="qr_attendance.php"><span class="menu-icon">▦</span><span>QR Attendance</span></a>
        <a class="menu-item" href="attendance_records.php"><span class="menu-icon">◷</span><span>Attendance Records</span></a>
        <a class="menu-item" href="reports.php"><span class="menu-icon">▥</span><span>Reports</span></a>
        <a class="menu-item" href="admin_logs.php"><span class="menu-icon">▣</span><span>Activity Logs</span></a>
        <a class="menu-item" href="admin_profile.php"><span class="menu-icon">⚙</span><span>My Profile</span></a>
        <a class="menu-item logout-item" href="admin_logout.php"><span class="menu-icon">↪</span><span>Logout</span></a>
    </nav>
</aside>
<main class="content">
    <div class="page-heading">
        <h2>QR Attendance</h2>
        <p>Generate activity QR codes for volunteer check-ins and record or update volunteer attendance.</p>
    </div>

    <?php if ($noticeMessage !== ''): ?>
        <div class="notice <?php echo $noticeIsError ? 'error' : ''; ?>" role="status"><?php echo htmlspecialchars($noticeMessage, ENT_QUOTES, 'UTF-8'); ?></div>
    <?php endif; ?>

    <div class="grid-2">
        <section class="panel" style="margin-bottom:0;">
            <h3>Activity QR Code</h3>
            <p class="desc">Select an activity to display its QR token for venue check-in.</p>

            <form method="GET" action="qr_attendance.php" style="margin-bottom:12px;">
                <div class="field">
                    <label for="pick_activity">Select Activity</label>
                    <select id="pick_activity" name="activity_id" onchange="this.form.submit()">
                        <?php foreach ($activities as $act): ?>
                            <option value="<?php echo (int) $act['id']; ?>" <?php echo (int) $act['id'] === $selectedActivityId ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($act['activity_code'] . ' - ' . $act['title'], ENT_QUOTES, 'UTF-8'); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </form>

            <div class="qr-card">
                <?php if ($selectedActivity): ?>
                    <strong><?php echo htmlspecialchars($selectedActivity['title'], ENT_QUOTES, 'UTF-8'); ?></strong><br>
                    <small style="color:var(--muted);"><?php echo htmlspecialchars($selectedActivity['activity_date'], ENT_QUOTES, 'UTF-8'); ?> · <?php echo htmlspecialchars($selectedActivity['location'], ENT_QUOTES, 'UTF-8'); ?></small>
                    <img src="<?php echo htmlspecialchars($qrImageUrl, ENT_QUOTES, 'UTF-8'); ?>" alt="Activity QR Code">
                    <div class="token-box"><?php echo htmlspecialchars($qrTokenValue, ENT_QUOTES, 'UTF-8'); ?></div>
                <?php else: ?>
                    <div class="empty">No community activities available yet.</div>
                <?php endif; ?>
            </div>
        </section>

        <section class="panel" style="margin-bottom:0;">
            <h3>Record Volunteer Attendance</h3>
            <p class="desc">Log or update attendance for an approved volunteer.</p>

            <form method="POST" action="qr_attendance.php">
                <input type="hidden" name="action" value="manual_checkin">
                <div class="form-grid">
                    <div class="field full">
                        <label for="rec_activity_id">Community Activity</label>
                        <select id="rec_activity_id" name="activity_id" required>
                            <option value="">Select activity</option>
                            <?php foreach ($activities as $act): ?>
                                <option value="<?php echo (int) $act['id']; ?>" <?php echo (int) $act['id'] === $selectedActivityId ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($act['activity_code'] . ' - ' . $act['title'] . ' (' . $act['activity_date'] . ')', ENT_QUOTES, 'UTF-8'); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field full">
                        <label for="rec_volunteer_id">Approved Volunteer</label>
                        <select id="rec_volunteer_id" name="volunteer_id" required>
                            <option value="">Select approved volunteer</option>
                            <?php foreach ($volunteers as $vol): ?>
                                <option value="<?php echo (int) $vol['id']; ?>">
                                    <?php echo htmlspecialchars($vol['full_name'] . ' (' . $vol['email'] . ')', ENT_QUOTES, 'UTF-8'); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field">
                        <label for="attendance_date">Attendance Date</label>
                        <input type="date" id="attendance_date" name="attendance_date" value="<?php echo htmlspecialchars($selectedActivity['activity_date'] ?? date('Y-m-d'), ENT_QUOTES, 'UTF-8'); ?>" required>
                    </div>
                    <div class="field">
                        <label for="att_status">Status</label>
                        <select id="att_status" name="status">
                            <option value="Present">Present</option>
                            <option value="Late">Late</option>
                            <option value="Excused">Excused</option>
                            <option value="Absent">Absent</option>
                        </select>
                    </div>
                    <div class="field full">
                        <label for="qr_payload">QR Token / Payload (Optional)</label>
                        <input type="text" id="qr_payload" name="qr_payload" value="<?php echo htmlspecialchars($qrTokenValue, ENT_QUOTES, 'UTF-8'); ?>" maxlength="255">
                    </div>
                </div>
                <div style="margin-top:12px;display:flex;gap:8px;flex-wrap:wrap;">
                    <button type="submit" class="btn">Save Attendance</button>
                    <a href="attendance_records.php" class="btn secondary">View All Attendance Records</a>
                </div>
            </form>
        </section>
    </div>

    <section class="panel">
        <h3>Recent Check-ins for Selected Activity</h3>
        <p class="desc">Attendance entries recorded under the currently selected activity.</p>
        <div class="table-scroll">
            <table>
                <thead>
                    <tr>
                        <th>Code</th>
                        <th>Volunteer</th>
                        <th>Date & Time</th>
                        <th>QR Payload</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($activityCheckins)): ?>
                        <tr><td colspan="5" class="empty">No attendance records found for this activity yet.</td></tr>
                    <?php else: ?>
                        <?php foreach ($activityCheckins as $ci): ?>
                            <?php
                                $st = (string) ($ci['status'] ?? 'Present');
                                $stL = strtolower($st);
                                $bCls = $stL === 'absent' ? 'absent' : ($stL === 'late' ? 'late' : '');
                            ?>
                            <tr>
                                <td><strong><?php echo htmlspecialchars($ci['attendance_code'], ENT_QUOTES, 'UTF-8'); ?></strong></td>
                                <td><?php echo htmlspecialchars($ci['volunteer_name'] ?? 'Volunteer', ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php echo htmlspecialchars($ci['attendance_date'] . ' · ' . $ci['attendance_time'], ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php echo htmlspecialchars($ci['qr_payload'] ?? '—', ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><span class="badge <?php echo htmlspecialchars($bCls, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($st, ENT_QUOTES, 'UTF-8'); ?></span></td>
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
</body>
</html>