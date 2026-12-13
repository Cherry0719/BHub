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
$sessionName = $_SESSION['user_name'] ?? 'System Administrator';
$adminAvatar = strtoupper(substr(trim($sessionName), 0, 1) ?: 'A');

$profile = [
    'user_code'      => '',
    'full_name'      => $sessionName,
    'email'          => '',
    'contact_number' => '',
    'address'        => '',
    'role'           => 'admin',
    'account_status' => 'Approved',
    'date_registered'=> null,
];

$noticeMessage = '';
$noticeIsError = false;

try {
    $aStmt = $pdo->prepare("
        SELECT user_code, full_name, email, contact_number, address, role, account_status, date_registered
        FROM users
        WHERE id = :id
        LIMIT 1
    ");
    $aStmt->execute([':id' => $adminId]);
    if ($aRow = $aStmt->fetch()) {
        $profile = array_merge($profile, $aRow);
        $profile['full_name'] = $aRow['full_name'] ?: $sessionName;
        $adminAvatar = strtoupper(substr(trim($profile['full_name']), 0, 1) ?: 'A');
    }
} catch (PDOException $e) {
    error_log('Admin profile load error: ' . $e->getMessage());
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = trim((string) ($_POST['action'] ?? 'update_profile'));

    if ($action === 'update_profile') {
        $fullName = trim((string) ($_POST['full_name'] ?? ''));
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $contactNumber = trim((string) ($_POST['contact_number'] ?? ''));
        $address = trim((string) ($_POST['address'] ?? ''));

        if ($fullName === '' || $email === '' || $contactNumber === '' || $address === '') {
            $noticeMessage = 'Please complete all required administrator profile fields.';
            $noticeIsError = true;
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $noticeMessage = 'Please enter a valid email address.';
            $noticeIsError = true;
        } else {
            try {
                $dupStmt = $pdo->prepare("SELECT id FROM users WHERE email = :email AND id != :uid LIMIT 1");
                $dupStmt->execute([':email' => $email, ':uid' => $adminId]);

                if ($dupStmt->fetch()) {
                    $noticeMessage = 'That email address is already used by another account.';
                    $noticeIsError = true;
                } else {
                    $nameParts = preg_split('/\s+/', $fullName, 2);
                    $firstName = $nameParts[0] ?? $fullName;
                    $lastName = $nameParts[1] ?? $firstName;

                    $pdo->beginTransaction();

                    $updStmt = $pdo->prepare("
                        UPDATE users
                        SET first_name = :first_name,
                            last_name = :last_name,
                            full_name = :full_name,
                            email = :email,
                            contact_number = :contact_number,
                            address = :address
                        WHERE id = :uid
                    ");
                    $updStmt->execute([
                        ':first_name'     => $firstName,
                        ':last_name'      => $lastName,
                        ':full_name'      => $fullName,
                        ':email'          => $email,
                        ':contact_number' => $contactNumber,
                        ':address'        => $address,
                        ':uid'            => $adminId,
                    ]);

                    $notif = $pdo->prepare("
                        INSERT INTO notifications (user_id, category, title, message, is_read)
                        VALUES (:uid, 'general', 'Admin Profile Updated', 'Your administrator profile details have been updated.', 0)
                    ");
                    $notif->execute([':uid' => $adminId]);

                    $log = $pdo->prepare("
                        INSERT INTO activity_logs (user_id, actor_role, module, action, description)
                        VALUES (:uid, 'admin', 'Admin Profile', 'Update Profile', 'Updated administrator profile details.')
                    ");
                    $log->execute([':uid' => $adminId]);

                    $pdo->commit();

                    $_SESSION['user_name'] = $fullName;
                    $profile['full_name'] = $fullName;
                    $profile['email'] = $email;
                    $profile['contact_number'] = $contactNumber;
                    $profile['address'] = $address;
                    $adminAvatar = strtoupper(substr(trim($fullName), 0, 1) ?: 'A');

                    $noticeMessage = 'Administrator profile updated successfully.';
                    $noticeIsError = false;
                }
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Admin profile update error: ' . $e->getMessage());
                $noticeMessage = 'Unable to update administrator profile right now.';
                $noticeIsError = true;
            }
        }
    } elseif ($action === 'change_password') {
        $currentPass = (string) ($_POST['current_password'] ?? '');
        $newPass = (string) ($_POST['new_password'] ?? '');
        $confirmPass = (string) ($_POST['confirm_password'] ?? '');

        if ($currentPass === '' || $newPass === '' || $confirmPass === '') {
            $noticeMessage = 'Please fill in current password, new password, and confirmation.';
            $noticeIsError = true;
        } elseif (strlen($newPass) < 8) {
            $noticeMessage = 'New password must be at least 8 characters long.';
            $noticeIsError = true;
        } elseif (!hash_equals($newPass, $confirmPass)) {
            $noticeMessage = 'New password and confirmation password do not match.';
            $noticeIsError = true;
        } else {
            try {
                $pwStmt = $pdo->prepare("SELECT password_hash FROM users WHERE id = :uid LIMIT 1");
                $pwStmt->execute([':uid' => $adminId]);
                $pwRow = $pwStmt->fetch();
                $storedHash = (string) ($pwRow['password_hash'] ?? '');

                if (!$pwRow || $storedHash === '' || !password_verify($currentPass, $storedHash)) {
                    $noticeMessage = 'Current password is incorrect.';
                    $noticeIsError = true;
                } else {
                    $newHash = password_hash($newPass, PASSWORD_DEFAULT);

                    $pdo->beginTransaction();

                    $savePw = $pdo->prepare("UPDATE users SET password_hash = :hash WHERE id = :uid");
                    $savePw->execute([':hash' => $newHash, ':uid' => $adminId]);

                    $notif = $pdo->prepare("
                        INSERT INTO notifications (user_id, category, title, message, is_read)
                        VALUES (:uid, 'general', 'Admin Password Changed', 'Your administrator account password was changed.', 0)
                    ");
                    $notif->execute([':uid' => $adminId]);

                    $log = $pdo->prepare("
                        INSERT INTO activity_logs (user_id, actor_role, module, action, description)
                        VALUES (:uid, 'admin', 'Admin Profile', 'Change Password', 'Changed administrator account password.')
                    ");
                    $log->execute([':uid' => $adminId]);

                    $pdo->commit();

                    $noticeMessage = 'Administrator password changed successfully.';
                    $noticeIsError = false;
                }
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Admin password change error: ' . $e->getMessage());
                $noticeMessage = 'Unable to change password right now.';
                $noticeIsError = true;
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Admin Profile | Bayanihan Hub</title>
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
.grid-2{display:grid;grid-template-columns:minmax(0,1.2fr) minmax(0,1fr);gap:16px;align-items:start}
.panel{padding:18px;margin-bottom:18px;background:rgba(255,255,255,.97);border:1px solid var(--border);border-radius:10px;box-shadow:0 3px 12px rgba(10,65,100,.04)}.panel h3{color:#084783;font-size:17px;margin-bottom:5px}.panel .desc{color:var(--muted);font-size:12px;margin-bottom:14px;line-height:1.5}
.meta-box{padding:13px;border:1px solid #e5eff5;border-radius:9px;background:#fbfdff;margin-bottom:14px;font-size:12px;line-height:1.7}
.field{margin-bottom:13px}.field label{display:block;margin-bottom:6px;color:#084783;font-size:12px;font-weight:bold}.field input{width:100%;padding:10px 12px;border:1px solid var(--border);border-radius:8px;background:#fff;color:var(--text);font-size:12px}
.btn{padding:10px 15px;border:0;border-radius:8px;background:#07965e;color:#fff;font-size:12px;font-weight:bold;cursor:pointer}.btn.secondary{background:#edf6fb;color:#07539b;border:1px solid var(--border)}
.badge{display:inline-block;padding:4px 9px;border-radius:20px;font-size:10px;font-weight:bold;background:#d7f7e4;color:#07834d}
.footer{margin-top:auto;padding:14px 25px;text-align:center;color:#fff;background:#07539b;border-top:2px solid #168b50;font-size:11px;line-height:1.8}.footer p{margin-top:3px;color:#d7eaff}
@media(max-width:1100px){.layout{grid-template-columns:210px minmax(0,1fr)}.grid-2{grid-template-columns:1fr}}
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
        <div class="avatar"><?php echo htmlspecialchars($adminAvatar, ENT_QUOTES, 'UTF-8'); ?></div>
        <div><strong><?php echo htmlspecialchars($profile['full_name'], ENT_QUOTES, 'UTF-8'); ?></strong><small>System Administrator</small></div>
    </div>
</header>
<div class="layout">
<aside class="sidebar">
    <h2>Admin Panel</h2>
    <p class="sidebar-description">Manage users, volunteers, assistance requests, activities, and attendance records.</p>
    <div class="menu-heading">ADMIN MENU</div>
    <nav class="menu" aria-label="Admin navigation">
        <a class="menu-item" href="admindashboard.php" aria-current="page"><span class="menu-icon">⌂</span><span>Admin Dashboard</span></a>
        <a class="menu-item" href="user_management.php"><span class="menu-icon">◈</span><span>User Management</span></a>
        <a class="menu-item" href="assistance_requests.php"><span class="menu-icon">▤</span><span>Assistance Requests</span></a>
        <a class="menu-item" href="community_activities.php"><span class="menu-icon">♧</span><span>Community Activities</span></a>
        <a class="menu-item" href="qr_attendance.php"><span class="menu-icon">▦</span><span>QR Attendance</span></a>
        <a class="menu-item" href="attendance_records.php"><span class="menu-icon">◷</span><span>Attendance Records</span></a>
        <a class="menu-item" href="reports.php"><span class="menu-icon">▥</span><span>Reports</span></a>
        <a class="menu-item" href="admin_logs.php"><span class="menu-icon">▣</span><span>Activity Logs</span></a>
        <a class="menu-item active" href="admin_profile.php"><span class="menu-icon">⚙</span><span>My Profile</span></a>
        <a class="menu-item logout-item" href="admin_logout.php"><span class="menu-icon">↪</span><span>Logout</span></a>
    </nav>
</aside>
<main class="content">
    <div class="page-heading">
        <h2>Admin Profile</h2>
        <p>Manage your administrator contact information and account password.</p>
    </div>

    <?php if ($noticeMessage !== ''): ?>
        <div class="notice <?php echo $noticeIsError ? 'error' : ''; ?>" role="status"><?php echo htmlspecialchars($noticeMessage, ENT_QUOTES, 'UTF-8'); ?></div>
    <?php endif; ?>

    <div class="grid-2">
        <section class="panel">
            <h3>Administrator Details</h3>
            <p class="desc">Update your account name, email, contact number, and address.</p>

            <div class="meta-box">
                <strong>Admin Code:</strong> <?php echo htmlspecialchars($profile['user_code'] ?: 'N/A', ENT_QUOTES, 'UTF-8'); ?><br>
                <strong>Role:</strong> Administrator<br>
                <strong>Account Status:</strong> <span class="badge"><?php echo htmlspecialchars($profile['account_status'] ?: 'Approved', ENT_QUOTES, 'UTF-8'); ?></span>
            </div>

            <form method="POST" action="admin_profile.php">
                <input type="hidden" name="action" value="update_profile">

                <div class="field">
                    <label for="full_name">Full Name</label>
                    <input type="text" id="full_name" name="full_name" value="<?php echo htmlspecialchars($profile['full_name'], ENT_QUOTES, 'UTF-8'); ?>" maxlength="185" required>
                </div>

                <div class="field">
                    <label for="email">Email Address</label>
                    <input type="email" id="email" name="email" value="<?php echo htmlspecialchars($profile['email'], ENT_QUOTES, 'UTF-8'); ?>" maxlength="150" required>
                </div>

                <div class="field">
                    <label for="contact_number">Contact Number</label>
                    <input type="text" id="contact_number" name="contact_number" value="<?php echo htmlspecialchars($profile['contact_number'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" maxlength="25" required>
                </div>

                <div class="field">
                    <label for="address">Address</label>
                    <input type="text" id="address" name="address" value="<?php echo htmlspecialchars($profile['address'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" maxlength="255" required>
                </div>

                <button type="submit" class="btn">Save Profile Changes</button>
            </form>
        </section>

        <section class="panel">
            <h3>Change Password</h3>
            <p class="desc">Use at least 8 characters for your administrator password.</p>

            <form method="POST" action="admin_profile.php">
                <input type="hidden" name="action" value="change_password">

                <div class="field">
                    <label for="current_password">Current Password</label>
                    <input type="password" id="current_password" name="current_password" required>
                </div>

                <div class="field">
                    <label for="new_password">New Password</label>
                    <input type="password" id="new_password" name="new_password" minlength="8" required>
                </div>

                <div class="field">
                    <label for="confirm_password">Confirm New Password</label>
                    <input type="password" id="confirm_password" name="confirm_password" minlength="8" required>
                </div>

                <button type="submit" class="btn secondary">Update Password</button>
            </form>
        </section>
    </div>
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