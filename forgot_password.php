<?php

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

session_start();

if (isset($_SESSION['user_id'], $_SESSION['user_role'])) {
    header('Location: ' . ($_SESSION['user_role'] === 'admin' ? 'admindashboard.php' : 'userdashboard.php'));
    exit;
}

require_once __DIR__ . '/db_connect.php';

require_once __DIR__ . '/PHPMailer/src/Exception.php';
require_once __DIR__ . '/PHPMailer/src/PHPMailer.php';
require_once __DIR__ . '/PHPMailer/src/SMTP.php';

$emailInput = '';
$errorMessage = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $emailInput = strtolower(trim((string) ($_POST['email'] ?? '')));

    if ($emailInput === '') {
        $errorMessage = 'Please enter your registered email address.';

    } elseif (!filter_var($emailInput, FILTER_VALIDATE_EMAIL)) {
        $errorMessage = 'Please enter a valid email address.';

    } else {

        $resetId = null;

        try {

            $stmt = $pdo->prepare("
                SELECT id, full_name, email, account_status
                FROM users
                WHERE email = :email
                LIMIT 1
            ");

            $stmt->execute([':email' => $emailInput]);
            $user = $stmt->fetch();

            if (!$user) {

                $errorMessage = 'No account was found with that email address.';

            } else {

                // Generate 6-digit OTP
                $otpCode = (string) random_int(100000, 999999);

                // OTP expires after 10 minutes
                $expiresAt = date('Y-m-d H:i:s', strtotime('+10 minutes'));

                // Remove previous OTP requests
                $deleteStmt = $pdo->prepare("
                    DELETE FROM password_resets
                    WHERE email = :email
                ");

                $deleteStmt->execute([':email' => $emailInput]);

                // Save new OTP in database
                $insertStmt = $pdo->prepare("
                    INSERT INTO password_resets
                    (email, otp_code, expires_at, verified)
                    VALUES (:email, :otp, :expires, 0)
                ");

                $insertStmt->execute([
                    ':email' => $emailInput,
                    ':otp' => $otpCode,
                    ':expires' => $expiresAt
                ]);

                $resetId = (int) $pdo->lastInsertId();

                // Configure PHPMailer
                $mail = new PHPMailer(true);

                $mail->isSMTP();
                $mail->Host = 'smtp.gmail.com';
                $mail->SMTPAuth = true;

                // CHANGE THESE WITH YOUR GMAIL DETAILS
                $mail->Username = 'andalcherry0@gmail.com';
                $mail->Password = 'vgpxvghgudvtffay';

                $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
                $mail->Port = 587;

                $mail->SMTPDebug = 0;
                $mail->CharSet = 'UTF-8';

                $mail->setFrom('andalcherry0@gmail.com', 'Bayanihan Hub');

                $mail->addAddress(
                    $user['email'],
                    $user['full_name']
                );

                $mail->isHTML(true);

                $mail->Subject = 'Bayanihan Hub - Password Reset OTP';

                $mail->Body = '
                    <div style="font-family:Arial,sans-serif;padding:25px;color:#123b68;">
                        <h2 style="color:#07539b;">Bayanihan Hub</h2>

                        <p>Hello ' . htmlspecialchars($user['full_name'], ENT_QUOTES, 'UTF-8') . ',</p>

                        <p>
                            We received a request to reset your Bayanihan Hub account password.
                            Use the verification code below:
                        </p>

                        <div style="
                            background:#eaf5ff;
                            padding:18px;
                            text-align:center;
                            border-radius:8px;
                            margin:20px 0;
                        ">
                            <h1 style="color:#07539b;letter-spacing:8px;margin:0;">
                                ' . $otpCode . '
                            </h1>
                        </div>

                        <p>This OTP will expire after <strong>10 minutes</strong>.</p>

                        <p>If you did not request a password reset, please ignore this email.</p>

                        <p>Thank you,<br><strong>Bayanihan Hub Team</strong></p>
                    </div>
                ';

                $mail->AltBody = "Your Bayanihan Hub password reset OTP is: $otpCode. It will expire after 10 minutes.";

                // Send OTP email
                $mail->send();

                // Save reset session after successful email sending
                $_SESSION['reset_user_id'] = (int) $user['id'];
                $_SESSION['reset_email'] = (string) $user['email'];

                // Record activity
                try {
                    $logStmt = $pdo->prepare("
                        INSERT INTO activity_logs
                        (user_id, actor_role, module, action, description)
                        VALUES (:uid, 'user', 'Authentication', 'Forgot Password', 'Requested a password reset OTP.')
                    ");

                    $logStmt->execute([
                        ':uid' => (int) $user['id']
                    ]);

                } catch (PDOException $logError) {
                    error_log('Forgot password activity log error: ' . $logError->getMessage());
                }

                header('Location: verify_otp.php');
                exit;
            }

        } catch (Throwable $e) {

            // Remove OTP record if email sending fails
            if ($resetId !== null) {
                try {
                    $deleteFailed = $pdo->prepare("
                        DELETE FROM password_resets
                        WHERE id = :id
                    ");

                    $deleteFailed->execute([':id' => $resetId]);

                } catch (PDOException $deleteError) {
                    error_log('OTP cleanup error: ' . $deleteError->getMessage());
                }
            }

            error_log('Forgot password error: ' . $e->getMessage());

            $errorMessage = 'Unable to send OTP to your email. Please check the email configuration and try again.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Forgot Password | Bayanihan Hub</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<style>
*{margin:0;padding:0;box-sizing:border-box}
body{min-height:100vh;font-family:Arial,Helvetica,sans-serif;color:#fff;background:#effafa url('Background.png') center/cover fixed}
.page{min-height:100vh;display:flex;flex-direction:column;background:rgba(5,45,78,.72)}
.header{display:flex;align-items:center;gap:12px;padding:8px 25px;color:#fff;background:linear-gradient(110deg,#07539b,#084783);border-bottom:2px solid #168b50}
.logo{width:58px;height:58px;object-fit:contain;flex-shrink:0}
.brand h1{font-size:24px;line-height:1.3}
.brand p{font-size:12px;line-height:1.5;color:#e0efff}
.main{flex:1;display:flex;align-items:center;justify-content:center;padding:38px 18px}
.auth-panel{width:100%;max-width:490px;padding:42px 40px;border:1px solid rgba(255,255,255,.35);border-radius:17px;background:linear-gradient(145deg,rgba(7,83,155,.97),rgba(8,124,145,.97) 65%,rgba(7,155,104,.97));box-shadow:0 18px 48px rgba(0,0,0,.24)}
.icon{width:68px;height:68px;display:grid;place-items:center;margin-bottom:22px;border:1px solid rgba(255,255,255,.45);border-radius:18px;background:rgba(255,255,255,.13);font-size:29px}
.eyebrow{color:#c9f7e5;font-size:11px;font-weight:bold;letter-spacing:1.5px;text-transform:uppercase}
h2{margin:9px 0 10px;font-size:29px;line-height:1.2}
.intro{margin-bottom:25px;color:#effcff;font-size:13px;line-height:1.7}
.form-group{margin-bottom:18px}
label{display:block;margin-bottom:8px;color:#fff;font-size:12px;font-weight:bold}
input{width:100%;min-height:47px;padding:12px 14px;border:1px solid rgba(255,255,255,.55);border-radius:8px;outline:none;background:rgba(255,255,255,.96);color:#123b68;font:inherit;font-size:13px}
input:focus{border-color:#baf5dc;box-shadow:0 0 0 3px rgba(255,255,255,.17)}
button.primary,.home-button{width:100%;min-height:47px;border-radius:8px;font-size:13px;font-weight:bold;cursor:pointer;transition:.2s}
.primary{border:0;color:#07539b;background:#fff}
.primary:hover{background:#eafff4;transform:translateY(-1px)}
.message{margin-bottom:17px;padding:12px;border-radius:8px;background:#fff;color:#123b68;font-size:12px;line-height:1.6;overflow-wrap:anywhere}
.message.error{border-left:4px solid #d93636}
.links{margin-top:20px;text-align:center;color:#eaf8ff;font-size:12px;line-height:1.9}
.links a{color:#fff;font-weight:bold;text-decoration:underline}
.home-button{display:flex;align-items:center;justify-content:center;margin-top:14px;border:1px solid rgba(255,255,255,.55);color:#fff;background:rgba(255,255,255,.13);text-decoration:none}
.home-button:hover{background:rgba(255,255,255,.22)}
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
<div class="eyebrow">Password Recovery</div>
<h2>Forgot Password</h2>
<p class="intro">Enter your registered email address to receive a 6-digit One-Time Password (OTP) for resetting your password.</p>

<?php if ($errorMessage !== ''): ?>
    <div class="message error" role="alert" aria-live="polite"><?php echo htmlspecialchars($errorMessage, ENT_QUOTES, 'UTF-8'); ?></div>
<?php endif; ?>

<form method="POST" action="forgot_password.php" id="forgotForm">
    <div class="form-group">
        <label for="email">Registered Email Address</label>
        <input type="email" id="email" name="email" value="<?php echo htmlspecialchars($emailInput, ENT_QUOTES, 'UTF-8'); ?>" autocomplete="email" placeholder="Enter your registered email" required>
    </div>

    <button type="submit" class="primary">SEND OTP <i class="fa-solid fa-paper-plane"></i></button>
</form>

<div class="links"><a href="login.php">Back to Login</a></div>
<a class="home-button" href="index.php"><i class="fa-solid fa-house" style="margin-right:8px" aria-hidden="true"></i> BACK TO HOME</a>
</section>
</main>
<footer class="footer"><strong>Bayanihan Hub: Community Volunteer and Assistance Coordination System</strong><br>© <?php echo date('Y'); ?> Bayanihan Hub. All Rights Reserved.</footer>
</div>
</body>
</html>