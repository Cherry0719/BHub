<?php
session_start();

if (isset($_SESSION['user_id'], $_SESSION['user_role'])) {
    $isAdmin = strtolower((string) $_SESSION['user_role']) === 'admin';
    header('Location: ' . ($isAdmin ? 'admindashboard.php' : 'userdashboard.php'));
    exit;
}

require_once __DIR__ . '/db_connect.php';

$email = strtolower(trim((string) ($_SESSION['reset_email'] ?? '')));
$isVerified = !empty($_SESSION['reset_verified']) && $email !== '';
$errorMessage = '';
$successMessage = '';

if ($isVerified) {
    try {
        $otpCheck = $pdo->prepare("
            SELECT id
            FROM password_resets
            WHERE email = :email AND verified = 1 AND expires_at >= NOW()
            ORDER BY id DESC
            LIMIT 1
        ");
        $otpCheck->execute([':email' => $email]);
        if (!$otpCheck->fetch()) {
            $isVerified = false;
        }
    } catch (PDOException $e) {
        error_log('Reset session verification error: ' . $e->getMessage());
        $isVerified = false;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$isVerified) {
        $errorMessage = 'OTP verification is required. Please start the recovery process again.';
    } else {
        $newPassword = (string) ($_POST['new_password'] ?? '');
        $confirmPassword = (string) ($_POST['confirm_password'] ?? '');

        if (mb_strlen($newPassword) < 8) {
            $errorMessage = 'Your new password must contain at least 8 characters.';
        } elseif (!hash_equals($newPassword, $confirmPassword)) {
            $errorMessage = 'New Password and Confirm New Password do not match.';
        } else {
            try {
                $pdo->beginTransaction();

                $userStmt = $pdo->prepare("SELECT id, role FROM users WHERE email = :email LIMIT 1");
                $userStmt->execute([':email' => $email]);
                $user = $userStmt->fetch();

                if (!$user) {
                    $pdo->rollBack();
                    $errorMessage = 'The registered account could not be found. Please request a new OTP.';
                } else {
                    $userId = (int) $user['id'];
                    $actorRole = strtolower((string) ($user['role'] ?? 'user')) === 'admin' ? 'admin' : 'user';
                    $newHash = password_hash($newPassword, PASSWORD_DEFAULT);

                    $updUser = $pdo->prepare("UPDATE users SET password_hash = :hash WHERE id = :id");
                    $updUser->execute([
                        ':hash' => $newHash,
                        ':id'   => $userId,
                    ]);

                    $delReset = $pdo->prepare("DELETE FROM password_resets WHERE email = :email");
                    $delReset->execute([':email' => $email]);

                    $logStmt = $pdo->prepare("
                        INSERT INTO activity_logs (user_id, actor_role, module, action, description)
                        VALUES (:user_id, :actor_role, 'Authentication', 'Password Reset', 'Account password was updated via OTP recovery.')
                    ");
                    $logStmt->execute([
                        ':user_id'    => $userId,
                        ':actor_role' => $actorRole,
                    ]);

                    $pdo->commit();

                    unset(
                        $_SESSION['reset_email'],
                        $_SESSION['reset_verified'],
                        $_SESSION['reset_id'],
                        $_SESSION['reset_user_id'],
                        $_SESSION['reset_otp'],
                        $_SESSION['reset_expires']
                    );
                    $isVerified = false;
                    $successMessage = 'Your password has been successfully changed. You can now sign in using your new password.';
                }
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Password reset error: ' . $e->getMessage());
                $errorMessage = 'Unable to update password right now. Please try again.';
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
<title>Reset Password | Bayanihan Hub</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<style>
*{margin:0;padding:0;box-sizing:border-box}body{min-height:100vh;font-family:Arial,Helvetica,sans-serif;color:#fff;background:#effafa url('Background.png') center/cover fixed}.page{min-height:100vh;display:flex;flex-direction:column;background:rgba(5,45,78,.72)}.header{display:flex;align-items:center;gap:12px;padding:8px 25px;color:#fff;background:linear-gradient(110deg,#07539b,#084783);border-bottom:2px solid #168b50}.logo{width:58px;height:58px;object-fit:contain;flex-shrink:0}.brand h1{font-size:24px;line-height:1.3}.brand p{font-size:12px;line-height:1.5;color:#e0efff}.main{flex:1;display:flex;align-items:center;justify-content:center;padding:38px 18px}.auth-panel{width:100%;max-width:490px;padding:42px 40px;border:1px solid rgba(255,255,255,.35);border-radius:17px;background:linear-gradient(145deg,rgba(7,83,155,.96),rgba(8,124,145,.96) 65%,rgba(7,155,104,.96));box-shadow:0 18px 48px rgba(0,0,0,.24)}.icon{width:68px;height:68px;display:grid;place-items:center;margin-bottom:22px;border:1px solid rgba(255,255,255,.45);border-radius:18px;background:rgba(255,255,255,.13);font-size:29px}.eyebrow{color:#c9f7e5;font-size:11px;font-weight:bold;letter-spacing:1.5px;text-transform:uppercase}.auth-panel h2{margin:9px 0 10px;font-size:29px;line-height:1.2}.intro{margin-bottom:25px;color:#effcff;font-size:13px;line-height:1.7}.form-group{margin-bottom:19px}label{display:block;margin-bottom:8px;color:#fff;font-size:12px;font-weight:bold}.input-wrap{position:relative}input{width:100%;min-height:47px;padding:12px 46px 12px 14px;border:1px solid rgba(255,255,255,.55);border-radius:8px;outline:none;background:rgba(255,255,255,.96);color:#123b68;font:inherit;font-size:13px}input:focus{border-color:#baf5dc;box-shadow:0 0 0 3px rgba(255,255,255,.17)}.toggle{position:absolute;top:50%;right:12px;transform:translateY(-50%);width:28px;height:28px;border:0;background:transparent;color:#07539b;cursor:pointer}.primary,.secondary{width:100%;min-height:47px;border:0;border-radius:8px;font-size:13px;font-weight:bold;cursor:pointer;transition:.2s}.primary{color:#07539b;background:#fff}.primary:hover{transform:translateY(-1px);background:#eafff4}.primary:disabled{opacity:.55;cursor:not-allowed;transform:none}.secondary{margin-top:11px;color:#fff;background:rgba(255,255,255,.13);border:1px solid rgba(255,255,255,.55)}.links{margin-top:20px;text-align:center;color:#eaf8ff;font-size:12px;line-height:1.9}.links a{color:#fff;font-weight:bold;text-decoration:underline}.message{margin-bottom:17px;padding:12px;border-radius:8px;background:#fff;color:#123b68;font-size:12px;line-height:1.6;overflow-wrap:anywhere}.message.error{border-left:4px solid #d93636}.message.success{border-left:4px solid #168b50}.hint{margin-top:-10px;margin-bottom:17px;color:#e5f8f1;font-size:11px;line-height:1.5}.footer{padding:15px 20px;color:#e7f3ff;background:linear-gradient(110deg,#07539b,#084783);border-top:2px solid #168b50;text-align:center;font-size:11px;line-height:1.6}@media(max-width:600px){.header{padding:8px 14px}.logo{width:47px;height:47px}.brand h1{font-size:20px}.brand p{font-size:10px}.main{padding:25px 14px}.auth-panel{padding:30px 23px}.auth-panel h2{font-size:25px}.footer{font-size:10px}}@media(max-width:380px){.header{gap:8px;padding:8px 11px}.logo{width:41px;height:41px}.brand h1{font-size:17px}.brand p{font-size:9px}.auth-panel{padding:25px 17px}}
</style>
</head>
<body>
<div class="page">
<header class="header">
<img src="Logo.png" alt="Bayanihan Hub Logo" class="logo">
<div class="brand"><h1>Bayanihan Hub</h1><p>Community Volunteer and Assistance Coordination System</p></div>
</header>
<main class="main">
<section class="auth-panel">
<div class="eyebrow">Account Security</div>
<h2>Reset Password</h2>
<p class="intro">Create a new password for your Bayanihan Hub account. Make sure both password fields match.</p>

<?php if ($successMessage !== ''): ?>
    <div class="message success" role="alert" aria-live="polite">
        <?php echo htmlspecialchars($successMessage, ENT_QUOTES, 'UTF-8'); ?> <a href="login.php" style="color:#07539b;font-weight:bold;">Go to Login</a>
    </div>
<?php elseif ($errorMessage !== ''): ?>
    <div class="message error" role="alert" aria-live="polite"><?php echo htmlspecialchars($errorMessage, ENT_QUOTES, 'UTF-8'); ?></div>
<?php elseif (!$isVerified): ?>
    <div class="message error" role="alert" aria-live="polite">You complete the OTP verification.</div>
<?php endif; ?>

<form method="POST" action="reset_password.php" id="resetForm">
<div class="form-group"><label for="newPassword">New Password</label><div class="input-wrap"><input type="password" id="newPassword" name="new_password" minlength="8" autocomplete="new-password" placeholder="Enter new password" required <?php echo !$isVerified ? 'disabled' : ''; ?>><button type="button" class="toggle" data-target="newPassword" aria-label="Show password"><i class="fa-solid fa-eye"></i></button></div></div>
<div class="hint">Password must contain at least 8 characters.</div>
<div class="form-group"><label for="confirmPassword">Confirm New Password</label><div class="input-wrap"><input type="password" id="confirmPassword" name="confirm_password" minlength="8" autocomplete="new-password" placeholder="Re-enter new password" required <?php echo !$isVerified ? 'disabled' : ''; ?>><button type="button" class="toggle" data-target="confirmPassword" aria-label="Show password"><i class="fa-solid fa-eye"></i></button></div></div>
<button type="submit" class="primary" <?php echo !$isVerified ? 'disabled' : ''; ?>>UPDATE PASSWORD <i class="fa-solid fa-check"></i></button>
</form>

<div class="links"><a href="login.php">Back to Login</a></div>
<a class="secondary" href="index.php" style="display:flex;align-items:center;justify-content:center;text-decoration:none"><i class="fa-solid fa-house" style="margin-right:8px" aria-hidden="true"></i> BACK TO HOME</a>
</section>
</main>
<footer class="footer"><strong>Bayanihan Hub: Community Volunteer and Assistance Coordination System</strong><br>© <?php echo date('Y'); ?> Bayanihan Hub. All Rights Reserved.</footer>
</div>
<script>
document.querySelectorAll('.toggle').forEach(btn=>btn.addEventListener('click',function(){const input=document.getElementById(this.dataset.target),icon=this.querySelector('i'),show=input.type==='password';input.type=show?'text':'password';icon.classList.toggle('fa-eye',!show);icon.classList.toggle('fa-eye-slash',show);this.setAttribute('aria-label',show?'Hide password':'Show password');}));
</script>
</body>
</html>