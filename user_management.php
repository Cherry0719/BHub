<?php
session_start();

if (!isset($_SESSION['user_id']) || strtolower((string) ($_SESSION['user_role'] ?? '')) !== 'admin') {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/db_connect.php';

$adminId = (int) $_SESSION['user_id'];
$adminName = $_SESSION['user_name'] ?? 'Administrator';
$adminAvatar = strtoupper(substr(trim($adminName), 0, 1) ?: 'A');

$flashMessage = '';
$flashType = 'success';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = trim((string) ($_POST['action'] ?? ''));
    $targetUserId = (int) ($_POST['target_user_id'] ?? 0);
    $reason = mb_substr(trim((string) ($_POST['reason'] ?? '')), 0, 500);

    if ($targetUserId > 0) {
        try {
            $pdo->beginTransaction();

            if ($action === 'approve_user') {
                $stmt = $pdo->prepare("
                    UPDATE users
                    SET account_status = 'Approved',
                        rejection_reason = NULL
                    WHERE id = :uid AND LOWER(role) = 'user'
                ");
                $stmt->execute([':uid' => $targetUserId]);

                $notif = $pdo->prepare("
                    INSERT INTO notifications (user_id, category, title, message, is_read)
                    VALUES (:uid, 'general', 'Account Approved', 'Your Bayanihan Hub user registration has been approved.', 0)
                ");
                $notif->execute([':uid' => $targetUserId]);

                $log = $pdo->prepare("
                    INSERT INTO activity_logs (user_id, actor_role, module, action, description)
                    VALUES (:aid, 'admin', 'User Management', 'Approve User', :desc)
                ");
                $log->execute([
                    ':aid'  => $adminId,
                    ':desc' => 'Approved user registration for user ID ' . $targetUserId . '.',
                ]);

                $pdo->commit();
                $flashMessage = 'User registration approved.';
            } elseif ($action === 'reject_user') {
                if ($reason === '') {
                    $reason = 'Rejected by administrator.';
                }
                $stmt = $pdo->prepare("
                    UPDATE users
                    SET account_status = 'Rejected',
                        rejection_reason = :reason
                    WHERE id = :uid AND LOWER(role) = 'user'
                ");
                $stmt->execute([
                    ':reason' => $reason,
                    ':uid'    => $targetUserId,
                ]);

                $notif = $pdo->prepare("
                    INSERT INTO notifications (user_id, category, title, message, is_read)
                    VALUES (:uid, 'general', 'Registration Rejected', :msg, 0)
                ");
                $notif->execute([
                    ':uid' => $targetUserId,
                    ':msg' => 'Your registration was rejected. Reason: ' . $reason,
                ]);

                $log = $pdo->prepare("
                    INSERT INTO activity_logs (user_id, actor_role, module, action, description)
                    VALUES (:aid, 'admin', 'User Management', 'Reject User', :desc)
                ");
                $log->execute([
                    ':aid'  => $adminId,
                    ':desc' => 'Rejected user registration for user ID ' . $targetUserId . ': ' . $reason,
                ]);

                $pdo->commit();
                $flashMessage = 'User registration marked as rejected.';
            } elseif ($action === 'approve_application') {
                $appStmt = $pdo->prepare("
                    SELECT id, duration_months, skills, availability
                    FROM volunteer_applications
                    WHERE user_id = :uid
                    ORDER BY id DESC
                    LIMIT 1
                ");
                $appStmt->execute([':uid' => $targetUserId]);
                $appRow = $appStmt->fetch();

                $months = max(1, min(12, (int) ($appRow['duration_months'] ?? 6)));
                $expirationDate = date('Y-m-d', strtotime('+' . $months . ' months'));

                if ($appRow) {
                    $updApp = $pdo->prepare("
                        UPDATE volunteer_applications
                        SET status = 'Approved',
                            rejection_reason = NULL,
                            reviewed_by = :rev,
                            reviewed_at = NOW()
                        WHERE id = :appid
                    ");
                    $updApp->execute([
                        ':rev'   => $adminId,
                        ':appid' => (int) $appRow['id'],
                    ]);
                }

                $updUser = $pdo->prepare("
                    UPDATE users
                    SET volunteer_status = 'Approved',
                        participation_status = 'Available for assignment',
                        membership_expiration = :exp_date,
                        skills = COALESCE(:skills, skills),
                        availability = COALESCE(:avail, availability)
                    WHERE id = :uid
                ");
                $updUser->execute([
                    ':exp_date' => $expirationDate,
                    ':skills'   => $appRow['skills'] ?? null,
                    ':avail'    => $appRow['availability'] ?? null,
                    ':uid'      => $targetUserId,
                ]);

                $notif = $pdo->prepare("
                    INSERT INTO notifications (user_id, category, title, message, is_read)
                    VALUES (:uid, 'volunteer', 'Volunteer Application Approved', :msg, 0)
                ");
                $notif->execute([
                    ':uid' => $targetUserId,
                    ':msg' => 'Congratulations! Your volunteer application is approved. Membership valid until ' . $expirationDate . '.',
                ]);

                $log = $pdo->prepare("
                    INSERT INTO activity_logs (user_id, actor_role, module, action, description)
                    VALUES (:aid, 'admin', 'User Management', 'Approve Volunteer', :desc)
                ");
                $log->execute([
                    ':aid'  => $adminId,
                    ':desc' => 'Approved volunteer application for user ID ' . $targetUserId . '.',
                ]);

                $pdo->commit();
                $flashMessage = 'Volunteer application approved.';
            } elseif ($action === 'reject_application') {
                if ($reason === '') {
                    $reason = 'Application did not meet requirements.';
                }

                $updApp = $pdo->prepare("
                    UPDATE volunteer_applications
                    SET status = 'Rejected',
                        rejection_reason = :reason,
                        reviewed_by = :rev,
                        reviewed_at = NOW()
                    WHERE user_id = :uid AND status IN ('Pending', 'Pending Review')
                ");
                $updApp->execute([
                    ':reason' => $reason,
                    ':rev'    => $adminId,
                    ':uid'    => $targetUserId,
                ]);

                $updUser = $pdo->prepare("
                    UPDATE users
                    SET volunteer_status = 'Rejected'
                    WHERE id = :uid
                ");
                $updUser->execute([':uid' => $targetUserId]);

                $notif = $pdo->prepare("
                    INSERT INTO notifications (user_id, category, title, message, is_read)
                    VALUES (:uid, 'volunteer', 'Volunteer Application Rejected', :msg, 0)
                ");
                $notif->execute([
                    ':uid' => $targetUserId,
                    ':msg' => 'Your volunteer application was rejected. Reason: ' . $reason,
                ]);

                $log = $pdo->prepare("
                    INSERT INTO activity_logs (user_id, actor_role, module, action, description)
                    VALUES (:aid, 'admin', 'User Management', 'Reject Volunteer', :desc)
                ");
                $log->execute([
                    ':aid'  => $adminId,
                    ':desc' => 'Rejected volunteer application for user ID ' . $targetUserId . ': ' . $reason,
                ]);

                $pdo->commit();
                $flashMessage = 'Volunteer application rejected.';
            } else {
                $pdo->rollBack();
            }
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('User management action error: ' . $e->getMessage());
            $flashMessage = 'Unable to update record in database.';
            $flashType = 'error';
        }
    }
}

$usersData = [];
$appsData = [];

try {
    $usersStmt = $pdo->query("
        SELECT id, user_code, first_name, last_name, full_name, email, contact_number,
               birth_date, gender, address, emergency_name, emergency_phone,
               date_registered,
               account_status, email_verified,
               id_type, id_number_masked, face_image_path, id_image_path,
               face_verification_status, face_match_status,
               volunteer_status, participation_status, membership_expiration
        FROM users
        WHERE LOWER(role) = 'user'
        ORDER BY date_registered DESC, id DESC
    ");
    foreach ($usersStmt->fetchAll() as $u) {
        $rawStatus = (string) ($u['account_status'] ?? 'Pending Review');
        $normalizedStatus = in_array($rawStatus, ['Approved', 'Active'], true)
            ? 'Approved'
            : ($rawStatus === 'Rejected' ? 'Rejected' : 'Pending Review');

        $fullName = trim((string) ($u['full_name'] ?? ''));
        $first = trim((string) ($u['first_name'] ?? ''));
        $last = trim((string) ($u['last_name'] ?? ''));
        if ($first === '' && $last === '' && $fullName !== '') {
            $parts = preg_split('/\s+/', $fullName) ?: [];
            $first = $parts[0] ?? $fullName;
            $last = count($parts) > 1 ? implode(' ', array_slice($parts, 1)) : '';
        }

        $regTs = !empty($u['date_registered']) ? strtotime((string) $u['date_registered']) : false;
        $regDateStr = $regTs ? date('F j, Y', $regTs) : 'N/A';

        $usersData[] = [
            'db_id'         => (int) $u['id'],
            'id'            => $u['user_code'],
            'first'         => $first,
            'last'          => $last,
            'email'         => $u['email'],
            'phone'         => $u['contact_number'] ?? 'N/A',
            'dob'           => $u['birth_date'] ?? 'N/A',
            'gender'        => $u['gender'] ?? 'N/A',
            'address'       => $u['address'] ?? 'N/A',
            'emergencyName' => $u['emergency_name'] ?? 'Not provided',
            'emergencyPhone'=> $u['emergency_phone'] ?? 'Not provided',
            'date'          => $regDateStr,
            'status'        => $normalizedStatus,
            'emailVerified' => ((int) ($u['email_verified'] ?? 0) === 1) ? 'Verified' : 'Unverified',
            'faceImage'     => !empty($u['face_image_path']) ? true : false,
            'faceResult'    => 'Face verification: ' . ($u['face_verification_status'] ?? 'Pending'),
            'matchResult'   => 'Face-to-ID match: ' . ($u['face_match_status'] ?? 'Pending'),
            'idType'        => $u['id_type'] ?? 'Valid ID',
            'idNumber'      => $u['id_number_masked'] ?? '••••',
            'idImage'       => !empty($u['id_image_path']) ? true : false,
            'participation' => $u['participation_status'] ?? 'Not yet participating',
            'volunteerStat' => $u['volunteer_status'] ?? 'Not Applied',
        ];
    }

    $appsStmt = $pdo->query("
        SELECT va.id, va.application_code, va.user_id, va.skills, va.availability,
               va.duration_months, va.experience, va.reason, va.other_details,
               va.status, va.submitted_at, u.user_code
        FROM volunteer_applications va
        INNER JOIN users u ON u.id = va.user_id
        ORDER BY va.submitted_at DESC, va.id DESC
    ");
    foreach ($appsStmt->fetchAll() as $a) {
        $st = (string) ($a['status'] ?? 'Pending');
        $normAppStatus = $st === 'Approved' ? 'Approved' : ($st === 'Rejected' ? 'Rejected' : 'Pending Review');
        $subTs = !empty($a['submitted_at']) ? strtotime((string) $a['submitted_at']) : false;
        $appsData[] = [
            'app_id'       => (int) $a['id'],
            'code'         => $a['application_code'],
            'db_user_id'   => (int) $a['user_id'],
            'userId'       => $a['user_code'],
            'skills'       => $a['skills'],
            'availability' => $a['availability'] . ' (' . (int) ($a['duration_months'] ?? 6) . ' mos)',
            'experience'   => $a['experience'] ?: 'Not specified',
            'reason'       => $a['reason'],
            'requirements' => $a['other_details'] ?: 'Submitted via volunteer application form.',
            'status'       => $normAppStatus,
            'submitted'    => $subTs ? date('F j, Y', $subTs) : 'N/A',
        ];
    }
} catch (PDOException $e) {
    error_log('User management fetch error: ' . $e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>User Management | Bayanihan Hub</title>

<style>
:root {
    --blue:#07539b;
    --navy:#073b70;
    --green:#168b50;
    --text:#123b68;
    --muted:#607b9d;
    --border:#d9eaf4;
    --light:#edf6fb;
}
* { margin:0; padding:0; box-sizing:border-box; }
body {
    min-height:100vh;
    font-family:Arial,Helvetica,sans-serif;
    color:var(--text);
    background:#effafa url("Background.png") center/cover fixed;
}
.page {
    min-height:100vh;
    display:flex;
    flex-direction:column;
    background:rgba(242,252,251,.78);
}
.header {
    display:flex;
    align-items:center;
    gap:12px;
    padding:8px 25px;
    color:#fff;
    background:linear-gradient(110deg,#07539b,#084783);
    border-bottom:2px solid #168b50;
}
.logo { width:58px; height:58px; object-fit:contain; }
.brand h1 { font-size:24px; line-height:1.3; }
.brand p { font-size:12px; color:#e0efff; }
.admin-account { display:flex; align-items:center; gap:9px; margin-left:auto; }
.avatar {
    width:38px;
    height:38px;
    display:grid;
    place-items:center;
    border-radius:50%;
    background:#d9edff;
    color:var(--blue);
    font-weight:bold;
}
.admin-account strong, .admin-account small { display:block; font-size:12px; }
.admin-account small { margin-top:3px; color:#d8e9fa; font-size:10px; }
.layout {
    display:grid;
    grid-template-columns:235px minmax(0,1fr);
    flex:1;
    width:100%;
    max-width:1600px;
    margin:0 auto;
}
.sidebar { padding:24px 12px; color:#fff; background:linear-gradient(160deg,#084783,#073b70); }
.sidebar h2 { margin:0 10px 8px; font-size:21px; }
.sidebar-description { margin:0 10px 20px; color:#c8e3fa; font-size:12px; line-height:1.6; }
.menu-heading {
    padding:13px 10px 10px;
    margin-bottom:8px;
    border-top:1px solid rgba(255,255,255,.2);
    color:#a8d6ef;
    font-size:11px;
    font-weight:bold;
}
.menu { display:grid; gap:4px; }
.menu-item {
    display:flex;
    align-items:center;
    gap:10px;
    min-height:42px;
    padding:9px 10px;
    border-radius:9px;
    color:#fff;
    text-decoration:none;
    font-size:12px;
    line-height:1.5;
}
.menu-item:hover { background:rgba(255,255,255,.12); }
.menu-item.active { background:#079c68; font-weight:bold; }
.menu-icon {
    width:28px;
    height:28px;
    flex:0 0 28px;
    display:grid;
    place-items:center;
    border-radius:7px;
    background:rgba(255,255,255,.13);
    font-size:17px;
}
.logout-item { margin-top:35px; padding-top:15px; border-top:1px solid rgba(255,255,255,.2); }
.content { min-width:0; padding:22px 25px; }
.page-heading { margin-bottom:17px; }
.page-heading h2 { margin-top:6px; color:#084783; font-size:32px; }
.page-heading p { margin-top:6px; color:var(--muted); font-size:12px; line-height:1.5; }
.stats { display:grid; grid-template-columns:repeat(4,minmax(0,1fr)); gap:13px; margin-bottom:18px; }
.stat-card {
    display:flex;
    align-items:center;
    gap:12px;
    padding:15px 14px;
    background:#fff;
    border:1px solid var(--border);
    border-radius:10px;
}
.stat-icon {
    width:44px;
    height:44px;
    display:grid;
    place-items:center;
    border-radius:50%;
    background:#d9edff;
    color:#0872bd;
    font-size:21px;
}
.stat-card:nth-child(2) .stat-icon { background:#d7f7e4; color:#07965e; }
.stat-card:nth-child(3) .stat-icon { background:#fff0bd; color:#b77900; }
.stat-card:nth-child(4) .stat-icon { background:#c9f6f5; color:#078b9a; }
.stat-info h3 { margin-bottom:6px; color:#607b9d; font-size:11px; font-weight:normal; }
.stat-number { color:#084783; font-size:23px; font-weight:bold; }
.panel { padding:17px; background:#fff; border:1px solid var(--border); border-radius:10px; }
.panel-top { margin-bottom:14px; }
.panel h3 { color:#084783; font-size:17px; }
.panel-description { margin-top:5px; color:#607b9d; font-size:12px; line-height:1.5; }
.notice {
    margin-bottom:13px;
    padding:10px 12px;
    border-radius:7px;
    background:#edf6fb;
    color:#07539b;
    font-size:11px;
    line-height:1.6;
}
.notice.flash-ok { background:#e2f7eb; color:#087443; }
.notice.flash-err { background:#fff0f1; color:#a12626; }
.tabs { display:flex; gap:7px; flex-wrap:wrap; margin-bottom:15px; padding-bottom:10px; border-bottom:1px solid var(--border); }
.tab {
    padding:10px 13px;
    border:1px solid var(--border);
    border-radius:8px;
    background:#fff;
    color:#315b82;
    font-size:11px;
    font-weight:bold;
    cursor:pointer;
}
.tab.active { background:#07539b; color:#fff; border-color:#07539b; }
.tab-count {
    display:inline-grid;
    place-items:center;
    min-width:19px;
    height:19px;
    margin-left:5px;
    padding:0 5px;
    border-radius:20px;
    background:#eaf3fa;
    color:#07539b;
    font-size:10px;
}
.tab.active .tab-count { background:#fff; }
.toolbar { display:flex; align-items:center; gap:9px; flex-wrap:wrap; margin-bottom:14px; }
.search-wrap { position:relative; flex:1 1 230px; }
.search-wrap input {
    width:100%;
    padding:11px 12px 11px 36px;
    border:1px solid var(--border);
    border-radius:8px;
    outline:none;
    font-size:12px;
}
.search-icon { position:absolute; left:12px; top:10px; color:#607b9d; }
.toolbar select {
    min-width:145px;
    padding:10px;
    border:1px solid var(--border);
    border-radius:8px;
    background:#fff;
    color:var(--text);
    font-size:12px;
}
.table-scroll { width:100%; overflow-x:auto; }
table { width:100%; min-width:900px; border-collapse:collapse; text-align:left; }
th { padding:12px 10px; background:#edf6fb; color:#084783; font-size:11px; white-space:nowrap; }
td { padding:12px 10px; border-bottom:1px solid #e5eff5; color:#244d78; font-size:11px; vertical-align:middle; }
.user-name { font-weight:bold; color:#084783; }
.user-email { display:block; margin-top:4px; color:#7188a3; font-size:10px; }
.pill { display:inline-block; padding:5px 9px; border-radius:20px; font-size:10px; font-weight:bold; white-space:nowrap; }
.pending { background:#fff0bd; color:#996000; }
.approved { background:#d7f7e4; color:#07834d; }
.rejected { background:#ffe0e2; color:#b42332; }
.actions { display:flex; gap:5px; flex-wrap:wrap; }
.action-btn {
    padding:7px 9px;
    border:1px solid var(--border);
    border-radius:6px;
    background:#fff;
    color:#07539b;
    font-size:10px;
    font-weight:bold;
    cursor:pointer;
}
.action-btn.approve { background:#07965e; color:#fff; border-color:#07965e; }
.action-btn.reject { color:#bd3541; border-color:#f1d2d5; }
.empty-state { text-align:center; padding:28px 12px; color:#7188a3; font-size:12px; }
.footer {
    margin-top:auto;
    padding:14px 25px;
    text-align:center;
    color:#fff;
    background:#07539b;
    border-top:2px solid #168b50;
    font-size:11px;
    line-height:1.8;
}
.footer p { margin-top:3px; color:#d7eaff; }
.modal-backdrop {
    position:fixed;
    inset:0;
    z-index:20;
    display:none;
    align-items:center;
    justify-content:center;
    padding:16px;
    background:rgba(4,35,65,.58);
}
.modal-backdrop.show { display:flex; }
.modal {
    width:min(100%,850px);
    max-height:92vh;
    overflow-y:auto;
    padding:21px;
    background:#fff;
    border-radius:12px;
    box-shadow:0 15px 45px rgba(0,0,0,.2);
}
.modal-header { display:flex; justify-content:space-between; align-items:center; margin-bottom:16px; }
.modal-header h3 { color:#084783; font-size:19px; }
.close-btn { width:32px; height:32px; border:0; border-radius:7px; background:#edf6fb; color:#07539b; font-size:20px; cursor:pointer; }
.section-title { margin:17px 0 9px; padding-bottom:7px; border-bottom:1px solid var(--border); color:#07539b; font-size:13px; }
.detail-grid { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:10px; }
.detail-item { padding:11px; background:#edf6fb; border:1px solid var(--border); border-radius:7px; }
.detail-item.full { grid-column:1/-1; }
.detail-item span { display:block; margin-bottom:5px; color:#607b9d; font-size:10px; font-weight:bold; }
.detail-item strong { display:block; color:#123b68; font-size:12px; line-height:1.5; overflow-wrap:anywhere; font-weight:normal; }
.verification-grid { display:grid; grid-template-columns:1fr 1fr; gap:12px; }
.verification-card { padding:12px; border:1px solid var(--border); border-radius:8px; background:#fbfdff; }
.verification-card h4 { margin-bottom:8px; color:#084783; font-size:12px; }
.image-placeholder {
    height:175px;
    display:grid;
    place-items:center;
    border:1px dashed #9dbbd2;
    border-radius:7px;
    background:#edf6fb;
    color:#607b9d;
    text-align:center;
    font-size:12px;
    padding:12px;
}
.image-placeholder b { display:block; font-size:28px; margin-bottom:8px; color:#07539b; }
.image-placeholder img { max-width:100%; max-height:100%; object-fit:contain; border-radius:5px; }
.verification-note { margin-top:8px; color:#607b9d; font-size:10px; line-height:1.5; }
.modal-actions { display:flex; justify-content:flex-end; gap:8px; flex-wrap:wrap; margin-top:18px; }
.btn { padding:10px 14px; border:0; border-radius:8px; background:#07965e; color:#fff; font-size:11px; font-weight:bold; cursor:pointer; }
.btn-light { background:#edf6fb; color:#07539b; border:1px solid var(--border); }
.btn-danger { background:#c83f4b; }
@media(max-width:1100px) {
    .layout { grid-template-columns:210px minmax(0,1fr); }
    .stats { grid-template-columns:repeat(2,minmax(0,1fr)); }
}
@media(max-width:680px) {
    body { background-attachment:scroll; }
    .header { padding:9px 12px; }
    .logo { width:45px; height:45px; }
    .brand h1 { font-size:18px; }
    .brand p { font-size:9px; }
    .admin-account>div:last-child { display:none; }
    .layout { display:flex; flex-direction:column; }
    .sidebar { padding:15px 10px; }
    .menu { grid-template-columns:repeat(2,minmax(0,1fr)); }
    .menu-item { font-size:10px; }
    .content { padding:17px 12px; }
    .page-heading h2 { font-size:26px; }
    .stats { gap:9px; }
    .stat-card { padding:11px 9px; }
    .stat-icon { width:32px; height:32px; }
    .panel { padding:13px 10px; }
    .detail-grid,.verification-grid { grid-template-columns:1fr; }
    .detail-item.full { grid-column:auto; }
    .modal { padding:15px; }
}
@media(max-width:360px) {
    .menu { grid-template-columns:1fr; }
    .stat-card { display:block; }
}
</style>
</head>

<body>
<div class="page">

<header class="header">
    <img src="Logo.png" alt="Bayanihan Hub Logo" class="logo">
    <div class="brand">
        <h1>Bayanihan Hub</h1>
        <p>Community Volunteer and Assistance Coordination System</p>
    </div>
    <div class="admin-account">
        <div class="avatar"><?php echo htmlspecialchars($adminAvatar, ENT_QUOTES, 'UTF-8'); ?></div>
        <div>
            <strong><?php echo htmlspecialchars($adminName, ENT_QUOTES, 'UTF-8'); ?></strong>
            <small>System Admin</small>
        </div>
    </div>
</header>

<div class="layout">

<aside class="sidebar">
    <h2>Admin Dashboard</h2>
    <p class="sidebar-description">Manage community assistance and volunteer coordination.</p>
    <div class="menu-heading">MAIN MENU</div>
    <nav class="menu" aria-label="Admin navigation">
        <a class="menu-item" href="admindashboard.php" aria-current="page"><span class="menu-icon">⌂</span><span>Admin Dashboard</span></a>
        <a class="menu-item active" href="user_management.php"><span class="menu-icon">◈</span><span>User Management</span></a>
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
        <h2>User Management</h2>
        <p>Review new user registrations, verify submitted identity information, and approve qualified users who apply to become community volunteers.</p>
    </div>

    <?php if ($flashMessage !== ''): ?>
        <div class="notice <?php echo $flashType === 'error' ? 'flash-err' : 'flash-ok'; ?>">
            <?php echo htmlspecialchars($flashMessage, ENT_QUOTES, 'UTF-8'); ?>
        </div>
    <?php endif; ?>

    <section class="stats">
        <article class="stat-card">
            <div class="stat-icon">♙</div>
            <div class="stat-info"><h3>Registered Users</h3><div class="stat-number" id="totalUsers">0</div></div>
        </article>
        <article class="stat-card">
            <div class="stat-icon">◷</div>
            <div class="stat-info"><h3>Pending Registrations</h3><div class="stat-number" id="pendingCount">0</div></div>
        </article>
        <article class="stat-card">
            <div class="stat-icon">✚</div>
            <div class="stat-info"><h3>Volunteer Applicants</h3><div class="stat-number" id="applicantCount">0</div></div>
        </article>
        <article class="stat-card">
            <div class="stat-icon">✓</div>
            <div class="stat-info"><h3>Approved Volunteers</h3><div class="stat-number" id="volunteerCount">0</div></div>
        </article>
    </section>

    <section class="panel">
        <div class="panel-top">
            <h3>Manage User Accounts</h3>
            <p class="panel-description">Review registrations and volunteer applications.</p>
        </div>

        <div class="notice">
            <strong>Admin account restriction:</strong>
            This page does not provide an option to add or register another administrator. Only one administrator account is allowed.
        </div>

        <div class="tabs">
            <button class="tab active" data-tab="pending" onclick="switchTab('pending')">Pending User Accounts <span class="tab-count" id="pendingTabCount">0</span></button>
            <button class="tab" data-tab="approved" onclick="switchTab('approved')">Approved Users <span class="tab-count" id="approvedTabCount">0</span></button>
            <button class="tab" data-tab="applications" onclick="switchTab('applications')">Volunteer Applications <span class="tab-count" id="applicationTabCount">0</span></button>
            <button class="tab" data-tab="volunteers" onclick="switchTab('volunteers')">Approved Volunteers <span class="tab-count" id="volunteerTabCount">0</span></button>
        </div>

        <div class="toolbar">
            <div class="search-wrap">
                <span class="search-icon">⌕</span>
                <input type="search" id="searchInput" placeholder="Search name, email, or user ID..." oninput="renderTable()">
            </div>
            <select id="statusFilter" onchange="renderTable()">
                <option value="">All Statuses</option>
                <option value="Pending Review">Pending Review</option>
                <option value="Approved">Approved</option>
                <option value="Rejected">Rejected</option>
            </select>
        </div>

        <div class="table-scroll">
            <table>
                <thead id="tableHead"></thead>
                <tbody id="tableBody"></tbody>
            </table>
            <div class="empty-state" id="emptyState" hidden>No records found. Try changing your search or filter.</div>
        </div>
    </section>

</main>
</div>

<form method="POST" action="user_management.php" id="adminActionForm" style="display:none;">
    <input type="hidden" name="action" id="formAction">
    <input type="hidden" name="target_user_id" id="formTargetUserId">
    <input type="hidden" name="reason" id="formReason">
</form>

<footer class="footer">
    <strong>Bayanihan Hub: Community Volunteer and Assistance Coordination System</strong>
    <p>Together in service, united in helping the community.</p>
    <p>&copy; <?php echo date("Y"); ?> Bayanihan Hub. All rights reserved.</p>
</footer>

</div>

<div class="modal-backdrop" id="detailsModal" role="dialog" aria-modal="true">
    <div class="modal">
        <div class="modal-header">
            <h3 id="detailsTitle">Registration Details</h3>
            <button class="close-btn" onclick="closeDetails()">&times;</button>
        </div>
        <div id="detailsContent"></div>
        <div class="modal-actions" id="detailsActions">
            <button class="btn btn-light" onclick="closeDetails()">Close</button>
        </div>
    </div>
</div>

<script>
let activeTab = "pending";
const users = <?php echo json_encode($usersData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
const applications = <?php echo json_encode($appsData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

function esc(value) {
    return String(value ?? "—").replace(/[&<>"']/g, char => ({
        "&":"&amp;",
        "<":"&lt;",
        ">":"&gt;",
        '"':"&quot;",
        "'":"&#39;"
    }[char]));
}

function userByDbId(dbId) {
    return users.find(user => Number(user.db_id) === Number(dbId));
}

function submitAdminAction(action, dbId, reason = "") {
    document.getElementById("formAction").value = action;
    document.getElementById("formTargetUserId").value = dbId;
    document.getElementById("formReason").value = reason;
    document.getElementById("adminActionForm").submit();
}

function switchTab(tab) {
    activeTab = tab;
    document.querySelectorAll(".tab").forEach(button => {
        button.classList.toggle("active", button.dataset.tab === tab);
    });
    document.getElementById("searchInput").value = "";
    document.getElementById("statusFilter").value = "";
    renderTable();
}

function renderCounts() {
    const pending = users.filter(u => u.status === "Pending Review").length;
    const approved = users.filter(u => u.status === "Approved").length;
    const pendingApps = applications.filter(a => a.status === "Pending Review").length;
    const volunteers = applications.filter(a => a.status === "Approved").length;

    document.getElementById("totalUsers").textContent = users.length;
    document.getElementById("pendingCount").textContent = pending;
    document.getElementById("applicantCount").textContent = pendingApps;
    document.getElementById("volunteerCount").textContent = volunteers;

    document.getElementById("pendingTabCount").textContent = pending;
    document.getElementById("approvedTabCount").textContent = approved;
    document.getElementById("applicationTabCount").textContent = pendingApps;
    document.getElementById("volunteerTabCount").textContent = volunteers;
}

function renderTable() {
    renderCounts();

    const query = document.getElementById("searchInput").value.trim().toLowerCase();
    const filter = document.getElementById("statusFilter").value;

    let rows = [];
    let head = "";

    if (activeTab === "pending") {
        head = `<tr><th>User ID</th><th>Applicant</th><th>Contact Details</th><th>Registration Date</th><th>Email Verification</th><th>Identity Review</th><th>Actions</th></tr>`;
        rows = users.filter(u => u.status === "Pending Review").map(u => ({
            u,
            search: `${u.id} ${u.first} ${u.last} ${u.email} ${u.phone}`,
            status: u.status
        }));
    } else if (activeTab === "approved") {
        head = `<tr><th>User ID</th><th>Full Name</th><th>Email / Contact</th><th>Account Status</th><th>Volunteer Application</th><th>Actions</th></tr>`;
        rows = users.filter(u => u.status === "Approved").map(u => ({
            u,
            search: `${u.id} ${u.first} ${u.last} ${u.email}`,
            status: u.status
        }));
    } else if (activeTab === "applications") {
        head = `<tr><th>User ID</th><th>Applicant</th><th>Volunteer Skills</th><th>Availability</th><th>Submitted</th><th>Status</th><th>Actions</th></tr>`;
        rows = applications.filter(a => a.status === "Pending Review").map(a => ({
            a,
            u: userByDbId(a.db_user_id),
            search: `${a.userId} ${a.skills}`,
            status: a.status
        })).filter(x => !!x.u);
    } else {
        head = `<tr><th>User ID</th><th>Volunteer Name</th><th>Contact Details</th><th>Skills</th><th>Availability</th><th>Participation Status</th><th>Actions</th></tr>`;
        rows = applications.filter(a => a.status === "Approved").map(a => ({
            a,
            u: userByDbId(a.db_user_id),
            search: `${a.userId} ${a.skills}`,
            status: "Approved"
        })).filter(x => !!x.u);
    }

    rows = rows.filter(x =>
        (!query || x.search.toLowerCase().includes(query)) &&
        (!filter || x.status === filter)
    );

    document.getElementById("tableHead").innerHTML = head;

    document.getElementById("tableBody").innerHTML = rows.map(x => {
        if (activeTab === "pending") {
            const u = x.u;
            return `<tr>
                <td>${esc(u.id)}</td>
                <td><span class="user-name">${esc(u.first)} ${esc(u.last)}</span><span class="user-email">${esc(u.email)}</span></td>
                <td>${esc(u.phone)}</td>
                <td>${esc(u.date)}</td>
                <td><span class="pill approved">${esc(u.emailVerified)}</span></td>
                <td><span class="pill pending">Needs review</span></td>
                <td><div class="actions">
                    <button class="action-btn" onclick="viewRegistration(${u.db_id})">Review Details</button>
                    <button class="action-btn approve" onclick="approveUser(${u.db_id})">Approve</button>
                    <button class="action-btn reject" onclick="rejectUser(${u.db_id})">Reject</button>
                </div></td>
            </tr>`;
        }
        if (activeTab === "approved") {
            const u = x.u;
            const app = applications.find(a => a.db_user_id === u.db_id);
            return `<tr>
                <td>${esc(u.id)}</td>
                <td><span class="user-name">${esc(u.first)} ${esc(u.last)}</span></td>
                <td>${esc(u.email)}<span class="user-email">${esc(u.phone)}</span></td>
                <td><span class="pill approved">Approved</span></td>
                <td>${app ? esc(app.status) : "Not applied"}</td>
                <td><button class="action-btn" onclick="viewRegistration(${u.db_id})">View Details</button></td>
            </tr>`;
        }
        if (activeTab === "applications") {
            const a = x.a, u = x.u;
            return `<tr>
                <td>${esc(u.id)}</td>
                <td><span class="user-name">${esc(u.first)} ${esc(u.last)}</span><span class="user-email">${esc(u.email)}</span></td>
                <td>${esc(a.skills)}</td>
                <td>${esc(a.availability)}</td>
                <td>${esc(a.submitted)}</td>
                <td><span class="pill pending">Pending Review</span></td>
                <td><div class="actions">
                    <button class="action-btn" onclick="viewApplication(${u.db_id})">Review</button>
                    <button class="action-btn approve" onclick="approveApplication(${u.db_id})">Approve</button>
                    <button class="action-btn reject" onclick="rejectApplication(${u.db_id})">Reject</button>
                </div></td>
            </tr>`;
        }
        const a = x.a, u = x.u;
        return `<tr>
            <td>${esc(u.id)}</td>
            <td><span class="user-name">${esc(u.first)} ${esc(u.last)}</span></td>
            <td>${esc(u.email)}<span class="user-email">${esc(u.phone)}</span></td>
            <td>${esc(a.skills)}</td>
            <td>${esc(a.availability)}</td>
            <td>${esc(u.participation)}</td>
            <td><button class="action-btn" onclick="viewApplication(${u.db_id})">View Profile</button></td>
        </tr>`;
    }).join("");

    document.getElementById("emptyState").hidden = rows.length !== 0;
}

function field(label, value, full = false) {
    return `<div class="detail-item ${full ? "full" : ""}"><span>${esc(label)}</span><strong>${esc(value || "Not provided")}</strong></div>`;
}

function openDetails(title, html, actions) {
    document.getElementById("detailsTitle").textContent = title;
    document.getElementById("detailsContent").innerHTML = html;
    document.getElementById("detailsActions").innerHTML = actions;
    document.getElementById("detailsModal").classList.add("show");
}

function viewRegistration(dbId) {
    const u = userByDbId(dbId);
    if (!u) return;

    const html = `
    <div class="section-title">Personal Information</div>
    <div class="detail-grid">
        ${field("User ID",u.id)} ${field("Registration Date",u.date)}
        ${field("Full Name",(u.first+" "+u.last).trim())} ${field("Date of Birth",u.dob)}
        ${field("Gender",u.gender)} ${field("Email Address",u.email)}
        ${field("Contact Number",u.phone)} ${field("Complete Address",u.address,true)}
    </div>
    <div class="section-title">Emergency Contact</div>
    <div class="detail-grid">
        ${field("Contact Person",u.emergencyName)} ${field("Emergency Contact Number",u.emergencyPhone)}
    </div>
    <div class="section-title">Face and Identity Verification</div>
    <div class="verification-grid">
        <div class="verification-card">
            <h4>Face Image / Selfie</h4>
            <div class="image-placeholder">${u.faceImage ? `<img src="verification_image.php?user_id=${Number(u.db_id)}&type=face" alt="Submitted selfie" loading="lazy">` : 'No selfie uploaded'}</div>
            <p class="verification-note">${esc(u.faceResult)}</p>
        </div>
        <div class="verification-card">
            <h4>Submitted Valid ID</h4>
            <div class="image-placeholder">${u.idImage ? `<img src="verification_image.php?user_id=${Number(u.db_id)}&type=id" alt="Submitted valid ID" loading="lazy">` : 'No valid ID uploaded'}</div>
            <p class="verification-note">${esc(u.idType)} · ${esc(u.idNumber)}<br>${esc(u.matchResult)}</p>
        </div>
    </div>
    <div class="section-title">Account Review</div>
    <div class="detail-grid">
        ${field("Email Verification",u.emailVerified)} ${field("Registration Status",u.status)}
    </div>`;

    const actions = `
        <button class="btn btn-light" onclick="closeDetails()">Close</button>
        ${u.status === "Pending Review" ? `
            <button class="btn btn-danger" onclick="rejectUser(${u.db_id})">Reject Registration</button>
            <button class="btn" onclick="approveUser(${u.db_id})">Approve Registration</button>
        ` : ""}
    `;
    openDetails("User Registration Review", html, actions);
}

function viewApplication(dbId) {
    const a = applications.find(x => x.db_user_id === Number(dbId));
    const u = userByDbId(dbId);
    if (!a || !u) return;

    const html = `
    <div class="section-title">Applicant Information</div>
    <div class="detail-grid">
        ${field("User ID",u.id)} ${field("Full Name",(u.first+" "+u.last).trim())}
        ${field("Email Address",u.email)} ${field("Contact Number",u.phone)}
        ${field("Home Address",u.address,true)}
    </div>
    <div class="section-title">Volunteer Application Details</div>
    <div class="detail-grid">
        ${field("Volunteer Skills",a.skills,true)} ${field("Availability",a.availability,true)}
        ${field("Previous Experience",a.experience,true)} ${field("Reason for Volunteering",a.reason,true)}
        ${field("Submitted Requirements",a.requirements,true)} ${field("Application Date",a.submitted)}
        ${field("Application Status",a.status)}
    </div>`;

    const actions = `
        <button class="btn btn-light" onclick="closeDetails()">Close</button>
        ${a.status === "Pending Review" ? `
            <button class="btn btn-danger" onclick="rejectApplication(${u.db_id})">Reject Application</button>
            <button class="btn" onclick="approveApplication(${u.db_id})">Approve Volunteer</button>
        ` : ""}
    `;
    openDetails("Volunteer Application Review", html, actions);
}

function closeDetails() {
    document.getElementById("detailsModal").classList.remove("show");
}

function approveUser(dbId) {
    if (!confirm("Approve this user registration?")) return;
    submitAdminAction("approve_user", dbId);
}

function rejectUser(dbId) {
    const reason = prompt("Enter the reason for rejecting this registration:");
    if (reason === null) return;
    if (!reason.trim()) { alert("Please provide a rejection reason."); return; }
    submitAdminAction("reject_user", dbId, reason.trim());
}

function approveApplication(dbId) {
    if (!confirm("Approve this volunteer application?")) return;
    submitAdminAction("approve_application", dbId);
}

function rejectApplication(dbId) {
    const reason = prompt("Enter the reason for rejecting this volunteer application:");
    if (reason === null) return;
    if (!reason.trim()) { alert("Please provide a rejection reason."); return; }
    submitAdminAction("reject_application", dbId, reason.trim());
}

document.getElementById("detailsModal").addEventListener("click", function(event) {
    if (event.target === this) closeDetails();
});
document.addEventListener("keydown", function(event) {
    if (event.key === "Escape") closeDetails();
});

renderTable();
</script>

</body>
</html>