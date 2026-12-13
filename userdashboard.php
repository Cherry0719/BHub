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
$membershipExpiration = null;
$requests = [];
$activities = [];
$assignments = [];
$completed = [];
$attendance = ['present' => 0, 'absent' => 0];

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
        $membershipExpiration = $uRow['membership_expiration'] ?? null;
    }

    $rStmt = $pdo->prepare("
        SELECT request_code, category, DATE(submitted_at) AS req_date, status
        FROM assistance_requests
        WHERE user_id = :uid
        ORDER BY submitted_at DESC, id DESC
        LIMIT 10
    ");
    $rStmt->execute([':uid' => $userId]);
    foreach ($rStmt->fetchAll() as $r) {
        $requests[] = [
            'id'     => $r['request_code'],
            'type'   => $r['category'],
            'date'   => $r['req_date'],
            'status' => $r['status'],
        ];
    }

    $aStmt = $pdo->query("
        SELECT title, activity_date, activity_time, location
        FROM community_activities
        WHERE status IN ('Planned', 'Ongoing')
        ORDER BY activity_date ASC, id ASC
        LIMIT 10
    ");
    foreach ($aStmt->fetchAll() as $act) {
        $activities[] = [
            'name'     => $act['title'],
            'date'     => $act['activity_date'],
            'time'     => $act['activity_time'] ?: 'TBA',
            'location' => $act['location'],
        ];
    }

    $isVolunteer = strtolower(trim((string) $volunteerStatus)) === 'approved';

    if ($isVolunteer) {
        $asgStmt = $pdo->prepare("
            SELECT ca.title, ca.activity_date, ca.activity_time, ca.location, aa.status
            FROM activity_assignments aa
            INNER JOIN community_activities ca ON ca.id = aa.activity_id
            WHERE aa.volunteer_id = :uid
            ORDER BY ca.activity_date ASC, aa.id ASC
        ");
        $asgStmt->execute([':uid' => $userId]);
        foreach ($asgStmt->fetchAll() as $asg) {
            if (strtolower(trim((string) ($asg['status'] ?? ''))) === 'completed') {
                $completed[] = [
                    'name'     => $asg['title'],
                    'date'     => $asg['activity_date'],
                    'location' => $asg['location'],
                ];
            } else {
                $assignments[] = [
                    'name'     => $asg['title'],
                    'date'     => $asg['activity_date'],
                    'time'     => $asg['activity_time'] ?: 'TBA',
                    'location' => $asg['location'],
                    'status'   => $asg['status'] ?: 'Upcoming',
                ];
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
            $stLower = strtolower(trim((string) ($attRow['status'] ?? '')));
            if ($stLower === 'present') {
                $attendance['present'] = (int) $attRow['cnt'];
            } elseif ($stLower === 'absent') {
                $attendance['absent'] = (int) $attRow['cnt'];
            }
        }
    }
} catch (PDOException $e) {
    error_log('User dashboard error: ' . $e->getMessage());
}

$formattedExpiration = 'Not Applicable';
if (!empty($membershipExpiration)) {
    $expTs = strtotime((string) $membershipExpiration);
    if ($expTs !== false) {
        $formattedExpiration = date('F j, Y', $expTs);
    }
}

$dashboardData = [
    'isVolunteer'          => strtolower(trim((string) $volunteerStatus)) === 'approved',
    'volunteerStatus'      => $volunteerStatus,
    'membershipExpiration' => $formattedExpiration,
    'requests'             => $requests,
    'activities'           => $activities,
    'assignments'          => $assignments,
    'completed'            => $completed,
    'attendance'           => $attendance,
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>User Dashboard | Bayanihan Hub</title>

    <style>
        :root {
            --blue: #07539b;
            --navy: #073b70;
            --green: #168b50;
            --text: #123b68;
            --muted: #607b9d;
            --border: #d9eaf4;
        }

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            min-height: 100vh;
            font-family: Arial, Helvetica, sans-serif;
            color: var(--text);
            background: #effafa url("Background.png") center/cover fixed;
        }

        .page {
            min-height: 100vh;
            display: flex;
            flex-direction: column;
            background: rgba(242, 252, 251, 0.78);
        }

        /* HEADER */
        .header {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 8px 25px;
            color: white;
            background: linear-gradient(110deg, #07539b, #084783);
            border-bottom: 2px solid var(--green);
        }

        .logo {
            width: 58px;
            height: 58px;
            object-fit: contain;
            flex-shrink: 0;
        }

        .brand h1 {
            font-size: 24px;
            line-height: 1.3;
        }

        .brand p {
            color: #e0efff;
            font-size: 12px;
            line-height: 1.5;
        }

        .user-account {
            display: flex;
            align-items: center;
            gap: 9px;
            margin-left: auto;
            color: white;
        }

        .avatar {
            width: 38px;
            height: 38px;
            display: grid;
            place-items: center;
            border-radius: 50%;
            background: #d9edff;
            color: var(--blue);
            font-weight: bold;
            font-size: 18px;
        }

        .user-account strong {
            display: block;
            font-size: 12px;
        }

        .user-account small {
            display: block;
            margin-top: 3px;
            color: #d8e9fa;
            font-size: 10px;
        }

        /* MAIN LAYOUT */
        .layout {
            display: grid;
            grid-template-columns: 235px minmax(0, 1fr);
            gap: 0;
            flex: 1;
            width: 100%;
            max-width: 1600px;
            margin: 0 auto;
        }

        /* SIDEBAR */
        .sidebar {
            padding: 24px 12px;
            color: white;
            background: linear-gradient(160deg, #084783, #073b70);
        }

        .sidebar h2 {
            margin: 0 10px 8px;
            font-size: 21px;
        }

        .sidebar-description {
            margin: 0 10px 20px;
            color: #c8e3fa;
            font-size: 12px;
            line-height: 1.6;
        }

        .menu-heading {
            padding: 13px 10px 10px;
            margin-bottom: 8px;
            border-top: 1px solid rgba(255,255,255,.2);
            color: #a8d6ef;
            font-size: 11px;
            font-weight: bold;
        }

        .menu {
            display: grid;
            gap: 4px;
        }

        .menu-item {
            display: flex;
            align-items: center;
            gap: 10px;
            min-height: 42px;
            padding: 9px 10px;
            border-radius: 9px;
            color: white;
            font-size: 12px;
            line-height: 1.5;
            overflow-wrap: anywhere;
            text-decoration: none;
        }

        .menu-item:hover {
            background: rgba(255,255,255,.12);
        }

        .menu-item.active {
            background: #079c68;
            font-weight: bold;
        }

        .menu-item[hidden] {
            display: none !important;
        }

        .menu-icon {
            width: 28px;
            height: 28px;
            flex: 0 0 28px;
            display: grid;
            place-items: center;
            border-radius: 7px;
            background: rgba(255,255,255,.13);
            font-size: 17px;
        }

        .logout-item {
            margin-top: 25px;
            padding-top: 15px;
            border-top: 1px solid rgba(255,255,255,.2);
        }

        /* CONTENT */
        .content {
            min-width: 0;
            padding: 22px 25px;
        }

        .welcome {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
            padding: 23px 30px;
            margin-bottom: 19px;
            border-radius: 10px;
            color: white;
            background: linear-gradient(110deg, #0872bd, #079b78, #2ab77d);
        }

        .welcome h3 {
            margin-bottom: 8px;
            font-size: 25px;
        }

        .welcome p {
            max-width: 650px;
            color: #f0fffa;
            font-size: 13px;
            line-height: 1.7;
        }

        .welcome-logo {
            width: 110px;
            height: 110px;
            object-fit: contain;
            flex-shrink: 0;
            opacity: .82;
            filter: brightness(0) invert(1);
        }

        .stats {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 13px;
            margin-bottom: 19px;
        }

        .stat-card {
            min-width: 0;
            display: flex;
            align-items: flex-start;
            gap: 12px;
            padding: 16px 14px;
            background: rgba(255,255,255,.96);
            border: 1px solid var(--border);
            border-radius: 10px;
            box-shadow: 0 3px 12px rgba(10, 65, 100, .04);
        }

        .stat-icon {
            width: 48px;
            height: 48px;
            flex: 0 0 48px;
            display: grid;
            place-items: center;
            border-radius: 50%;
            background: #d9edff;
            color: #0872bd;
            font-size: 23px;
        }

        .stat-card:nth-child(2) .stat-icon {
            background: #fff0bd;
            color: #b77900;
        }

        .stat-card:nth-child(3) .stat-icon {
            background: #d7f7e4;
            color: #07965e;
        }

        .stat-card:nth-child(4) .stat-icon {
            background: #c9f6f5;
            color: #078b9a;
        }

        .stat-info {
            min-width: 0;
        }

        .stat-info h3 {
            margin: 8px 0 10px;
            color: #084783;
            font-size: 13px;
            line-height: 1.4;
        }

        .stat-number {
            margin-bottom: 15px;
            color: #084783;
            font-size: 23px;
            font-weight: bold;
        }

        .stat-info p {
            color: #607b9d;
            font-size: 10px;
            line-height: 1.5;
        }

        .details-grid {
            display: grid;
            grid-template-columns: minmax(0, 1.35fr) minmax(0, 1fr);
            gap: 16px;
        }

        .table-scroll {
            width: 100%;
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            text-align: left;
        }

        th {
            padding: 11px 9px;
            background: #edf6fb;
            color: #084783;
            font-size: 11px;
        }

        td {
            padding: 13px 9px;
            border-bottom: 1px solid #e5eff5;
            color: #244d78;
            font-size: 11px;
        }

        tbody tr:last-child td {
            border-bottom: none;
        }

        .footer {
            margin-top: auto;
            padding: 14px 25px;
            text-align: center;
            color: white;
            background: #07539b;
            border-top: 2px solid #168b50;
            font-size: 11px;
            line-height: 1.8;
        }

        .footer strong {
            font-size: 12px;
        }

        .footer p {
            margin-top: 3px;
            color: #d7eaff;
        }

        .role-toolbar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            padding: 13px 16px;
            margin-bottom: 16px;
            background: rgba(255,255,255,.96);
            border: 1px solid var(--border);
            border-radius: 10px;
        }

        .role-toolbar strong {
            display: block;
            color: #084783;
            font-size: 13px;
        }

        .role-toolbar p {
            margin-top: 4px;
            color: var(--muted);
            font-size: 11px;
        }

        .role-panel {
            min-width: 0;
            padding: 17px;
            background: rgba(255,255,255,.96);
            border: 1px solid var(--border);
            border-radius: 10px;
        }

        .role-panel h3 {
            margin-bottom: 6px;
            color: #084783;
            font-size: 17px;
        }

        .role-panel .panel-description {
            margin-bottom: 14px;
            color: #607b9d;
            font-size: 12px;
            line-height: 1.5;
        }

        .role-list {
            display: grid;
            gap: 10px;
        }

        .role-row {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 12px;
            padding: 12px;
            border: 1px solid #e5eff5;
            border-radius: 8px;
            background: #fbfdff;
        }

        .role-row strong {
            display: block;
            color: #084783;
            font-size: 12px;
            line-height: 1.5;
        }

        .role-row small {
            display: block;
            margin-top: 4px;
            color: #607b9d;
            font-size: 11px;
            line-height: 1.6;
        }

        .role-tag {
            display: inline-block;
            padding: 5px 9px;
            border-radius: 20px;
            background: #d9edff;
            color: #07539b;
            font-size: 10px;
            font-weight: bold;
            white-space: nowrap;
        }

        .role-tag.pending {
            background: #fff0bd;
            color: #a65b00;
        }

        .role-tag.approved,
        .role-tag.active {
            background: #d7f7e4;
            color: #07834d;
        }

        .role-tag.rejected {
            background: #ffe0e2;
            color: #b42332;
        }

        .membership-box {
            padding: 15px;
            border-radius: 9px;
            background: #f1f8fc;
        }

        .membership-box strong {
            color: #084783;
            font-size: 18px;
        }

        .membership-box p {
            margin-top: 7px;
            color: #607b9d;
            font-size: 11px;
            line-height: 1.6;
        }

        .empty-note {
            padding: 16px;
            text-align: center;
            color: #7188a3;
            font-size: 12px;
            border: 1px dashed var(--border);
            border-radius: 8px;
        }

        /* TABLET */
        @media (max-width: 1100px) {
            .layout {
                grid-template-columns: 210px minmax(0, 1fr);
            }

            .content {
                padding: 20px 16px;
            }

            .stats {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .details-grid {
                grid-template-columns: minmax(0, 1fr);
            }

            .welcome-logo {
                width: 85px;
                height: 85px;
            }
        }

        /* MOBILE */
        @media (max-width: 680px) {
            body {
                background-attachment: scroll;
            }

            .header {
                padding: 9px 12px;
                gap: 9px;
            }

            .logo {
                width: 45px;
                height: 45px;
            }

            .brand h1 {
                font-size: 18px;
            }

            .brand p {
                max-width: 250px;
                font-size: 9px;
            }

            .user-account {
                gap: 0;
            }

            .user-account > div:last-child {
                display: none;
            }

            .avatar {
                width: 32px;
                height: 32px;
            }

            .layout {
                display: flex;
                flex-direction: column;
            }

            .sidebar {
                padding: 15px 10px;
            }

            .sidebar h2 {
                font-size: 18px;
            }

            .sidebar-description {
                margin-bottom: 12px;
            }

            .menu-heading {
                padding-top: 10px;
            }

            .menu {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .menu-item {
                min-height: 42px;
                gap: 7px;
                padding: 8px 6px;
                font-size: 10px;
            }

            .menu-icon {
                width: 24px;
                height: 24px;
                flex-basis: 24px;
                font-size: 14px;
            }

            .logout-item {
                margin-top: 8px;
            }

            .content {
                padding: 17px 12px;
            }

            .welcome {
                padding: 20px 16px;
                margin-bottom: 14px;
            }

            .welcome h3 {
                font-size: 20px;
            }

            .welcome p {
                font-size: 12px;
            }

            .welcome-logo {
                display: none;
            }

            .stats {
                gap: 9px;
                margin-bottom: 14px;
            }

            .stat-card {
                gap: 8px;
                padding: 11px 9px;
            }

            .stat-icon {
                width: 32px;
                height: 32px;
                flex-basis: 32px;
                font-size: 16px;
            }

            .stat-info h3 {
                margin: 4px 0 8px;
                font-size: 11px;
            }

            .stat-number {
                margin-bottom: 8px;
                font-size: 21px;
            }

            .stat-info p {
                font-size: 9px;
            }

            .details-grid {
                gap: 12px;
            }

            table {
                min-width: 420px;
            }

            .footer {
                padding: 12px 10px;
                font-size: 10px;
            }

            .footer strong {
                font-size: 11px;
            }

            .role-toolbar {
                align-items: stretch;
                flex-direction: column;
            }

            .role-row {
                flex-direction: column;
            }
        }

        @media (max-width: 360px) {
            .brand h1 {
                font-size: 16px;
            }

            .brand p {
                max-width: 200px;
                font-size: 8px;
            }

            .menu {
                grid-template-columns: 1fr;
            }

            .menu-item {
                font-size: 12px;
            }

            .stat-card {
                display: block;
            }

            .stat-info h3 {
                margin-top: 8px;
            }
        }
    </style>
</head>

<body>
<div class="page">

    <!-- HEADER -->
    <header class="header">
        <img src="Logo.png" alt="Bayanihan Hub Logo" class="logo">

        <div class="brand">
            <h1>Bayanihan Hub</h1>
            <p>Community Volunteer and Assistance Coordination System</p>
        </div>

        <div class="user-account">
            <div class="avatar"><?php echo htmlspecialchars($userAvatar, ENT_QUOTES, 'UTF-8'); ?></div>
            <div>
                <strong><?php echo htmlspecialchars($userName, ENT_QUOTES, 'UTF-8'); ?></strong>
                <small><?php echo $dashboardData['isVolunteer'] ? 'Approved Volunteer' : 'Community Member'; ?></small>
            </div>
        </div>
    </header>

    <!-- SIDEBAR AND MAIN CONTENT -->
    <div class="layout">

        <aside class="sidebar">
            <h2>User Dashboard</h2>

            <p class="sidebar-description">
                Access community services and participate in volunteer activities
                using one account.
            </p>

            <div class="menu-heading">MAIN MENU</div>

            <nav class="menu" aria-label="User navigation">
                <a class="menu-item active" href="userdashboard.php" aria-current="page"><span class="menu-icon">⌂</span><span>Dashboard</span></a>
                <a class="menu-item" href="request_assistance.php"><span class="menu-icon">✚</span><span>Request Assistance</span></a>
                <a class="menu-item" href="my_requests.php"><span class="menu-icon">▤</span><span>My Requests</span></a>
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

        <!-- DASHBOARD CONTENT -->
        <main class="content">

            <!-- WELCOME BANNER -->
            <section class="welcome">
                <div>
                    <h3>Welcome to Bayanihan Hub, <?php echo htmlspecialchars($userName, ENT_QUOTES, 'UTF-8'); ?>!</h3>
                    <p>
                        Access community assistance, explore upcoming activities,
                        manage your volunteer assignments, and keep track of your
                        participation — all with one account.
                    </p>
                </div>

                <img src="Logo.png" alt="" class="welcome-logo">
            </section>

            <section class="role-toolbar">
                <div>
                    <strong id="accountRoleTitle">Resident Account</strong>
                    <p id="accountRoleDescription">Your resident services are available below. Volunteer features will appear here once your application is approved.</p>
                </div>
                <span class="role-tag" id="membershipBadge">Resident</span>
            </section>

            <section class="stats" id="summaryCards"></section>
            <section class="details-grid" id="roleDashboardContent"></section>

        </main>
    </div>

    <!-- FOOTER -->
    <footer class="footer">
        <strong>
            Bayanihan Hub: Community Volunteer and Assistance Coordination System
        </strong>

        <p>Together in service, united in helping the community.</p>

        <p>
            &copy; <?php echo date("Y"); ?> Bayanihan Hub. All rights reserved.
        </p>
    </footer>

</div>

<script>
const dashboardData = <?php echo json_encode($dashboardData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

function safeText(value){
    return String(value ?? '').replace(/[&<>"']/g, ch => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[ch]));
}

function statusBadgeClass(statusText){
    const s = String(statusText ?? '').toLowerCase();
    if (s.includes('pending') || s.includes('review')) return 'pending';
    if (s.includes('approved') || s.includes('completed') || s.includes('active')) return 'approved';
    if (s.includes('rejected') || s.includes('declined') || s.includes('cancelled')) return 'rejected';
    return '';
}

function renderUserDashboard(){
    const volunteerStatus = dashboardData.volunteerStatus || 'Not Applied';
    const volStatusLower = String(volunteerStatus).toLowerCase();
    const isVolunteer = !!dashboardData.isVolunteer;
    const cards = document.getElementById('summaryCards');
    const content = document.getElementById('roleDashboardContent');
    const pending = (dashboardData.requests || []).filter(r => ['pending','under review'].includes(String(r.status ?? '').toLowerCase())).length;

    document.getElementById('accountRoleTitle').textContent = isVolunteer ? 'Resident + Volunteer Account' : 'Resident Account';
    document.getElementById('accountRoleDescription').textContent = isVolunteer
        ? 'Your resident services remain available, together with your volunteer assignments, attendance, participation, and membership details.'
        : 'Your resident services are available below. Volunteer features will appear here once your application is approved.';
    document.getElementById('membershipBadge').textContent = isVolunteer ? 'Volunteer Approved' : 'Resident';

    cards.innerHTML = `
        <article class="stat-card"><div class="stat-icon">▤</div><div class="stat-info"><h3>Submitted Requests</h3><div class="stat-number">${(dashboardData.requests || []).length}</div><p>Your assistance requests</p></div></article>
        <article class="stat-card"><div class="stat-icon">◷</div><div class="stat-info"><h3>Pending Requests</h3><div class="stat-number">${pending}</div><p>Awaiting a decision</p></div></article>
        <article class="stat-card"><div class="stat-icon">♧</div><div class="stat-info"><h3>Available Activities</h3><div class="stat-number">${(dashboardData.activities || []).length}</div><p>Community activities to join</p></div></article>
        ${isVolunteer ? `<article class="stat-card"><div class="stat-icon">✓</div><div class="stat-info"><h3>Upcoming Assignments</h3><div class="stat-number">${(dashboardData.assignments || []).length}</div><p>Scheduled volunteer tasks</p></div></article>` : ''}`;

    const requestsHtml = (dashboardData.requests || []).length
        ? `<table><thead><tr><th>Request ID</th><th>Request Type</th><th>Date Submitted</th><th>Status</th></tr></thead><tbody>
            ${dashboardData.requests.map(r=>`<tr><td>${safeText(r.id)}</td><td>${safeText(r.type)}</td><td>${safeText(r.date)}</td><td><span class="role-tag ${statusBadgeClass(r.status)}">${safeText(r.status)}</span></td></tr>`).join('')}
           </tbody></table>`
        : `<div class="empty-note">No assistance requests submitted yet.</div>`;

    const activitiesHtml = (dashboardData.activities || []).length
        ? (dashboardData.activities.map(a=>`<div class="role-row"><div><strong>${safeText(a.name)}</strong><small>${safeText(a.date)} · ${safeText(a.time)}<br>Location: ${safeText(a.location)}</small></div><span class="role-tag active">Available</span></div>`).join(''))
        : `<div class="empty-note">No upcoming community activities available right now.</div>`;

    const attPresent = Number(dashboardData.attendance?.present ?? 0);
    const attAbsent = Number(dashboardData.attendance?.absent ?? 0);

    content.innerHTML = `
        <section class="role-panel">
            <h3>My Assistance Requests</h3><p class="panel-description">Your submitted assistance requests and their current statuses.</p>
            <div class="table-scroll">${requestsHtml}</div>
        </section>
        <section class="role-panel">
            <h3>Available Community Activities</h3><p class="panel-description">Community activities available to residents.</p>
            <div class="role-list">${activitiesHtml}</div>
        </section>
        ${!isVolunteer ? `
        <section class="role-panel">
            <h3>Volunteer Application</h3><p class="panel-description">Apply to become a volunteer. Once approved, volunteer features will be added to this same dashboard.</p>
            <div class="membership-box"><strong>${safeText(volunteerStatus)}</strong><p>${volStatusLower==='pending' ? 'Your volunteer application is awaiting review.' : volStatusLower==='rejected' ? 'Your volunteer application was not approved.' : 'You are currently using the resident account. Submit a volunteer application to access volunteer opportunities.'}</p>
            <a class="role-tag" href="volunteer_application.php" style="display:inline-block;margin-top:12px;text-decoration:none">${(volStatusLower==='pending' || volStatusLower==='rejected')?'View Application':'Apply as Volunteer'}</a></div>
        </section>` : `
        <section class="role-panel">
            <h3>Upcoming Volunteer Assignments</h3><p class="panel-description">Your scheduled volunteer activities and assigned tasks.</p>
            <div class="role-list">${(dashboardData.assignments || []).length ? dashboardData.assignments.map(a=>`<div class="role-row"><div><strong>${safeText(a.name)}</strong><small>${safeText(a.date)} · ${safeText(a.time)}<br>Location: ${safeText(a.location)}</small></div><span class="role-tag ${statusBadgeClass(a.status)}">${safeText(a.status)}</span></div>`).join('') : `<div class="empty-note">No upcoming assignments yet.</div>`}</div>
        </section>
        <section class="role-panel">
            <h3>Attendance</h3><p class="panel-description">Your volunteer attendance summary.</p>
            <div class="membership-box"><strong>${attPresent} Present · ${attAbsent} Absent</strong><p>Attendance records for your volunteer activities.</p></div>
        </section>
        <section class="role-panel">
            <h3>Participation and Completed Tasks</h3><p class="panel-description">Your completed volunteer activities.</p>
            <div class="role-list">${(dashboardData.completed || []).length ? dashboardData.completed.map(a=>`<div class="role-row"><div><strong>${safeText(a.name)}</strong><small>Completed: ${safeText(a.date)}<br>Location: ${safeText(a.location)}</small></div><span class="role-tag approved">Completed</span></div>`).join('') : `<div class="empty-note">No completed tasks recorded yet.</div>`}</div>
        </section>
        <section class="role-panel">
            <h3>Volunteer Membership</h3>
            <div class="membership-box"><strong>Active</strong><p>Membership expiration: ${safeText(dashboardData.membershipExpiration)}</p></div>
        </section>`}`;
}
renderUserDashboard();
</script>

</body>
</html>