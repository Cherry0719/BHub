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
require_once __DIR__ . '/mail_helper.php';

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
    error_log('Admin community activities user lookup error: ' . $e->getMessage());
}

$noticeMessage = '';
$noticeIsError = false;
$allowedStatuses = ['Planned', 'Ongoing', 'Completed', 'Cancelled'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = trim((string) ($_POST['action'] ?? ''));

    try {
        if ($action === 'create_activity') {
            $title = trim((string) ($_POST['title'] ?? ''));
            $description = trim((string) ($_POST['description'] ?? ''));
            $activityDate = trim((string) ($_POST['activity_date'] ?? ''));
            $activityTime = trim((string) ($_POST['activity_time'] ?? ''));
            $location = trim((string) ($_POST['location'] ?? ''));
            $status = trim((string) ($_POST['status'] ?? 'Planned'));

            if ($title === '' || $activityDate === '' || $location === '') {
                $noticeMessage = 'Please provide at least the Activity Title, Date, and Location.';
                $noticeIsError = true;
            } elseif (!in_array($status, $allowedStatuses, true)) {
                $noticeMessage = 'Invalid activity status selected.';
                $noticeIsError = true;
            } else {
                $actCode = 'ACT-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(2)));

                $pdo->beginTransaction();

                $ins = $pdo->prepare("
                    INSERT INTO community_activities (
                        activity_code, title, description,
                        activity_date, activity_time, location,
                        status, created_by
                    ) VALUES (
                        :code, :title, :description,
                        :act_date, :act_time, :location,
                        :status, :created_by
                    )
                ");
                $ins->execute([
                    ':code'        => $actCode,
                    ':title'       => $title,
                    ':description' => $description !== '' ? $description : null,
                    ':act_date'    => $activityDate,
                    ':act_time'    => $activityTime !== '' ? $activityTime : null,
                    ':location'    => $location,
                    ':status'      => $status,
                    ':created_by'  => $adminId,
                ]);

                $log = $pdo->prepare("
                    INSERT INTO activity_logs (user_id, actor_role, module, action, description)
                    VALUES (:uid, 'admin', 'Community Activities', 'Create Activity', :desc)
                ");
                $log->execute([
                    ':uid'  => $adminId,
                    ':desc' => 'Created community activity ' . $actCode . ' ("' . $title . '").',
                ]);

                $pdo->commit();
                $noticeMessage = 'Community activity "' . $title . '" (' . $actCode . ') has been created.';
                $noticeIsError = false;
            }
        } elseif ($action === 'update_status') {
            $activityId = (int) ($_POST['activity_id'] ?? 0);
            $newStatus = trim((string) ($_POST['status'] ?? ''));

            if ($activityId <= 0 || !in_array($newStatus, $allowedStatuses, true)) {
                $noticeMessage = 'Invalid activity or status value.';
                $noticeIsError = true;
            } else {
                $chk = $pdo->prepare("SELECT id, activity_code, title FROM community_activities WHERE id = :id LIMIT 1");
                $chk->execute([':id' => $activityId]);
                $actRow = $chk->fetch();

                if (!$actRow) {
                    $noticeMessage = 'Community activity not found.';
                    $noticeIsError = true;
                } else {
                    $pdo->beginTransaction();

                    $upd = $pdo->prepare("UPDATE community_activities SET status = :status WHERE id = :id");
                    $upd->execute([':status' => $newStatus, ':id' => $activityId]);

                    $log = $pdo->prepare("
                        INSERT INTO activity_logs (user_id, actor_role, module, action, description)
                        VALUES (:uid, 'admin', 'Community Activities', 'Update Status', :desc)
                    ");
                    $log->execute([
                        ':uid'  => $adminId,
                        ':desc' => 'Updated activity ' . ($actRow['activity_code'] ?? ('#' . $activityId)) . ' status to ' . $newStatus . '.',
                    ]);

                    $pdo->commit();
                    $noticeMessage = 'Updated "' . ($actRow['title'] ?? 'activity') . '" status to ' . $newStatus . '.';
                    $noticeIsError = false;
                }
            }
        } elseif ($action === 'assign_volunteer') {
            $activityId = (int) ($_POST['activity_id'] ?? 0);
            $volunteerId = (int) ($_POST['volunteer_id'] ?? 0);
            $notes = trim((string) ($_POST['assignment_notes'] ?? ''));

            if ($activityId <= 0 || $volunteerId <= 0) {
                $noticeMessage = 'Please choose both a community activity and a volunteer.';
                $noticeIsError = true;
            } else {
                $actStmt = $pdo->prepare("
                    SELECT id, activity_code, title, activity_date, activity_time, location
                    FROM community_activities
                    WHERE id = :id
                    LIMIT 1
                ");
                $actStmt->execute([':id' => $activityId]);
                $actInfo = $actStmt->fetch();

                $volStmt = $pdo->prepare("SELECT id, full_name, email FROM users WHERE id = :id LIMIT 1");
                $volStmt->execute([':id' => $volunteerId]);
                $volInfo = $volStmt->fetch();

                if (!$actInfo || !$volInfo) {
                    $noticeMessage = 'Selected activity or volunteer account was not found.';
                    $noticeIsError = true;
                } else {
                    $dupStmt = $pdo->prepare("
                        SELECT id FROM activity_assignments
                        WHERE activity_id = :aid AND volunteer_id = :vid
                        LIMIT 1
                    ");
                    $dupStmt->execute([':aid' => $activityId, ':vid' => $volunteerId]);

                    if ($dupStmt->fetch()) {
                        $noticeMessage = ($volInfo['full_name'] ?? 'Volunteer') . ' is already assigned to "' . ($actInfo['title'] ?? 'this activity') . '".';
                        $noticeIsError = true;
                    } else {
                        $pdo->beginTransaction();

                        $finalNotes = $notes !== '' ? $notes : 'Assigned by administrator';

                        $insAsg = $pdo->prepare("
                            INSERT INTO activity_assignments (
                                activity_id, volunteer_id, assignment_notes, status
                            ) VALUES (
                                :aid, :vid, :notes, 'Assigned'
                            )
                        ");
                        $insAsg->execute([
                            ':aid'   => $activityId,
                            ':vid'   => $volunteerId,
                            ':notes' => $finalNotes,
                        ]);

                        $notif = $pdo->prepare("
                            INSERT INTO notifications (user_id, category, title, message, is_read)
                            VALUES (:uid, 'activities', 'New Activity Assignment', :msg, 0)
                        ");
                        $notif->execute([
                            ':uid' => $volunteerId,
                            ':msg' => 'You have been assigned to "' . $actInfo['title'] . '". Notes: ' . $finalNotes . '. Please upload a photo as proof once completed.',
                        ]);

                        $log = $pdo->prepare("
                            INSERT INTO activity_logs (user_id, actor_role, module, action, description)
                            VALUES (:uid, 'admin', 'Community Activities', 'Assign Volunteer', :desc)
                        ");
                        $log->execute([
                            ':uid'  => $adminId,
                            ':desc' => 'Assigned ' . ($volInfo['full_name'] ?? ('User #' . $volunteerId)) . ' to "' . $actInfo['title'] . '".',
                        ]);

                        $pdo->commit();

                        $emailSubject = 'Bayanihan Hub - New Activity Assignment: ' . $actInfo['title'];
                        $emailBody = '
                            <p>You have been assigned to a community activity by the administrator:</p>
                            <table style="width:100%;border-collapse:collapse;margin:14px 0;font-size:13px;">
                                <tr><td style="padding:7px;border:1px solid #d9eaf4;background:#f4faff;"><strong>Activity:</strong></td><td style="padding:7px;border:1px solid #d9eaf4;">' . htmlspecialchars($actInfo['title'], ENT_QUOTES, 'UTF-8') . ' (' . htmlspecialchars($actInfo['activity_code'], ENT_QUOTES, 'UTF-8') . ')</td></tr>
                                <tr><td style="padding:7px;border:1px solid #d9eaf4;background:#f4faff;"><strong>Date & Time:</strong></td><td style="padding:7px;border:1px solid #d9eaf4;">' . htmlspecialchars($actInfo['activity_date'] . ($actInfo['activity_time'] ? ' · ' . $actInfo['activity_time'] : ''), ENT_QUOTES, 'UTF-8') . '</td></tr>
                                <tr><td style="padding:7px;border:1px solid #d9eaf4;background:#f4faff;"><strong>Location:</strong></td><td style="padding:7px;border:1px solid #d9eaf4;">' . htmlspecialchars($actInfo['location'], ENT_QUOTES, 'UTF-8') . '</td></tr>
                                <tr><td style="padding:7px;border:1px solid #d9eaf4;background:#f4faff;"><strong>Task / Notes:</strong></td><td style="padding:7px;border:1px solid #d9eaf4;">' . htmlspecialchars($finalNotes, ENT_QUOTES, 'UTF-8') . '</td></tr>
                            </table>
                            <p>Please log in to <strong>Bayanihan Hub</strong> under <em>Community Activities and Assignments</em> to view your task and upload a <strong>picture as proof</strong>.</p>
                        ';
                        $altText = "You have been assigned to {$actInfo['title']} ({$actInfo['activity_code']}) on {$actInfo['activity_date']} at {$actInfo['location']}. Notes: {$finalNotes}. Please upload a picture proof in Bayanihan Hub.";

                        $mailSent = sendBayanihanEmail(
                            (string) $volInfo['email'],
                            (string) $volInfo['full_name'],
                            $emailSubject,
                            $emailBody,
                            $altText
                        );

                        $noticeMessage = 'Assigned ' . ($volInfo['full_name'] ?? 'volunteer') . ' to "' . $actInfo['title'] . '".'
                            . ($mailSent ? ' Assignment email sent to ' . $volInfo['email'] . '.' : ' Assignment saved, but email delivery failed.');
                        $noticeIsError = false;
                    }
                }
            }
        } elseif ($action === 'verify_proof') {
            $proofId = (int) ($_POST['proof_id'] ?? 0);
            $assignmentId = (int) ($_POST['assignment_id'] ?? 0);

            if ($proofId > 0) {
                $pdo->beginTransaction();

                $updProof = $pdo->prepare("
                    UPDATE completion_proofs
                    SET verification_status = 'Verified',
                        verified_by = :vid,
                        verified_at = NOW()
                    WHERE id = :pid
                ");
                $updProof->execute([':vid' => $adminId, ':pid' => $proofId]);

                if ($assignmentId > 0) {
                    $updAsg = $pdo->prepare("UPDATE activity_assignments SET status = 'Completed' WHERE id = :aid");
                    $updAsg->execute([':aid' => $assignmentId]);
                }

                $pdo->commit();
                $noticeMessage = 'Proof verified and assignment marked as Completed.';
                $noticeIsError = false;
            }
        }
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Community activities POST error: ' . $e->getMessage());
        $noticeMessage = 'Unable to save activity changes right now.';
        $noticeIsError = true;
    }
}

$activities = [];
$volunteers = [];
$assignmentsList = [];

try {
    $actListStmt = $pdo->query("
        SELECT ca.id, ca.activity_code, ca.title, ca.description,
               ca.activity_date, ca.activity_time, ca.location, ca.status,
               (SELECT COUNT(*) FROM activity_assignments aa WHERE aa.activity_id = ca.id AND aa.status != 'Cancelled') AS assigned_count
        FROM community_activities ca
        ORDER BY ca.activity_date DESC, ca.id DESC
    ");
    $activities = $actListStmt->fetchAll();

    $volListStmt = $pdo->query("
        SELECT id, full_name, email, volunteer_status
        FROM users
        WHERE LOWER(role) = 'user' AND volunteer_status = 'Approved'
        ORDER BY full_name ASC
    ");
    $volunteers = $volListStmt->fetchAll();

    $asgStmt = $pdo->query("
        SELECT aa.id AS assignment_id, aa.activity_id, aa.volunteer_id,
               aa.assignment_notes, aa.status AS assignment_status, aa.assigned_at,
               ca.activity_code, ca.title AS activity_title,
               u.full_name AS volunteer_name, u.email AS volunteer_email,
               cp.id AS proof_id, cp.photo_path, cp.verification_status, cp.uploaded_at
        FROM activity_assignments aa
        INNER JOIN community_activities ca ON ca.id = aa.activity_id
        INNER JOIN users u ON u.id = aa.volunteer_id
        LEFT JOIN completion_proofs cp
               ON cp.activity_id = aa.activity_id AND cp.volunteer_id = aa.volunteer_id
        ORDER BY aa.id DESC
    ");
    $assignmentsList = $asgStmt->fetchAll();
} catch (PDOException $e) {
    error_log('Community activities load error: ' . $e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Community Activities | Bayanihan Hub</title>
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
.grid-2{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px;margin-bottom:18px;align-items:start}
.panel{padding:18px;margin-bottom:18px;background:rgba(255,255,255,.97);border:1px solid var(--border);border-radius:10px;box-shadow:0 3px 12px rgba(10,65,100,.04)}.panel h3{color:#084783;font-size:17px;margin-bottom:5px}.panel .desc{color:var(--muted);font-size:12px;margin-bottom:14px;line-height:1.5}
.form-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}.field{min-width:0}.field.full{grid-column:1/-1}.field label{display:block;margin-bottom:5px;color:#084783;font-size:11px;font-weight:bold}.field input,.field select,.field textarea{width:100%;padding:9px 11px;border:1px solid var(--border);border-radius:8px;background:#fff;color:var(--text);font-size:12px;font-family:Arial,Helvetica,sans-serif}.field textarea{min-height:70px;resize:vertical}
.btn{padding:8px 13px;border:0;border-radius:7px;background:#07965e;color:#fff;font-size:11px;font-weight:bold;cursor:pointer;text-decoration:none;display:inline-block}
.toolbar{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:14px}.toolbar input,.toolbar select{padding:10px 12px;border:1px solid var(--border);border-radius:8px;background:#fff;color:var(--text);font-size:12px}.toolbar input{flex:1 1 220px}
.table-scroll{width:100%;overflow-x:auto}table{width:100%;border-collapse:collapse;text-align:left}th{padding:10px 8px;background:#edf6fb;color:#084783;font-size:11px;white-space:nowrap}td{padding:11px 8px;border-bottom:1px solid #e5eff5;color:#244d78;font-size:11px;vertical-align:middle}
.badge{display:inline-block;padding:3px 8px;border-radius:20px;font-size:10px;font-weight:bold;background:#d9edff;color:#07539b}.badge.ongoing,.badge.completed{background:#d7f7e4;color:#07834d}.badge.cancelled{background:#ffe0e2;color:#b42332}
.inline-form{display:flex;gap:6px;align-items:center;flex-wrap:wrap}.inline-form select{padding:6px 8px;border:1px solid var(--border);border-radius:6px;font-size:11px;color:var(--text);background:#fff}
.proof-thumb{width:54px;height:54px;object-fit:cover;border-radius:6px;border:1px solid var(--border);vertical-align:middle}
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
        <a class="menu-item active" href="community_activities.php"><span class="menu-icon">♧</span><span>Community Activities</span></a>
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
        <h2>Community Activities</h2>
        <p>Create community activities, update event statuses, assign approved volunteers, and review photo proofs.</p>
    </div>

    <?php if ($noticeMessage !== ''): ?>
        <div class="notice <?php echo $noticeIsError ? 'error' : ''; ?>" role="status"><?php echo htmlspecialchars($noticeMessage, ENT_QUOTES, 'UTF-8'); ?></div>
    <?php endif; ?>

    <div class="grid-2">
        <section class="panel" style="margin-bottom:0;">
            <h3>Create New Activity</h3>
            <p class="desc">Schedule a new community event or volunteer activity.</p>
            <form method="POST" action="community_activities.php">
                <input type="hidden" name="action" value="create_activity">
                <div class="form-grid">
                    <div class="field full">
                        <label for="title">Activity Title</label>
                        <input type="text" id="title" name="title" placeholder="e.g. Barangay Coastal Clean-up" maxlength="150" required>
                    </div>
                    <div class="field">
                        <label for="status">Initial Status</label>
                        <select id="status" name="status">
                            <?php foreach ($allowedStatuses as $st): ?>
                                <option value="<?php echo htmlspecialchars($st, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($st, ENT_QUOTES, 'UTF-8'); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field">
                        <label for="activity_date">Activity Date</label>
                        <input type="date" id="activity_date" name="activity_date" required>
                    </div>
                    <div class="field">
                        <label for="activity_time">Activity Time</label>
                        <input type="text" id="activity_time" name="activity_time" placeholder="e.g. 07:00 AM - 11:00 AM" maxlength="50">
                    </div>
                    <div class="field">
                        <label for="location">Location / Venue</label>
                        <input type="text" id="location" name="location" placeholder="Barangay hall, covered court, etc." maxlength="255" required>
                    </div>
                    <div class="field full">
                        <label for="description">Description</label>
                        <textarea id="description" name="description" placeholder="Activity details and instructions..."></textarea>
                    </div>
                </div>
                <div style="margin-top:12px;">
                    <button type="submit" class="btn">Create Activity</button>
                </div>
            </form>
        </section>

        <section class="panel" style="margin-bottom:0;">
            <h3>Assign Approved Volunteer (With Email Alert)</h3>
            <p class="desc">Assign an approved volunteer to a community activity and automatically email them their task.</p>
            <form method="POST" action="community_activities.php">
                <input type="hidden" name="action" value="assign_volunteer">
                <div class="form-grid">
                    <div class="field full">
                        <label for="assign_activity_id">Community Activity</label>
                        <select id="assign_activity_id" name="activity_id" required>
                            <option value="">Select activity</option>
                            <?php foreach ($activities as $act): ?>
                                <option value="<?php echo (int) $act['id']; ?>">
                                    <?php echo htmlspecialchars($act['activity_code'] . ' - ' . $act['title'] . ' (' . $act['activity_date'] . ')', ENT_QUOTES, 'UTF-8'); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field full">
                        <label for="assign_volunteer_id">Approved Volunteer</label>
                        <select id="assign_volunteer_id" name="volunteer_id" required>
                            <option value="">Select approved volunteer</option>
                            <?php foreach ($volunteers as $vol): ?>
                                <option value="<?php echo (int) $vol['id']; ?>">
                                    <?php echo htmlspecialchars($vol['full_name'] . ' (' . $vol['email'] . ')', ENT_QUOTES, 'UTF-8'); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field full">
                        <label for="assignment_notes">Assignment Notes / Task Role</label>
                        <input type="text" id="assignment_notes" name="assignment_notes" placeholder="e.g. Registration desk or logistics team" maxlength="255">
                    </div>
                </div>
                <div style="margin-top:12px;">
                    <button type="submit" class="btn">Assign & Send Email</button>
                </div>
            </form>
        </section>
    </div>

    <section class="panel">
        <h3>Volunteer Assignments & Submitted Picture Proofs</h3>
        <p class="desc">Review photo proofs submitted by volunteers and verify completed assignments.</p>
        <div class="table-scroll">
            <table>
                <thead>
                    <tr>
                        <th>Volunteer</th>
                        <th>Activity</th>
                        <th>Task / Notes</th>
                        <th>Status</th>
                        <th>Picture Proof</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($assignmentsList)): ?>
                        <tr><td colspan="6" class="empty">No volunteer assignments yet.</td></tr>
                    <?php else: ?>
                        <?php foreach ($assignmentsList as $asg): ?>
                            <tr>
                                <td>
                                    <strong><?php echo htmlspecialchars($asg['volunteer_name'], ENT_QUOTES, 'UTF-8'); ?></strong><br>
                                    <small style="color:var(--muted);"><?php echo htmlspecialchars($asg['volunteer_email'], ENT_QUOTES, 'UTF-8'); ?></small>
                                </td>
                                <td>
                                    <strong><?php echo htmlspecialchars($asg['activity_title'], ENT_QUOTES, 'UTF-8'); ?></strong><br>
                                    <small style="color:var(--muted);"><?php echo htmlspecialchars($asg['activity_code'], ENT_QUOTES, 'UTF-8'); ?></small>
                                </td>
                                <td><?php echo htmlspecialchars($asg['assignment_notes'] ?: 'Volunteer Assignment', ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><span class="badge <?php echo strtolower($asg['assignment_status']) === 'completed' ? 'completed' : 'ongoing'; ?>"><?php echo htmlspecialchars($asg['assignment_status'], ENT_QUOTES, 'UTF-8'); ?></span></td>
                                <td>
                                    <?php if (!empty($asg['photo_path'])): ?>
                                        <a href="<?php echo htmlspecialchars($asg['photo_path'], ENT_QUOTES, 'UTF-8'); ?>" target="_blank" title="Click to view full image">
                                            <img src="<?php echo htmlspecialchars($asg['photo_path'], ENT_QUOTES, 'UTF-8'); ?>" alt="Proof" class="proof-thumb">
                                        </a><br>
                                        <small style="color:var(--muted);"><?php echo htmlspecialchars($asg['verification_status'] ?? 'Pending Verification', ENT_QUOTES, 'UTF-8'); ?></small>
                                    <?php else: ?>
                                        <span style="color:var(--muted);">No proof uploaded yet</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if (!empty($asg['photo_path']) && ($asg['verification_status'] ?? '') !== 'Verified'): ?>
                                        <form method="POST" action="community_activities.php">
                                            <input type="hidden" name="action" value="verify_proof">
                                            <input type="hidden" name="proof_id" value="<?php echo (int) $asg['proof_id']; ?>">
                                            <input type="hidden" name="assignment_id" value="<?php echo (int) $asg['assignment_id']; ?>">
                                            <button type="submit" class="btn">Verify & Complete</button>
                                        </form>
                                    <?php elseif ($asg['assignment_status'] === 'Completed' || ($asg['verification_status'] ?? '') === 'Verified'): ?>
                                        <span style="color:#07834d;font-weight:bold;">Verified ✓</span>
                                    <?php else: ?>
                                        <span style="color:var(--muted);">Waiting for proof</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <h3>Scheduled & Past Community Activities</h3>
        <p class="desc">Search activities or update their status directly.</p>
        <div class="toolbar">
            <input type="search" id="actSearch" placeholder="Search activity code, title, or location..." oninput="filterActivities()">
            <select id="actStatusFilter" onchange="filterActivities()">
                <option value="">All Statuses</option>
                <?php foreach ($allowedStatuses as $stOpt): ?>
                    <option value="<?php echo htmlspecialchars($stOpt, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($stOpt, ENT_QUOTES, 'UTF-8'); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="table-scroll">
            <table id="activitiesTable">
                <thead>
                    <tr>
                        <th>Code & Title</th>
                        <th>Schedule & Venue</th>
                        <th>Participants</th>
                        <th>Status</th>
                        <th>Change Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($activities)): ?>
                        <tr class="empty-row"><td colspan="5" class="empty">No community activities found yet.</td></tr>
                    <?php else: ?>
                        <?php foreach ($activities as $act): ?>
                            <?php
                                $st = (string) ($act['status'] ?? 'Planned');
                                $stL = strtolower($st);
                                $badgeCls = $stL === 'ongoing' ? 'ongoing' : ($stL === 'completed' ? 'completed' : ($stL === 'cancelled' ? 'cancelled' : ''));
                            ?>
                            <tr data-status="<?php echo htmlspecialchars($st, ENT_QUOTES, 'UTF-8'); ?>" data-search="<?php echo htmlspecialchars(strtolower(($act['activity_code'] ?? '') . ' ' . ($act['title'] ?? '') . ' ' . ($act['location'] ?? '')), ENT_QUOTES, 'UTF-8'); ?>">
                                <td>
                                    <strong><?php echo htmlspecialchars($act['title'], ENT_QUOTES, 'UTF-8'); ?></strong><br>
                                    <small style="color:var(--muted);"><?php echo htmlspecialchars($act['activity_code'], ENT_QUOTES, 'UTF-8'); ?></small>
                                </td>
                                <td>
                                    <?php echo htmlspecialchars($act['activity_date'], ENT_QUOTES, 'UTF-8'); ?><?php echo !empty($act['activity_time']) ? ' · ' . htmlspecialchars($act['activity_time'], ENT_QUOTES, 'UTF-8') : ''; ?><br>
                                    <small style="color:var(--muted);"><?php echo htmlspecialchars($act['location'], ENT_QUOTES, 'UTF-8'); ?></small>
                                </td>
                                <td><?php echo (int) ($act['assigned_count'] ?? 0); ?> assigned</td>
                                <td><span class="badge <?php echo htmlspecialchars($badgeCls, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($st, ENT_QUOTES, 'UTF-8'); ?></span></td>
                                <td>
                                    <form method="POST" action="community_activities.php" class="inline-form">
                                        <input type="hidden" name="action" value="update_status">
                                        <input type="hidden" name="activity_id" value="<?php echo (int) $act['id']; ?>">
                                        <select name="status">
                                            <?php foreach ($allowedStatuses as $stOpt): ?>
                                                <option value="<?php echo htmlspecialchars($stOpt, ENT_QUOTES, 'UTF-8'); ?>" <?php echo $st === $stOpt ? 'selected' : ''; ?>>
                                                    <?php echo htmlspecialchars($stOpt, ENT_QUOTES, 'UTF-8'); ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                        <button type="submit" class="btn">Update</button>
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
function filterActivities(){
    const q = document.getElementById('actSearch').value.trim().toLowerCase();
    const st = document.getElementById('actStatusFilter').value;
    document.querySelectorAll('#activitiesTable tbody tr:not(.empty-row)').forEach(row => {
        const matchQ = !q || (row.dataset.search || '').includes(q);
        const matchS = !st || row.dataset.status === st;
        row.style.display = (matchQ && matchS) ? '' : 'none';
    });
}
</script>
</body>
</html>