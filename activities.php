<?php
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/db_connect.php';
require_once __DIR__ . '/mail_helper.php';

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
    error_log('Activities user lookup error: ' . $e->getMessage());
}

$isApprovedVolunteer = strtolower($volunteerStatus) === 'approved';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = trim((string) ($_POST['action'] ?? ''));
    $activityId = (int) ($_POST['activity_id'] ?? 0);

    if ($activityId <= 0) {
        $noticeMessage = 'Invalid activity selection.';
        $noticeIsError = true;
    } else {
        try {
            $actCheck = $pdo->prepare("
                SELECT id, activity_code, title, status
                FROM community_activities
                WHERE id = :aid
                LIMIT 1
            ");
            $actCheck->execute([':aid' => $activityId]);
            $actRow = $actCheck->fetch();

            if (!$actRow) {
                $noticeMessage = 'The selected community activity was not found.';
                $noticeIsError = true;
            } elseif ($action === 'join_activity') {
                if (!in_array((string) $actRow['status'], ['Planned', 'Ongoing'], true)) {
                    $noticeMessage = 'You can only join Planned or Ongoing community activities.';
                    $noticeIsError = true;
                } else {
                    $dupStmt = $pdo->prepare("
                        SELECT id
                        FROM activity_assignments
                        WHERE activity_id = :aid AND volunteer_id = :uid
                        LIMIT 1
                    ");
                    $dupStmt->execute([':aid' => $activityId, ':uid' => $userId]);

                    if ($dupStmt->fetch()) {
                        $noticeMessage = 'You have already joined or been assigned to "' . ($actRow['title'] ?? 'this activity') . '".';
                        $noticeIsError = true;
                    } else {
                        $pdo->beginTransaction();

                        $initialStatus = $isApprovedVolunteer ? 'Assigned' : 'Upcoming';
                        $insAsg = $pdo->prepare("
                            INSERT INTO activity_assignments (activity_id, volunteer_id, assignment_notes, status)
                            VALUES (:aid, :uid, 'Joined via Community Activities page', :status)
                        ");
                        $insAsg->execute([
                            ':aid'    => $activityId,
                            ':uid'    => $userId,
                            ':status' => $initialStatus,
                        ]);

                        $notif = $pdo->prepare("
                            INSERT INTO notifications (user_id, category, title, message, is_read)
                            VALUES (:uid, 'activities', 'Activity Registration Recorded', :msg, 0)
                        ");
                        $notif->execute([
                            ':uid' => $userId,
                            ':msg' => 'You joined "' . $actRow['title'] . '" (status: ' . $initialStatus . ').',
                        ]);

                        $log = $pdo->prepare("
                            INSERT INTO activity_logs (user_id, actor_role, module, action, description)
                            VALUES (:uid, :role, 'Community Activities', 'Join Activity', :desc)
                        ");
                        $log->execute([
                            ':uid'  => $userId,
                            ':role' => $userRole === 'admin' ? 'admin' : 'user',
                            ':desc' => 'Joined activity "' . $actRow['title'] . '" (ID ' . $activityId . ').',
                        ]);

                        $pdo->commit();
                        $noticeMessage = 'You have joined "' . $actRow['title'] . '" with status ' . $initialStatus . '.';
                        $noticeIsError = false;
                    }
                }
            } elseif ($action === 'cancel_assignment') {
                $pdo->beginTransaction();

                $delStmt = $pdo->prepare("
                    DELETE FROM activity_assignments
                    WHERE activity_id = :aid AND volunteer_id = :uid
                ");
                $delStmt->execute([':aid' => $activityId, ':uid' => $userId]);

                if ($delStmt->rowCount() > 0) {
                    $log = $pdo->prepare("
                        INSERT INTO activity_logs (user_id, actor_role, module, action, description)
                        VALUES (:uid, :role, 'Community Activities', 'Leave Activity', :desc)
                    ");
                    $log->execute([
                        ':uid'  => $userId,
                        ':role' => $userRole === 'admin' ? 'admin' : 'user',
                        ':desc' => 'Left/cancelled participation for activity "' . $actRow['title'] . '" (ID ' . $activityId . ').',
                    ]);

                    $pdo->commit();
                    $noticeMessage = 'Your participation/assignment for "' . $actRow['title'] . '" has been cancelled.';
                    $noticeIsError = false;
                } else {
                    $pdo->rollBack();
                    $noticeMessage = 'No active assignment found to cancel.';
                    $noticeIsError = true;
                }
            } elseif ($action === 'upload_proof') {
                $asgCheck = $pdo->prepare("
                    SELECT id, status
                    FROM activity_assignments
                    WHERE activity_id = :aid AND volunteer_id = :uid
                    LIMIT 1
                ");
                $asgCheck->execute([':aid' => $activityId, ':uid' => $userId]);
                $asgRow = $asgCheck->fetch();

                if (!$asgRow) {
                    $noticeMessage = 'Assignment record not found.';
                    $noticeIsError = true;
                } elseif (!isset($_FILES['proof_photo']) || $_FILES['proof_photo']['error'] !== UPLOAD_ERR_OK) {
                    $noticeMessage = 'Please select a valid image file to upload as proof.';
                    $noticeIsError = true;
                } else {
                    $file = $_FILES['proof_photo'];
                    $maxSize = 5 * 1024 * 1024;
                    $finfo = new finfo(FILEINFO_MIME_TYPE);
                    $mime = $finfo->file($file['tmp_name']);
                    $allowedMimes = [
                        'image/jpeg' => 'jpg',
                        'image/png'  => 'png',
                        'image/webp' => 'webp',
                    ];

                    if ($file['size'] > $maxSize) {
                        $noticeMessage = 'Image size must not exceed 5MB.';
                        $noticeIsError = true;
                    } elseif (!isset($allowedMimes[$mime])) {
                        $noticeMessage = 'Only JPG, PNG, and WEBP images are allowed.';
                        $noticeIsError = true;
                    } else {
                        $uploadDir = __DIR__ . '/uploads/proofs';
                        if (!is_dir($uploadDir)) {
                            mkdir($uploadDir, 0755, true);
                        }

                        $ext = $allowedMimes[$mime];
                        $fileName = 'proof_act' . $activityId . '_vol' . $userId . '_' . time() . '.' . $ext;
                        $targetPath = $uploadDir . '/' . $fileName;
                        $relativePath = 'uploads/proofs/' . $fileName;

                        if (move_uploaded_file($file['tmp_name'], $targetPath)) {
                            $pdo->beginTransaction();

                            $existingProof = $pdo->prepare("
                                SELECT id FROM completion_proofs
                                WHERE activity_id = :aid AND volunteer_id = :uid
                                LIMIT 1
                            ");
                            $existingProof->execute([':aid' => $activityId, ':uid' => $userId]);
                            $pRow = $existingProof->fetch();

                            if ($pRow) {
                                $updProof = $pdo->prepare("
                                    UPDATE completion_proofs
                                    SET photo_path = :photo,
                                        verification_status = 'Pending Verification',
                                        verified_by = NULL,
                                        verified_at = NULL,
                                        uploaded_at = NOW()
                                    WHERE id = :pid
                                ");
                                $updProof->execute([
                                    ':photo' => $relativePath,
                                    ':pid'   => (int) $pRow['id'],
                                ]);
                            } else {
                                $insProof = $pdo->prepare("
                                    INSERT INTO completion_proofs (
                                        activity_id, volunteer_id, task_title, photo_path, verification_status
                                    ) VALUES (
                                        :aid, :uid, :title, :photo, 'Pending Verification'
                                    )
                                ");
                                $insProof->execute([
                                    ':aid'   => $activityId,
                                    ':uid'   => $userId,
                                    ':title' => (string) $actRow['title'],
                                    ':photo' => $relativePath,
                                ]);
                            }

                            $adminStmt = $pdo->query("SELECT id, full_name, email FROM users WHERE LOWER(role) = 'admin'");
                            $admins = $adminStmt->fetchAll();

                            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
                            $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
                            $basePath = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\');
                            $fullImageUrl = $scheme . '://' . $host . $basePath . '/' . $relativePath;

                            foreach ($admins as $adm) {
                                $admNotif = $pdo->prepare("
                                    INSERT INTO notifications (user_id, category, title, message, is_read)
                                    VALUES (:uid, 'activities', 'Volunteer Proof Submitted', :msg, 0)
                                ");
                                $admNotif->execute([
                                    ':uid' => (int) $adm['id'],
                                    ':msg' => $userName . ' submitted a picture proof for "' . $actRow['title'] . '".',
                                ]);

                                sendBayanihanEmail(
                                    (string) $adm['email'],
                                    (string) ($adm['full_name'] ?: 'Administrator'),
                                    'Bayanihan Hub - Proof Submitted: ' . $actRow['title'],
                                    '<p>Volunteer <strong>' . htmlspecialchars($userName, ENT_QUOTES, 'UTF-8') . '</strong> uploaded a picture proof for <strong>' . htmlspecialchars($actRow['title'], ENT_QUOTES, 'UTF-8') . '</strong> (' . htmlspecialchars($actRow['activity_code'], ENT_QUOTES, 'UTF-8') . ').</p>
                                     <p><a href="' . htmlspecialchars($fullImageUrl, ENT_QUOTES, 'UTF-8') . '" style="display:inline-block;padding:10px 16px;background:#07965e;color:#fff;text-decoration:none;border-radius:6px;font-weight:bold;">View Uploaded Proof Photo</a></p>',
                                    "{$userName} uploaded a picture proof for {$actRow['title']} ({$actRow['activity_code']}). View photo: {$fullImageUrl}"
                                );
                            }

                            $log = $pdo->prepare("
                                INSERT INTO activity_logs (user_id, actor_role, module, action, description)
                                VALUES (:uid, :role, 'Community Activities', 'Upload Proof', :desc)
                            ");
                            $log->execute([
                                ':uid'  => $userId,
                                ':role' => $userRole === 'admin' ? 'admin' : 'user',
                                ':desc' => 'Uploaded picture proof for "' . $actRow['title'] . '".',
                            ]);

                            $pdo->commit();
                            $noticeMessage = 'Picture proof uploaded and sent to the administrator!';
                            $noticeIsError = false;
                        } else {
                            $noticeMessage = 'Failed to save uploaded image on the server.';
                            $noticeIsError = true;
                        }
                    }
                }
            }
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Activities action error: ' . $e->getMessage());
            $noticeMessage = 'Unable to process your activity action right now.';
            $noticeIsError = true;
        }
    }
}

$activitiesList = [];
$myAssignmentMap = [];

try {
    $myStmt = $pdo->prepare("
        SELECT aa.id, aa.activity_id, aa.assignment_notes, aa.status, aa.assigned_at,
               cp.photo_path AS proof_image, cp.verification_status, cp.uploaded_at AS proof_submitted_at
        FROM activity_assignments aa
        LEFT JOIN completion_proofs cp
               ON cp.activity_id = aa.activity_id AND cp.volunteer_id = aa.volunteer_id
        WHERE aa.volunteer_id = :uid
    ");
    $myStmt->execute([':uid' => $userId]);
    foreach ($myStmt->fetchAll() as $row) {
        $myAssignmentMap[(int) $row['activity_id']] = [
            'assignment_id'      => (int) $row['id'],
            'assignment_notes'   => $row['assignment_notes'] ?: 'Volunteer Assignment',
            'status'             => $row['status'] ?: 'Assigned',
            'proof_image'        => $row['proof_image'] ?: null,
            'proof_submitted_at' => $row['proof_submitted_at'] ?: null,
            'assigned_at'        => $row['assigned_at'],
        ];
    }

    $actStmt = $pdo->query("
        SELECT ca.id, ca.activity_code, ca.title, ca.description,
               ca.activity_date, ca.activity_time, ca.location, ca.status,
               (SELECT COUNT(*) FROM activity_assignments aa WHERE aa.activity_id = ca.id AND aa.status != 'Cancelled') AS joined_count
        FROM community_activities ca
        ORDER BY ca.activity_date ASC, ca.id DESC
    ");

    foreach ($actStmt->fetchAll() as $a) {
        $aid = (int) $a['id'];
        $joined = isset($myAssignmentMap[$aid]);
        $activitiesList[] = [
            'id'           => $aid,
            'code'         => $a['activity_code'],
            'title'        => $a['title'],
            'description'  => $a['description'] ?: 'Community volunteer activity.',
            'date'         => $a['activity_date'],
            'time'         => $a['activity_time'] ?: 'TBA',
            'location'     => $a['location'],
            'joined_count' => (int) ($a['joined_count'] ?? 0),
            'status'       => $a['status'] ?: 'Planned',
            'is_joined'    => $joined,
            'assignment'   => $joined ? $myAssignmentMap[$aid] : null,
        ];
    }
} catch (PDOException $e) {
    error_log('Activities load error: ' . $e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Community Activities and Assignments | Bayanihan Hub</title>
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
.panel{padding:18px;margin-bottom:18px;background:rgba(255,255,255,.97);border:1px solid var(--border);border-radius:10px;box-shadow:0 3px 12px rgba(10,65,100,.04)}.panel h3{color:#084783;font-size:17px;margin-bottom:5px}.panel .desc{color:var(--muted);font-size:12px;margin-bottom:14px;line-height:1.5}
.toolbar{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:15px}.toolbar input,.toolbar select{padding:10px 12px;border:1px solid var(--border);border-radius:8px;background:#fff;color:var(--text);font-size:12px}.toolbar input{flex:1 1 220px}
.cards-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}
.act-card{padding:16px;border:1px solid var(--border);border-radius:10px;background:#fbfdff;display:flex;flex-direction:column;justify-content:space-between;gap:12px}
.act-top{display:flex;justify-content:space-between;align-items:flex-start;gap:10px}.act-title{color:#084783;font-size:15px;font-weight:bold}.act-code{display:block;margin-top:3px;color:var(--muted);font-size:10px}
.badge{display:inline-block;padding:4px 9px;border-radius:20px;font-size:10px;font-weight:bold;white-space:nowrap;background:#d9edff;color:#07539b}.badge.ongoing,.badge.assigned{background:#d7f7e4;color:#07834d}.badge.completed{background:#e5eff5;color:#315b82}.badge.cancelled,.badge.pending{background:#fff0bd;color:#996000}
.act-meta{font-size:11px;color:#244d78;line-height:1.7}.act-desc{font-size:12px;color:var(--muted);line-height:1.6}
.proof-box{margin-top:10px;padding:10px;border:1px dashed #a8d6ef;border-radius:8px;background:#f4faff;font-size:11px}
.proof-box img{max-width:120px;max-height:90px;border-radius:6px;border:1px solid var(--border);margin-top:6px;display:block}
.proof-form{display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-top:6px}
.proof-form input[type="file"]{font-size:11px;max-width:210px}
.act-footer{display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;padding-top:10px;border-top:1px solid #e5eff5}
.btn{padding:8px 13px;border:0;border-radius:7px;background:#07965e;color:#fff;font-size:11px;font-weight:bold;cursor:pointer}.btn.secondary{background:#edf6fb;color:#07539b;border:1px solid var(--border)}.btn.danger{background:#fff0f1;color:#b42332;border:1px solid #f1d2d5}.btn:disabled{opacity:.55;cursor:not-allowed}
.empty{padding:24px;text-align:center;color:var(--muted);font-size:12px}
.footer{margin-top:auto;padding:14px 25px;text-align:center;color:#fff;background:#07539b;border-top:2px solid #168b50;font-size:11px;line-height:1.8}.footer p{margin-top:3px;color:#d7eaff}
@media(max-width:1100px){.layout{grid-template-columns:210px minmax(0,1fr)}.cards-grid{grid-template-columns:1fr}}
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
        <a class="menu-item active" href="activities.php" aria-current="page"><span class="menu-icon">♧</span><span>Community Activities and Assignments</span></a>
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
        <h2>Community Activities and Assignments</h2>
        <p>Browse upcoming and ongoing community activities, join open events, and submit photo proof for your assignments.</p>
    </div>

    <?php if ($noticeMessage !== ''): ?>
        <div class="notice <?php echo $noticeIsError ? 'error' : ''; ?>" role="status"><?php echo htmlspecialchars($noticeMessage, ENT_QUOTES, 'UTF-8'); ?></div>
    <?php endif; ?>

    <section class="panel">
        <h3>My Assignments & Joined Activities</h3>
        <p class="desc">View your assigned tasks and upload a picture as proof of participation.</p>
        <div id="myAssignmentsContainer"></div>
    </section>

    <section class="panel">
        <h3>Community Activities</h3>
        <p class="desc">Filter by keyword or status to view community activities.</p>
        <div class="toolbar">
            <input type="search" id="activitySearch" placeholder="Search activity title, code, or location..." oninput="renderActivities()">
            <select id="statusFilter" onchange="renderActivities()">
                <option value="">All Statuses</option>
                <option value="Planned">Planned</option>
                <option value="Ongoing">Ongoing</option>
                <option value="Completed">Completed</option>
                <option value="Cancelled">Cancelled</option>
            </select>
        </div>
        <div class="cards-grid" id="activitiesGrid"></div>
        <div class="empty" id="emptyActivities" hidden>No matching community activities found.</div>
    </section>
</main>
</div>
<footer class="footer">
    <strong>Bayanihan Hub: Community Volunteer and Assistance Coordination System</strong>
    <p>Together in service, united in helping the community.</p>
    <p>&copy; <?php echo date("Y"); ?> Bayanihan Hub. All rights reserved.</p>
</footer>
</div>

<form method="POST" action="activities.php" id="activityActionForm" style="display:none;">
    <input type="hidden" name="action" id="formActAction">
    <input type="hidden" name="activity_id" id="formActId">
</form>

<script>
const activitiesData = <?php echo json_encode($activitiesList, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

function esc(v){
    return String(v ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
}

function submitAct(action, activityId){
    document.getElementById('formActAction').value = action;
    document.getElementById('formActId').value = activityId;
    document.getElementById('activityActionForm').submit();
}

function renderMyAssignments(){
    const container = document.getElementById('myAssignmentsContainer');
    const mine = activitiesData.filter(a => a.is_joined);
    if (!mine.length) {
        container.innerHTML = '<div class="empty">You have not joined or been assigned to any activity yet.</div>';
        return;
    }
    container.innerHTML = '<div class="cards-grid">' + mine.map(a => {
        const asg = a.assignment || {};
        const canCancel = ['Planned', 'Ongoing'].includes(a.status) && asg.status !== 'Completed' && !asg.proof_image;
        const proofHtml = asg.proof_image
            ? `<div class="proof-box">
                    <strong>Submitted Proof:</strong> (${esc(asg.proof_submitted_at || 'Uploaded')})
                    <a href="${esc(asg.proof_image)}" target="_blank">
                        <img src="${esc(asg.proof_image)}" alt="Proof Photo">
                    </a>
               </div>`
            : `<div class="proof-box">
                    <strong>Submit Picture as Proof:</strong>
                    <form method="POST" action="activities.php" enctype="multipart/form-data" class="proof-form">
                        <input type="hidden" name="action" value="upload_proof">
                        <input type="hidden" name="activity_id" value="${Number(a.id)}">
                        <input type="file" name="proof_photo" accept="image/jpeg,image/png,image/webp" required>
                        <button type="submit" class="btn">Send Proof</button>
                    </form>
               </div>`;

        return `<article class="act-card">
            <div>
                <div class="act-top">
                    <div>
                        <div class="act-title">${esc(a.title)}</div>
                        <span class="act-code">${esc(a.code)} · ${esc(asg.assignment_notes || 'Volunteer Assignment')}</span>
                    </div>
                    <span class="badge assigned">${esc(asg.status || 'Assigned')}</span>
                </div>
                <div class="act-meta" style="margin-top:8px;">
                    <strong>Date & Time:</strong> ${esc(a.date)} · ${esc(a.time)}<br>
                    <strong>Location:</strong> ${esc(a.location)}
                </div>
                ${proofHtml}
            </div>
            <div class="act-footer">
                <span class="act-code">Activity Status: ${esc(a.status)}</span>
                ${canCancel ? `<button type="button" class="btn danger" onclick="submitAct('cancel_assignment', ${Number(a.id)})">Cancel Participation</button>` : ''}
            </div>
        </article>`;
    }).join('') + '</div>';
}

function renderActivities(){
    const q = document.getElementById('activitySearch').value.trim().toLowerCase();
    const st = document.getElementById('statusFilter').value;

    const filtered = activitiesData.filter(a => {
        const matchQ = !q || `${a.title} ${a.location} ${a.code}`.toLowerCase().includes(q);
        const matchSt = !st || a.status === st;
        return matchQ && matchSt;
    });

    const grid = document.getElementById('activitiesGrid');
    grid.innerHTML = filtered.map(a => {
        const isOpen = ['Planned', 'Ongoing'].includes(a.status);
        const badgeCls = a.status === 'Ongoing' ? 'ongoing' : (a.status === 'Completed' ? 'completed' : (a.status === 'Cancelled' ? 'cancelled' : ''));

        let actionBtn = '';
        if (a.is_joined) {
            actionBtn = `<button type="button" class="btn secondary" disabled>Joined (${esc(a.assignment?.status || 'Active')})</button>`;
        } else if (!isOpen) {
            actionBtn = `<button type="button" class="btn secondary" disabled>${esc(a.status)}</button>`;
        } else {
            actionBtn = `<button type="button" class="btn" onclick="submitAct('join_activity', ${Number(a.id)})">Join Activity</button>`;
        }

        return `<article class="act-card">
            <div>
                <div class="act-top">
                    <div>
                        <div class="act-title">${esc(a.title)}</div>
                        <span class="act-code">${esc(a.code)}</span>
                    </div>
                    <span class="badge ${badgeCls}">${esc(a.status)}</span>
                </div>
                <p class="act-desc" style="margin-top:8px;">${esc(a.description)}</p>
                <div class="act-meta" style="margin-top:8px;">
                    <strong>Date & Time:</strong> ${esc(a.date)} · ${esc(a.time)}<br>
                    <strong>Location:</strong> ${esc(a.location)}<br>
                    <strong>Participants:</strong> ${Number(a.joined_count)} joined
                </div>
            </div>
            <div class="act-footer">
                <span class="act-code">${a.is_joined ? 'Registered' : 'Open for community'}</span>
                ${actionBtn}
            </div>
        </article>`;
    }).join('');

    document.getElementById('emptyActivities').hidden = filtered.length !== 0;
}

renderMyAssignments();
renderActivities();
</script>
</body>
</html>