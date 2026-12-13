<?php
session_start();

if (!isset($_SESSION['user_id']) || strtolower((string) ($_SESSION['user_role'] ?? '')) !== 'admin') {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/db_connect.php';

$adminName = $_SESSION['user_name'] ?? 'Administrator';
$adminAvatar = strtoupper(substr(trim($adminName), 0, 1) ?: 'A');

// Summary counts from MySQL
$stats = [
    'users'      => 0,
    'requests'   => 0,
    'attendance' => 0,
    'activities' => 0,
];

$usersRows = [];
$requestsRows = [];
$attendanceRows = [];
$participationRows = [];
$activitiesRows = [];

try {
    $stats['users'] = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE LOWER(role) = 'user'")->fetchColumn();
    $stats['requests'] = (int) $pdo->query("SELECT COUNT(*) FROM assistance_requests")->fetchColumn();
    $stats['attendance'] = (int) $pdo->query("SELECT COUNT(*) FROM attendance_records")->fetchColumn();
    $stats['activities'] = (int) $pdo->query("SELECT COUNT(*) FROM community_activities WHERE status = 'Completed'")->fetchColumn();

    // Fetch report datasets
    $usersRows = $pdo->query("
        SELECT user_code, full_name, email, contact_number, role, account_status, created_at AS date_registered
        FROM users
        ORDER BY created_at DESC, id DESC
    ")->fetchAll();

    $requestsRows = $pdo->query("
        SELECT ar.request_code,
               COALESCE(NULLIF(u.full_name, ''), ar.request_code) AS full_name,
               ar.category,
               ar.submitted_at,
               ar.status
        FROM assistance_requests ar
        LEFT JOIN users u ON u.id = ar.user_id
        ORDER BY ar.submitted_at DESC, ar.id DESC
    ")->fetchAll();

    $attendanceRows = $pdo->query("
        SELECT ar.attendance_code,
               u.full_name AS volunteer_name,
               ca.title AS activity_title,
               ar.attendance_date,
               ar.attendance_time,
               ar.status
        FROM attendance_records ar
        INNER JOIN users u ON u.id = ar.volunteer_id
        INNER JOIN community_activities ca ON ca.id = ar.activity_id
        ORDER BY ar.attendance_date DESC, ar.attendance_time DESC, ar.id DESC
    ")->fetchAll();

    $participationRows = $pdo->query("
        SELECT aa.id,
               u.full_name AS volunteer_name,
               ca.title AS activity_title,
               ca.activity_date,
               COALESCE(NULLIF(aa.task_role, ''), NULLIF(aa.assignment_notes, ''), 'General Assignment') AS assignment_label,
               aa.status,
               aa.assigned_at
        FROM activity_assignments aa
        INNER JOIN users u ON u.id = aa.volunteer_id
        INNER JOIN community_activities ca ON ca.id = aa.activity_id
        ORDER BY aa.assigned_at DESC, aa.id DESC
    ")->fetchAll();

    $activitiesRows = $pdo->query("
        SELECT activity_code, title, activity_date, location, description, status
        FROM community_activities
        WHERE status = 'Completed'
        ORDER BY activity_date DESC, id DESC
    ")->fetchAll();
} catch (PDOException $e) {
    error_log('Reports query error: ' . $e->getMessage());
}

$reportPayload = [
    'users'         => $usersRows,
    'requests'      => $requestsRows,
    'attendance'    => $attendanceRows,
    'participation' => $participationRows,
    'activities'    => $activitiesRows,
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Reports and Records | Bayanihan Hub</title>

<style>
:root {
    --blue: #07539b;
    --navy: #073b70;
    --green: #168b50;
    --text: #123b68;
    --muted: #607b9d;
    --border: #d9eaf4;
}
* { margin: 0; padding: 0; box-sizing: border-box; }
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

/* HEADER - MATCHES ADMIN DASHBOARD */
.header {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 8px 25px;
    color: white;
    background: linear-gradient(110deg, #07539b, #084783);
    border-bottom: 2px solid #168b50;
}
.logo {
    width: 58px;
    height: 58px;
    object-fit: contain;
    flex-shrink: 0;
}
.brand h1 { font-size: 24px; line-height: 1.3; }
.brand p { font-size: 12px; line-height: 1.5; color: #e0efff; }
.admin-account {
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
.admin-account strong { display: block; font-size: 12px; }
.admin-account small {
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

/* SIDEBAR - MATCHES ADMIN DASHBOARD */
.sidebar {
    padding: 24px 12px;
    color: white;
    background: linear-gradient(160deg, #084783, #073b70);
}
.sidebar h2 { margin: 0 10px 8px; font-size: 21px; }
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
.menu { display: grid; gap: 4px; }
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
.menu-item:hover { background: rgba(255,255,255,.10); }
.menu-item.active {
    background: #079c68;
    font-weight: bold;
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
    margin-top: 35px;
    padding-top: 15px;
    border-top: 1px solid rgba(255,255,255,.2);
}

/* CONTENT - MATCHES ADMIN DASHBOARD */
.content { min-width: 0; padding: 22px 25px; }
.page-heading {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    margin-bottom: 16px;
}
.page-heading h2 {
    margin-top: 0;
    color: #084783;
    font-size: 32px;
}
.page-description {
     margin-top: 7px;
     color: #607b9d;
     font-size: 13px;
     line-height: 1.6;
     max-width: 850px;
}

/* SUMMARY CARDS - MATCHES ADMIN DASHBOARD */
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
.stat-card:nth-child(2) .stat-icon { background: #fff0bd; color: #b77900; }
.stat-card:nth-child(3) .stat-icon { background: #d7f7e4; color: #07965e; }
.stat-card:nth-child(4) .stat-icon { background: #c9f6f5; color: #078b9a; }
.stat-info { min-width: 0; }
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
.stat-info p { color: #607b9d; font-size: 10px; line-height: 1.5; }

/* PANELS - MATCHES ADMIN DASHBOARD */
.panel {
    min-width: 0;
    padding: 17px;
    background: rgba(255,255,255,.96);
    border: 1px solid var(--border);
    border-radius: 10px;
    margin-bottom: 16px;
}
.panel h3 { margin-bottom: 6px; color: #084783; font-size: 17px; }
.panel-description {
    margin-bottom: 14px;
    color: #607b9d;
    font-size: 12px;
    line-height: 1.5;
}

/* FORM ELEMENTS FOLLOW THE SAME COLOR AND STYLE */
.form-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 13px;
}
.form-group { min-width: 0; }
.form-group label {
    display: block;
    margin-bottom: 6px;
    color: #084783;
    font-size: 11px;
    font-weight: bold;
}
.form-group input,
.form-group select {
    width: 100%;
    min-height: 39px;
    padding: 9px 10px;
    border: 1px solid var(--border);
    border-radius: 7px;
    outline: none;
    background: #fff;
    color: #244d78;
    font-family: Arial, Helvetica, sans-serif;
    font-size: 12px;
}
.form-group input:focus,
.form-group select:focus { border-color: #07965e; }
.form-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-top: 14px;
}
.btn {
    min-height: 36px;
    padding: 9px 14px;
    border: 0;
    border-radius: 7px;
    cursor: pointer;
    font-size: 11px;
    font-weight: bold;
}
.btn-primary { background: #07539b; color: white; }
.btn-primary:hover { background: #073b70; }
.btn-green { background: #079c68; color: white; }
.btn-green:hover { background: #078455; }
.btn-light { background: #d9edff; color: #07539b; }
.btn-light:hover { background: #c5e2fa; }

/* TABLE STYLE MATCHES ADMIN DASHBOARD */
.table-scroll { width: 100%; overflow-x: auto; }
table { width: 100%; border-collapse: collapse; text-align: left; }
th {
    padding: 11px 9px;
    background: #edf6fb;
    color: #084783;
    font-size: 11px;
    white-space: nowrap;
}
td {
    padding: 13px 9px;
    border-bottom: 1px solid #e5eff5;
    color: #244d78;
    font-size: 11px;
}
tbody tr:last-child td { border-bottom: none; }
.status {
    display: inline-block;
    padding: 5px 10px;
    border-radius: 20px;
    font-size: 10px;
    font-weight: bold;
    white-space: nowrap;
}
.pending { color: #a65b00; background: #fff0bd; }
.review { color: #07539b; background: #d9edff; }
.approved { color: #07834d; background: #d7f7e4; }
.empty-message {
    padding: 22px 10px;
    color: #607b9d;
    text-align: center;
}
.report-toolbar {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 10px;
    margin-bottom: 12px;
}
.report-toolbar strong { color: #084783; font-size: 13px; }
.report-toolbar span { color: #607b9d; font-size: 11px; }

/* FOOTER - EXACT FORMAT FROM ADMIN DASHBOARD */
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
.footer strong { font-size: 12px; }
.footer p { margin-top: 3px; color: #d7eaff; }

/* TABLET */
@media (max-width: 1100px) {
    .layout { grid-template-columns: 210px minmax(0, 1fr); }
    .content { padding: 20px 16px; }
    .stats { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}

/* MOBILE */
@media (max-width: 680px) {
    body { background-attachment: scroll; }
    .header { padding: 9px 12px; gap: 9px; }
    .logo { width: 45px; height: 45px; }
    .brand h1 { font-size: 18px; }
    .brand p { max-width: 250px; font-size: 9px; }
    .admin-account { gap: 0; }
    .admin-account > div:last-child { display: none; }
    .avatar { width: 32px; height: 32px; }
    .layout { display: flex; flex-direction: column; }
    .sidebar { padding: 15px 10px; }
    .sidebar h2 { font-size: 18px; }
    .sidebar-description { margin-bottom: 12px; }
    .menu-heading { padding-top: 10px; }
    .menu { grid-template-columns: repeat(2, minmax(0, 1fr)); }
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
    .logout-item { margin-top: 8px; }
    .content { padding: 17px 12px; }
    .page-heading { margin-bottom: 13px; }
    .page-heading h2 { font-size: 26px; }
    .stats { gap: 9px; margin-bottom: 14px; }
    .stat-card { gap: 8px; padding: 11px 9px; }
    .stat-icon {
        width: 32px;
        height: 32px;
        flex-basis: 32px;
        font-size: 16px;
    }
    .stat-info h3 { margin: 4px 0 8px; font-size: 11px; }
    .stat-number { margin-bottom: 8px; font-size: 21px; }
    .stat-info p { font-size: 9px; }
    .panel { padding: 13px 10px; }
    .panel h3 { font-size: 15px; }
    table { min-width: 420px; }
    .form-grid { grid-template-columns: 1fr; }
    .form-actions .btn { flex: 1 1 120px; }
    .footer { padding: 12px 10px; font-size: 10px; }
    .footer strong { font-size: 11px; }
}
@media (max-width: 360px) {
    .brand h1 { font-size: 16px; }
    .brand p { max-width: 200px; font-size: 8px; }
    .menu { grid-template-columns: 1fr; }
    .menu-item { font-size: 12px; }
    .stat-card { display: block; }
    .stat-info h3 { margin-top: 8px; }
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
            <p class="sidebar-description">
                Manage community assistance and volunteer coordination.
            </p>

            <div class="menu-heading">MAIN MENU</div>

            <nav class="menu" aria-label="Admin navigation">
                <a class="menu-item" href="admindashboard.php" aria-current="page"><span class="menu-icon">⌂</span><span>Admin Dashboard</span></a>
                <a class="menu-item" href="user_management.php"><span class="menu-icon">◈</span><span>User Management</span></a>
                <a class="menu-item" href="assistance_requests.php"><span class="menu-icon">▤</span><span>Assistance Requests</span></a>
                <a class="menu-item" href="community_activities.php"><span class="menu-icon">♧</span><span>Community Activities</span></a>
                <a class="menu-item" href="qr_attendance.php"><span class="menu-icon">▦</span><span>QR Attendance</span></a>
                <a class="menu-item" href="attendance_records.php"><span class="menu-icon">◷</span><span>Attendance Records</span></a>
                <a class="menu-item active" href="reports.php"><span class="menu-icon">▥</span><span>Reports</span></a>
                <a class="menu-item" href="admin_logs.php"><span class="menu-icon">▣</span><span>Activity Logs</span></a>
                <a class="menu-item" href="admin_profile.php"><span class="menu-icon">⚙</span><span>My Profile</span></a>
                <a class="menu-item logout-item" href="admin_logout.php"><span class="menu-icon">↪</span><span>Logout</span></a>
            </nav>
        </aside>

        <main class="content">

            <div class="page-heading">
                <div>
                    <h2>Reports and Records</h2>
                    <p class="page-description">
                        Generate and review reports about registered users,
                        assistance requests, volunteer attendance, participation,
                        and completed community activities.
                    </p>
                </div>
            </div>

            <section class="stats">
                <article class="stat-card">
                    <div class="stat-icon">♙</div>
                    <div class="stat-info">
                        <h3>Registered Users</h3>
                        <div class="stat-number" id="totalUsers"><?php echo (int) $stats['users']; ?></div>
                        <p>User accounts overview</p>
                    </div>
                </article>

                <article class="stat-card">
                    <div class="stat-icon">▤</div>
                    <div class="stat-info">
                        <h3>Assistance Requests</h3>
                        <div class="stat-number" id="totalRequests"><?php echo (int) $stats['requests']; ?></div>
                        <p>Community assistance overview</p>
                    </div>
                </article>

                <article class="stat-card">
                    <div class="stat-icon">▦</div>
                    <div class="stat-info">
                        <h3>Volunteer Attendance</h3>
                        <div class="stat-number" id="totalAttendance"><?php echo (int) $stats['attendance']; ?></div>
                        <p>Volunteer attendance overview</p>
                    </div>
                </article>

                <article class="stat-card">
                    <div class="stat-icon">✚</div>
                    <div class="stat-info">
                        <h3>Completed Activities</h3>
                        <div class="stat-number" id="totalActivities"><?php echo (int) $stats['activities']; ?></div>
                        <p>Completed community activities</p>
                    </div>
                </article>
            </section>

            <section class="panel">
                <h3>Generate Report</h3>
                <p class="panel-description">
                    Select a report category and date range to view the corresponding records.
                </p>

                <div class="form-grid">
                    <div class="form-group">
                        <label for="reportType">Report Category</label>
                        <select id="reportType">
                            <option value="users">Registered Users</option>
                            <option value="requests">Assistance Requests</option>
                            <option value="attendance">Volunteer Attendance</option>
                            <option value="participation">Volunteer Participation</option>
                            <option value="activities">Completed Community Activities</option>
                        </select>
                    </div>

                    <div class="form-group">
                        <label for="searchReport">Search Records</label>
                        <input type="text" id="searchReport" placeholder="Search records...">
                    </div>

                    <div class="form-group">
                        <label for="startDate">Start Date</label>
                        <input type="date" id="startDate">
                    </div>

                    <div class="form-group">
                        <label for="endDate">End Date</label>
                        <input type="date" id="endDate">
                    </div>
                </div>

                <div class="form-actions">
                    <button class="btn btn-primary" type="button" onclick="generateReport()">Generate Report</button>
                    <button class="btn btn-green" type="button" onclick="exportCSV()">Export CSV</button>
                    <button class="btn btn-light" type="button" onclick="printReport()">Print Report</button>
                    <button class="btn btn-light" type="button" onclick="resetFilters()">Reset Filters</button>
                </div>
            </section>

            <section class="panel">
                <div class="report-toolbar">
                    <strong id="reportTitle">Registered Users Report</strong>
                    <span id="recordCount">0 records found</span>
                </div>

                <div class="table-scroll">
                    <table>
                        <thead id="reportHead"></thead>
                        <tbody id="reportBody">
                            <tr>
                                <td class="empty-message">No records available.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

        </main>
    </div>

    <footer class="footer">
        <strong>
            Bayanihan Hub: Community Volunteer and Assistance Coordination System
        </strong>
        <p>Together in service, united in helping the community.</p>
        <p>&copy; <?php echo date("Y"); ?> Bayanihan Hub. All rights reserved.</p>
    </footer>

</div>

<script>
const dbReports = <?php echo json_encode($reportPayload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

function val(record, field, fallback = "N/A") {
    if (!record || record[field] === undefined || record[field] === null || String(record[field]).trim() === "") {
        return fallback;
    }
    return record[field];
}

function displayDate(value) {
    if (!value || value === "N/A") return "N/A";
    const str = String(value).trim();
    const date = new Date(/^\d{4}-\d{2}-\d{2}$/.test(str) ? str + "T00:00:00" : str.replace(" ", "T"));
    return Number.isNaN(date.getTime()) ? str : date.toLocaleDateString();
}

function safe(value) {
    return String(value ?? "").replace(/[&<>"']/g, char => ({
        "&": "&amp;",
        "<": "&lt;",
        ">": "&gt;",
        '"': "&quot;",
        "'": "&#039;"
    })[char]);
}

function badgeClass(statusText) {
    const s = String(statusText || "").toLowerCase();
    if (s.includes("pending") || s.includes("review")) return "pending";
    if (s.includes("approved") || s.includes("present") || s.includes("completed") || s.includes("active")) return "approved";
    return "review";
}

const reports = {
    users: {
        title: "Registered Users Report",
        headers: ["User ID", "Full Name", "Email", "Contact Number", "Role", "Status"],
        source: () => dbReports.users || [],
        dateField: "date_registered",
        row: r => [
            val(r, "user_code"),
            val(r, "full_name"),
            val(r, "email"),
            val(r, "contact_number"),
            val(r, "role"),
            val(r, "account_status")
        ],
        search: r => [r.user_code, r.full_name, r.email, r.contact_number, r.role, r.account_status]
    },
    requests: {
        title: "Assistance Requests Report",
        headers: ["Request ID", "Applicant", "Request Type", "Date", "Status"],
        source: () => dbReports.requests || [],
        dateField: "submitted_at",
        row: r => [
            val(r, "request_code"),
            val(r, "full_name"),
            val(r, "category"),
            displayDate(val(r, "submitted_at", "")),
            val(r, "status")
        ],
        search: r => [r.request_code, r.full_name, r.category, r.status]
    },
    attendance: {
        title: "Volunteer Attendance Report",
        headers: ["Attendance ID", "Volunteer", "Activity", "Date", "Time", "Status"],
        source: () => dbReports.attendance || [],
        dateField: "attendance_date",
        row: r => [
            val(r, "attendance_code"),
            val(r, "volunteer_name"),
            val(r, "activity_title"),
            displayDate(val(r, "attendance_date", "")),
            val(r, "attendance_time"),
            val(r, "status", "Present")
        ],
        search: r => [r.attendance_code, r.volunteer_name, r.activity_title, r.status]
    },
    participation: {
        title: "Volunteer Participation Report",
        headers: ["Record ID", "Volunteer", "Activity", "Date", "Assignment", "Status"],
        source: () => dbReports.participation || [],
        dateField: "activity_date",
        row: r => [
            "ASG-" + val(r, "id"),
            val(r, "volunteer_name"),
            val(r, "activity_title"),
            displayDate(val(r, "activity_date", "")),
            val(r, "assignment_label"),
            val(r, "status", "Assigned")
        ],
        search: r => [r.id, r.volunteer_name, r.activity_title, r.assignment_label, r.status]
    },
    activities: {
        title: "Completed Community Activities Report",
        headers: ["Activity ID", "Activity Name", "Date", "Location", "Description", "Status"],
        source: () => dbReports.activities || [],
        dateField: "activity_date",
        row: r => [
            val(r, "activity_code"),
            val(r, "title"),
            displayDate(val(r, "activity_date", "")),
            val(r, "location"),
            val(r, "description"),
            val(r, "status")
        ],
        search: r => [r.activity_code, r.title, r.location, r.description, r.status]
    }
};

let currentHeaders = [];
let currentRows = [];

function withinDateRange(record, dateField) {
    const rawDate = record ? record[dateField] : "";
    if (!rawDate) return true;

    const str = String(rawDate).trim();
    const date = new Date(/^\d{4}-\d{2}-\d{2}$/.test(str) ? str + "T00:00:00" : str.replace(" ", "T"));
    if (Number.isNaN(date.getTime())) return true;

    const start = document.getElementById("startDate").value;
    const end = document.getElementById("endDate").value;

    if (start && date < new Date(start + "T00:00:00")) return false;
    if (end && date > new Date(end + "T23:59:59")) return false;
    return true;
}

function generateReport() {
    const type = document.getElementById("reportType").value;
    const definition = reports[type];
    const query = document.getElementById("searchReport").value.trim().toLowerCase();

    const records = definition.source().filter(record => {
        if (!withinDateRange(record, definition.dateField)) return false;
        if (!query) return true;
        return definition.search(record).some(value =>
            String(value ?? "").toLowerCase().includes(query)
        );
    });

    currentHeaders = definition.headers;
    currentRows = records.map(definition.row);

    document.getElementById("reportTitle").textContent = definition.title;
    document.getElementById("recordCount").textContent =
        records.length + (records.length === 1 ? " record found" : " records found");

    document.getElementById("reportHead").innerHTML =
        "<tr>" + currentHeaders.map(item => `<th>${safe(item)}</th>`).join("") + "</tr>";

    const body = document.getElementById("reportBody");

    if (!currentRows.length) {
        body.innerHTML = `<tr><td colspan="${currentHeaders.length}" class="empty-message">
            No matching database records found for the selected filter.
        </td></tr>`;
        return;
    }

    body.innerHTML = currentRows.map(row =>
        "<tr>" + row.map((cell, index) => {
            const value = safe(cell);
            if (index === row.length - 1) {
                return `<td><span class="status ${badgeClass(cell)}">${value}</span></td>`;
            }
            return `<td>${value}</td>`;
        }).join("") + "</tr>"
    ).join("");
}

function csvCell(value) {
    const text = String(value ?? "");
    const safeText = /^[=+\-@\t\r]/.test(text) ? "'" + text : text;
    return '"' + safeText.replace(/"/g, '""') + '"';
}

function exportCSV() {
    if (!currentRows.length) {
        alert("There are no records to export. Generate a report first.");
        return;
    }

    const csvRows = [currentHeaders, ...currentRows];
    const csv = csvRows.map(row => row.map(csvCell).join(",")).join("\r\n");

    const blob = new Blob(["\uFEFF" + csv], { type: "text/csv;charset=utf-8;" });
    const url = URL.createObjectURL(blob);
    const link = document.createElement("a");
    link.href = url;
    link.download = document.getElementById("reportType").value + "_report.csv";
    document.body.appendChild(link);
    link.click();
    link.remove();
    URL.revokeObjectURL(url);
}

function printReport() {
    if (!currentRows.length) {
        alert("There are no records to print. Generate a report first.");
        return;
    }

    const printWindow = window.open("", "_blank");
    if (!printWindow) {
        alert("Please allow pop-ups to print the report.");
        return;
    }

    const title = document.getElementById("reportTitle").textContent;
    const headings = currentHeaders.map(value => `<th>${safe(value)}</th>`).join("");
    const rows = currentRows.map(row =>
        "<tr>" + row.map(value => `<td>${safe(value)}</td>`).join("") + "</tr>"
    ).join("");

    printWindow.document.write(`<!DOCTYPE html>
    <html><head><title>${safe(title)}</title>
    <style>
        body{font-family:Arial,sans-serif;padding:25px;color:#123b68}
        h2{color:#07539b;margin-bottom:6px}
        p{font-size:12px;margin-bottom:18px}
        table{width:100%;border-collapse:collapse}
        th,td{border:1px solid #d9eaf4;padding:9px;text-align:left;font-size:11px}
        th{background:#edf6fb;color:#084783}
    </style></head><body>
    <h2>Bayanihan Hub</h2>
    <p>Community Volunteer and Assistance Coordination System</p>
    <h3>${safe(title)}</h3>
    <p>Generated on: ${safe(new Date().toLocaleString())}</p>
    <table><thead><tr>${headings}</tr></thead><tbody>${rows}</tbody></table>
    </body></html>`);

    printWindow.document.close();
    printWindow.focus();
    printWindow.print();
}

function resetFilters() {
    document.getElementById("reportType").value = "users";
    document.getElementById("searchReport").value = "";
    document.getElementById("startDate").value = "";
    document.getElementById("endDate").value = "";
    generateReport();
}

document.addEventListener("DOMContentLoaded", function() {
    generateReport();

    document.getElementById("reportType").addEventListener("change", generateReport);
    document.getElementById("searchReport").addEventListener("input", generateReport);
    document.getElementById("startDate").addEventListener("change", generateReport);
    document.getElementById("endDate").addEventListener("change", generateReport);
});
</script>

</body>
</html>