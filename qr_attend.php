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

if (!empty($_SESSION['qr_attend_flash']) && is_array($_SESSION['qr_attend_flash'])) {
    $noticeMessage = (string) ($_SESSION['qr_attend_flash']['message'] ?? '');
    $noticeIsError = (bool) ($_SESSION['qr_attend_flash']['error'] ?? false);
    unset($_SESSION['qr_attend_flash']);
}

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
    error_log('QR attend user lookup error: ' . $e->getMessage());
}

$isApprovedVolunteer = strtolower($volunteerStatus) === 'approved';

$activities = [];
try {
    $actStmt = $pdo->query("
        SELECT id, activity_code, title, activity_date, activity_time, location, status
        FROM community_activities
        WHERE status IN ('Planned', 'Ongoing', 'Completed')
        ORDER BY activity_date DESC, id DESC
    ");
    $activities = $actStmt->fetchAll();
} catch (PDOException $e) {
    error_log('QR attend activities fetch error: ' . $e->getMessage());
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $selectedActivityId = (int) ($_POST['activity_id'] ?? 0);
    $qrPayloadInput = trim((string) ($_POST['qr_payload'] ?? ''));

    if (!$isApprovedVolunteer && $userRole !== 'admin') {
        $noticeMessage = 'Only approved volunteers can record QR attendance. Please check your volunteer application status.';
        $noticeIsError = true;
    } elseif ($qrPayloadInput === '') {
        $noticeMessage = 'Please scan or enter a valid QR code payload before submitting attendance.';
        $noticeIsError = true;
    } else {
        try {
            $matchedActivity = null;
            $haystack = strtolower($qrPayloadInput);

            foreach ($activities as $act) {
                $codeNeedle = strtolower((string) $act['activity_code']);
                $idNeedle = 'act:' . (int) $act['id'];
                if (
                    ($codeNeedle !== '' && strpos($haystack, $codeNeedle) !== false) ||
                    strpos($haystack, $idNeedle) !== false ||
                    $haystack === strtolower((string) $act['id'])
                ) {
                    $matchedActivity = $act;
                    break;
                }
            }

            if ($selectedActivityId > 0) {
                foreach ($activities as $act) {
                    if ((int) $act['id'] === $selectedActivityId) {
                        if ($matchedActivity && (int) $matchedActivity['id'] !== $selectedActivityId) {
                            $matchedActivity = null;
                            $noticeMessage = 'The scanned QR code does not match the selected community activity.';
                            $noticeIsError = true;
                        } else {
                            $matchedActivity = $act;
                        }
                        break;
                    }
                }
            }

            if (!$matchedActivity) {
                if ($noticeMessage === '') {
                    $noticeMessage = 'Invalid or unrecognized QR code token for the selected activity.';
                    $noticeIsError = true;
                }
            } else {
                $actId = (int) $matchedActivity['id'];
                $attDate = date('Y-m-d');
                $attTime = date('H:i:s');

                $dupStmt = $pdo->prepare("
                    SELECT id, attendance_code, attendance_time
                    FROM attendance_records
                    WHERE activity_id = :aid AND volunteer_id = :uid AND attendance_date = :adate
                    LIMIT 1
                ");
                $dupStmt->execute([
                    ':aid'   => $actId,
                    ':uid'   => $userId,
                    ':adate' => $attDate,
                ]);
                $existingAtt = $dupStmt->fetch();

                if ($existingAtt) {
                    $noticeMessage = 'You have already recorded attendance for "' . $matchedActivity['title'] . '" today (' . $existingAtt['attendance_code'] . ' at ' . $existingAtt['attendance_time'] . ').';
                    $noticeIsError = true;
                } else {
                    $pdo->beginTransaction();

                    $attCode = 'ATT-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(2)));
                    $insAtt = $pdo->prepare("
                        INSERT INTO attendance_records (
                            attendance_code, activity_id, volunteer_id,
                            attendance_date, attendance_time, qr_payload, status
                        ) VALUES (
                            :code, :aid, :uid, :adate, :atime, :payload, 'Present'
                        )
                    ");
                    $insAtt->execute([
                        ':code'    => $attCode,
                        ':aid'     => $actId,
                        ':uid'     => $userId,
                        ':adate'   => $attDate,
                        ':atime'   => $attTime,
                        ':payload' => mb_substr($qrPayloadInput, 0, 255),
                    ]);

                    $asgCheck = $pdo->prepare("
                        SELECT id FROM activity_assignments WHERE activity_id = :aid AND volunteer_id = :uid LIMIT 1
                    ");
                    $asgCheck->execute([':aid' => $actId, ':uid' => $userId]);
                    if (!$asgCheck->fetch()) {
                        $insAsg = $pdo->prepare("
                            INSERT INTO activity_assignments (activity_id, volunteer_id, assignment_notes, status)
                            VALUES (:aid, :uid, 'Checked in via QR Attendance', 'Assigned')
                        ");
                        $insAsg->execute([':aid' => $actId, ':uid' => $userId]);
                    }

                    $notif = $pdo->prepare("
                        INSERT INTO notifications (user_id, category, title, message, is_read)
                        VALUES (:uid, 'activities', 'QR Attendance Recorded', :msg, 0)
                    ");
                    $notif->execute([
                        ':uid' => $userId,
                        ':msg' => 'Your attendance (' . $attCode . ') for "' . $matchedActivity['title'] . '" was recorded as Present on ' . $attDate . '.',
                    ]);

                    $log = $pdo->prepare("
                        INSERT INTO activity_logs (user_id, actor_role, module, action, description)
                        VALUES (:uid, :role, 'QR Attendance', 'Check In', :desc)
                    ");
                    $log->execute([
                        ':uid'  => $userId,
                        ':role' => $userRole === 'admin' ? 'admin' : 'user',
                        ':desc' => 'Recorded QR attendance ' . $attCode . ' for activity "' . $matchedActivity['title'] . '".',
                    ]);

                    $pdo->commit();
                    $_SESSION['qr_attend_flash'] = [
                        'message' => 'SUCCESS! QR Code scanned successfully. Your attendance for "' . $matchedActivity['title'] . '" has been recorded as PRESENT. Attendance Code: ' . $attCode,
                        'error'   => false,
                    ];
                    header('Location: qr_attend.php');
                    exit;
                }
            }
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('QR attend submit error: ' . $e->getMessage());
            $noticeMessage = 'Unable to save QR attendance right now. Please try again.';
            $noticeIsError = true;
        }
    }
}

$myAttendance = [];
try {
    $myAttStmt = $pdo->prepare("
        SELECT ar.attendance_code, ar.attendance_date, ar.attendance_time, ar.status,
               ca.title AS activity_title, ca.location
        FROM attendance_records ar
        INNER JOIN community_activities ca ON ca.id = ar.activity_id
        WHERE ar.volunteer_id = :uid
        ORDER BY ar.attendance_date DESC, ar.attendance_time DESC, ar.id DESC
        LIMIT 25
    ");
    $myAttStmt->execute([':uid' => $userId]);
    $myAttendance = $myAttStmt->fetchAll();
} catch (PDOException $e) {
    error_log('My attendance fetch error: ' . $e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>QR Code Attendance | Bayanihan Hub</title>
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
.panel{padding:18px;margin-bottom:18px;background:rgba(255,255,255,.97);border:1px solid var(--border);border-radius:10px;box-shadow:0 3px 12px rgba(10,65,100,.04)}.panel h3{color:#084783;font-size:17px;margin-bottom:5px}.panel .desc{color:var(--muted);font-size:12px;margin-bottom:14px;line-height:1.5}
.form-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}.field{min-width:0}.field.full{grid-column:1/-1}.field label{display:block;margin-bottom:6px;color:#084783;font-size:12px;font-weight:bold}.field input,.field select{width:100%;padding:10px 12px;border:1px solid var(--border);border-radius:8px;background:#fff;color:var(--text);font-size:12px}
.scanner-box{margin-top:14px;padding:14px;border:1px dashed #9bbbd1;border-radius:10px;background:#f7fbfd}
.scanner-actions{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:10px}
video{display:none;width:min(100%,360px);max-height:250px;border-radius:8px;background:#083b66;object-fit:cover}
.btn{padding:10px 15px;border:0;border-radius:8px;background:#07965e;color:#fff;font-size:12px;font-weight:bold;cursor:pointer}.btn.secondary{background:#edf6fb;color:#07539b;border:1px solid var(--border)}.btn:disabled{opacity:.55;cursor:not-allowed}
.table-scroll{width:100%;overflow-x:auto}table{width:100%;border-collapse:collapse;text-align:left}th{padding:11px 9px;background:#edf6fb;color:#084783;font-size:11px;white-space:nowrap}td{padding:12px 9px;border-bottom:1px solid #e5eff5;color:#244d78;font-size:11px}
.pill{display:inline-block;padding:4px 9px;border-radius:20px;font-size:10px;font-weight:bold;background:#d7f7e4;color:#07834d}.pill.absent{background:#ffe0e2;color:#b42332}
.empty{padding:22px;text-align:center;color:var(--muted);font-size:12px}
.footer{margin-top:auto;padding:14px 25px;text-align:center;color:#fff;background:#07539b;border-top:2px solid #168b50;font-size:11px;line-height:1.8}.footer p{margin-top:3px;color:#d7eaff}
@media(max-width:1100px){.layout{grid-template-columns:210px minmax(0,1fr)}}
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
        <a class="menu-item active" href="qr_attend.php" aria-current="page"><span class="menu-icon">▦</span><span>QR Code Attendance</span></a>
        <a class="menu-item" href="my_participation.php"><span class="menu-icon">◷</span><span>My Participation</span></a>
        <a class="menu-item" href="notifications.php"><span class="menu-icon">✉</span><span>Notifications</span></a>
        <a class="menu-item" href="my_profile.php"><span class="menu-icon">⚙</span><span>My Profile</span></a>
        <a class="menu-item" href="my_activity_logs.php"><span class="menu-icon">▣</span><span>My Activity Logs</span></a>
        <a class="menu-item logout-item" href="user_logout.php"><span class="menu-icon">↪</span><span>Logout</span></a>
    </nav>
</aside>
<main class="content">
    <div class="page-heading">
        <h2>QR Code Attendance</h2>
        <p>Check in for your community volunteer activities using the activity QR code or payload code.</p>
    </div>

    <?php if (!$isApprovedVolunteer && $userRole !== 'admin'): ?>
        <div class="notice warn" role="status">
            <strong>Volunteer Approval Required:</strong> Your current volunteer status is <strong><?php echo htmlspecialchars($volunteerStatus, ENT_QUOTES, 'UTF-8'); ?></strong>. Only approved volunteers can submit attendance records.
        </div>
    <?php endif; ?>

    <?php if ($noticeMessage !== ''): ?>
        <div class="notice <?php echo $noticeIsError ? 'error' : ''; ?>" role="status"><?php echo htmlspecialchars($noticeMessage, ENT_QUOTES, 'UTF-8'); ?></div>
    <?php endif; ?>

    <section class="panel">
        <h3>Record Volunteer Attendance</h3>
        <p class="desc">Select a community activity and enter or scan the QR code provided at the venue.</p>

        <form method="POST" action="qr_attend.php" id="qrAttendForm">
            <div class="form-grid">
                <div class="field">
                    <label for="activitySelect">Community Activity</label>
                    <select id="activitySelect" name="activity_id" required>
                        <option value="">Select activity</option>
                        <?php foreach ($activities as $act): ?>
                            <option value="<?php echo (int) $act['id']; ?>">
                                <?php echo htmlspecialchars($act['activity_code'] . ' - ' . $act['title'] . ' (' . $act['activity_date'] . ')', ENT_QUOTES, 'UTF-8'); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="field">
                    <label for="qrPayload">QR Code / Attendance Token</label>
                    <input type="text" id="qrPayload" name="qr_payload" placeholder="Enter or scan QR code text (e.g. ACT-001)" maxlength="255" required>
                </div>
            </div>

        <div class="scanner-box">

                <div class="scanner-actions">

                    <button type="button"
                        class="btn secondary"
                        id="openCamBtn">
                        Start QR Scanner
                    </button>

                    <button type="button"
                        class="btn secondary"
                        id="closeCamBtn"
                        disabled>
                        Stop Scanner
                    </button>

                </div>

            <div id="qr-reader"
                style="width:100%;max-width:420px;margin:10px auto;">
            </div>

            <p id="camStatus"
                class="desc"
                role="status"
                aria-live="polite"
                style="margin-top:10px;">
                Click Start QR Scanner to scan your attendance QR code.
            </p>

        </div>

            <div style="margin-top:16px;display:flex;justify-content:flex-end;gap:10px;flex-wrap:wrap;">
                <a href="userdashboard.php" class="btn secondary" style="text-decoration:none;">Back to Dashboard</a>
                <button type="submit" class="btn" <?php echo (!$isApprovedVolunteer && $userRole !== 'admin') ? 'disabled' : ''; ?>>Submit Attendance</button>
            </div>
        </form>
    </section>

    <section class="panel">
        <h3>My Attendance History</h3>
        <p class="desc">Recent attendance check-ins recorded in the database.</p>
        <div class="table-scroll">
            <table>
                <thead>
                    <tr>
                        <th>Attendance Code</th>
                        <th>Activity</th>
                        <th>Location</th>
                        <th>Date</th>
                        <th>Time</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($myAttendance)): ?>
                        <tr><td colspan="6" class="empty">No attendance records found yet.</td></tr>
                    <?php else: ?>
                        <?php foreach ($myAttendance as $rec): ?>
                            <?php $isPresent = strtolower((string) ($rec['status'] ?? 'Present')) === 'present'; ?>
                            <tr>
                                <td><?php echo htmlspecialchars($rec['attendance_code'], ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php echo htmlspecialchars($rec['activity_title'], ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php echo htmlspecialchars($rec['location'] ?? 'N/A', ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php echo htmlspecialchars($rec['attendance_date'], ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php echo htmlspecialchars($rec['attendance_time'], ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><span class="pill <?php echo $isPresent ? '' : 'absent'; ?>"><?php echo htmlspecialchars($rec['status'] ?? 'Present', ENT_QUOTES, 'UTF-8'); ?></span></td>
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

<script src="https://unpkg.com/html5-qrcode">

(function () {

    const openBtn = document.getElementById('openCamBtn');
    const closeBtn = document.getElementById('closeCamBtn');
    const status = document.getElementById('camStatus');

    const qrInput = document.getElementById('qrPayload');
    const activitySelect = document.getElementById('activitySelect');
    const form = document.getElementById('qrAttendForm');

    let scanner = null;
    let scanned = false;

    function showMessage(message, error = false) {
        status.textContent = message;
        status.style.color = error ? '#a12626' : '#087443';
    }

    async function stopScanner() {

        if (scanner) {
            try {
                if (scanner.isScanning) {
                    await scanner.stop();
                }

                await scanner.clear();

            } catch (error) {
                console.error(error);
            }

            scanner = null;
        }

        closeBtn.disabled = true;
        openBtn.disabled = false;
    }

    async function onScanSuccess(decodedText) {

        if (scanned) return;

        scanned = true;

        qrInput.value = decodedText.trim();

        // Get activity ID from QR payload
        const match = decodedText.match(/\|ID:(\d+)/i);

        if (match) {

            const activityId = match[1];

            activitySelect.value = activityId;

        }

        showMessage(
            'QR Code Scanned Successfully! Recording attendance...'
        );

        await stopScanner();

        setTimeout(function () {
            form.requestSubmit();
        }, 700);

    }

    openBtn.addEventListener('click', async function () {

        if (typeof Html5Qrcode === 'undefined') {
            showMessage(
                'Scanner library unavailable. Check your internet connection.',
                true
            );
            return;
        }

        try {

            scanned = false;

            openBtn.disabled = true;
            closeBtn.disabled = false;

            scanner = new Html5Qrcode('qr-reader');

            await scanner.start(
                { facingMode: 'environment' },
                {
                    fps: 10,
                    qrbox: {
                        width: 240,
                        height: 240
                    }
                },
                onScanSuccess,
                function () {}
            );

            showMessage(
                'Camera active. Point it at the activity QR code.'
            );

        } catch (error) {

            showMessage(
                'Unable to access camera. Please allow camera permission.',
                true
            );

            await stopScanner();

        }

    });

    closeBtn.addEventListener('click', async function () {

        scanned = true;

        await stopScanner();

        showMessage('QR Scanner stopped.');

    });

})();
</script>
</body>
</html>