<?php
session_start();

if (isset($_SESSION['user_id'], $_SESSION['user_role'])) {
    $isAdmin = strtolower((string) $_SESSION['user_role']) === 'admin';
    header('Location: ' . ($isAdmin ? 'admindashboard.php' : 'userdashboard.php'));
    exit;
}

require_once __DIR__ . '/db_connect.php';

$email = strtolower(trim((string) ($_SESSION['reset_email'] ?? $_GET['email'] ?? '')));
$errorMessage = '';
$infoMessage = '';
$hasActiveRequest = false;

if ($email !== '') {
    try {
        $checkStmt = $pdo->prepare("
            SELECT id, expires_at, verified
            FROM password_resets
            WHERE email = :email
            ORDER BY id DESC
            LIMIT 1
        ");
        $checkStmt->execute([':email' => $email]);
        $latestReset = $checkStmt->fetch();

        if ($latestReset && !empty($latestReset['expires_at']) && strtotime((string) $latestReset['expires_at']) >= time()) {
            $hasActiveRequest = true;
            $_SESSION['reset_email'] = $email;
        }
    } catch (PDOException $e) {
        error_log('OTP lookup error: ' . $e->getMessage());
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $enteredOtp = trim((string) ($_POST['otp'] ?? ''));

    if ($email === '' || !$hasActiveRequest) {
        $errorMessage = 'No active password recovery request was found. Please return to Forgot Password and request an OTP first.';
    } elseif (!preg_match('/^\d{6}$/', $enteredOtp)) {
        $errorMessage = 'Please enter all 6 digits of your OTP.';
    } else {
        try {
            $stmt = $pdo->prepare("
                SELECT id, otp_code, expires_at
                FROM password_resets
                WHERE email = :email
                ORDER BY id DESC
                LIMIT 1
            ");
            $stmt->execute([':email' => $email]);
            $row = $stmt->fetch();

            if (!$row) {
                $errorMessage = 'No OTP record found for this email. Please request a new OTP.';
            } elseif (empty($row['expires_at']) || strtotime((string) $row['expires_at']) < time()) {
                $errorMessage = 'Your OTP has expired. Please request a new OTP.';
            } elseif (!hash_equals((string) $row['otp_code'], $enteredOtp)) {
                $errorMessage = 'The OTP you entered is incorrect. Please try again.';
            } else {
                $upd = $pdo->prepare("UPDATE password_resets SET verified = 1 WHERE id = :id");
                $upd->execute([':id' => (int) $row['id']]);

                $_SESSION['reset_email'] = $email;
                $_SESSION['reset_verified'] = true;
                $_SESSION['reset_id'] = (int) $row['id'];

                header('Location: reset_password.php');
                exit;
            }
        } catch (PDOException $e) {
            error_log('OTP verification error: ' . $e->getMessage());
            $errorMessage = 'Unable to verify OTP right now. Please try again.';
        }
    }
}

$maskedEmail = 'your email';
if ($email !== '' && strpos($email, '@') !== false) {
    [$localPart, $domainPart] = explode('@', $email, 2);
    $maskedEmail = mb_substr($localPart, 0, 2) . '•••@' . $domainPart;
}

$canSubmitOtp = ($email !== '' && $hasActiveRequest);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>OTP Verification | Bayanihan Hub</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<style>
*{margin:0;padding:0;box-sizing:border-box}
body{min-height:100vh;font-family:Arial,Helvetica,sans-serif;color:#fff;background:#effafa url('Background.png') center/cover fixed}
.page{min-height:100vh;display:flex;flex-direction:column;background:rgba(5,45,78,.72)}
.header{display:flex;align-items:center;gap:12px;padding:8px 25px;color:#fff;background:linear-gradient(110deg,#07539b,#084783);border-bottom:2px solid #168b50}
.logo{width:58px;height:58px;object-fit:contain;flex-shrink:0}.brand h1{font-size:24px;line-height:1.3}.brand p{font-size:12px;line-height:1.5;color:#e0efff}
.main{flex:1;display:flex;align-items:center;justify-content:center;padding:38px 18px}
.auth-panel{width:100%;max-width:490px;padding:42px 40px;border:1px solid rgba(255,255,255,.35);border-radius:17px;background:linear-gradient(145deg,rgba(7,83,155,.97),rgba(8,124,145,.97) 65%,rgba(7,155,104,.97));box-shadow:0 18px 48px rgba(0,0,0,.24)}
.icon{width:68px;height:68px;display:grid;place-items:center;margin-bottom:22px;border:1px solid rgba(255,255,255,.45);border-radius:18px;background:rgba(255,255,255,.13);font-size:29px}
.eyebrow{color:#c9f7e5;font-size:11px;font-weight:bold;letter-spacing:1.5px;text-transform:uppercase}
h2{margin:9px 0 10px;font-size:29px;line-height:1.2}.intro{margin-bottom:25px;color:#effcff;font-size:13px;line-height:1.7}
label{display:block;margin-bottom:8px;color:#fff;font-size:12px;font-weight:bold}
input{width:100%;min-height:49px;padding:12px 14px;border:1px solid rgba(255,255,255,.55);border-radius:8px;outline:none;background:#fff;color:#123b68;font:inherit;font-size:20px;letter-spacing:9px;text-align:center}
input:focus{border-color:#baf5dc;box-shadow:0 0 0 3px rgba(255,255,255,.17)}
button,.home-button{width:100%;min-height:47px;border-radius:8px;font-size:13px;font-weight:bold;cursor:pointer;transition:.2s}
.primary{margin-top:18px;border:0;color:#07539b;background:#fff}.primary:hover{background:#eafff4;transform:translateY(-1px)}.primary:disabled{opacity:.55;cursor:not-allowed;transform:none}
.message{margin-bottom:17px;padding:12px;border-radius:8px;background:#fff;color:#123b68;font-size:12px;line-height:1.6;overflow-wrap:anywhere}
.message.error{border-left:4px solid #d93636}.message.success{border-left:4px solid #168b50}
.links{margin-top:20px;text-align:center;color:#eaf8ff;font-size:12px;line-height:1.9}.links a{color:#fff;font-weight:bold;text-decoration:underline}
.home-button{display:flex;align-items:center;justify-content:center;margin-top:14px;border:1px solid rgba(255,255,255,.55);color:#fff;background:rgba(255,255,255,.13);text-decoration:none}.home-button:hover{background:rgba(255,255,255,.22)}
.footer{padding:15px 20px;color:#e7f3ff;background:linear-gradient(110deg,#07539b,#084783);border-top:2px solid #168b50;text-align:center;font-size:11px;line-height:1.6}
@media(max-width:600px){.header{padding:8px 14px}.logo{width:47px;height:47px}.brand h1{font-size:20px}.brand p{font-size:10px}.main{padding:25px 14px}.auth-panel{padding:30px 23px}.auth-panel h2{font-size:25px}.footer{font-size:10px}}
@media(max-width:380px){.header{gap:8px;padding:8px 11px}.logo{width:41px;height:41px}.brand h1{font-size:17px}.brand p{font-size:9px}.auth-panel{padding:25px 17px}}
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
<div class="eyebrow">Identity Verification</div>
<h2>OTP Verification</h2>
<p class="intro">Enter the 6-digit One-Time Password sent for your registered email address: <strong><?php echo htmlspecialchars($maskedEmail, ENT_QUOTES, 'UTF-8'); ?></strong>.</p>

<?php if ($errorMessage !== ''): ?>
    <div class="message error" role="alert" aria-live="polite"><?php echo htmlspecialchars($errorMessage, ENT_QUOTES, 'UTF-8'); ?></div>
<?php elseif (!$canSubmitOtp): ?>
    <div class="message error" role="alert" aria-live="polite">No active password recovery request was found or your OTP has expired. Please return to Forgot Password and request a new OTP.</div>
<?php endif; ?>

<form method="POST" action="verify_otp.php<?php echo $email !== '' ? '?email=' . urlencode($email) : ''; ?>" id="otpForm">
<label for="otp">6-Digit Verification Code</label>
<input type="text" id="otp" name="otp" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]{6}" placeholder="••••••" required <?php echo !$canSubmitOtp ? 'disabled' : ''; ?>>
<button type="submit" class="primary" id="verifyButton" <?php echo !$canSubmitOtp ? 'disabled' : ''; ?>>VERIFY OTP <i class="fa-solid fa-check"></i></button>
</form>

<div class="links"><a href="forgot_password.php">Request a new OTP</a><br><a href="login.php">Back to Login</a></div>
<a class="home-button" href="index.php"><i class="fa-solid fa-house" style="margin-right:8px" aria-hidden="true"></i> BACK TO HOME</a>
</section>
</main>
<footer class="footer"><strong>Bayanihan Hub: Community Volunteer and Assistance Coordination System</strong><br>© <?php echo date('Y'); ?> Bayanihan Hub. All Rights Reserved.</footer>
</div>
<script>
const otpInput = document.getElementById('otp');
if (otpInput) {
    otpInput.addEventListener('input', function () {
        this.value = this.value.replace(/\D/g, '').slice(0, 6);
    });
}
</script>
</body>
</html>